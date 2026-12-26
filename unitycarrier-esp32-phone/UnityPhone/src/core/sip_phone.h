// A small SIP phone (RFC 3261) for one line and one call at a time, over UDP.
//
// It registers with the server (MagnusBilling / Asterisk), keeps the registration and the NAT path open,
// places and receives calls with G.711 voice and keypad tones, and answers the server's checks (OPTIONS).
// poll() must run every few milliseconds on one task; the other methods may be called from any task.
#pragma once
#include "rtp.h"
#include "sip_msg.h"

#include <mutex>
#include <stdint.h>
#include <string>
#include <vector>

struct SipConfig {
    std::string server;            // e.g. unitycarrier.com
    uint16_t port = 5060;
    std::string user;              // SIP username
    std::string password;
    std::string authUser;          // when the login name differs from the SIP username (normally empty)
    std::string domain;            // SIP domain, empty = server
    std::string displayName;
    std::string userAgent = "UnityPhone/1.0";
    uint16_t localPort = 0;        // 0 = any free port (avoids router "SIP ALG" problems)
    uint16_t rtpPort = 40000;
    uint32_t expires = 300;        // registration lifetime in seconds
    bool stripPlus = true;         // +14155550123 is dialled as 14155550123
};

enum class RegState { Off, Registering, Registered, Failed };

// An IPv4 address and port, both in network byte order. (The socket headers stay out of this header: on the
// ESP32 they clash with Arduino's IPAddress.h.)
struct NetAddr {
    uint32_t ip = 0;
    uint16_t port = 0;
};
enum class CallState { Idle, Calling, Ringing, Incoming, Active, Ending };

struct PhoneStatus {
    RegState reg = RegState::Off;
    std::string regInfo;           // why it failed, for the screen
    CallState call = CallState::Idle;
    bool outgoing = false;
    std::string number;            // the other side's number
    std::string name;              // the other side's display name, if any
    uint32_t answeredAt = 0;       // phone_millis() when the call was answered
    std::string ended;             // why the last call ended ("Busy", "Call ended", ...)
    uint32_t endedCount = 0;       // goes up by one each time a call ends (even one too short to see)
    uint32_t version = 0;          // changes whenever anything above changes
};

class SipPhone {
public:
    bool begin(const SipConfig& config);  // false: see status().regInfo
    void end();
    void poll();

    bool dial(const std::string& number);
    void answer();
    void hangup();                         // hang up, cancel, or decline an incoming call
    void sendDtmf(char digit) { rtp_.queueDtmf(digit); }

    PhoneStatus status();
    RtpStream& media() { return rtp_; }
    std::string localIp();

private:
    struct ClientTx {
        bool active = false;
        std::string method;
        int cseq = 0;
        std::string branch;
        std::string data;
        uint32_t nextSend = 0, interval = 0, deadline = 0;
        bool provisional = false;
    };
    struct Retransmit {  // our 200 OK to an incoming INVITE, until the ACK arrives
        bool active = false;
        std::string data;
        NetAddr to;
        uint32_t nextSend = 0, interval = 0, deadline = 0;
    };
    struct Dialog {
        bool outgoing = false;
        std::string callId, localTag, remoteTag;
        std::string localIdentity;            // our From/To header value, with our tag
        std::string remoteIdentity;           // theirs, with their tag once known
        std::string remoteUri;                // who we called
        std::string remoteTarget;             // Contact of the other side
        std::vector<std::string> routeSet;
        int localCseq = 0;
        int inviteCseq = 0;
        std::string inviteBranch, inviteUri;
        int authTries = 0;
        bool cancelPending = false;           // hang up pressed before the server said anything
        bool byeAfterAnswer = false;
        // Incoming INVITE: what responses must copy.
        std::vector<std::string> vias;
        std::string fromValue, toValue;
        int remoteCseq = 0;
        NetAddr source;
        std::string offer;                    // their SDP
        SipMessage invite;                    // their INVITE, for the final response
        bool byeSent = false;
        uint32_t sdpVersion = 1;
        uint32_t sdpSession = 0;
    };

    // Transport.
    bool resolve();
    void send(const std::string& data, const NetAddr& to);
    void sendToServer(const std::string& data) { send(data, server_); }
    void startTx(ClientTx& tx, const std::string& method, int cseq, const std::string& branch, const std::string& data);
    void runTx(ClientTx& tx, uint32_t now);
    void onPacket(const char* data, size_t len, const NetAddr& from);

    // Registration.
    void sendRegister(const std::string& authHeader);
    void onRegisterResponse(const SipMessage& r);
    void setReg(RegState s, const std::string& info);

    // Calls.
    std::string buildInvite(const std::string& authHeader);
    void onInviteResponse(const SipMessage& r);
    void onRequest(const SipMessage& m, const NetAddr& from);
    void onIncomingInvite(const SipMessage& m, const NetAddr& from);
    void sendAckFor2xx();
    void sendAckForFailure(const SipMessage& r);
    void sendBye();
    void sendCancel();
    void respond(const SipMessage& req, const NetAddr& to, int code, const char* reason, const std::string& tag,
                 const std::string& extra = "", const std::string& body = "");
    std::string responseText(const SipMessage& req, int code, const char* reason, const std::string& tag,
                             const std::string& extra, const std::string& body);
    void onOtherResponse(const SipMessage& r);
    bool startMedia(const std::string& sdp);
    void endCall(const std::string& why);
    void setCall(CallState s);

    // Helpers.
    std::string domain() const { return cfg_.domain.empty() ? cfg_.server : cfg_.domain; }
    std::string aor() const { return "sip:" + cfg_.user + "@" + domain(); }
    std::string contact() const;
    std::string via(const std::string& branch) const;
    std::string authorization(const std::string& challenge, const std::string& method, const std::string& uri);
    std::string ourSdp(int answerPayload, int dtmf, const std::string& direction);
    static std::string token(int bytes);
    static std::string reasonFor(int code);

    std::mutex lock_;
    SipConfig cfg_;
    PhoneStatus st_;
    int fd_ = -1;
    NetAddr server_;
    std::string localIp_;
    RtpStream rtp_;

    // Registration.
    std::string regCallId_, regTag_;
    int regCseq_ = 0;
    int regAuthTries_ = 0;
    std::string regNonce_;
    uint32_t regRefreshAt_ = 0;
    uint32_t keepaliveAt_ = 0;
    ClientTx regTx_;

    // Call.
    Dialog dlg_;
    ClientTx inviteTx_, otherTx_;
    Retransmit okRetx_;
    std::string lastInviteResponse_;          // resent when their INVITE is repeated
    uint32_t nonceCount_ = 0;
    uint32_t endingDeadline_ = 0;
    std::string pendingEnd_;                  // reason shown once the hang-up completes
    std::string endedCallId_;                 // the last call, to answer its late repeats
    std::string nonceForCount_;
};

const char* reg_state_name(RegState s);
const char* call_state_name(CallState s);
