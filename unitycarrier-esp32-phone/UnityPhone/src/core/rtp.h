// Voice packets (RTP, RFC 3550) in G.711, keypad tones (RFC 4733) and a small jitter buffer.
//
// Two sides use it at the same time:
//   - the network task calls receive() to read arriving packets into the jitter buffer;
//   - the audio task calls sendFrame() with each 20 ms of microphone audio and readFrame() for the speaker.
// Everything those two share is either atomic or behind the small lock, so neither has to wait long.
#pragma once
#include <atomic>
#include <mutex>
#include <stdint.h>
#include <string>

class RtpStream {
public:
    static const int kFrame = 160;  // 20 ms at 8000 samples per second

    bool open(uint16_t localPort);
    void close();
    uint16_t localPort() const { return port_; }

    // The other side's address and the codec (0 = PCMU, 8 = PCMA); dtmfPayload -1 when it has no keypad events.
    void start(const std::string& remoteIp, uint16_t remotePort, int payload, int dtmfPayload);
    void stop();
    bool active() const { return active_.load(); }
    void setSending(bool on) { sending_.store(on); }  // off while the other side has us on hold

    // Audio task.
    void sendFrame(const int16_t* pcm);
    bool readFrame(int16_t* pcm);  // false when there was no voice (silence is written)
    void queueDtmf(char digit);

    // Network task.
    void receive();

    uint32_t lastReceiveMs() const { return lastRx_.load(); }
    uint32_t packetsSent() const { return sent_.load(); }
    uint32_t packetsReceived() const { return received_.load(); }
    int payload() const { return payload_.load(); }

private:
    void sendPacket(const uint8_t* data, size_t len);
    void sendDtmfPacket(bool end, bool marker);

    int fd_ = -1;
    uint16_t port_ = 0;
    std::mutex remoteLock_;
    uint32_t remoteAddr_ = 0;   // network order
    uint16_t remotePort_ = 0;   // network order
    std::atomic<bool> active_{false};
    std::atomic<bool> sending_{true};
    std::atomic<int> payload_{0};
    std::atomic<int> dtmfPayload_{101};

    // Sending (audio task only).
    uint16_t seq_ = 0;
    uint32_t ts_ = 0;
    uint32_t ssrc_ = 0;
    bool first_ = true;
    std::atomic<char> dtmfQueued_{0};
    int dtmfCode_ = -1;      // event being sent, -1 none
    int dtmfFrames_ = 0;     // frames sent for it
    uint32_t dtmfTs_ = 0;

    // Receiving: one producer (receive) and one consumer (readFrame).
    static const uint32_t kRing = 4096;  // 512 ms
    int16_t ring_[kRing];
    std::atomic<uint32_t> w_{0}, r_{0};
    bool prefilling_ = true;             // consumer only
    std::atomic<bool> flush_{false};
    int lastSeq_ = -1;                   // producer only
    uint32_t lastSsrc_ = 0;
    std::atomic<uint32_t> lastRx_{0}, sent_{0}, received_{0};
};

// SDP (RFC 4566) for one audio stream.
struct SdpInfo {
    std::string ip;          // where to send voice
    uint16_t port = 0;
    int payload = -1;        // chosen codec: 0 PCMU or 8 PCMA, -1 none we can use
    int dtmfPayload = -1;    // telephone-event payload type
    std::string direction = "sendrecv";
};

SdpInfo sdp_parse(const std::string& body);
// Our offer (both codecs) or, with answerPayload >= 0, an answer with that codec.
std::string sdp_build(const std::string& ip, uint16_t port, uint32_t sessionId, uint32_t version, int answerPayload,
                      int dtmfPayload, const std::string& direction);
