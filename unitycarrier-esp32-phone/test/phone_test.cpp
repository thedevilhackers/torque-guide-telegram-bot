// Runs the phone core on Linux against a real Asterisk (see run-tests.sh): registration, calls in both directions,
// voice in both directions (checked by tone frequency), keypad tones, busy, cancel, decline, early media and
// a MagnusBilling-style chan_sip server.
#include "../UnityPhone/src/core/md5.h"
#include "../UnityPhone/src/core/g711.h"
#include "../UnityPhone/src/core/sip_phone.h"
#include "../UnityPhone/src/core/platform.h"

#include <atomic>
#include <chrono>
#include <cmath>
#include <cstdarg>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <functional>
#include <mutex>
#include <random>
#include <string>
#include <thread>

static std::atomic<bool> g_verbose{false};
static int g_failures = 0, g_passes = 0;

uint32_t phone_millis() {
    using namespace std::chrono;
    static const auto start = steady_clock::now();
    return (uint32_t)duration_cast<milliseconds>(steady_clock::now() - start).count();
}

uint32_t phone_random() {
    static std::mt19937 rng((unsigned)std::random_device{}());
    static std::mutex m;
    std::lock_guard<std::mutex> lock(m);
    return rng();
}

void phone_log(const char* fmt, ...) {
    if (!g_verbose) return;
    va_list ap;
    va_start(ap, fmt);
    char buf[512];
    vsnprintf(buf, sizeof(buf), fmt, ap);
    va_end(ap);
    printf("      %s\n", buf);
}

static void check(bool ok, const std::string& what);
// Waits for the call to end, then checks why (the reason is read after the wait).
#define CHECK_ENDED(tp, expected, label) do { bool idle_ = (tp).waitCall(CallState::Idle); std::string why_ = (tp).phone.status().ended; \
    check(idle_ && why_ == (expected), std::string(label) + ": " + why_); } while (0)
static void check(bool ok, const std::string& what) {
    printf("%s %s\n", ok ? "PASS" : "FAIL", what.c_str());
    ok ? g_passes++ : g_failures++;
}

// One simulated phone: network task + audio task that sends a tone and listens for one.
struct TestPhone {
    std::string name;
    SipPhone phone;
    std::atomic<bool> run{true};
    std::atomic<double> sendHz{0};
    std::atomic<double> listenHz{0};
    std::atomic<double> heardPower{0}, otherPower{0};
    std::atomic<int> voiceFrames{0};
    std::thread net, audio;

    explicit TestPhone(const std::string& n) : name(n) {}

    void start(const SipConfig& cfg) {
        phone.begin(cfg);
        net = std::thread([this] {
            while (run) {
                phone.poll();
                std::this_thread::sleep_for(std::chrono::milliseconds(2));
            }
        });
        audio = std::thread([this] {
            int16_t out[160], in[160];
            double phase = 0;
            auto next = std::chrono::steady_clock::now();
            while (run) {
                double hz = sendHz;
                for (int i = 0; i < 160; i++) {
                    out[i] = hz > 0 ? (int16_t)(8000 * sin(phase)) : 0;
                    phase += 2 * M_PI * hz / 8000.0;
                }
                phone.media().sendFrame(out);
                if (phone.media().readFrame(in)) {
                    voiceFrames++;
                    double want = listenHz;
                    if (want > 0) {
                        // Goertzel at the tone we expect and at an unrelated one.
                        auto power = [&](double f) {
                            double k = 2 * cos(2 * M_PI * f / 8000.0), s1 = 0, s2 = 0;
                            for (int i = 0; i < 160; i++) {
                                double s = in[i] + k * s1 - s2;
                                s2 = s1;
                                s1 = s;
                            }
                            return s1 * s1 + s2 * s2 - k * s1 * s2;
                        };
                        heardPower = 0.8 * heardPower + 0.2 * power(want);
                        otherPower = 0.8 * otherPower + 0.2 * power(want * 1.37 + 90);
                    }
                }
                next += std::chrono::milliseconds(20);
                std::this_thread::sleep_until(next);
            }
        });
    }

    void stop() {
        phone.end();
        run = false;
        if (net.joinable()) net.join();
        if (audio.joinable()) audio.join();
    }

    bool waitFor(std::function<bool(const PhoneStatus&)> cond, int ms) {
        uint32_t until = phone_millis() + (uint32_t)ms;
        while ((int32_t)(phone_millis() - until) < 0) {
            if (cond(phone.status())) return true;
            std::this_thread::sleep_for(std::chrono::milliseconds(20));
        }
        return cond(phone.status());
    }
    bool waitCall(CallState s, int ms = 8000) {
        return waitFor([s](const PhoneStatus& p) { return p.call == s; }, ms);
    }
    bool hears(double hz, int ms = 4000) {
        listenHz = hz;
        heardPower = 0;
        otherPower = 0;
        uint32_t until = phone_millis() + (uint32_t)ms;
        while ((int32_t)(phone_millis() - until) < 0) {
            if (heardPower > 1e10 && heardPower > 50 * otherPower) return true;
            std::this_thread::sleep_for(std::chrono::milliseconds(40));
        }
        return false;
    }
};

static std::string asterisk(const std::string& cmd) {
    std::string full = std::string(getenv("ASTERISK_CMD") ? getenv("ASTERISK_CMD") : "asterisk") + " -rx \"" + cmd + "\" 2>/dev/null";
    FILE* p = popen(full.c_str(), "r");
    std::string out;
    if (!p) return out;
    char buf[256];
    while (fgets(buf, sizeof(buf), p)) out += buf;
    pclose(p);
    return out;
}

static SipConfig config(const std::string& user, const std::string& pass, uint16_t port, uint16_t rtp) {
    SipConfig c;
    c.server = "127.0.0.1";
    c.port = port;
    c.user = user;
    c.password = pass;
    c.rtpPort = rtp;
    c.expires = 120;
    return c;
}

static void unitTests() {
    // RFC 1321 test vectors and the RFC 2617 digest example.
    check(md5_hex("") == "d41d8cd98f00b204e9800998ecf8427e", "MD5 of an empty string");
    check(md5_hex("The quick brown fox jumps over the lazy dog") == "9e107d9d372bb6826bd81d3542a419d6", "MD5 of the fox sentence");
    std::string ha1 = md5_hex("Mufasa:testrealm@host.com:Circle Of Life");
    std::string ha2 = md5_hex("GET:/dir/index.html");
    check(md5_hex(ha1 + ":dcd98b7102dd2f0e8b11d0f600bfb0c093:00000001:0a4f113b:auth:" + ha2) == "6629fae49393a05397450978507c4ef1",
          "digest response from RFC 2617");
    // G.711 round trips stay within the codec's step size.
    bool ok = true;
    for (int v = -32000; v <= 32000; v += 97) {
        int u = g711_ulaw_decode(g711_ulaw_encode((int16_t)v));
        int a = g711_alaw_decode(g711_alaw_encode((int16_t)v));
        int tol = std::abs(v) / 16 + 40;
        if (std::abs(u - v) > tol || std::abs(a - v) > tol) ok = false;
    }
    check(ok, "G.711 mu-law and A-law round trips");
    check(g711_ulaw_encode(0) == 0xFF && g711_alaw_encode(0) == 0xD5, "G.711 silence bytes");
    // SIP parsing.
    const char* raw = "SIP/2.0 401 Unauthorized\r\nv: SIP/2.0/UDP 10.0.0.2:5060;branch=z9hG4bK1;rport=5060\r\n"
                      "From: <sip:a@b>;tag=111\r\nt: \"Bob\" <sip:a@b>;tag=222\r\ni: abc@x\r\nCSeq: 7 REGISTER\r\n"
                      "WWW-Authenticate: Digest algorithm=MD5, realm=\"asterisk\", nonce=\"1a2b\", qop=\"auth\", opaque=\"op\"\r\n"
                      "l: 0\r\n\r\n";
    SipMessage m;
    check(m.parse(raw, strlen(raw)) && m.status == 401 && m.cseq() == 7 && m.cseqMethod() == "REGISTER" && m.callId() == "abc@x",
          "SIP response with short header names");
    check(sip_param(m.get("To"), "tag") == "222" && sip_display_of(m.get("To")) == "Bob", "To tag and display name");
    std::string ch = m.get("WWW-Authenticate");
    check(sip_auth_param(ch, "nonce") == "1a2b" && sip_auth_param(ch, "realm") == "asterisk" && sip_auth_param(ch, "qop") == "auth",
          "digest challenge fields (nonce is not confused with cnonce)");
    SdpInfo sdp = sdp_parse("v=0\r\nc=IN IP4 10.1.2.3\r\nm=audio 4000 RTP/AVP 18 8 0 101\r\na=rtpmap:101 telephone-event/8000\r\na=sendonly\r\n");
    check(sdp.ip == "10.1.2.3" && sdp.port == 4000 && sdp.payload == 8 && sdp.dtmfPayload == 101 && sdp.direction == "sendonly",
          "SDP offer: first codec we have (PCMA), keypad events, hold");
}

int main(int argc, char** argv) {
    g_verbose = argc > 1 && std::string(argv[1]) == "-v";
    unitTests();

    // ---------------------------------------------------------------- PJSIP server (qop=auth)
    TestPhone a("esp1"), b("esp2"), wrong("esp3");
    a.start(config("esp1", "secret1", 5070, 41000));
    b.start(config("esp2", "secret2", 5070, 42000));
    wrong.start(config("esp3", "not-the-password", 5070, 43000));
    check(a.waitFor([](const PhoneStatus& s) { return s.reg == RegState::Registered; }, 6000), "esp1 registers (digest with qop)");
    check(b.waitFor([](const PhoneStatus& s) { return s.reg == RegState::Registered; }, 6000), "esp2 registers");
    check(wrong.waitFor([](const PhoneStatus& s) { return s.reg == RegState::Failed; }, 8000) &&
              wrong.phone.status().regInfo == "Wrong SIP username or password",
          "wrong password is reported: " + wrong.phone.status().regInfo);
    wrong.stop();

    // Echo test: our tone comes back.
    a.sendHz = 1000;
    check(a.phone.dial("600"), "dial the echo test");
    check(a.waitCall(CallState::Active), "echo test answers");
    check(a.hears(1000), "voice goes out and comes back (1000 Hz echoed)");
    std::string ch = asterisk("core show channels concise");
    check(ch.find("PJSIP/esp1") != std::string::npos, "Asterisk shows the call");
    a.phone.hangup();
    CHECK_ENDED(a, "Call ended", "hang up");
    std::this_thread::sleep_for(std::chrono::milliseconds(500));
    check(asterisk("core show channels concise").find("PJSIP/esp1") == std::string::npos, "Asterisk has no channel left");

    // Keypad tones (RFC 4733).
    asterisk("database del test digits");
    a.sendHz = 0;
    check(a.phone.dial("601") && a.waitCall(CallState::Active), "dial the keypad test");
    std::this_thread::sleep_for(std::chrono::milliseconds(800));
    for (char d : std::string("1234")) {
        a.phone.sendDtmf(d);
        std::this_thread::sleep_for(std::chrono::milliseconds(300));
    }
    check(a.waitCall(CallState::Idle, 8000), "keypad test hangs up after four digits");
    std::string digits = asterisk("database get test digits");
    check(digits.find("1234") != std::string::npos, "Asterisk received the keypad digits 1234 (" + sip_trim(digits) + ")");

    // Busy, unknown number, early media.
    check(a.phone.dial("602"), "dial a busy number");
    CHECK_ENDED(a, "Busy", "busy number");
    check(a.phone.dial("999"), "dial an unknown number");
    CHECK_ENDED(a, "Number not found", "unknown number");
    check(a.phone.dial("603") && a.waitCall(CallState::Ringing), "early media call rings");
    check(a.hears(440, 3000), "early media tone (440 Hz) plays before the answer");
    check(a.waitCall(CallState::Active, 6000), "then it answers");
    a.sendHz = 1500;
    check(a.hears(1500), "and the voice path works after early media");
    a.phone.hangup();
    a.waitCall(CallState::Idle);

    // Phone to phone: esp1 calls esp2 (A-law only), voice both ways, esp2 hangs up.
    a.sendHz = 700;
    b.sendHz = 1200;
    check(a.phone.dial("esp2"), "esp1 calls esp2");
    check(b.waitCall(CallState::Incoming), "esp2 rings");
    PhoneStatus bs = b.phone.status();
    check(bs.number == "esp1" && bs.name == "ESP One", "esp2 sees who is calling: " + bs.name + " <" + bs.number + ">");
    check(a.waitCall(CallState::Ringing), "esp1 hears that it rings");
    b.phone.answer();
    check(a.waitCall(CallState::Active) && b.waitCall(CallState::Active), "both sides are connected");
    check(b.phone.media().payload() == 8, "esp2 talks A-law (its only codec)");
    check(b.hears(700), "esp2 hears esp1 (700 Hz)");
    check(a.hears(1200), "esp1 hears esp2 (1200 Hz)");
    b.phone.hangup();
    CHECK_ENDED(a, "Call ended", "esp2 hangs up, esp1 is told");
    check(b.waitCall(CallState::Idle), "esp2 is idle");

    // Cancel while it rings.
    check(a.phone.dial("esp2") && b.waitCall(CallState::Incoming), "esp1 calls esp2 again");
    a.waitCall(CallState::Ringing);
    a.phone.hangup();
    CHECK_ENDED(a, "Call cancelled", "esp1 cancels");
    CHECK_ENDED(b, "Missed call from esp1", "esp2 shows a missed call");

    // Decline.
    check(a.phone.dial("esp2") && b.waitCall(CallState::Incoming), "esp1 calls esp2 a third time");
    b.phone.hangup();
    CHECK_ENDED(b, "Call declined", "esp2 declines");
    CHECK_ENDED(a, "Busy", "esp1 hears busy");

    // Incoming call hung up by the caller after answering (BYE from the other side, phone answered).
    check(b.phone.dial("esp1") && a.waitCall(CallState::Incoming), "esp2 calls esp1");
    a.phone.answer();
    check(b.waitCall(CallState::Active) && a.waitCall(CallState::Active), "esp1 answers");
    b.phone.hangup();
    CHECK_ENDED(a, "Call ended", "the caller hangs up, esp1 is told");

    // The server's checks (OPTIONS) are answered: Asterisk lists the phone as reachable.
    std::this_thread::sleep_for(std::chrono::milliseconds(11000));
    std::string contacts = asterisk("pjsip show contacts");
    check(contacts.find("esp1") != std::string::npos && contacts.find("Avail") != std::string::npos, "Asterisk's OPTIONS checks get answers (Avail)");
    a.stop();
    b.stop();

    // ---------------------------------------------------------------- chan_sip server, MagnusBilling style
    TestPhone mb("mb100");
    mb.start(config("mb100", "Mb-Secret_100", 5080, 44000));
    check(mb.waitFor([](const PhoneStatus& s) { return s.reg == RegState::Registered; }, 6000), "registers on chan_sip (digest without qop)");
    mb.sendHz = 900;
    check(mb.phone.dial("600") && mb.waitCall(CallState::Active), "chan_sip: echo test answers (INVITE challenged with 401/407)");
    check(mb.hears(900), "chan_sip: voice round trip with nat=force_rport,comedia");
    mb.phone.hangup();
    check(mb.waitCall(CallState::Idle), "chan_sip: hang up");
    std::string peers = asterisk("sip show peers");
    check(peers.find("mb100") != std::string::npos && peers.find("OK (") != std::string::npos, "chan_sip qualify sees the phone as OK");
    mb.stop();

    printf("\n%d passed, %d failed\n", g_passes, g_failures);
    return g_failures == 0 ? 0 : 1;
}
