// Draws every screen of the desk phone into pictures, driving the real UI code (ui.cpp) and the real phone core
// against a test Asterisk: a finger taps the dial pad, calls are placed and received. See run-preview.sh.
#include "host_lgfx.h"
#include "../../UnityPhone/settings.h"
#include "../../UnityPhone/status_client.h"
#include "../../UnityPhone/ui.h"
#include "../../UnityPhone/src/core/sip_phone.h"

#include <atomic>
#include <cstdio>
#include <functional>
#include <string>
#include <thread>

extern AdminStatus g_admin;
void preview_set_mic_level(int v);

static std::string g_out = ".";

static void save(LGFX& lcd, const std::string& name) {
    std::string ppm = g_out + "/" + name + ".ppm";
    FILE* f = fopen(ppm.c_str(), "wb");
    fprintf(f, "P6\n%d %d\n255\n", (int)lcd.width(), (int)lcd.height());
    for (int y = 0; y < lcd.height(); y++) {
        for (int x = 0; x < lcd.width(); x++) {
            uint16_t c = lcd.readPixel(x, y);
            unsigned char rgb[3] = {(unsigned char)(((c >> 11) & 31) * 255 / 31), (unsigned char)(((c >> 5) & 63) * 255 / 63),
                                    (unsigned char)((c & 31) * 255 / 31)};
            fwrite(rgb, 1, 3, f);
        }
    }
    fclose(f);
    printf("  saved %s\n", name.c_str());
}

struct Preview {
    LGFX& lcd;
    SipPhone& phone;
    int W, H;
    bool big;

    void step(int ms = 40) {
        uint32_t until = millis() + (uint32_t)ms;
        while ((int32_t)(millis() - until) < 0) {
            ui_loop();
            std::this_thread::sleep_for(std::chrono::milliseconds(10));
        }
    }
    void tap(int x, int y, int holdMs = 60) {
        lcd.touchX = x;
        lcd.touchY = y;
        step(holdMs);
        lcd.touchX = -1;
        step(60);
    }
    bool until(std::function<bool(const PhoneStatus&)> cond, int ms) {
        uint32_t end = millis() + (uint32_t)ms;
        while ((int32_t)(millis() - end) < 0) {
            if (cond(phone.status())) return true;
            step(30);
        }
        return cond(phone.status());
    }
    // Same layout maths as ui.cpp (dialer with the admin strip).
    int topH() const { return big ? 34 : 26; }
    void key(char c, bool inCall = false) {
        static const char* keys = "123456789*0#";
        int gap = big ? 8 : 6;
        int top, bottom;
        if (inCall) {
            top = topH() + (big ? 72 : 58);
            bottom = H - (big ? 66 : 52) - 2 * gap;
        } else {
            top = topH() + (big ? 28 : 22) + 6 + (big ? 70 : 48) + gap;
            bottom = H - (big ? 72 : 50) - 2 * gap;
        }
        int kw = (W - 4 * gap) / 3, kh = (bottom - top - 3 * gap) / 4;
        int i = (int)(strchr(keys, c) - keys);
        tap(gap + (i % 3) * (kw + gap) + kw / 2, top + (i / 3) * (kh + gap) + kh / 2);
    }
    void callButton() { int barH = big ? 72 : 50, gap = big ? 8 : 6; tap(W / 2, H - barH - gap + barH / 2); }
    void menuButton() { int barH = big ? 72 : 50, gap = big ? 8 : 6, side = (W - 4 * gap) / 4; tap(gap + side / 2, H - barH - gap + barH / 2); }
    void inCallKeypadButton() {
        int gap = big ? 10 : 8, endH = big ? 70 : 52, endY = H - endH - (big ? 12 : 8), rowH = big ? 60 : 44;
        int row1 = endY - 2 * (gap + rowH), bw = (W - 3 * gap) / 2;
        tap(2 * gap + bw + bw / 2, row1 + rowH / 2);
    }
    void hideButton() { int gap = big ? 8 : 6, barH = big ? 66 : 52, bw = (W - 3 * gap) / 2; tap(gap + bw / 2, H - barH - gap + barH / 2); }
    void backButton(bool menu) {
        int gap = menu ? (big ? 10 : 6) : (big ? 8 : 6), bh = menu ? (big ? 60 : 44) : (big ? 56 : 44);
        tap(menu ? W / 2 : gap + 10, H - bh / 2 - gap);
    }
    void strip() { tap(W / 2, topH() + (big ? 14 : 11)); }
};

static void sampleAdmin() {
    g_admin.configured = true;
    g_admin.ok = true;
    g_admin.updated = "18:42";
    g_admin.online = 7;
    g_admin.admins = 1;
    g_admin.today = 38;
    g_admin.live = 4;
    g_admin.callsToday = 1284;
    g_admin.minutesToday = 9310;
    g_admin.support = 2;
    const char* users[][2] = {{"acme-callcenter", "Chrome/Windows"}, {"7100204", "Safari/iPhone"}, {"carol", "Firefox/Linux"},
                              {"dialer01", "Chrome/Mac"}, {"7100219", "Telegram/Android"}};
    int mins[] = {48, 31, 12, 7, 2};
    g_admin.visitorCount = 5;
    for (int i = 0; i < 5; i++) {
        g_admin.visitors[i].user = users[i][0];
        g_admin.visitors[i].device = users[i][1];
        g_admin.visitors[i].minutes = mins[i];
    }
    g_admin.version++;
}

static int run(int W, int H, const char* tag, uint16_t sipPort, uint16_t rtp) {
    LGFX lcd;
    lcd.setColorDepth(16);
    lcd.createSprite(W, H);
    std::string t = tag;
    ui_init(&lcd);

    ui_message("Unity Desk Phone", "Connecting to Wi-Fi", "Office WiFi");
    save(lcd, t + "-1-starting");
    ui_setup_screen("UnityPhone-3FA2", "48213907", "http://192.168.4.1/");
    save(lcd, t + "-0-setup");

    SipPhone phone, other;
    PhoneSettings cfg;
    cfg.sipServer = "127.0.0.1";
    cfg.sipUser = "esp1";
    cfg.statusUrl = "https://www.unitycarrier.com/pay/panel/device.php?k=sample";
    sampleAdmin();
    SipConfig sc;
    sc.server = "127.0.0.1";
    sc.port = sipPort;
    sc.user = "esp1";
    sc.password = "secret1";
    sc.rtpPort = rtp;
    phone.begin(sc);
    SipConfig oc = sc;
    oc.user = "esp2";
    oc.password = "secret2";
    oc.rtpPort = (uint16_t)(rtp + 100);
    other.begin(oc);
    std::atomic<bool> runNet{true};
    std::thread net([&] {
        int16_t silence[160] = {0}, in[160];
        while (runNet) {
            phone.poll();
            other.poll();
            phone.media().sendFrame(silence);
            phone.media().readFrame(in);
            other.media().sendFrame(silence);
            other.media().readFrame(in);
            std::this_thread::sleep_for(std::chrono::milliseconds(5));
        }
    });

    ui_set_wifi(true, -58);
    ui_begin(&lcd, &phone, &cfg);
    Preview p{lcd, phone, W, H, W >= 320};
    bool ok = p.until([](const PhoneStatus& s) { return s.reg == RegState::Registered; }, 6000);
    p.step(100);
    printf("%s registered: %s\n", tag, ok ? "yes" : "NO");
    save(lcd, t + "-2-dialer");

    for (char c : std::string("14155550123")) p.key(c);
    save(lcd, t + "-3-number");
    p.callButton();  // not in the test dialplan: "Number not found"
    p.until([](const PhoneStatus& s) { return s.call == CallState::Idle && !s.ended.empty(); }, 6000);
    p.step(200);
    save(lcd, t + "-4-ended");

    phone.dial("603");  // early media, then answered
    p.until([](const PhoneStatus& s) { return s.call == CallState::Ringing; }, 5000);
    p.step(200);
    save(lcd, t + "-5-ringing");
    bool active = p.until([](const PhoneStatus& s) { return s.call == CallState::Active; }, 8000);
    p.step(2300);
    save(lcd, t + "-6-in-call");
    p.inCallKeypadButton();
    p.key('1', true);
    p.key('2', true);
    p.key('#', true);
    save(lcd, t + "-7-call-keypad");
    p.hideButton();
    phone.hangup();
    p.until([](const PhoneStatus& s) { return s.call == CallState::Idle; }, 5000);
    p.step(200);

    other.dial("esp1");
    bool rang = p.until([](const PhoneStatus& s) { return s.call == CallState::Incoming; }, 6000);
    p.step(200);
    save(lcd, t + "-8-incoming");
    phone.hangup();
    p.until([](const PhoneStatus& s) { return s.call == CallState::Idle; }, 5000);
    p.step(5200);  // the "declined" note fades

    preview_set_mic_level(46);
    p.menuButton();
    p.step(200);
    save(lcd, t + "-9-menu");
    p.backButton(true);
    p.strip();
    p.step(200);
    save(lcd, t + "-10-admin");
    p.backButton(false);

    runNet = false;
    net.join();
    phone.end();
    other.end();
    printf("%s: registered %s, in call %s, incoming %s\n", tag, ok ? "yes" : "NO", active ? "yes" : "NO", rang ? "yes" : "NO");
    return ok && active && rang ? 0 : 1;
}

int main(int argc, char** argv) {
    if (argc > 1) g_out = argv[1];
    int bad = run(240, 320, "small", 5070, 45000);
    bad += run(320, 480, "large", 5070, 46000);
    return bad;
}
