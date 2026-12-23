#include "sip_phone.h"
#include "md5.h"
#include "platform.h"

#include <algorithm>
#include <ctype.h>
#include <arpa/inet.h>
#include <fcntl.h>
#include <netdb.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <unistd.h>

namespace {

const uint32_t T1 = 500;        // RFC 3261 timers
const uint32_t T2 = 4000;
const uint32_t kTxTimeout = 32000;
const uint32_t kRingLimit = 180000;
const char* kAllow = "INVITE, ACK, CANCEL, BYE, OPTIONS, INFO, NOTIFY, UPDATE";

sockaddr_in toSock(const NetAddr& a) {
    sockaddr_in s = {};
    s.sin_family = AF_INET;
    s.sin_addr.s_addr = a.ip;
    s.sin_port = a.port;
    return s;
}

NetAddr fromSock(const sockaddr_in& s) {
    NetAddr a;
    a.ip = s.sin_addr.s_addr;
    a.port = s.sin_port;
    return a;
}

std::string ipText(const NetAddr& a) {
    in_addr in = {};
    in.s_addr = a.ip;
    return inet_ntoa(in);
}

bool reached(uint32_t now, uint32_t t) {
    return (int32_t)(now - t) >= 0;
}

std::string firstLine(const std::string& s) {
    size_t e = s.find("\r\n");
    return s.substr(0, e == std::string::npos ? std::min<size_t>(s.size(), 80) : e);
}

std::string answerDirection(const std::string& offer) {
    if (offer == "sendonly") return "recvonly";
    if (offer == "recvonly") return "sendonly";
    if (offer == "inactive") return "inactive";
    return "sendrecv";
}

}  // namespace

const char* reg_state_name(RegState s) {
    switch (s) {
        case RegState::Off: return "off";
        case RegState::Registering: return "registering";
        case RegState::Registered: return "registered";
        case RegState::Failed: return "failed";
    }
    return "?";
}

const char* call_state_name(CallState s) {
    switch (s) {
        case CallState::Idle: return "idle";
        case CallState::Calling: return "calling";
        case CallState::Ringing: return "ringing";
        case CallState::Incoming: return "incoming";
        case CallState::Active: return "active";
        case CallState::Ending: return "ending";
    }
    return "?";
}

std::string SipPhone::token(int bytes) {
    static const char* hex = "0123456789abcdef";
    std::string out;
    for (int i = 0; i < bytes; i++) {
        uint32_t r = phone_random();
        out += hex[(r >> 4) & 15];
        out += hex[r & 15];
    }
    return out;
}

std::string SipPhone::reasonFor(int code) {
    switch (code) {
        case 402: return "Not enough credit";
        case 403: return "Call not allowed. Check your balance";
        case 404: case 604: return "Number not found";
        case 408: case 480: return "No answer";
        case 410: return "Number no longer in use";
        case 484: return "Incomplete number";
        case 486: case 600: return "Busy";
        case 487: return "Call cancelled";
        case 488: case 606: return "Codec not accepted. Ask support to allow alaw/ulaw";
        case 503: case 502: return "Network busy, try again";
        case 603: return "Call declined";
    }
    if (code >= 500) return "Server error (" + std::to_string(code) + ")";
    return "Call failed (" + std::to_string(code) + ")";
}

// ------------------------------------------------------------------ setup

bool SipPhone::begin(const SipConfig& config) {
    end();
    std::lock_guard<std::mutex> lock(lock_);
    cfg_ = config;
    st_ = PhoneStatus();
    if (cfg_.server.empty() || cfg_.user.empty()) {
        setReg(RegState::Failed, "Enter the SIP server and username");
        return false;
    }
    fd_ = socket(AF_INET, SOCK_DGRAM, IPPROTO_UDP);
    if (fd_ < 0) {
        setReg(RegState::Failed, "No network socket");
        return false;
    }
    sockaddr_in a = {};
    a.sin_family = AF_INET;
    a.sin_addr.s_addr = htonl(INADDR_ANY);
    a.sin_port = htons(cfg_.localPort);
    if (bind(fd_, (sockaddr*)&a, sizeof(a)) != 0) {
        a.sin_port = 0;
        bind(fd_, (sockaddr*)&a, sizeof(a));
    }
    socklen_t len = sizeof(a);
    getsockname(fd_, (sockaddr*)&a, &len);
    cfg_.localPort = ntohs(a.sin_port);
    fcntl(fd_, F_SETFL, fcntl(fd_, F_GETFL, 0) | O_NONBLOCK);

    bool rtpOk = false;
    for (int i = 0; i < 20 && !rtpOk; i++) rtpOk = rtp_.open((uint16_t)(cfg_.rtpPort + 2 * i));
    if (!rtpOk) {
        setReg(RegState::Failed, "No port for voice");
        return false;
    }

    regCallId_ = token(8) + "@unityphone";
    regTag_ = token(4);
    regCseq_ = (int)(phone_random() % 1000) + 1;
    regAuthTries_ = 0;
    if (!resolve()) {
        setReg(RegState::Failed, "Cannot find " + cfg_.server);
        regRefreshAt_ = phone_millis() + 15000;
        return true;
    }
    phone_log("SIP %s@%s via %s:%u, local %s:%u, voice port %u", cfg_.user.c_str(), domain().c_str(),
              ipText(server_).c_str(), (unsigned)ntohs(server_.port), localIp_.c_str(), (unsigned)cfg_.localPort,
              (unsigned)rtp_.localPort());
    sendRegister("");
    return true;
}

void SipPhone::end() {
    std::lock_guard<std::mutex> lock(lock_);
    if (fd_ < 0) return;
    if (st_.call == CallState::Active) sendBye();
    if (st_.reg == RegState::Registered) {
        uint32_t keep = cfg_.expires;
        cfg_.expires = 0;
        sendRegister("");  // best effort: no wait for the answer
        cfg_.expires = keep;
    }
    rtp_.close();
    ::close(fd_);
    fd_ = -1;
    regTx_ = ClientTx();
    inviteTx_ = ClientTx();
    otherTx_ = ClientTx();
    okRetx_ = Retransmit();
    st_.reg = RegState::Off;
    st_.call = CallState::Idle;
    st_.version++;
}

bool SipPhone::resolve() {
    addrinfo hints = {};
    hints.ai_family = AF_INET;
    hints.ai_socktype = SOCK_DGRAM;
    addrinfo* res = nullptr;
    std::string port = std::to_string(cfg_.port);
    if (getaddrinfo(cfg_.server.c_str(), port.c_str(), &hints, &res) != 0 || res == nullptr) return false;
    sockaddr_in found;
    memcpy(&found, res->ai_addr, sizeof(found));
    freeaddrinfo(res);
    server_ = fromSock(found);

    // Our own address on the way to the server, for Via, Contact and SDP.
    int probe = socket(AF_INET, SOCK_DGRAM, IPPROTO_UDP);
    if (probe >= 0) {
        sockaddr_in to = toSock(server_);
        if (connect(probe, (sockaddr*)&to, sizeof(to)) == 0) {
            sockaddr_in me = {};
            socklen_t len = sizeof(me);
            if (getsockname(probe, (sockaddr*)&me, &len) == 0) localIp_ = inet_ntoa(me.sin_addr);
        }
        ::close(probe);
    }
    if (localIp_.empty() || localIp_ == "0.0.0.0") return false;
    return true;
}

std::string SipPhone::localIp() {
    std::lock_guard<std::mutex> lock(lock_);
    return localIp_;
}

PhoneStatus SipPhone::status() {
    std::lock_guard<std::mutex> lock(lock_);
    return st_;
}

void SipPhone::setReg(RegState s, const std::string& info) {
    if (st_.reg != s || st_.regInfo != info) {
        st_.reg = s;
        st_.regInfo = info;
        st_.version++;
    }
}

void SipPhone::setCall(CallState s) {
    if (st_.call != s) {
        st_.call = s;
        st_.version++;
        phone_log("call: %s", call_state_name(s));
    }
}

// ------------------------------------------------------------------ transport

void SipPhone::send(const std::string& data, const NetAddr& addr) {
    if (fd_ < 0) return;
    sockaddr_in to = toSock(addr);
    sendto(fd_, data.data(), data.size(), 0, (const sockaddr*)&to, sizeof(to));
    if (data.size() > 4) phone_log("SIP > %s", firstLine(data).c_str());
}

void SipPhone::startTx(ClientTx& tx, const std::string& method, int cseq, const std::string& branch, const std::string& data) {
    uint32_t now = phone_millis();
    tx.active = true;
    tx.method = method;
    tx.cseq = cseq;
    tx.branch = branch;
    tx.data = data;
    tx.interval = T1;
    tx.nextSend = now + T1;
    tx.deadline = now + kTxTimeout;
    tx.provisional = false;
    sendToServer(data);
}

void SipPhone::runTx(ClientTx& tx, uint32_t now) {
    if (!tx.active || tx.provisional) return;
    if (reached(now, tx.nextSend)) {
        sendToServer(tx.data);
        tx.interval = tx.method == "INVITE" ? tx.interval * 2 : std::min(tx.interval * 2, T2);
        tx.nextSend = now + tx.interval;
    }
}

std::string SipPhone::contact() const {
    return "<sip:" + cfg_.user + "@" + localIp_ + ":" + std::to_string(cfg_.localPort) + ">";
}

std::string SipPhone::via(const std::string& branch) const {
    return "SIP/2.0/UDP " + localIp_ + ":" + std::to_string(cfg_.localPort) + ";rport;branch=" + branch;
}

std::string SipPhone::authorization(const std::string& challenge, const std::string& method, const std::string& uri) {
    std::string realm = sip_auth_param(challenge, "realm");
    std::string nonce = sip_auth_param(challenge, "nonce");
    std::string opaque = sip_auth_param(challenge, "opaque");
    std::string qop = sip_auth_param(challenge, "qop");
    std::string user = cfg_.authUser.empty() ? cfg_.user : cfg_.authUser;
    std::string ha1 = md5_hex(user + ":" + realm + ":" + cfg_.password);
    std::string ha2 = md5_hex(method + ":" + uri);
    std::string out = "Digest username=\"" + user + "\", realm=\"" + realm + "\", nonce=\"" + nonce + "\", uri=\"" + uri + "\"";
    bool useQop = false;
    for (const std::string& q : sip_split_list(qop)) {
        if (sip_iequals(q, "auth")) useQop = true;
    }
    if (useQop) {
        if (nonce != nonceForCount_) {
            nonceForCount_ = nonce;
            nonceCount_ = 0;
        }
        char nc[9];
        snprintf(nc, sizeof(nc), "%08x", (unsigned)++nonceCount_);
        std::string cnonce = token(8);
        out += ", response=\"" + md5_hex(ha1 + ":" + nonce + ":" + nc + ":" + cnonce + ":auth:" + ha2) + "\"";
        out += ", algorithm=MD5, qop=auth, nc=" + std::string(nc) + ", cnonce=\"" + cnonce + "\"";
    } else {
        out += ", response=\"" + md5_hex(ha1 + ":" + nonce + ":" + ha2) + "\", algorithm=MD5";
    }
    if (!opaque.empty()) out += ", opaque=\"" + opaque + "\"";
    return out;
}

std::string SipPhone::ourSdp(int answerPayload, int dtmf, const std::string& direction) {
    return sdp_build(localIp_, rtp_.localPort(), dlg_.sdpSession, dlg_.sdpVersion, answerPayload, dtmf, direction);
}

// ------------------------------------------------------------------ main loop

void SipPhone::poll() {
    std::lock_guard<std::mutex> lock(lock_);
    if (fd_ < 0) return;
    char buf[4096];
    for (int i = 0; i < 16; i++) {
        sockaddr_in from = {};
        socklen_t fromLen = sizeof(from);
        int n = recvfrom(fd_, buf, sizeof(buf) - 1, 0, (sockaddr*)&from, &fromLen);
        if (n <= 0) break;
        onPacket(buf, (size_t)n, fromSock(from));
    }
    rtp_.receive();

    uint32_t now = phone_millis();
    runTx(regTx_, now);
    runTx(inviteTx_, now);
    runTx(otherTx_, now);

    if (regTx_.active && reached(now, regTx_.deadline)) {
        regTx_.active = false;
        setReg(RegState::Failed, "The SIP server does not answer");
        regRefreshAt_ = now + 30000;
    }
    if (inviteTx_.active && reached(now, inviteTx_.deadline)) {
        inviteTx_.active = false;
        if (inviteTx_.provisional && st_.call == CallState::Ringing) {
            sendCancel();
            pendingEnd_ = "No answer";
        } else {
            endCall(st_.call == CallState::Ending ? pendingEnd_ : "The SIP server does not answer");
        }
    }
    if (otherTx_.active && reached(now, otherTx_.deadline)) {
        otherTx_.active = false;
        if (st_.call == CallState::Ending) endCall(pendingEnd_);
    }
    if (st_.call == CallState::Ending && endingDeadline_ && reached(now, endingDeadline_)) endCall(pendingEnd_);

    if (okRetx_.active) {
        if (reached(now, okRetx_.deadline)) {
            okRetx_.active = false;
            if (st_.call == CallState::Active && !dlg_.outgoing) {
                sendBye();
                pendingEnd_ = "Connection lost";
            }
        } else if (reached(now, okRetx_.nextSend)) {
            send(okRetx_.data, okRetx_.to);
            okRetx_.interval = std::min(okRetx_.interval * 2, T2);
            okRetx_.nextSend = now + okRetx_.interval;
        }
    }

    if (st_.call == CallState::Active && rtp_.active() && reached(now, rtp_.lastReceiveMs() + 60000)) {
        phone_log("no voice for 60 s, hanging up");
        sendBye();
        pendingEnd_ = "Connection lost";
    }

    if (!regTx_.active && regRefreshAt_ && reached(now, regRefreshAt_)) {
        regRefreshAt_ = 0;
        if (localIp_.empty() || st_.reg == RegState::Failed) {
            if (!resolve()) {
                setReg(RegState::Failed, "Cannot find " + cfg_.server);
                regRefreshAt_ = now + 15000;
                return;
            }
        }
        regAuthTries_ = 0;
        sendRegister("");
    }
    if (st_.reg == RegState::Registered && reached(now, keepaliveAt_)) {
        sockaddr_in to = toSock(server_);
        sendto(fd_, "\r\n\r\n", 4, 0, (sockaddr*)&to, sizeof(to));  // keeps the router's NAT path open
        keepaliveAt_ = now + 25000;
    }
}

void SipPhone::onPacket(const char* data, size_t len, const NetAddr& from) {
    bool blank = true;
    for (size_t i = 0; i < len && blank; i++) blank = data[i] == '\r' || data[i] == '\n' || data[i] == ' ' || data[i] == 0;
    if (blank) return;  // keepalive
    SipMessage m;
    if (!m.parse(data, len)) {
        phone_log("SIP < unreadable packet (%u bytes)", (unsigned)len);
        return;
    }
    if (m.isRequest) {
        phone_log("SIP < %s %s", m.method.c_str(), m.uri.c_str());
        onRequest(m, from);
        return;
    }
    phone_log("SIP < %d %s (%s)", m.status, m.reason.c_str(), m.cseqMethod().c_str());
    std::string method = m.cseqMethod();
    if (method == "REGISTER" && m.callId() == regCallId_) onRegisterResponse(m);
    else if (method == "INVITE") onInviteResponse(m);
    else if ((method == "BYE" || method == "CANCEL") && m.callId() == dlg_.callId) onOtherResponse(m);
}

// ------------------------------------------------------------------ registration

void SipPhone::sendRegister(const std::string& authHeader) {
    std::string branch = "z9hG4bK" + token(8);
    int cseq = ++regCseq_;
    std::string uri = "sip:" + domain();
    std::string msg = "REGISTER " + uri + " SIP/2.0\r\n"
        "Via: " + via(branch) + "\r\n"
        "Max-Forwards: 70\r\n"
        "From: <" + aor() + ">;tag=" + regTag_ + "\r\n"
        "To: <" + aor() + ">\r\n"
        "Call-ID: " + regCallId_ + "\r\n"
        "CSeq: " + std::to_string(cseq) + " REGISTER\r\n"
        "Contact: " + contact() + "\r\n"
        "Expires: " + std::to_string(cfg_.expires) + "\r\n"
        "Allow: " + kAllow + "\r\n"
        "User-Agent: " + cfg_.userAgent + "\r\n" +
        authHeader +
        "Content-Length: 0\r\n\r\n";
    if (cfg_.expires > 0 && st_.reg != RegState::Registered) setReg(RegState::Registering, "");
    startTx(regTx_, "REGISTER", cseq, branch, msg);
}

void SipPhone::onRegisterResponse(const SipMessage& r) {
    if (!regTx_.active || r.cseq() != regTx_.cseq) return;
    if (r.status < 200) {
        regTx_.provisional = true;
        return;
    }
    regTx_.active = false;
    uint32_t now = phone_millis();
    if (r.status == 401 || r.status == 407) {
        std::string challenge = r.get(r.status == 401 ? "WWW-Authenticate" : "Proxy-Authenticate");
        bool stale = sip_iequals(sip_auth_param(challenge, "stale"), "true");
        if (regAuthTries_ >= 1 && !stale) {
            setReg(RegState::Failed, "Wrong SIP username or password");
            regRefreshAt_ = now + 60000;
            return;
        }
        regAuthTries_++;
        std::string header = r.status == 401 ? "Authorization: " : "Proxy-Authorization: ";
        sendRegister(header + authorization(challenge, "REGISTER", "sip:" + domain()) + "\r\n");
        return;
    }
    if (r.status == 423) {
        uint32_t min = (uint32_t)atoi(r.get("Min-Expires").c_str());
        if (min > cfg_.expires && min < 7200) {
            cfg_.expires = min;
            sendRegister("");
            return;
        }
    }
    if (r.status >= 200 && r.status < 300) {
        if (cfg_.expires == 0) {
            setReg(RegState::Off, "");
            return;
        }
        uint32_t expires = 0;
        for (const std::string& c : r.getAll("Contact")) {
            std::string e = sip_param(c, "expires");
            if (!e.empty() && sip_uri_of(c).find(localIp_) != std::string::npos) expires = (uint32_t)atoi(e.c_str());
        }
        if (expires == 0) expires = (uint32_t)atoi(r.get("Expires").c_str());
        if (expires == 0 || expires > cfg_.expires) expires = cfg_.expires;
        regAuthTries_ = 0;
        setReg(RegState::Registered, "");
        uint32_t refresh = expires > 60 ? (expires - 30) : (expires * 3 / 4 + 1);
        regRefreshAt_ = now + refresh * 1000;
        keepaliveAt_ = now + 25000;
        return;
    }
    std::string why = r.status == 403 ? "SIP line refused: blocked or wrong password"
                    : r.status == 404 ? "Unknown SIP username"
                    : "Registration refused (" + std::to_string(r.status) + ")";
    setReg(RegState::Failed, why);
    regRefreshAt_ = now + 60000;
}

// ------------------------------------------------------------------ outgoing calls

bool SipPhone::dial(const std::string& raw) {
    std::lock_guard<std::mutex> lock(lock_);
    if (fd_ < 0 || st_.call != CallState::Idle || localIp_.empty()) return false;
    // Phone numbers keep digits, * and # (spaces, dashes and brackets go); SIP names such as "office2" keep their letters.
    bool name = false;
    for (char c : raw) name = name || isalpha((unsigned char)c);
    std::string number;
    for (char c : raw) {
        if ((c >= '0' && c <= '9') || c == '*' || c == '#' || (c == '+' && number.empty())) number += c;
        else if (name && (isalpha((unsigned char)c) || c == '.' || c == '_' || c == '-')) number += c;
    }
    if (cfg_.stripPlus && !number.empty() && number[0] == '+') number.erase(0, 1);
    if (number.empty()) return false;

    dlg_ = Dialog();
    dlg_.outgoing = true;
    dlg_.callId = token(10) + "@" + localIp_;
    dlg_.localTag = token(4);
    std::string display = cfg_.displayName.empty() ? "" : "\"" + cfg_.displayName + "\" ";
    dlg_.localIdentity = display + "<" + aor() + ">;tag=" + dlg_.localTag;
    dlg_.remoteUri = "sip:" + number + "@" + domain();
    dlg_.remoteIdentity = "<" + dlg_.remoteUri + ">";
    dlg_.inviteUri = dlg_.remoteUri;
    dlg_.sdpSession = phone_random() % 1000000000u;
    st_.number = number;
    st_.name.clear();
    st_.outgoing = true;
    st_.ended.clear();
    st_.answeredAt = 0;
    pendingEnd_ = "Call ended";
    setCall(CallState::Calling);
    std::string msg = buildInvite("");
    startTx(inviteTx_, "INVITE", dlg_.inviteCseq, dlg_.inviteBranch, msg);
    return true;
}

std::string SipPhone::buildInvite(const std::string& authHeader) {
    dlg_.inviteBranch = "z9hG4bK" + token(8);
    dlg_.inviteCseq = ++dlg_.localCseq;
    std::string sdp = ourSdp(-1, 101, "sendrecv");
    return "INVITE " + dlg_.inviteUri + " SIP/2.0\r\n"
        "Via: " + via(dlg_.inviteBranch) + "\r\n"
        "Max-Forwards: 70\r\n"
        "From: " + dlg_.localIdentity + "\r\n"
        "To: <" + dlg_.remoteUri + ">\r\n"
        "Call-ID: " + dlg_.callId + "\r\n"
        "CSeq: " + std::to_string(dlg_.inviteCseq) + " INVITE\r\n"
        "Contact: " + contact() + "\r\n"
        "Allow: " + kAllow + "\r\n"
        "User-Agent: " + cfg_.userAgent + "\r\n" +
        authHeader +
        "Content-Type: application/sdp\r\n"
        "Content-Length: " + std::to_string(sdp.size()) + "\r\n\r\n" + sdp;
}

void SipPhone::onInviteResponse(const SipMessage& r) {
    if (r.callId() != dlg_.callId || !dlg_.outgoing) {
        // A late 200 OK for a call we already gave up: acknowledge and end it on the server too.
        if (r.status >= 200 && r.status < 300 && r.callId() == endedCallId_) {
            phone_log("late answer for a finished call, hanging it up");
        }
        return;
    }
    if (r.cseq() != dlg_.inviteCseq) return;  // the INVITE before authentication
    uint32_t now = phone_millis();
    int code = r.status;
    std::string toTag = sip_param(r.get("To"), "tag");
    if (code < 200) {
        if (inviteTx_.active && !inviteTx_.provisional) {
            inviteTx_.provisional = true;
            inviteTx_.deadline = now + kRingLimit;
        }
        if (!toTag.empty()) dlg_.remoteTag = toTag;
        if (dlg_.cancelPending) {
            dlg_.cancelPending = false;
            sendCancel();
            return;
        }
        if ((code == 180 || code == 183) && st_.call == CallState::Calling) setCall(CallState::Ringing);
        if (!r.body.empty() && st_.call != CallState::Ending) startMedia(r.body);  // early media: ringback, announcements
        return;
    }
    bool repeat = !inviteTx_.active && (st_.call == CallState::Active || (st_.call == CallState::Ending && dlg_.byeSent));
    inviteTx_.active = false;
    if (code < 300) {
        if (!toTag.empty()) dlg_.remoteTag = toTag;
        dlg_.remoteIdentity = "<" + dlg_.remoteUri + ">" + (dlg_.remoteTag.empty() ? "" : ";tag=" + dlg_.remoteTag);
        std::string target = sip_uri_of(r.get("Contact"));
        dlg_.remoteTarget = target.empty() ? dlg_.inviteUri : target;
        std::vector<std::string> rr = r.getAll("Record-Route");
        dlg_.routeSet.assign(rr.rbegin(), rr.rend());
        sendAckFor2xx();
        if (repeat) return;
        if (st_.call == CallState::Ending || dlg_.cancelPending) {
            sendBye();  // hung up while it was being answered
            return;
        }
        if (!startMedia(r.body)) {
            sendBye();
            pendingEnd_ = "No common codec";
            return;
        }
        st_.answeredAt = now;
        setCall(CallState::Active);
        return;
    }
    sendAckForFailure(r);
    if ((code == 401 || code == 407) && dlg_.authTries < 1 && st_.call != CallState::Ending) {
        dlg_.authTries++;
        std::string challenge = r.get(code == 401 ? "WWW-Authenticate" : "Proxy-Authenticate");
        std::string header = (code == 401 ? "Authorization: " : "Proxy-Authorization: ") + authorization(challenge, "INVITE", dlg_.inviteUri) + "\r\n";
        std::string msg = buildInvite(header);
        startTx(inviteTx_, "INVITE", dlg_.inviteCseq, dlg_.inviteBranch, msg);
        return;
    }
    if (code == 401 || code == 407) {
        endCall("Wrong SIP password");
        return;
    }
    endCall(st_.call == CallState::Ending ? pendingEnd_ : reasonFor(code));
}

void SipPhone::sendAckFor2xx() {
    std::string routes;
    for (const std::string& r : dlg_.routeSet) routes += "Route: " + r + "\r\n";
    std::string msg = "ACK " + dlg_.remoteTarget + " SIP/2.0\r\n"
        "Via: " + via("z9hG4bK" + token(8)) + "\r\n" + routes +
        "Max-Forwards: 70\r\n"
        "From: " + dlg_.localIdentity + "\r\n"
        "To: " + dlg_.remoteIdentity + "\r\n"
        "Call-ID: " + dlg_.callId + "\r\n"
        "CSeq: " + std::to_string(dlg_.inviteCseq) + " ACK\r\n"
        "User-Agent: " + cfg_.userAgent + "\r\n"
        "Content-Length: 0\r\n\r\n";
    sendToServer(msg);
}

void SipPhone::sendAckForFailure(const SipMessage& r) {
    std::string msg = "ACK " + dlg_.inviteUri + " SIP/2.0\r\n"
        "Via: " + via(dlg_.inviteBranch) + "\r\n"
        "Max-Forwards: 70\r\n"
        "From: " + dlg_.localIdentity + "\r\n"
        "To: " + r.get("To") + "\r\n"
        "Call-ID: " + dlg_.callId + "\r\n"
        "CSeq: " + std::to_string(dlg_.inviteCseq) + " ACK\r\n"
        "Content-Length: 0\r\n\r\n";
    sendToServer(msg);
}

void SipPhone::sendCancel() {
    std::string msg = "CANCEL " + dlg_.inviteUri + " SIP/2.0\r\n"
        "Via: " + via(dlg_.inviteBranch) + "\r\n"
        "Max-Forwards: 70\r\n"
        "From: " + dlg_.localIdentity + "\r\n"
        "To: <" + dlg_.remoteUri + ">\r\n"
        "Call-ID: " + dlg_.callId + "\r\n"
        "CSeq: " + std::to_string(dlg_.inviteCseq) + " CANCEL\r\n"
        "User-Agent: " + cfg_.userAgent + "\r\n"
        "Content-Length: 0\r\n\r\n";
    startTx(otherTx_, "CANCEL", dlg_.inviteCseq, dlg_.inviteBranch, msg);
    rtp_.stop();
    setCall(CallState::Ending);
    endingDeadline_ = phone_millis() + kTxTimeout;
}

void SipPhone::sendBye() {
    std::string routes;
    for (const std::string& r : dlg_.routeSet) routes += "Route: " + r + "\r\n";
    std::string branch = "z9hG4bK" + token(8);
    int cseq = ++dlg_.localCseq;
    std::string msg = "BYE " + (dlg_.remoteTarget.empty() ? dlg_.inviteUri : dlg_.remoteTarget) + " SIP/2.0\r\n"
        "Via: " + via(branch) + "\r\n" + routes +
        "Max-Forwards: 70\r\n"
        "From: " + dlg_.localIdentity + "\r\n"
        "To: " + dlg_.remoteIdentity + "\r\n"
        "Call-ID: " + dlg_.callId + "\r\n"
        "CSeq: " + std::to_string(cseq) + " BYE\r\n"
        "User-Agent: " + cfg_.userAgent + "\r\n"
        "Content-Length: 0\r\n\r\n";
    dlg_.byeSent = true;
    startTx(otherTx_, "BYE", cseq, branch, msg);  // to the server, which is also where incoming calls come from
    rtp_.stop();
    okRetx_.active = false;
    setCall(CallState::Ending);
    endingDeadline_ = phone_millis() + kTxTimeout;
}

void SipPhone::onOtherResponse(const SipMessage& r) {
    if (!otherTx_.active || r.cseq() != otherTx_.cseq || r.cseqMethod() != otherTx_.method) return;
    if (r.status < 200) {
        otherTx_.provisional = true;
        return;
    }
    otherTx_.active = false;
    if (otherTx_.method == "BYE") endCall(pendingEnd_);
    // CANCEL: the INVITE's 487 (or its 200 OK) finishes the call.
}

void SipPhone::hangup() {
    std::lock_guard<std::mutex> lock(lock_);
    switch (st_.call) {
        case CallState::Idle:
        case CallState::Ending:
            return;
        case CallState::Calling:
            pendingEnd_ = "Call cancelled";
            if (inviteTx_.provisional) {
                sendCancel();
            } else {
                dlg_.cancelPending = true;  // a CANCEL may only follow the server's first answer
                setCall(CallState::Ending);
                endingDeadline_ = phone_millis() + kTxTimeout;
            }
            return;
        case CallState::Ringing:
            pendingEnd_ = "Call cancelled";
            sendCancel();
            return;
        case CallState::Incoming: {
            lastInviteResponse_ = responseText(dlg_.invite, 486, "Busy Here", dlg_.localTag, "", "");
            send(lastInviteResponse_, dlg_.source);
            endCall("Call declined");
            return;
        }
        case CallState::Active:
            pendingEnd_ = "Call ended";
            sendBye();
            return;
    }
}

// ------------------------------------------------------------------ incoming calls

void SipPhone::answer() {
    std::lock_guard<std::mutex> lock(lock_);
    if (st_.call != CallState::Incoming) return;
    std::string body;
    if (!dlg_.offer.empty()) {
        SdpInfo offer = sdp_parse(dlg_.offer);
        if (offer.payload < 0) {
            lastInviteResponse_ = responseText(dlg_.invite, 488, "Not Acceptable Here", dlg_.localTag, "", "");
            send(lastInviteResponse_, dlg_.source);
            endCall("No common codec");
            return;
        }
        body = ourSdp(offer.payload, offer.dtmfPayload, answerDirection(offer.direction));
        startMedia(dlg_.offer);
    } else {
        body = ourSdp(-1, 101, "sendrecv");  // they expect our offer here and answer in the ACK
    }
    std::string text = responseText(dlg_.invite, 200, "OK", dlg_.localTag,
                                    "Contact: " + contact() + "\r\nAllow: " + kAllow + "\r\nContent-Type: application/sdp\r\n", body);
    lastInviteResponse_ = text;
    uint32_t now = phone_millis();
    okRetx_.active = true;
    okRetx_.data = text;
    okRetx_.to = dlg_.source;
    okRetx_.interval = T1;
    okRetx_.nextSend = now + T1;
    okRetx_.deadline = now + kTxTimeout;
    send(text, dlg_.source);
    st_.answeredAt = now;
    pendingEnd_ = "Call ended";
    setCall(CallState::Active);
}

void SipPhone::onIncomingInvite(const SipMessage& m, const NetAddr& from) {
    dlg_ = Dialog();
    dlg_.outgoing = false;
    dlg_.callId = m.callId();
    dlg_.localTag = token(4);
    dlg_.remoteTag = sip_param(m.get("From"), "tag");
    dlg_.fromValue = m.get("From");
    dlg_.toValue = m.get("To");
    dlg_.localIdentity = dlg_.toValue + ";tag=" + dlg_.localTag;
    dlg_.remoteIdentity = dlg_.fromValue;
    dlg_.remoteTarget = sip_uri_of(m.get("Contact"));
    dlg_.routeSet = m.getAll("Record-Route");
    dlg_.remoteCseq = m.cseq();
    dlg_.localCseq = (int)(phone_random() % 1000) + 1;
    dlg_.source = from;
    dlg_.offer = m.body;
    dlg_.invite = m;
    dlg_.sdpSession = phone_random() % 1000000000u;
    st_.number = sip_user_of(sip_uri_of(dlg_.fromValue));
    st_.name = sip_display_of(dlg_.fromValue);
    if (st_.name == st_.number) st_.name.clear();
    st_.outgoing = false;
    st_.ended.clear();
    st_.answeredAt = 0;
    respond(m, from, 100, "Trying", "");
    lastInviteResponse_ = responseText(m, 180, "Ringing", dlg_.localTag, "Contact: " + contact() + "\r\n", "");
    send(lastInviteResponse_, from);
    setCall(CallState::Incoming);
}

void SipPhone::onRequest(const SipMessage& m, const NetAddr& from) {
    const std::string& method = m.method;
    bool ours = !dlg_.callId.empty() && m.callId() == dlg_.callId && st_.call != CallState::Idle;

    if (method == "OPTIONS") {
        respond(m, from, 200, "OK", token(4), std::string("Allow: ") + kAllow + "\r\nAccept: application/sdp\r\n");
        return;
    }
    if (method == "INVITE") {
        if (ours && !dlg_.outgoing && m.cseq() == dlg_.remoteCseq) {
            if (!lastInviteResponse_.empty()) send(lastInviteResponse_, from);  // they repeated their INVITE
            return;
        }
        if (ours && st_.call == CallState::Active) {
            // Re-INVITE: hold, unhold or a new media address.
            dlg_.remoteCseq = m.cseq();
            std::string dir = "sendrecv";
            int payload = rtp_.payload();
            int dtmf = 101;
            if (!m.body.empty()) {
                SdpInfo offer = sdp_parse(m.body);
                if (offer.payload >= 0) {
                    startMedia(m.body);
                    payload = offer.payload;
                    dtmf = offer.dtmfPayload;
                }
                dir = answerDirection(offer.direction);
            }
            dlg_.sdpVersion++;
            std::string body = ourSdp(payload, dtmf, dir);
            respond(m, from, 200, "OK", "", "Contact: " + contact() + "\r\nContent-Type: application/sdp\r\n", body);
            return;
        }
        if (!endedCallId_.empty() && m.callId() == endedCallId_) {
            if (!lastInviteResponse_.empty()) send(lastInviteResponse_, from);
            return;
        }
        if (st_.call != CallState::Idle) {
            respond(m, from, 486, "Busy Here", token(4));
            return;
        }
        onIncomingInvite(m, from);
        return;
    }
    if (method == "ACK") {
        if (m.callId() == dlg_.callId) {
            okRetx_.active = false;
            if (!m.body.empty() && st_.call == CallState::Active) startMedia(m.body);
        }
        return;  // never answered
    }
    if (method == "CANCEL") {
        if (ours && st_.call == CallState::Incoming) {
            respond(m, from, 200, "OK", dlg_.localTag);
            lastInviteResponse_ = responseText(dlg_.invite, 487, "Request Terminated", dlg_.localTag, "", "");
            send(lastInviteResponse_, dlg_.source);
            std::string who = st_.number;
            endCall(who.empty() ? "Missed call" : "Missed call from " + who);
        } else {
            respond(m, from, 481, "Call/Transaction Does Not Exist", token(4));
        }
        return;
    }
    if (method == "BYE") {
        if (ours) {
            respond(m, from, 200, "OK", "");
            endCall("Call ended");
        } else {
            respond(m, from, 481, "Call/Transaction Does Not Exist", "");
        }
        return;
    }
    if (method == "UPDATE" && ours && !m.body.empty()) {
        SdpInfo offer = sdp_parse(m.body);
        if (offer.payload >= 0) startMedia(m.body);
        dlg_.sdpVersion++;
        respond(m, from, 200, "OK", "", "Contact: " + contact() + "\r\nContent-Type: application/sdp\r\n",
                ourSdp(offer.payload >= 0 ? offer.payload : rtp_.payload(), offer.dtmfPayload, answerDirection(offer.direction)));
        return;
    }
    if (method == "INFO" || method == "NOTIFY" || method == "UPDATE" || method == "MESSAGE") {
        respond(m, from, 200, "OK", "");
        return;
    }
    respond(m, from, 501, "Not Implemented", "");
}

std::string SipPhone::responseText(const SipMessage& req, int code, const char* reason, const std::string& tag,
                                   const std::string& extra, const std::string& body) {
    std::string out = "SIP/2.0 " + std::to_string(code) + " " + reason + "\r\n";
    for (const std::string& v : req.getAll("Via")) out += "Via: " + v + "\r\n";
    if (req.method == "INVITE" && code > 100 && code < 300) {
        for (const std::string& rr : req.getAll("Record-Route")) out += "Record-Route: " + rr + "\r\n";
    }
    std::string to = req.get("To");
    if (!tag.empty() && sip_param(to, "tag").empty() && code > 100) to += ";tag=" + tag;
    out += "From: " + req.get("From") + "\r\n"
           "To: " + to + "\r\n"
           "Call-ID: " + req.callId() + "\r\n"
           "CSeq: " + req.get("CSeq") + "\r\n"
           "User-Agent: " + cfg_.userAgent + "\r\n" + extra +
           "Content-Length: " + std::to_string(body.size()) + "\r\n\r\n" + body;
    return out;
}

void SipPhone::respond(const SipMessage& req, const NetAddr& to, int code, const char* reason, const std::string& tag,
                       const std::string& extra, const std::string& body) {
    send(responseText(req, code, reason, tag, extra, body), to);
}

// ------------------------------------------------------------------ media and endings

bool SipPhone::startMedia(const std::string& sdp) {
    SdpInfo s = sdp_parse(sdp);
    if (s.payload < 0 || s.port == 0 || s.ip.empty()) {
        phone_log("no usable audio in the SDP");
        return false;
    }
    rtp_.start(s.ip, s.port, s.payload, s.dtmfPayload);
    bool hold = s.ip == "0.0.0.0" || s.direction == "recvonly" || s.direction == "inactive";
    rtp_.setSending(!hold);
    phone_log("voice %s:%u %s%s", s.ip.c_str(), (unsigned)s.port, s.payload == 8 ? "PCMA" : "PCMU", hold ? " (on hold)" : "");
    return true;
}

void SipPhone::endCall(const std::string& why) {
    rtp_.stop();
    inviteTx_.active = false;
    otherTx_.active = false;
    endingDeadline_ = 0;
    endedCallId_ = dlg_.callId;
    st_.ended = why;
    st_.endedCount++;
    st_.version++;
    setCall(CallState::Idle);
}
