#include "ui.h"
#include "audio.h"
#include "status_client.h"
#include "src/core/sip_phone.h"

#include <vector>

namespace {

// Colours (RGB888, same palette as the website).
const uint32_t BG = 0x050A14, PANEL = 0x0F172A, PANEL2 = 0x1E293B, LINE = 0x334155, TEXT = 0xF1F5F9, MUTED = 0x94A3B8,
               CYAN = 0x22D3EE, VIOLET = 0xA78BFA, GREEN = 0x16A34A, GREEN_HI = 0x22C55E, RED = 0xDC2626, RED_HI = 0xEF4444,
               AMBER = 0xF59E0B;

enum class Screen { Dialer, Calling, Incoming, InCall, CallKeypad, Menu, Admin };

struct Button {
    int x, y, w, h;
    int id;
    String label, sub;
    uint32_t fill, color;
    const lgfx::IFont* font;
};

enum : int {
    B_KEY = 0,  // + the character
    B_CALL = 1000, B_DEL, B_MENU, B_END, B_ANSWER, B_DECLINE, B_MUTE, B_PAD, B_VOLDN, B_VOLUP, B_HIDE,
    B_MICDN, B_MICUP, B_ECHO, B_CAL, B_SETUP, B_BACK, B_ADMIN, B_REFRESH,
};

LGFX* lcd = nullptr;
SipPhone* phone = nullptr;
PhoneSettings* cfg = nullptr;
int W = 240, H = 320;
bool big = false;  // 3.5" screens

Screen screen = Screen::Dialer;
std::vector<Button> buttons;
String number;           // being dialled
String dtmfTyped;        // keys pressed during a call
String endedMsg;
uint32_t endedUntil = 0;
uint32_t busyToneUntil = 0;
uint32_t lastStatus = 0xffffffff, lastAdmin = 0xffffffff;
uint32_t lastEndedCount = 0;
CallState lastCall = CallState::Idle;
RegState lastReg = RegState::Off;
String lastRegInfo;
uint32_t lastSecond = 0xffffffff;
bool wifiUp = false;
int wifiRssi = -100;
bool wifiDrawn = false;
int wifiBarsDrawn = -1;
bool setupWanted = false;
uint32_t lastTouch = 0;
bool dimmed = false;
int pressedId = -1;
uint32_t pressedAt = 0;
bool longDone = false;
int lastMicLevel = -1;

const lgfx::IFont* fBig() { return big ? &fonts::FreeSansBold24pt7b : &fonts::FreeSansBold18pt7b; }
const lgfx::IFont* fKey() { return big ? &fonts::FreeSansBold24pt7b : &fonts::FreeSansBold18pt7b; }
const lgfx::IFont* fMid() { return big ? &fonts::FreeSansBold18pt7b : &fonts::FreeSansBold12pt7b; }
const lgfx::IFont* fLabel() { return big ? &fonts::FreeSansBold12pt7b : &fonts::FreeSansBold9pt7b; }
const lgfx::IFont* fSmall() { return big ? &fonts::FreeSans12pt7b : &fonts::FreeSans9pt7b; }
const lgfx::IFont* fTiny() { return &fonts::Font2; }

int topH() { return big ? 34 : 26; }
bool adminOn() { return cfg && cfg->statusUrl.length() > 0; }
int stripH() { return adminOn() ? (big ? 28 : 22) : 0; }

void text(const String& s, int x, int y, const lgfx::IFont* font, uint32_t color, lgfx::textdatum_t datum = lgfx::textdatum_t::middle_center) {
    lcd->setFont(font);
    lcd->setTextColor(color);
    lcd->setTextDatum(datum);
    lcd->drawString(s.c_str(), x, y);
}

String fit(const String& s, const lgfx::IFont* font, int maxW) {
    lcd->setFont(font);
    if (lcd->textWidth(s.c_str()) <= maxW) return s;
    String t = s;
    while (t.length() > 1 && lcd->textWidth((t + "..").c_str()) > maxW) t.remove(t.length() - 1);
    return t + "..";
}

void drawButton(const Button& b, bool pressed = false) {
    uint32_t fill = pressed ? LINE : b.fill;
    lcd->fillRoundRect(b.x, b.y, b.w, b.h, big ? 14 : 10, fill);
    if (b.fill == PANEL) lcd->drawRoundRect(b.x, b.y, b.w, b.h, big ? 14 : 10, PANEL2);
    if (b.sub.length()) {
        text(b.label, b.x + b.w / 2, b.y + b.h / 2 - (big ? 8 : 5), b.font, b.color);
        text(b.sub, b.x + b.w / 2, b.y + b.h - (big ? 12 : 7), big ? fTiny() : &fonts::Font0, MUTED);
    } else {
        text(b.label, b.x + b.w / 2, b.y + b.h / 2, b.font, b.color);
    }
}

void add(int x, int y, int w, int h, int id, const String& label, uint32_t fill, uint32_t color, const lgfx::IFont* font, const String& sub = "") {
    buttons.push_back({x, y, w, h, id, label, sub, fill, color, font});
}

// ---------------------------------------------------------------- top bar and admin strip

void drawWifi() {
    int bars = !wifiUp ? 0 : wifiRssi > -55 ? 4 : wifiRssi > -65 ? 3 : wifiRssi > -75 ? 2 : 1;
    int x = W - (big ? 34 : 26), base = topH() - (big ? 8 : 6);
    lcd->fillRect(x - 2, 0, W - x + 2, topH(), PANEL);
    for (int i = 0; i < 4; i++) {
        int bh = (big ? 5 : 4) * (i + 1);
        lcd->fillRect(x + i * (big ? 7 : 5), base - bh, big ? 5 : 3, bh, i < bars ? TEXT : LINE);
    }
    if (!wifiUp) text("x", x + (big ? 12 : 9), topH() / 2, fTiny(), RED_HI);
    wifiBarsDrawn = bars;
    wifiDrawn = true;
}

void drawTop() {
    PhoneStatus st = phone->status();
    lcd->fillRect(0, 0, W, topH(), PANEL);
    uint32_t dot = !wifiUp ? RED_HI : st.reg == RegState::Registered ? GREEN_HI : st.reg == RegState::Failed ? RED_HI : AMBER;
    lcd->fillCircle(big ? 16 : 12, topH() / 2, big ? 6 : 5, dot);
    String s = !wifiUp ? String("No Wi-Fi") : st.reg == RegState::Registered ? String("Ready  ") + cfg->sipUser
             : st.reg == RegState::Failed ? String(st.regInfo.c_str()) : String("Connecting...");
    text(fit(s, fSmall(), W - (big ? 80 : 64)), big ? 30 : 24, topH() / 2, fSmall(), TEXT, lgfx::textdatum_t::middle_left);
    drawWifi();
    lastReg = st.reg;
    lastRegInfo = st.regInfo.c_str();
}

void drawStrip() {
    if (!adminOn()) return;
    AdminStatus a = status_get();
    int y = topH();
    lcd->fillRect(0, y, W, stripH(), BG);
    String s;
    uint32_t color = CYAN;
    if (!a.ok) {
        s = a.error.length() ? a.error : "Admin status: loading...";
        color = a.error.length() ? AMBER : MUTED;
    } else {
        s = String(a.online) + " in panel / " + String(a.live) + " live";
        if (a.support > 0) s += " / " + String(a.support) + " waiting";
    }
    lcd->fillCircle(big ? 14 : 11, y + stripH() / 2, big ? 4 : 3, a.ok ? GREEN_HI : color);
    text(fit(s, fSmall(), W - 26), big ? 26 : 20, y + stripH() / 2, fSmall(), color, lgfx::textdatum_t::middle_left);
    lastAdmin = a.version;
}

// ---------------------------------------------------------------- screens

int numberH() { return big ? 70 : 48; }

void drawNumber() {
    int y = topH() + stripH() + 6, h = numberH();
    lcd->fillRoundRect(6, y, W - 12, h, 12, PANEL);
    String s = number;
    const lgfx::IFont* font = fBig();
    lcd->setFont(font);
    if (lcd->textWidth(s.c_str()) > W - 32) font = fMid();
    lcd->setFont(font);
    if (lcd->textWidth(s.c_str()) > W - 32) {
        font = fLabel();
        s = fit(s, font, W - 32);
    }
    if (s.isEmpty()) {
        // Why the last call ended, for a few seconds; otherwise a hint.
        bool msg = endedMsg.length() && millis() < endedUntil;
        text(fit(msg ? endedMsg : String("Enter a number"), fSmall(), W - 28), W / 2, y + h / 2, fSmall(), msg ? AMBER : MUTED);
    } else {
        text(s, W - 18, y + h / 2 + 4, font, TEXT, lgfx::textdatum_t::middle_right);
        if (endedMsg.length() && millis() < endedUntil) {
            text(fit(endedMsg, &fonts::Font0, W - 28), 16, y + 7, &fonts::Font0, AMBER, lgfx::textdatum_t::top_left);
        }
    }
}

void keypad(int top, int bottom, bool inCall) {
    static const char* keys = "123456789*0#";
    static const char* subs[12] = {"", "ABC", "DEF", "GHI", "JKL", "MNO", "PQRS", "TUV", "WXYZ", "", "+", ""};
    int gap = big ? 8 : 6;
    int kw = (W - 4 * gap) / 3, kh = (bottom - top - 3 * gap) / 4;
    const lgfx::IFont* font = kh >= (big ? 60 : 44) ? fKey() : fMid();
    bool letters = !inCall && kh >= (big ? 50 : 36);
    for (int i = 0; i < 12; i++) {
        int r = i / 3, c = i % 3;
        add(gap + c * (kw + gap), top + r * (kh + gap), kw, kh, B_KEY + keys[i], String(keys[i]), PANEL, TEXT, font,
            letters ? subs[i] : "");
    }
}

void showDialer() {
    screen = Screen::Dialer;
    buttons.clear();
    lcd->fillScreen(BG);
    drawTop();
    drawStrip();
    if (adminOn()) add(0, topH(), W, stripH(), B_ADMIN, "", BG, BG, fTiny());
    int numBottom = topH() + stripH() + 6 + numberH() + (big ? 8 : 6);
    int barH = big ? 72 : 50, gap = big ? 8 : 6;
    keypad(numBottom, H - barH - gap * 2, false);
    int y = H - barH - gap;
    int side = (W - 4 * gap) / 4;
    add(gap, y, side, barH, B_MENU, "Menu", PANEL, MUTED, fLabel());
    add(2 * gap + side, y, W - 4 * gap - 2 * side, barH, B_CALL, "Call", GREEN, TEXT, fMid());
    add(W - gap - side, y, side, barH, B_DEL, "Del", PANEL, MUTED, fLabel());
    drawNumber();
    for (const Button& b : buttons) if (b.id != B_ADMIN) drawButton(b);
}

void drawPeer(const PhoneStatus& st, int y) {
    String name = st.name.length() ? String(st.name.c_str()) : String(st.number.c_str());
    text(fit(name, fBig(), W - 20), W / 2, y, fBig(), TEXT);
    if (st.name.length()) text(fit(st.number.c_str(), fSmall(), W - 20), W / 2, y + (big ? 44 : 30), fSmall(), MUTED);
}

void showCalling() {
    screen = Screen::Calling;
    buttons.clear();
    lcd->fillScreen(BG);
    drawTop();
    PhoneStatus st = phone->status();
    drawPeer(st, H / 3);
    text(st.call == CallState::Ringing ? "Ringing..." : st.call == CallState::Ending ? "Ending..." : "Calling...", W / 2, H / 3 + (big ? 90 : 70), fLabel(), CYAN);
    int bh = big ? 80 : 64;
    add(16, H - bh - 18, W - 32, bh, B_END, "End", RED, TEXT, fMid());
    for (const Button& b : buttons) drawButton(b);
}

void showIncoming() {
    screen = Screen::Incoming;
    buttons.clear();
    lcd->fillScreen(BG);
    drawTop();
    PhoneStatus st = phone->status();
    text("Incoming call", W / 2, H / 4, fLabel(), CYAN);
    drawPeer(st, H / 4 + (big ? 70 : 52));
    int bh = big ? 84 : 68, gap = 12;
    int bw = (W - 3 * gap) / 2;
    add(gap, H - bh - 18, bw, bh, B_DECLINE, "Decline", RED, TEXT, fLabel());
    add(2 * gap + bw, H - bh - 18, bw, bh, B_ANSWER, "Answer", GREEN, TEXT, fLabel());
    for (const Button& b : buttons) drawButton(b);
}

// In-call layout, from the bottom up, so it fits 240x320 as well as 320x480.
struct CallLayout {
    int endY, endH, rowH, gap, row1, row2, timerY, peerY;
};

CallLayout callLayout() {
    CallLayout l;
    l.gap = big ? 10 : 8;
    l.endH = big ? 70 : 52;
    l.endY = H - l.endH - (big ? 12 : 8);
    l.rowH = big ? 60 : 44;
    l.row2 = l.endY - l.gap - l.rowH;
    l.row1 = l.row2 - l.gap - l.rowH;
    l.timerY = l.row1 - (big ? 40 : 28);
    l.peerY = topH() + (l.timerY - topH()) / 2 - (big ? 18 : 12);
    return l;
}

void drawTimer(const PhoneStatus& st) {
    uint32_t secs = st.answeredAt ? (millis() - st.answeredAt) / 1000 : 0;
    char t[16];
    snprintf(t, sizeof(t), "%u:%02u", (unsigned)(secs / 60), (unsigned)(secs % 60));
    int y = callLayout().timerY;
    lcd->fillRect(0, y - (big ? 22 : 15), W, big ? 44 : 30, BG);
    text(st.call == CallState::Ending ? String("Ending...") : String(t), W / 2, y, fMid(), st.call == CallState::Ending ? AMBER : GREEN_HI);
    lastSecond = secs;
}

void showInCall() {
    screen = Screen::InCall;
    buttons.clear();
    lcd->fillScreen(BG);
    drawTop();
    PhoneStatus st = phone->status();
    CallLayout l = callLayout();
    drawPeer(st, l.peerY);
    drawTimer(st);
    int bw = (W - 3 * l.gap) / 2;
    add(l.gap, l.row1, bw, l.rowH, B_MUTE, audio_muted() ? "Unmute" : "Mute", audio_muted() ? AMBER : PANEL, audio_muted() ? BG : TEXT, fLabel());
    add(2 * l.gap + bw, l.row1, bw, l.rowH, B_PAD, "Keypad", PANEL, TEXT, fLabel());
    add(l.gap, l.row2, bw, l.rowH, B_VOLDN, "Vol -", PANEL, TEXT, fLabel(), "volume " + String(cfg->volume));
    add(2 * l.gap + bw, l.row2, bw, l.rowH, B_VOLUP, "Vol +", PANEL, TEXT, fLabel(), "volume " + String(cfg->volume));
    add(16, l.endY, W - 32, l.endH, B_END, "End", RED, TEXT, fMid());
    for (const Button& b : buttons) drawButton(b);
}

void drawTyped() {
    int y = topH() + 6, h = big ? 56 : 44;
    lcd->fillRoundRect(6, y, W - 12, h, 10, PANEL);
    String s = dtmfTyped.length() ? dtmfTyped : String("Keys you press are sent");
    text(fit(s, dtmfTyped.length() ? fMid() : fSmall(), W - 24), W / 2, y + h / 2, dtmfTyped.length() ? fMid() : fSmall(),
         dtmfTyped.length() ? TEXT : MUTED);
}

void showCallKeypad() {
    screen = Screen::CallKeypad;
    buttons.clear();
    lcd->fillScreen(BG);
    drawTop();
    int top = topH() + (big ? 72 : 58);
    int barH = big ? 66 : 52, gap = big ? 8 : 6;
    keypad(top, H - barH - 2 * gap, true);
    int bw = (W - 3 * gap) / 2;
    add(gap, H - barH - gap, bw, barH, B_HIDE, "Hide", PANEL, TEXT, fLabel());
    add(2 * gap + bw, H - barH - gap, bw, barH, B_END, "End", RED, TEXT, fLabel());
    drawTyped();
    for (const Button& b : buttons) drawButton(b);
}

int menuMeterY = 0;

void drawMicMeter() {
    int y = menuMeterY;
    int lvl = audio_mic_level();
    int w = (W - 40) * lvl / 100;
    lcd->fillRect(20, y, W - 40, big ? 8 : 5, PANEL2);
    lcd->fillRect(20, y, w, big ? 8 : 5, lvl > 85 ? RED_HI : GREEN_HI);
    lastMicLevel = lvl;
}

void showMenu() {
    screen = Screen::Menu;
    buttons.clear();
    lcd->fillScreen(BG);
    drawTop();
    int gap = big ? 10 : 6, rowH = big ? 54 : 36, y = topH() + gap;
    int bw = big ? 64 : 46;
    auto row = [&](const String& label, int down, int up) {
        lcd->fillRoundRect(gap, y, W - 2 * gap, rowH, 10, PANEL);
        text(label, gap + 12, y + rowH / 2, fLabel(), TEXT, lgfx::textdatum_t::middle_left);
        add(W - gap - 2 * bw - 8, y + 3, bw, rowH - 6, down, "-", PANEL2, TEXT, fMid());
        add(W - gap - bw - 4, y + 3, bw, rowH - 6, up, "+", PANEL2, TEXT, fMid());
        y += rowH + gap;
    };
    row("Volume  " + String(cfg->volume), B_VOLDN, B_VOLUP);
    row("Mic  " + String(cfg->micGain), B_MICDN, B_MICUP);
    menuMeterY = y - gap + (big ? 4 : 2);  // the mic level, between the mic row and the next one
    y += big ? 12 : 8;
    add(gap, y, W - 2 * gap, rowH, B_ECHO, String("Echo reduction: ") + (cfg->echoReduction ? "on" : "off"), PANEL, TEXT, fLabel());
    y += rowH + gap;
    if (adminOn()) {
        add(gap, y, W - 2 * gap, rowH, B_ADMIN, "Live panel status", PANEL, CYAN, fLabel());
        y += rowH + gap;
    }
#if UC_TOUCH_NEEDS_CALIBRATION
    int half = (W - 3 * gap) / 2;
    add(gap, y, half, rowH, B_CAL, "Touch", PANEL, TEXT, fLabel());
    add(2 * gap + half, y, half, rowH, B_SETUP, "Wi-Fi & SIP", PANEL, TEXT, fLabel());
#else
    add(gap, y, W - 2 * gap, rowH, B_SETUP, "Wi-Fi & SIP setup", PANEL, TEXT, fLabel());
#endif
    y += rowH + gap;
    int bh = big ? 60 : 44;
    add(gap, H - bh - gap, W - 2 * gap, bh, B_BACK, "Back", PANEL2, TEXT, fLabel());
    for (const Button& b : buttons) drawButton(b);
    String ip = phone->localIp().c_str();
    if (ip.length()) text("IP " + ip, W / 2, (y + H - bh - gap) / 2, fTiny(), MUTED);
    drawMicMeter();
}

void showAdmin() {
    screen = Screen::Admin;
    buttons.clear();
    lcd->fillScreen(BG);
    drawTop();
    AdminStatus a = status_get();
    int y = topH() + (big ? 22 : 16);
    text("Live panel status", W / 2, y, fLabel(), CYAN);
    y += big ? 22 : 16;
    if (!a.ok) {
        text(fit(a.error.length() ? a.error : String("Loading..."), fSmall(), W - 16), W / 2, y + 30, fSmall(), a.error.length() ? AMBER : MUTED);
    } else {
        text("updated " + a.updated, W / 2, y, fTiny(), MUTED);
        y += big ? 14 : 10;
        int gap = big ? 8 : 6, tw = (W - 3 * gap) / 2, th = big ? 64 : 50;
        auto tile = [&](int x, int ty, const String& value, const String& label, uint32_t color) {
            lcd->fillRoundRect(x, ty, tw, th, 10, PANEL);
            text(value, x + tw / 2, ty + th / 2 - (big ? 8 : 6), fMid(), color);
            text(label, x + tw / 2, ty + th - (big ? 12 : 9), fTiny(), MUTED);
        };
        tile(gap, y, String(a.online), "in the panel now", GREEN_HI);
        tile(2 * gap + tw, y, String(a.live), "calls live", CYAN);
        y += th + gap;
        tile(gap, y, String(a.callsToday), "calls today", TEXT);
        tile(2 * gap + tw, y, String(a.support), "support waiting", a.support ? AMBER : TEXT);
        y += th + gap;
        text(fit(String(a.today) + " today / " + String(a.admins) + (a.admins == 1 ? " admin" : " admins") + " online", fTiny(), W - 12),
             W / 2, y + 6, fTiny(), MUTED);
        y += big ? 24 : 18;
        int lineH = big ? 26 : 20;
        for (int i = 0; i < a.visitorCount && y + lineH < H - (big ? 70 : 56); i++, y += lineH) {
            const AdminStatus::Visitor& v = a.visitors[i];
            lcd->fillCircle(14, y + lineH / 2, 3, GREEN_HI);
            text(fit(v.user, fTiny(), W / 2 - 20), 24, y + lineH / 2, fTiny(), TEXT, lgfx::textdatum_t::middle_left);
            text(fit(v.device + "  " + String(v.minutes) + "m", fTiny(), W / 2 - 10), W - 10, y + lineH / 2, fTiny(), MUTED,
                 lgfx::textdatum_t::middle_right);
        }
        if (a.visitorCount == 0) text("No customer has the panel open", W / 2, y + 10, fTiny(), MUTED);
    }
    int gap = big ? 8 : 6, bh = big ? 56 : 44, bw = (W - 3 * gap) / 2;
    add(gap, H - bh - gap, bw, bh, B_BACK, "Back", PANEL2, TEXT, fLabel());
    add(2 * gap + bw, H - bh - gap, bw, bh, B_REFRESH, "Refresh", PANEL, CYAN, fLabel());
    for (const Button& b : buttons) drawButton(b);
    lastAdmin = a.version;
}

void showForCall(const PhoneStatus& st) {
    switch (st.call) {
        case CallState::Calling:
        case CallState::Ringing: showCalling(); break;
        case CallState::Incoming: showIncoming(); break;
        case CallState::Active: if (screen != Screen::CallKeypad) showInCall(); break;
        case CallState::Ending: if (screen == Screen::InCall || screen == Screen::CallKeypad) drawTimer(st); else showCalling(); break;
        case CallState::Idle: showDialer(); break;
    }
}

// ---------------------------------------------------------------- actions

void setVolume(int v) {
    cfg->volume = v < 0 ? 0 : (v > 10 ? 10 : v);
    audio_set_volume(cfg->volume);
    settings_save_audio(*cfg);
}

void press(int id) {
    PhoneStatus st = phone->status();
    if (id >= B_KEY && id < B_KEY + 128) {
        char c = (char)(id - B_KEY);
        audio_key(c);
        if (screen == Screen::CallKeypad) {
            phone->sendDtmf(c);
            if (dtmfTyped.length() > 24) dtmfTyped.remove(0, 1);
            dtmfTyped += c;
            drawTyped();
        } else if (screen == Screen::Dialer && number.length() < 32 && c != '0') {
            number += c;
            endedMsg = "";
            drawNumber();
        }
        return;
    }
    switch (id) {
        case B_CALL:
            if (number.isEmpty()) return;
            if (!wifiUp) { endedMsg = "No Wi-Fi"; endedUntil = millis() + 3000; drawNumber(); return; }
            if (!phone->dial(number.c_str())) { endedMsg = "Cannot call right now"; endedUntil = millis() + 3000; drawNumber(); }
            break;
        case B_DEL:
            if (number.length()) number.remove(number.length() - 1);
            drawNumber();
            break;
        case B_MENU: showMenu(); break;
        case B_END: case B_DECLINE: phone->hangup(); break;
        case B_ANSWER: phone->answer(); break;
        case B_MUTE: audio_set_mute(!audio_muted()); showInCall(); break;
        case B_PAD: dtmfTyped = ""; showCallKeypad(); break;
        case B_HIDE: showInCall(); break;
        case B_VOLDN: setVolume(cfg->volume - 1); screen == Screen::Menu ? showMenu() : showInCall(); break;
        case B_VOLUP: setVolume(cfg->volume + 1); screen == Screen::Menu ? showMenu() : showInCall(); break;
        case B_MICDN: cfg->micGain = max(1, cfg->micGain - 1); audio_set_mic_gain(cfg->micGain); settings_save_audio(*cfg); showMenu(); break;
        case B_MICUP: cfg->micGain = min(10, cfg->micGain + 1); audio_set_mic_gain(cfg->micGain); settings_save_audio(*cfg); showMenu(); break;
        case B_ECHO: cfg->echoReduction = !cfg->echoReduction; audio_set_echo_reduction(cfg->echoReduction); settings_save_audio(*cfg); showMenu(); break;
        case B_CAL: ui_calibrate(*cfg); showMenu(); break;
        case B_SETUP: setupWanted = true; break;
        case B_ADMIN: status_refresh_now(); showAdmin(); break;
        case B_REFRESH: status_refresh_now(); break;
        case B_BACK: st.call == CallState::Idle ? showDialer() : showForCall(st); break;
    }
}

const Button* hit(int x, int y) {
    for (const Button& b : buttons) {
        if (x >= b.x && x < b.x + b.w && y >= b.y && y < b.y + b.h) return &b;
    }
    return nullptr;
}

void handleTouch() {
    int32_t x, y;
    bool down = lcd->getTouch(&x, &y);
    uint32_t now = millis();
    if (down) {
        lastTouch = now;
        if (dimmed) {
            lcd->setBrightness(200);
            dimmed = false;
            pressedId = -2;  // this touch only wakes the screen
            return;
        }
        if (pressedId == -1) {
            const Button* b = hit(x, y);
            pressedId = b ? b->id : -2;
            pressedAt = now;
            longDone = false;
            if (b) {
                drawButton(*b, true);
                // most buttons act at once; "0" and "Del" wait to see whether they are held
                if (b->id != B_KEY + '0' && b->id != B_DEL) press(b->id);
            }
        } else if (!longDone && now - pressedAt > 650) {
            if (pressedId == B_KEY + '0' && screen == Screen::Dialer) {
                number += '+';
                drawNumber();
                longDone = true;
            } else if (pressedId == B_DEL) {
                number = "";
                drawNumber();
                longDone = true;
            }
        }
        return;
    }
    if (pressedId != -1) {
        int id = pressedId;
        pressedId = -1;
        if (!longDone && id == B_KEY + '0') {
            if (screen == Screen::Dialer && number.length() < 32) {
                number += '0';
                audio_key('0');
                endedMsg = "";
                drawNumber();
            } else if (screen == Screen::CallKeypad) {
                press(B_KEY + '0');
            }
        }
        if (!longDone && id == B_DEL) press(B_DEL);
        for (const Button& b : buttons) {
            if (b.id == id && b.id != B_ADMIN) drawButton(b);
        }
    }
}

}  // namespace

// ---------------------------------------------------------------- public

void ui_init(LGFX* display) {
    lcd = display;
    W = lcd->width();
    H = lcd->height();
    big = W >= 320;
}

void ui_begin(LGFX* display, SipPhone* p, PhoneSettings* settings) {
    ui_init(display);
    phone = p;
    cfg = settings;
    number = "";
    dtmfTyped = "";
    endedMsg = "";
    lastStatus = lastAdmin = 0xffffffff;
    lastCall = CallState::Idle;
    lastEndedCount = p->status().endedCount;
    lastTouch = millis();
    showDialer();
}

void ui_set_wifi(bool connected, int rssi) {
    wifiUp = connected;
    wifiRssi = rssi;
}

bool ui_setup_requested() {
    bool v = setupWanted;
    setupWanted = false;
    return v;
}

void ui_message(const String& title, const String& line1, const String& line2) {
    lcd->fillScreen(BG);
    int w = lcd->width(), h = lcd->height();
    lcd->fillRoundRect(w / 2 - 28, h / 3 - 60, 56, 56, 14, PANEL);
    lcd->drawRoundRect(w / 2 - 28, h / 3 - 60, 56, 56, 14, VIOLET);
    lcd->fillArc(w / 2, h / 3 - 38, 13, 10, 0, 180, CYAN);  // the "U" mark
    lcd->fillRect(w / 2 - 13, h / 3 - 50, 3, 12, CYAN);
    lcd->fillRect(w / 2 + 10, h / 3 - 50, 3, 12, CYAN);
    lcd->setFont(&fonts::FreeSansBold12pt7b);
    lcd->setTextDatum(lgfx::textdatum_t::middle_center);
    lcd->setTextColor(TEXT);
    lcd->drawString(title.c_str(), w / 2, h / 3 + 20);
    lcd->setFont(&fonts::FreeSans9pt7b);
    lcd->setTextColor(MUTED);
    lcd->drawString(line1.c_str(), w / 2, h / 3 + 52);
    if (line2.length()) lcd->drawString(line2.c_str(), w / 2, h / 3 + 76);
}

void ui_setup_screen(const String& ap, const String& password, const String& url) {
    lcd->fillScreen(BG);
    int w = lcd->width();
    int y = 30;
    auto line = [&](const String& s, const lgfx::IFont* f, uint32_t c, int step) {
        lcd->setFont(f);
        lcd->setTextColor(c);
        lcd->setTextDatum(lgfx::textdatum_t::middle_center);
        lcd->drawString(s.c_str(), w / 2, y);
        y += step;
    };
    line("Setup", &fonts::FreeSansBold12pt7b, CYAN, 36);
    line("1. On your phone, join Wi-Fi", &fonts::FreeSans9pt7b, MUTED, 26);
    line(ap, &fonts::FreeSansBold12pt7b, TEXT, 30);
    line("password", &fonts::FreeSans9pt7b, MUTED, 24);
    line(password, &fonts::FreeSansBold12pt7b, TEXT, 40);
    line("2. A page opens. If not, open", &fonts::FreeSans9pt7b, MUTED, 26);
    line(url, &fonts::FreeSansBold9pt7b, TEXT, 34);
    line("3. Enter Wi-Fi and SIP details", &fonts::FreeSans9pt7b, MUTED, 24);
    line("and press Save.", &fonts::FreeSans9pt7b, MUTED, 24);
}

void ui_calibrate(PhoneSettings& settings) {
#if UC_TOUCH_NEEDS_CALIBRATION
    lcd->fillScreen(BG);
    lcd->setFont(&fonts::FreeSans9pt7b);
    lcd->setTextColor(TEXT);
    lcd->setTextDatum(lgfx::textdatum_t::middle_center);
    lcd->drawString("Touch each arrow tip", lcd->width() / 2, lcd->height() / 2 - 12);
    lcd->drawString("with a fingernail or stylus", lcd->width() / 2, lcd->height() / 2 + 12);
    uint16_t cal[8];
    lcd->calibrateTouch(cal, CYAN, BG, max(lcd->width(), lcd->height()) >> 3);
    memcpy(settings.touchCal, cal, sizeof(cal));
    settings.touchCalOk = true;
    settings_save_touch(cal);
#else
    (void)settings;
#endif
}

void ui_loop() {
    PhoneStatus st = phone->status();
    uint32_t now = millis();
    if (st.version != lastStatus) {
        lastStatus = st.version;
        if (st.call != lastCall) {
            CallState was = lastCall;
            lastCall = st.call;
            lcd->setBrightness(200);
            dimmed = false;
            lastTouch = now;
            audio_tone(st.call == CallState::Incoming ? ToneMode::Ring : st.call == CallState::Ringing ? ToneMode::Ringback : ToneMode::None);
            if (st.call == CallState::Idle) {
                audio_set_mute(false);
                lastEndedCount = st.endedCount;
                endedMsg = st.ended.c_str();
                endedUntil = now + 5000;
                if (st.ended == "Busy" && was != CallState::Active) {
                    audio_tone(ToneMode::Busy);
                    busyToneUntil = now + 3000;
                }
            }
            showForCall(st);
        } else if (st.call == CallState::Idle && st.endedCount != lastEndedCount) {
            // A call that started and ended between two looks (e.g. "Number not found" at once).
            lastEndedCount = st.endedCount;
            endedMsg = st.ended.c_str();
            endedUntil = now + 5000;
            if (screen == Screen::Dialer) drawNumber();
        } else if (st.reg != lastReg || String(st.regInfo.c_str()) != lastRegInfo) {
            drawTop();
        }
    }
    if (busyToneUntil && now > busyToneUntil) {
        busyToneUntil = 0;
        audio_tone(ToneMode::None);
    }
    if (screen == Screen::Dialer && endedMsg.length() && now > endedUntil) {
        endedMsg = "";
        drawNumber();
    }
    if ((screen == Screen::InCall) && st.call == CallState::Active && st.answeredAt && (now - st.answeredAt) / 1000 != lastSecond) drawTimer(st);
    if (screen == Screen::Menu && abs(audio_mic_level() - lastMicLevel) > 3) drawMicMeter();
    AdminStatus a = status_get();
    if (a.version != lastAdmin) {
        if (screen == Screen::Dialer) drawStrip();
        else if (screen == Screen::Admin) showAdmin();
        else lastAdmin = a.version;
    }
    int bars = !wifiUp ? 0 : wifiRssi > -55 ? 4 : wifiRssi > -65 ? 3 : wifiRssi > -75 ? 2 : 1;
    if (wifiDrawn && bars != wifiBarsDrawn) drawTop();
    handleTouch();
    // Dim the screen after a minute without touches, unless a call is on.
    if (!dimmed && st.call == CallState::Idle && now - lastTouch > 60000) {
        lcd->setBrightness(30);
        dimmed = true;
    }
}
