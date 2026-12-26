#include "ui.h"
#include "audio.h"
#include "status_client.h"
#include "src/core/sip_phone.h"

#include <ctime>
#include <vector>

namespace {

// Colours (RGB888, same palette as the website).
const uint32_t BG = 0x050A14, PANEL = 0x0F172A, PANEL2 = 0x1E293B, LINE = 0x334155, TEXT = 0xF1F5F9, MUTED = 0x94A3B8,
               CYAN = 0x22D3EE, VIOLET = 0xA78BFA, GREEN = 0x16A34A, GREEN_HI = 0x22C55E, RED = 0xDC2626, RED_HI = 0xEF4444,
               AMBER = 0xF59E0B, BUBBLE_OUT = 0x0E3446;

enum class Screen { Dialer, Calling, Incoming, InCall, CallKeypad, Menu, AdminHome, AdminList, Chat, Templates, Confirm, History };
enum class ListKind { Support, Live, Recent, Visitors, History, Templates };

struct Button {
    int x, y, w, h;
    int id;
    String label, sub;
    uint32_t fill, color;
    const lgfx::IFont* font;
    bool hidden;  // a touch area over something drawn another way (list rows, the admin strip)
};

enum : int {
    B_KEY = 0,  // + the character
    B_CALL = 1000, B_DEL, B_MENU, B_END, B_ANSWER, B_DECLINE, B_MUTE, B_PAD, B_VOLDN, B_VOLUP, B_HIDE,
    B_MICDN, B_MICUP, B_ECHO, B_CAL, B_SETUP, B_BACK, B_ADMIN, B_REFRESH,
    B_T_VISITORS, B_T_LIVE, B_T_SUPPORT, B_T_RECENT, B_HISTORY, B_PREV, B_NEXT, B_CALLBACK, B_REPLY, B_SEND,
    B_ROW = 2000,  // + the row number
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

// Admin screens
String lastSig;                  // what the open admin screen shows: redrawn only when it changes
ListKind listKind = ListKind::Support;
int listPage = 0, listPages = 1;
std::vector<String> rowKeys, rowNames;
Conversation conv;
String chatThread, pickedId, pickedTitle, confirmError;
uint32_t chatToastUntil = 0;
String notice;                   // "New support message" on the dial pad strip, for a few seconds
uint32_t noticeColor = 0, noticeUntil = 0;
bool noticeSupport = false;
bool alertsPrimed = false;
String seenSupportLast;
uint32_t seenLastPaid = 0;
int seenPending = -1;

// Call history
std::vector<CallRecord> history;
int missedNew = 0;
bool incomingPending = false, declinedByUser = false;
CallRecord incomingRec;

void enter(Screen s);
void showAdminHome(bool full);
void showList(bool full);
void openList(ListKind kind);
void openChat(const String& thread, const String& name);
void showChat();
void showConfirm();
void sendReply();
bool dialNumber(const String& num);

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
        bool roomy = big || b.h >= 48;  // admin tiles: a larger label under the number
        text(b.label, b.x + b.w / 2, b.y + b.h / 2 - (big ? 8 : roomy ? 7 : 5), b.font, b.color);
        text(fit(b.sub, roomy ? fTiny() : &fonts::Font0, b.w - 6), b.x + b.w / 2, b.y + b.h - (big ? 12 : roomy ? 10 : 7),
             roomy ? fTiny() : &fonts::Font0, MUTED);
    } else {
        text(b.label, b.x + b.w / 2, b.y + b.h / 2, b.font, b.color);
    }
}

void add(int x, int y, int w, int h, int id, const String& label, uint32_t fill, uint32_t color, const lgfx::IFont* font, const String& sub = "",
         bool hidden = false) {
    buttons.push_back({x, y, w, h, id, label, sub, fill, color, font, hidden});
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
    if (notice.length() && millis() < noticeUntil) {
        s = notice;
        color = noticeColor;
    } else if (!a.ok) {
        s = a.error.length() ? a.error : "Admin status: loading...";
        color = a.error.length() ? AMBER : MUTED;
    } else {
        // The longest wording that fits.
        String sup = a.support > 0 ? String(a.support) : String("");
        String ways[3] = {String(a.online) + " in panel / " + String(a.live) + " live" + (sup.length() ? " / " + sup + " waiting" : String("")),
                          String(a.online) + " online  " + String(a.live) + " live" + (sup.length() ? "  " + sup + " support" : String("")),
                          "Panel " + String(a.online) + "  Live " + String(a.live) + (sup.length() ? "  Chat " + sup : String(""))};
        lcd->setFont(fSmall());
        s = ways[2];
        for (int i = 2; i >= 0; i--) if ((int)lcd->textWidth(ways[i].c_str()) <= W - 26) s = ways[i];
        if (a.support > 0) color = AMBER;
    }
    lcd->fillCircle(big ? 14 : 11, y + stripH() / 2, big ? 4 : 3, a.ok && color == CYAN ? GREEN_HI : color);
    text(fit(s, fSmall(), W - 26), big ? 26 : 20, y + stripH() / 2, fSmall(), color, lgfx::textdatum_t::middle_left);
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
        String hint = msg ? endedMsg : missedNew > 0 ? String(missedNew) + (missedNew == 1 ? " missed call" : " missed calls") + ": Menu > History"
                                                     : String("Enter a number");
        text(fit(hint, fSmall(), W - 28), W / 2, y + h / 2, fSmall(), msg || missedNew > 0 ? AMBER : MUTED);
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
    enter(Screen::Dialer);
    lcd->fillScreen(BG);
    drawTop();
    drawStrip();
    if (adminOn()) add(0, topH(), W, stripH(), B_ADMIN, "", BG, BG, fTiny(), "", true);
    int numBottom = topH() + stripH() + 6 + numberH() + (big ? 8 : 6);
    int barH = big ? 72 : 50, gap = big ? 8 : 6;
    keypad(numBottom, H - barH - gap * 2, false);
    int y = H - barH - gap;
    int side = (W - 4 * gap) / 4;
    add(gap, y, side, barH, B_MENU, "Menu", PANEL, MUTED, fLabel());
    add(2 * gap + side, y, W - 4 * gap - 2 * side, barH, B_CALL, "Call", GREEN, TEXT, fMid());
    add(W - gap - side, y, side, barH, B_DEL, "Del", PANEL, MUTED, fLabel());
    drawNumber();
    for (const Button& b : buttons) if (!b.hidden) drawButton(b);
}

void drawPeer(const PhoneStatus& st, int y) {
    String name = st.name.length() ? String(st.name.c_str()) : String(st.number.c_str());
    text(fit(name, fBig(), W - 20), W / 2, y, fBig(), TEXT);
    if (st.name.length()) text(fit(st.number.c_str(), fSmall(), W - 20), W / 2, y + (big ? 44 : 30), fSmall(), MUTED);
}

void showCalling() {
    enter(Screen::Calling);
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
    enter(Screen::Incoming);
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
    enter(Screen::InCall);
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
    enter(Screen::CallKeypad);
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
    enter(Screen::Menu);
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
    String hist = missedNew > 0 ? "History (" + String(missedNew) + ")" : String("History");
    if (adminOn()) {
        int half = (W - 3 * gap) / 2;
        add(gap, y, half, rowH, B_ADMIN, "Admin", PANEL, CYAN, fLabel());
        add(2 * gap + half, y, half, rowH, B_HISTORY, hist, PANEL, missedNew > 0 ? AMBER : TEXT, fLabel());
    } else {
        add(gap, y, W - 2 * gap, rowH, B_HISTORY, hist, PANEL, missedNew > 0 ? AMBER : TEXT, fLabel());
    }
    y += rowH + gap;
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

// ---------------------------------------------------------------- admin screens

String minutesText(int m) {
    return m < 60 ? String(m) + "m" : m < 1440 ? String(m / 60) + "h" : String(m / 1440) + "d";
}

// "5m", "2h" since a Unix time; empty while the clock is not set (it comes from the internet after Wi-Fi).
String ago(uint32_t when) {
    time_t now = time(nullptr);
    if (when == 0 || now < 1700000000) return "";
    long d = (long)now - (long)when;
    return d < 60 ? String("now") : minutesText((int)(d / 60));
}

String clockText(int secs) {
    char t[16];
    snprintf(t, sizeof(t), "%d:%02d", secs / 60, secs % 60);
    return t;
}

// Splits text into lines that fit maxW; the last line ends in ".." when the text is longer than maxLines.
std::vector<String> wrap(const String& s, const lgfx::IFont* font, int maxW, int maxLines) {
    lcd->setFont(font);
    std::vector<String> out;
    String line;
    bool more = false;
    int i = 0, n = s.length();
    while (i < n) {
        int sp = s.indexOf(' ', i);
        if (sp < 0) sp = n;
        String word = s.substring(i, sp);
        i = sp + 1;
        String trial = line.length() ? line + " " + word : word;
        if (lcd->textWidth(trial.c_str()) <= maxW) {
            line = trial;
            continue;
        }
        if (line.length()) out.push_back(line);
        line = "";
        while (lcd->textWidth(word.c_str()) > maxW && (int)out.size() < maxLines) {
            int k = word.length();
            while (k > 1 && lcd->textWidth(word.substring(0, k).c_str()) > maxW) k--;
            out.push_back(word.substring(0, k));
            word = word.substring(k);
        }
        if ((int)out.size() >= maxLines) {
            more = true;
            break;
        }
        line = word;
    }
    if (line.length()) {
        if ((int)out.size() < maxLines) out.push_back(line);
        else more = true;
    }
    if (more && !out.empty()) out.back() = fit(out.back() + " ......", font, maxW);
    return out;
}

bool isAdminScreen(Screen s) {
    return s == Screen::AdminHome || s == Screen::AdminList || s == Screen::Chat || s == Screen::Templates || s == Screen::Confirm;
}

void enter(Screen s) {
    if (s != screen) lastSig = "";
    screen = s;
    buttons.clear();
    status_set_fast(isAdminScreen(s));
}

int barH() { return big ? 56 : 44; }
int gapS() { return big ? 8 : 6; }

// Two buttons, or one, along the bottom.
void bottomBar(int leftId, const String& left, int rightId, const String& right, uint32_t rightFill = PANEL, uint32_t rightColor = CYAN) {
    int gap = gapS(), bh = barH(), y = H - bh - gap;
    if (rightId < 0) {
        add(gap, y, W - 2 * gap, bh, leftId, left, PANEL2, TEXT, fLabel());
        return;
    }
    int bw = (W - 3 * gap) / 2;
    add(gap, y, bw, bh, leftId, left, PANEL2, TEXT, fLabel());
    add(2 * gap + bw, y, bw, bh, rightId, right, rightFill, rightColor, fLabel());
}

void drawHeader(const String& title, const String& right) {
    int hh = big ? 38 : 28, y = topH();
    lcd->fillRect(0, y, W, hh, BG);
    lcd->setFont(fTiny());
    int rw = right.length() ? lcd->textWidth(right.c_str()) + 14 : 0;
    lcd->setFont(fLabel());
    if (rw && (int)lcd->textWidth(title.c_str()) > W - 20 - rw) rw = 0;  // the title matters more
    text(fit(title, fLabel(), W - 20 - rw), 10, y + hh / 2, fLabel(), CYAN, lgfx::textdatum_t::middle_left);
    if (rw) text(right, W - 10, y + hh / 2, fTiny(), MUTED, lgfx::textdatum_t::middle_right);
}

void showAdminHome(bool full) {
    AdminStatus a = status_get();
    String sig = a.ok ? String(a.online) + "|" + String(a.live) + "|" + String(a.support) + "|" + String(a.callsToday) + "|" +
                            String(a.minutesToday) + "|" + a.revenueToday + "|" + a.profitToday + "|" + a.topupsAmount + "|" +
                            String(a.topupsToday) + "|" + String(a.pending) + "|" + String(a.low) + "|" + a.lastPaidText + "|" + a.updated
                      : "x" + a.error;
    if (!full && screen == Screen::AdminHome && sig == lastSig) return;
    if (screen != Screen::AdminHome) full = true;
    enter(Screen::AdminHome);
    lastSig = sig;
    int gap = gapS(), bh = barH();
    if (full) {
        lcd->fillScreen(BG);
        drawTop();
    } else {
        lcd->fillRect(0, topH(), W, H - bh - gap - topH(), BG);
    }
    drawHeader("Admin", a.ok ? "updated " + a.updated : "");
    int y = topH() + (big ? 38 : 28);
    if (!a.ok) {
        text(fit(a.error.length() ? a.error : String("Loading..."), fSmall(), W - 16), W / 2, y + 70, fSmall(), a.error.length() ? AMBER : MUTED);
    } else {
        int tw = (W - 3 * gap) / 2, th = big ? 72 : 50;
        auto tile = [&](int col, int row, int id, const String& value, const String& label, uint32_t color) {
            int x = gap + col * (tw + gap), ty = y + row * (th + gap);
            const lgfx::IFont* f = fMid();
            lcd->setFont(f);
            if (lcd->textWidth(value.c_str()) > tw - 10) f = fLabel();
            Button b{x, ty, tw, th, id, fit(value, f, tw - 8), label, PANEL, color, f, false};
            if (id >= 0) buttons.push_back(b);
            drawButton(b);
        };
        tile(0, 0, B_T_VISITORS, String(a.online), "in the panel  >", GREEN_HI);
        tile(1, 0, B_T_LIVE, String(a.live), "calls live  >", CYAN);
        tile(0, 1, B_T_SUPPORT, String(a.support), "support  >", a.support ? AMBER : TEXT);
        tile(1, 1, B_T_RECENT, String(a.callsToday), "calls today  >", TEXT);
        tile(0, 2, -1, a.revenueToday.length() ? a.revenueToday : String("-"), "revenue today", GREEN_HI);
        tile(1, 2, -1, a.topupsAmount.length() ? a.topupsAmount : String("-"), String(a.topupsToday) + (a.topupsToday == 1 ? " top-up" : " top-ups"), VIOLET);
        y += 3 * th + 3 * gap;
        int lh = big ? 22 : 16;
        String l1;
        if (a.profitToday.length()) l1 = "Profit " + a.profitToday;
        if (a.pending >= 0) l1 += (l1.length() ? " / " : "") + String(a.pending) + (a.pending == 1 ? " sign-up" : " sign-ups");
        if (a.low >= 0) l1 += (l1.length() ? " / " : "") + String(a.low) + " low";
        text(fit(l1, fTiny(), W - 12), W / 2, y + lh / 2, fTiny(), a.pending > 0 ? AMBER : MUTED);
        if (a.lastPaidText.length()) {
            // "alice $25.00": the amount first, so a long name is what gets cut.
            int sp = -1;
            for (int i = (int)a.lastPaidText.length() - 1; i >= 0 && sp < 0; i--) if (a.lastPaidText[i] == ' ') sp = i;
            String amount = sp > 0 ? a.lastPaidText.substring(sp + 1) : a.lastPaidText, who = sp > 0 ? a.lastPaidText.substring(0, sp) : String("");
            String when = ago(a.lastPaid);
            text(fit("Last top-up " + amount + (when.length() ? "  " + when : String("")) + (who.length() ? "  " + who : String("")), fTiny(), W - 12),
                 W / 2, y + lh + lh / 2, fTiny(), MUTED);
        }
    }
    bottomBar(B_BACK, "Back", B_REFRESH, "Refresh");
    for (const Button& b : buttons) {
        if (full && b.y >= H - bh - gap) drawButton(b);
    }
}

struct Row {
    String title, right, detail;
    uint32_t rightColor, detailColor;
    bool tap;
};

// One list screen: support chats, live calls, recent calls, who is in the panel, call history or saved messages.
void showList(bool full) {
    AdminStatus a = status_get();
    std::vector<Row> rows;
    rowKeys.clear();
    rowNames.clear();
    String title, right = a.ok ? "updated " + a.updated : String(""), empty;
    switch (listKind) {
        case ListKind::Support:
            title = "Support waiting";
            empty = "No chat is waiting for a reply";
            for (int i = 0; i < a.chatCount; i++) {
                const AdminStatus::Chat& c = a.chats[i];
                rows.push_back({c.name, minutesText(c.minutes) + (c.unread > 1 ? "  (" + String(c.unread) + ")" : String("")), c.text, AMBER, MUTED, true});
                rowKeys.push_back(c.thread);
                rowNames.push_back(c.name);
            }
            break;
        case ListKind::Live:
            title = "Live calls";
            empty = "No calls right now";
            for (int i = 0; i < a.liveCount; i++) {
                const AdminStatus::LiveCall& c = a.liveCalls[i];
                rows.push_back({c.number, clockText(c.seconds), c.sip + "  /  " + c.status, GREEN_HI, MUTED, false});
            }
            break;
        case ListKind::Recent:
            title = "Recent calls";
            if (a.ok) right = String(a.minutesToday) + " min today";
            empty = "No answered calls yet today";
            for (int i = 0; i < a.recentCount; i++) {
                const AdminStatus::RecentCall& c = a.recent[i];
                rows.push_back({c.number, c.time,
                                clockText(c.seconds) + "  " + c.cost + "  " + c.user + (c.country.length() ? "  " + c.country : String("")), MUTED, MUTED, false});
            }
            break;
        case ListKind::Visitors:
            title = "In the panel now";
            empty = "No customer has the panel open";
            for (int i = 0; i < a.visitorCount; i++) {
                const AdminStatus::Visitor& v = a.visitors[i];
                rows.push_back({v.user, minutesText(v.minutes), v.device, GREEN_HI, MUTED, false});
            }
            break;
        case ListKind::History:
            title = "Call history";
            right = "";
            empty = "No calls yet";
            for (const CallRecord& r : history) {
                String kind = r.type == 'o' ? "Outgoing" : r.type == 'i' ? "Incoming" : "Missed";
                rows.push_back({r.name.length() ? r.name : r.number, ago(r.when), kind + (r.name.length() ? "  /  " + r.number : String("")),
                                MUTED, r.type == 'm' ? RED_HI : MUTED, true});
                rowKeys.push_back(r.number);
                rowNames.push_back(r.name);
            }
            break;
        case ListKind::Templates:
            title = "Saved messages";
            right = "";
            empty = "No saved messages for customers";
            for (int i = 0; i < a.templateCount; i++) {
                rows.push_back({a.templates[i].title, "", "", MUTED, MUTED, true});
                rowKeys.push_back(a.templates[i].id);
                rowNames.push_back(a.templates[i].title);
            }
            break;
    }
    if (listKind != ListKind::History && listKind != ListKind::Templates && !a.ok) empty = a.error.length() ? a.error : String("Loading...");
    title += " (" + String((int)rows.size()) + ")";

    int gap = gapS(), bh = barH();
    int top = topH() + (big ? 38 : 28), bottom = H - bh - 2 * gap;
    int rowH = big ? 58 : 41;
    int per = max(1, (bottom - top) / rowH);
    int pages = max(1, ((int)rows.size() + per - 1) / per);
    if (listPage >= pages) listPage = pages - 1;

    String sig = String(listPage) + "|" + String(pages) + "|" + empty;
    for (const Row& r : rows) sig += "|" + r.title + "|" + r.right + "|" + r.detail;
    Screen target = listKind == ListKind::History ? Screen::History : listKind == ListKind::Templates ? Screen::Templates : Screen::AdminList;
    if (!full && screen == target && sig == lastSig) return;
    if (screen != target || pages != listPages) full = true;
    enter(target);
    lastSig = sig;
    listPages = pages;

    if (full) {
        lcd->fillScreen(BG);
        drawTop();
    } else {
        lcd->fillRect(0, topH(), W, bottom + gap - topH(), BG);
    }
    drawHeader(title, right);
    if (rows.empty()) text(fit(empty, fSmall(), W - 16), W / 2, top + (bottom - top) / 3, fSmall(), MUTED);
    for (int i = listPage * per, k = 0; i < (int)rows.size() && k < per; i++, k++) {
        const Row& r = rows[i];
        int y = top + k * rowH;
        int l1 = r.detail.length() ? y + (big ? 18 : 13) : y + rowH / 2, l2 = y + (big ? 41 : 30);
        lcd->setFont(fTiny());
        int rw = r.right.length() ? lcd->textWidth(r.right.c_str()) + 10 : 0;
        text(fit(r.title, fLabel(), W - 22 - rw), 10, l1, fLabel(), TEXT, lgfx::textdatum_t::middle_left);
        if (rw) text(r.right, W - 10, l1, fTiny(), r.rightColor, lgfx::textdatum_t::middle_right);
        if (r.detail.length()) text(fit(r.detail, fTiny(), W - (r.tap ? 34 : 20)), 10, l2, fTiny(), r.detailColor, lgfx::textdatum_t::middle_left);
        if (r.tap) text(">", W - 12, r.detail.length() ? l2 : l1, fLabel(), MUTED, lgfx::textdatum_t::middle_right);
        lcd->drawFastHLine(8, y + rowH - 1, W - 16, PANEL2);
        if (r.tap) add(0, y, W, rowH - 1, B_ROW + i, r.title, BG, BG, fTiny(), "", true);
    }
    if (pages > 1) {
        int y = H - bh - gap, bw = (W - 4 * gap) / 4;
        add(gap, y, W - 4 * gap - 2 * bw, bh, B_BACK, "Back", PANEL2, TEXT, fLabel());
        add(W - 2 * gap - 2 * bw, y, bw, bh, B_PREV, "<", PANEL, listPage > 0 ? TEXT : LINE, fMid());
        add(W - gap - bw, y, bw, bh, B_NEXT, ">", PANEL, listPage < pages - 1 ? TEXT : LINE, fMid());
        text(String(listPage + 1) + "/" + String(pages), W / 2, bottom + gap / 2 - (big ? 6 : 4), &fonts::Font0, MUTED);
    } else if (listKind == ListKind::History || listKind == ListKind::Templates) {
        bottomBar(B_BACK, "Back", -1, "");
    } else {
        bottomBar(B_BACK, "Back", B_REFRESH, "Refresh");
    }
    for (const Button& b : buttons) {
        if (full && !b.hidden) drawButton(b);
    }
}

void openList(ListKind kind) {
    listKind = kind;
    listPage = 0;
    if (kind != ListKind::History && kind != ListKind::Templates) status_refresh_now();
    showList(true);
}

// One support chat: the latest messages, newest at the bottom.
void showChat() {
    enter(Screen::Chat);
    lcd->fillScreen(BG);
    drawTop();
    AdminStatus a = status_get();
    drawHeader(conv.name.length() ? conv.name : chatThread, conv.phone);
    int gap = gapS(), bh = barH();
    int top = topH() + (big ? 38 : 28), bottom = H - bh - 2 * gap;
    bool canCall = conv.phone.length() > 0, canReply = a.canReply && conv.ok;
    int n = 1 + (canCall ? 1 : 0) + (canReply ? 1 : 0);
    int bw = (W - (n + 1) * gap) / n, x = gap, y = H - bh - gap;
    add(x, y, bw, bh, B_BACK, "Back", PANEL2, TEXT, fLabel());
    x += bw + gap;
    if (canCall) {
        add(x, y, bw, bh, B_CALLBACK, "Call", GREEN, TEXT, fLabel());
        x += bw + gap;
    }
    if (canReply) add(x, y, bw, bh, B_REPLY, "Reply", PANEL, CYAN, fLabel());
    for (const Button& b : buttons) drawButton(b);

    if (!conv.ok) {
        text(fit(conv.error.length() ? conv.error : String("Loading..."), fSmall(), W - 16), W / 2, (top + bottom) / 2, fSmall(), AMBER);
        return;
    }
    if (conv.count == 0) {
        text("No messages", W / 2, (top + bottom) / 2, fSmall(), MUTED);
        return;
    }
    const lgfx::IFont* f = big ? &fonts::FreeSans9pt7b : fTiny();
    const lgfx::IFont* meta = big ? fTiny() : &fonts::Font0;
    int lh = big ? 21 : 16, mh = big ? 18 : 12, maxW = W - (big ? 60 : 44);
    int yb = bottom;
    for (int i = conv.count - 1; i >= 0; i--) {
        const Conversation::Message& m = conv.messages[i];
        String who = (m.in ? (conv.name.length() ? conv.name : String("Customer")) : (m.author.length() ? m.author : String("Support"))) + "  " + m.time;
        std::vector<String> lines = wrap(m.text, f, maxW - 14, big ? 6 : 5);
        lcd->setFont(meta);
        int bw2 = lcd->textWidth(who.c_str());
        lcd->setFont(f);
        for (const String& l : lines) bw2 = max(bw2, (int)lcd->textWidth(l.c_str()));
        bw2 = min(maxW, bw2 + 14);
        int hh = mh + (int)lines.size() * lh + 8;
        if (yb - hh < top) break;
        yb -= hh;
        int bx = m.in ? 6 : W - 6 - bw2;
        lcd->fillRoundRect(bx, yb, bw2, hh - 4, 8, m.in ? PANEL : BUBBLE_OUT);
        text(fit(who, meta, bw2 - 12), bx + 7, yb + 4, meta, m.in ? MUTED : CYAN, lgfx::textdatum_t::top_left);
        for (size_t k = 0; k < lines.size(); k++) text(lines[k], bx + 7, yb + mh + 2 + (int)k * lh, f, TEXT, lgfx::textdatum_t::top_left);
    }
}

void loading(const String& what) {
    int gap = gapS(), bh = barH();
    int top = topH() + (big ? 38 : 28), bottom = H - bh - 2 * gap;
    lcd->fillRect(0, top, W, bottom - top, BG);
    text(what, W / 2, (top + bottom) / 2, fSmall(), MUTED);
}

void openChat(const String& thread, const String& name) {
    chatThread = thread;
    conv = Conversation();
    conv.name = name;
    enter(Screen::Chat);
    lcd->fillScreen(BG);
    drawTop();
    drawHeader(name, "");
    loading("Loading...");
    status_conversation(thread, conv);  // waits for the website (a second or two)
    if (conv.name.isEmpty()) conv.name = name;
    showChat();
}

void showConfirm() {
    enter(Screen::Confirm);
    lcd->fillScreen(BG);
    drawTop();
    drawHeader("Reply to " + (conv.name.length() ? conv.name : chatThread), "");
    int y = topH() + (big ? 70 : 52);
    text("Send this saved message?", W / 2, y, fSmall(), MUTED);
    y += big ? 40 : 30;
    for (const String& l : wrap("\"" + pickedTitle + "\"", fMid(), W - 24, 3)) {
        text(l, W / 2, y, fMid(), TEXT);
        y += big ? 36 : 26;
    }
    y += big ? 10 : 6;
    text(fit("It goes to their panel and Telegram", fTiny(), W - 16), W / 2, y, fTiny(), MUTED);
    if (confirmError.length()) {
        y += big ? 30 : 22;
        for (const String& l : wrap(confirmError, fTiny(), W - 20, 3)) {
            text(l, W / 2, y, fTiny(), AMBER);
            y += big ? 20 : 16;
        }
    }
    bottomBar(B_BACK, "Cancel", B_SEND, "Send", GREEN, TEXT);
    for (const Button& b : buttons) drawButton(b);
}

void sendReply() {
    for (const Button& b : buttons) {
        if (b.id == B_SEND) {
            Button s = b;
            s.label = "Sending...";
            s.font = fTiny();
            drawButton(s);
        }
    }
    String error;
    if (status_reply(chatThread, pickedId, error)) {
        confirmError = "";
        notice = "Sent: " + pickedTitle;
        noticeColor = GREEN_HI;
        noticeUntil = millis() + 6000;
        noticeSupport = false;
        String name = conv.name;
        status_conversation(chatThread, conv);
        if (conv.name.isEmpty()) conv.name = name;
        showChat();
        drawHeader("Sent:  " + pickedTitle, "");  // for a few seconds
        chatToastUntil = millis() + 3000;
    } else {
        confirmError = error.length() ? error : String("Not sent");
        showConfirm();
    }
}

// ---------------------------------------------------------------- call history

void pushHistory(char type, const String& num, const String& name) {
    if (num.isEmpty()) return;
    CallRecord r;
    r.type = type;
    r.number = num;
    r.name = name;
    time_t now = time(nullptr);
    r.when = now > 1700000000 ? (uint32_t)now : 0;
    history.insert(history.begin(), r);
    if (history.size() > 20) history.resize(20);
    settings_save_history(history);
}

bool dialNumber(const String& num) {
    if (!wifiUp) {
        endedMsg = "No Wi-Fi";
        endedUntil = millis() + 3000;
        return false;
    }
    if (!phone->dial(num.c_str())) {
        endedMsg = "Cannot call right now";
        endedUntil = millis() + 3000;
        return false;
    }
    pushHistory('o', num, "");
    return true;
}

// ---------------------------------------------------------------- alerts

void alert(const String& msg, uint32_t color, bool support) {
    notice = msg;
    noticeColor = color;
    noticeUntil = millis() + 15000;
    noticeSupport = support;
    if (phone->status().call == CallState::Idle) {
        audio_chime();
        lcd->setBrightness(200);
        dimmed = false;
        lastTouch = millis();
    }
    if (screen == Screen::Dialer) drawStrip();
}

// New support messages, payments and sign-ups chime and show on the dial pad.
void checkAlerts(const AdminStatus& a) {
    if (!a.ok) return;
    if (alertsPrimed) {
        if (a.supportLast.length() && a.supportLast != seenSupportLast) alert("New support message", AMBER, true);
        else if (a.lastPaid > seenLastPaid) alert("Top-up: " + a.lastPaidText, GREEN_HI, false);
        else if (seenPending >= 0 && a.pending > seenPending) alert("New sign-up waiting", VIOLET, false);
    }
    bool newSupport = alertsPrimed && a.supportLast.length() && a.supportLast != seenSupportLast;
    seenSupportLast = a.supportLast;
    seenLastPaid = a.lastPaid;
    seenPending = a.pending;
    alertsPrimed = true;
    if (newSupport && screen == Screen::Chat) {
        status_conversation(chatThread, conv);
        showChat();
    }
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
    if (id >= B_ROW && id < B_ROW + 100) {
        size_t i = (size_t)(id - B_ROW);
        if (i >= rowKeys.size()) return;
        if (screen == Screen::AdminList && listKind == ListKind::Support) {
            openChat(rowKeys[i], rowNames[i]);
        } else if (screen == Screen::History) {
            number = rowKeys[i];  // ready to call back: press Call
            endedMsg = "";
            showDialer();
        } else if (screen == Screen::Templates) {
            pickedId = rowKeys[i];
            pickedTitle = rowNames[i];
            confirmError = "";
            showConfirm();
        }
        return;
    }
    switch (id) {
        case B_CALL:
            if (number.isEmpty()) {
                // An empty number and Call: the last number dialled, ready to call again.
                for (const CallRecord& r : history) {
                    if (r.type == 'o') {
                        number = r.number;
                        break;
                    }
                }
                drawNumber();
                return;
            }
            if (!dialNumber(number)) drawNumber();
            break;
        case B_DEL:
            if (number.length()) number.remove(number.length() - 1);
            drawNumber();
            break;
        case B_MENU: showMenu(); break;
        case B_END: phone->hangup(); break;
        case B_DECLINE: declinedByUser = true; phone->hangup(); break;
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
        case B_ADMIN:
            status_refresh_now();
            if (screen == Screen::Dialer && notice.length() && noticeSupport && millis() < noticeUntil) openList(ListKind::Support);
            else showAdminHome(true);
            break;
        case B_T_VISITORS: openList(ListKind::Visitors); break;
        case B_T_LIVE: openList(ListKind::Live); break;
        case B_T_SUPPORT: openList(ListKind::Support); break;
        case B_T_RECENT: openList(ListKind::Recent); break;
        case B_HISTORY: missedNew = 0; openList(ListKind::History); break;
        case B_PREV: if (listPage > 0) { listPage--; showList(true); } break;
        case B_NEXT: if (listPage < listPages - 1) { listPage++; showList(true); } break;
        case B_REFRESH:
            status_refresh_now();
            if (screen == Screen::Chat) openChat(chatThread, conv.name);
            break;
        case B_CALLBACK: {
            String n;
            for (size_t i = 0; i < conv.phone.length(); i++) {
                char c = conv.phone[i];
                if ((c >= '0' && c <= '9') || (c == '+' && n.isEmpty())) n += c;
            }
            if (n.length() && !dialNumber(n)) showChat();
            break;
        }
        case B_REPLY: openList(ListKind::Templates); break;
        case B_SEND: sendReply(); break;
        case B_BACK:
            if (st.call != CallState::Idle) showForCall(st);
            else if (screen == Screen::AdminList) showAdminHome(true);
            else if (screen == Screen::Chat) openList(ListKind::Support);
            else if (screen == Screen::Templates) showChat();
            else if (screen == Screen::Confirm) openList(ListKind::Templates);
            else showDialer();
            break;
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
                if (!b->hidden) drawButton(*b, true);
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
            if (b.id == id && !b.hidden) drawButton(b);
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
    settings_load_history(history);
    missedNew = 0;
    notice = "";
    noticeUntil = 0;
    noticeSupport = false;
    alertsPrimed = false;  // the first numbers after start never chime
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
            // Call history: an incoming call is "missed" unless it is answered.
            if (st.call == CallState::Incoming) {
                incomingPending = true;
                declinedByUser = false;
                incomingRec.type = 'm';
                incomingRec.number = st.number.c_str();
                incomingRec.name = st.name.c_str();
            } else if (st.call == CallState::Active && incomingPending) {
                incomingRec.type = 'i';
            }
            if (st.call == CallState::Idle && incomingPending) {
                incomingPending = false;
                pushHistory(incomingRec.type, incomingRec.number, incomingRec.name);
                if (incomingRec.type == 'm' && !declinedByUser) missedNew++;
            }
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
    uint32_t adminVersion = status_version();
    if (adminVersion != lastAdmin) {
        lastAdmin = adminVersion;
        checkAlerts(status_get());
        if (screen == Screen::Dialer) drawStrip();
        else if (screen == Screen::AdminHome) showAdminHome(false);
        else if (screen == Screen::AdminList) showList(false);
    }
    if (notice.length() && now > noticeUntil) {
        notice = "";
        if (screen == Screen::Dialer) drawStrip();
    }
    if (chatToastUntil && now > chatToastUntil) {
        chatToastUntil = 0;
        if (screen == Screen::Chat) drawHeader(conv.name.length() ? conv.name : chatThread, conv.phone);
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

#ifdef UC_HOST_PREVIEW
bool ui_preview_find(const char* label, int* x, int* y) {
    for (const Button& b : buttons) {
        if (b.label == label || b.label.startsWith(label) || (b.sub.length() && strstr(b.sub.c_str(), label))) {
            *x = b.x + b.w / 2;
            *y = b.y + b.h / 2;
            return true;
        }
    }
    return false;
}
#endif
