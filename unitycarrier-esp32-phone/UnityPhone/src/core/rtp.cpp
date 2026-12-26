#include "rtp.h"
#include "g711.h"
#include "platform.h"

#include <arpa/inet.h>
#include <errno.h>
#include <fcntl.h>
#include <netinet/in.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/socket.h>
#include <unistd.h>
#include <vector>

namespace {
const uint32_t kPrefill = 480;    // start playing after 60 ms of voice
const uint32_t kMaxFill = 2400;   // more than 300 ms waiting: skip ahead
const uint32_t kKeepFill = 960;   // to 120 ms
const int kDtmfFrames = 5;        // 100 ms tone
}  // namespace

bool RtpStream::open(uint16_t localPort) {
    close();
    fd_ = socket(AF_INET, SOCK_DGRAM, IPPROTO_UDP);
    if (fd_ < 0) return false;
    sockaddr_in a = {};
    a.sin_family = AF_INET;
    a.sin_addr.s_addr = htonl(INADDR_ANY);
    a.sin_port = htons(localPort);
    if (bind(fd_, (sockaddr*)&a, sizeof(a)) != 0) {
        ::close(fd_);
        fd_ = -1;
        return false;
    }
    fcntl(fd_, F_SETFL, fcntl(fd_, F_GETFL, 0) | O_NONBLOCK);
    port_ = localPort;
    return true;
}

void RtpStream::close() {
    stop();
    if (fd_ >= 0) ::close(fd_);
    fd_ = -1;
}

void RtpStream::start(const std::string& remoteIp, uint16_t remotePort, int payload, int dtmfPayload) {
    in_addr addr = {};
    inet_aton(remoteIp.c_str(), &addr);
    {
        std::lock_guard<std::mutex> lock(remoteLock_);
        remoteAddr_ = addr.s_addr;
        remotePort_ = htons(remotePort);
    }
    payload_.store(payload);
    dtmfPayload_.store(dtmfPayload);
    sending_.store(addr.s_addr != 0);  // 0.0.0.0 means "on hold"
    if (!active_.load()) {
        seq_ = (uint16_t)phone_random();
        ts_ = phone_random();
        ssrc_ = phone_random();
        first_ = true;
        lastSeq_ = -1;
        flush_.store(true);
        lastRx_.store(phone_millis());
        active_.store(true);
    }
}

void RtpStream::stop() {
    active_.store(false);
    dtmfQueued_.store(0);
}

void RtpStream::queueDtmf(char digit) {
    dtmfQueued_.store(digit);
}

void RtpStream::sendPacket(const uint8_t* data, size_t len) {
    sockaddr_in to = {};
    to.sin_family = AF_INET;
    {
        std::lock_guard<std::mutex> lock(remoteLock_);
        to.sin_addr.s_addr = remoteAddr_;
        to.sin_port = remotePort_;
    }
    if (fd_ < 0 || to.sin_addr.s_addr == 0 || to.sin_port == 0) return;
    if (sendto(fd_, data, len, 0, (sockaddr*)&to, sizeof(to)) > 0) sent_.fetch_add(1);
}

void RtpStream::sendDtmfPacket(bool end, bool marker) {
    uint8_t p[16];
    p[0] = 0x80;
    p[1] = (uint8_t)((marker ? 0x80 : 0) | (dtmfPayload_.load() & 0x7f));
    p[2] = (uint8_t)(seq_ >> 8);
    p[3] = (uint8_t)seq_;
    seq_++;
    p[4] = (uint8_t)(dtmfTs_ >> 24); p[5] = (uint8_t)(dtmfTs_ >> 16); p[6] = (uint8_t)(dtmfTs_ >> 8); p[7] = (uint8_t)dtmfTs_;
    p[8] = (uint8_t)(ssrc_ >> 24); p[9] = (uint8_t)(ssrc_ >> 16); p[10] = (uint8_t)(ssrc_ >> 8); p[11] = (uint8_t)ssrc_;
    uint16_t duration = (uint16_t)(dtmfFrames_ * kFrame);
    p[12] = (uint8_t)dtmfCode_;
    p[13] = (uint8_t)((end ? 0x80 : 0) | 10);  // volume -10 dBm0
    p[14] = (uint8_t)(duration >> 8);
    p[15] = (uint8_t)duration;
    sendPacket(p, sizeof(p));
}

void RtpStream::sendFrame(const int16_t* pcm) {
    if (!active_.load()) return;
    if (!sending_.load()) {
        ts_ += kFrame;
        return;
    }
    // Keypad tones go out instead of voice while they last (RFC 4733).
    char digit = dtmfQueued_.exchange(0);
    if (digit && dtmfCode_ < 0 && dtmfPayload_.load() >= 0) {
        const char* keys = "0123456789*#ABCD";
        const char* at = strchr(keys, digit);
        if (at) {
            dtmfCode_ = (int)(at - keys);
            dtmfFrames_ = 0;
            dtmfTs_ = ts_;
        }
    }
    if (dtmfCode_ >= 0) {
        dtmfFrames_++;
        if (dtmfFrames_ < kDtmfFrames) {
            sendDtmfPacket(false, dtmfFrames_ == 1);
        } else {
            for (int i = 0; i < 3; i++) sendDtmfPacket(true, false);  // end packet, sent three times
            dtmfCode_ = -1;
        }
        ts_ += kFrame;
        return;
    }

    uint8_t p[12 + kFrame];
    int pt = payload_.load();
    p[0] = 0x80;
    p[1] = (uint8_t)((first_ ? 0x80 : 0) | (pt & 0x7f));
    first_ = false;
    p[2] = (uint8_t)(seq_ >> 8);
    p[3] = (uint8_t)seq_;
    seq_++;
    p[4] = (uint8_t)(ts_ >> 24); p[5] = (uint8_t)(ts_ >> 16); p[6] = (uint8_t)(ts_ >> 8); p[7] = (uint8_t)ts_;
    p[8] = (uint8_t)(ssrc_ >> 24); p[9] = (uint8_t)(ssrc_ >> 16); p[10] = (uint8_t)(ssrc_ >> 8); p[11] = (uint8_t)ssrc_;
    for (int i = 0; i < kFrame; i++) p[12 + i] = pt == 8 ? g711_alaw_encode(pcm[i]) : g711_ulaw_encode(pcm[i]);
    ts_ += kFrame;
    sendPacket(p, sizeof(p));
}

void RtpStream::receive() {
    if (fd_ < 0) return;
    uint8_t buf[1500];
    for (;;) {
        sockaddr_in from = {};
        socklen_t fromLen = sizeof(from);
        int n = recvfrom(fd_, buf, sizeof(buf), 0, (sockaddr*)&from, &fromLen);
        if (n <= 0) return;
        if (!active_.load() || n < 12 || (buf[0] >> 6) != 2) continue;
        int pt = buf[1] & 0x7f;
        size_t off = 12 + (size_t)(buf[0] & 0x0f) * 4;
        if (buf[0] & 0x10) {  // header extension
            if ((size_t)n < off + 4) continue;
            off += 4 + (size_t)((buf[off + 2] << 8) | buf[off + 3]) * 4;
        }
        size_t end = (size_t)n;
        if (buf[0] & 0x20) {  // padding
            uint8_t pad = buf[n - 1];
            if (pad > end - off) continue;
            end -= pad;
        }
        if (off >= end) continue;
        if (pt != 0 && pt != 8) continue;  // keypad events and comfort noise are not played
        uint16_t seq = (uint16_t)((buf[2] << 8) | buf[3]);
        uint32_t ssrc = ((uint32_t)buf[8] << 24) | ((uint32_t)buf[9] << 16) | ((uint32_t)buf[10] << 8) | buf[11];
        if (ssrc != lastSsrc_) {
            lastSsrc_ = ssrc;
            lastSeq_ = -1;
        }
        if (lastSeq_ >= 0) {
            int16_t diff = (int16_t)(seq - (uint16_t)lastSeq_);
            if (diff <= 0) continue;  // late or repeated packet
        }
        lastSeq_ = seq;
        lastRx_.store(phone_millis());
        received_.fetch_add(1);

        uint32_t w = w_.load(std::memory_order_relaxed);
        uint32_t r = r_.load(std::memory_order_acquire);
        size_t count = end - off;
        if (kRing - (w - r) < count) continue;  // full: the reader skips ahead soon
        for (size_t i = 0; i < count; i++) {
            ring_[(w + i) & (kRing - 1)] = pt == 8 ? g711_alaw_decode(buf[off + i]) : g711_ulaw_decode(buf[off + i]);
        }
        w_.store(w + (uint32_t)count, std::memory_order_release);
    }
}

bool RtpStream::readFrame(int16_t* pcm) {
    uint32_t w = w_.load(std::memory_order_acquire);
    uint32_t r = r_.load(std::memory_order_relaxed);
    if (flush_.exchange(false)) {
        r = w;
        prefilling_ = true;
    }
    uint32_t fill = w - r;
    if (fill > kMaxFill) {
        r = w - kKeepFill;
        fill = kKeepFill;
    }
    if (prefilling_ && fill >= kPrefill) prefilling_ = false;
    if (prefilling_ || fill < (uint32_t)kFrame) {
        prefilling_ = true;
        memset(pcm, 0, sizeof(int16_t) * kFrame);
        r_.store(r, std::memory_order_release);
        return false;
    }
    for (int i = 0; i < kFrame; i++) pcm[i] = ring_[(r + i) & (kRing - 1)];
    r_.store(r + kFrame, std::memory_order_release);
    return true;
}

// ------------------------------------------------------------------ SDP

SdpInfo sdp_parse(const std::string& body) {
    SdpInfo info;
    std::string sessionIp, mediaIp;
    std::vector<int> offered;
    bool inAudio = false;
    size_t pos = 0;
    while (pos < body.size()) {
        size_t nl = body.find('\n', pos);
        std::string line = body.substr(pos, nl == std::string::npos ? std::string::npos : nl - pos);
        pos = nl == std::string::npos ? body.size() : nl + 1;
        if (!line.empty() && line.back() == '\r') line.pop_back();
        if (line.size() < 2 || line[1] != '=') continue;
        char type = line[0];
        std::string v = line.substr(2);
        if (type == 'm') {
            inAudio = v.compare(0, 6, "audio ") == 0;
            if (inAudio) {
                info.port = (uint16_t)atoi(v.c_str() + 6);
                size_t prof = v.find("RTP/AVP");
                if (prof != std::string::npos) {
                    const char* p = v.c_str() + prof + 7;
                    while (*p) {
                        while (*p == ' ') p++;
                        if (!*p) break;
                        offered.push_back(atoi(p));
                        while (*p && *p != ' ') p++;
                    }
                }
            }
        } else if (type == 'c') {
            size_t ip4 = v.find("IP4 ");
            if (ip4 != std::string::npos) {
                std::string ip = v.substr(ip4 + 4);
                size_t slash = ip.find('/');
                if (slash != std::string::npos) ip = ip.substr(0, slash);
                (inAudio ? mediaIp : sessionIp) = ip;
            }
        } else if (type == 'a' && inAudio) {
            if (v == "sendrecv" || v == "sendonly" || v == "recvonly" || v == "inactive") info.direction = v;
            if (v.compare(0, 7, "rtpmap:") == 0) {
                int pt = atoi(v.c_str() + 7);
                size_t sp = v.find(' ');
                if (sp != std::string::npos && strncasecmp(v.c_str() + sp + 1, "telephone-event/8000", 20) == 0) info.dtmfPayload = pt;
            }
        }
    }
    info.ip = mediaIp.empty() ? sessionIp : mediaIp;
    for (int pt : offered) {
        if (pt == 0 || pt == 8) {
            info.payload = pt;
            break;
        }
    }
    return info;
}

std::string sdp_build(const std::string& ip, uint16_t port, uint32_t sessionId, uint32_t version, int answerPayload,
                      int dtmfPayload, const std::string& direction) {
    char head[256];
    snprintf(head, sizeof(head), "v=0\r\no=UnityPhone %u %u IN IP4 %s\r\ns=UnityPhone\r\nc=IN IP4 %s\r\nt=0 0\r\n",
             (unsigned)sessionId, (unsigned)version, ip.c_str(), ip.c_str());
    std::string sdp = head;
    std::string fmts;
    std::string maps;
    if (answerPayload < 0) {
        fmts = "0 8";
        maps = "a=rtpmap:0 PCMU/8000\r\na=rtpmap:8 PCMA/8000\r\n";
    } else {
        fmts = answerPayload == 8 ? "8" : "0";
        maps = answerPayload == 8 ? "a=rtpmap:8 PCMA/8000\r\n" : "a=rtpmap:0 PCMU/8000\r\n";
    }
    int dtmf = answerPayload < 0 ? 101 : dtmfPayload;
    if (dtmf >= 0) {
        fmts += " " + std::to_string(dtmf);
        maps += "a=rtpmap:" + std::to_string(dtmf) + " telephone-event/8000\r\na=fmtp:" + std::to_string(dtmf) + " 0-15\r\n";
    }
    sdp += "m=audio " + std::to_string(port) + " RTP/AVP " + fmts + "\r\n" + maps + "a=ptime:20\r\na=" + direction + "\r\n";
    return sdp;
}
