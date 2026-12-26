#include "status_client.h"
#include "root_certs.h"

#include <HTTPClient.h>
#include <NetworkClientSecure.h>
#include <WiFi.h>
#include <atomic>
#include <mutex>

namespace {

String g_url;
AdminStatus g_status;
std::mutex g_lock;          // g_status
std::mutex g_http;          // one HTTPS request at a time (memory)
std::atomic<uint32_t> g_version{0};
volatile bool g_now = false;
volatile bool g_fast = false;

// Splits "a|b|c" into at most n parts.
int split(const String& value, String* parts, int n) {
    int count = 0, start = 0;
    while (count < n - 1) {
        int bar = value.indexOf('|', start);
        if (bar < 0) break;
        parts[count++] = value.substring(start, bar);
        start = bar + 1;
    }
    parts[count++] = value.substring(start);
    return count;
}

// The screen fonts are plain ASCII: a few UTF-8 punctuation marks become ASCII, other characters (accents, emoji)
// are left out.
String plain(const String& s) {
    String out;
    size_t n = s.length();
    for (size_t i = 0; i < n; i++) {
        unsigned char c = (unsigned char)s[i];
        if (c < 0x80) {
            out += (char)c;
            continue;
        }
        if (c == 0xE2 && i + 2 < n && (unsigned char)s[i + 1] == 0x80) {
            unsigned char d = (unsigned char)s[i + 2];
            if (d == 0x98 || d == 0x99) out += '\'';
            else if (d == 0x9C || d == 0x9D) out += '"';
            else if (d == 0x93 || d == 0x94) out += '-';
            else if (d == 0xA6) out += "...";
            i += 2;
            continue;
        }
        if (c == 0xC2 && i + 1 < n && (unsigned char)s[i + 1] == 0xB7) {  // middle dot
            out += '/';
            i++;
            continue;
        }
        i += c >= 0xF0 ? 3 : c >= 0xE0 ? 2 : c >= 0xC0 ? 1 : 0;
    }
    out.trim();
    return out;
}

String ascii(const String& s) {
    String t = plain(s);
    t.replace(" / ", "/");
    return t;
}

// Reads the gateway's "key=value" lines (see device.php).
void parse(const String& body, AdminStatus& s) {
    int start = 0;
    while (start < (int)body.length()) {
        int end = body.indexOf('\n', start);
        if (end < 0) end = body.length();
        String line = body.substring(start, end);
        start = end + 1;
        line.trim();
        int eq = line.indexOf('=');
        if (eq <= 0) continue;
        String key = line.substring(0, eq), value = plain(line.substring(eq + 1));
        String p[6];
        if (key == "online") s.online = value.toInt();
        else if (key == "admins") s.admins = value.toInt();
        else if (key == "today") s.today = value.toInt();
        else if (key == "live") s.live = value.toInt();
        else if (key == "calls_today") s.callsToday = value.toInt();
        else if (key == "minutes_today") s.minutesToday = value.toInt();
        else if (key == "support") s.support = value.toInt();
        else if (key == "updated") s.updated = value;
        else if (key == "revenue_today") s.revenueToday = value;
        else if (key == "profit_today") s.profitToday = value;
        else if (key == "topups_today") s.topupsToday = value.toInt();
        else if (key == "topups_amount") s.topupsAmount = value;
        else if (key == "pending") s.pending = value.length() ? value.toInt() : -1;
        else if (key == "low") s.low = value.length() ? value.toInt() : -1;
        else if (key == "last_paid") s.lastPaid = (uint32_t)value.toInt();
        else if (key == "last_paid_text") s.lastPaidText = value;
        else if (key == "support_last") s.supportLast = value;
        else if (key == "reply") s.canReply = value == "1";
        else if (key == "c" && s.visitorCount < 8) {
            split(value, p, 3);
            AdminStatus::Visitor& v = s.visitors[s.visitorCount++];
            v.user = p[0];
            v.device = ascii(p[1]);
            v.minutes = p[2].toInt();
        } else if (key == "s" && s.chatCount < 6) {
            split(value, p, 5);
            AdminStatus::Chat& c = s.chats[s.chatCount++];
            c.thread = p[0];
            c.name = p[1];
            c.minutes = p[2].toInt();
            c.unread = p[3].toInt();
            c.text = p[4];
        } else if (key == "l" && s.liveCount < 8) {
            split(value, p, 4);
            AdminStatus::LiveCall& c = s.liveCalls[s.liveCount++];
            c.sip = p[0];
            c.number = p[1];
            c.seconds = p[2].toInt();
            c.status = p[3];
        } else if (key == "r" && s.recentCount < 8) {
            split(value, p, 6);
            AdminStatus::RecentCall& c = s.recent[s.recentCount++];
            c.time = p[0];
            c.user = p[1];
            c.number = p[2];
            c.seconds = p[3].toInt();
            c.cost = p[4];
            c.country = p[5];
        } else if (key == "t" && s.templateCount < 8) {
            split(value, p, 2);
            s.templates[s.templateCount].id = p[0];
            s.templates[s.templateCount].title = p[1];
            s.templateCount++;
        }
    }
}

String friendlyError(int code) {
    if (code == 401 || code == 403) return "Status link refused: make a new one in the admin panel";
    if (code < 0) return "Cannot reach the website";
    return "Website answered " + String(code);
}

// GET (body empty) or POST a form; returns the HTTP code, or a negative number when the request failed.
int request(const String& url, const String& form, String& body) {
    std::lock_guard<std::mutex> lock(g_http);
    if (WiFi.status() != WL_CONNECTED) return -1;
    NetworkClientSecure client;
    client.setCACert(kRootCerts);
    HTTPClient http;
    http.setTimeout(8000);
    http.setUserAgent("UnityPhone/1.1");
    if (!http.begin(client, url)) return -2;
    int code;
    if (form.length()) {
        http.addHeader("Content-Type", "application/x-www-form-urlencoded");
        code = http.POST(form);
    } else {
        code = http.GET();
    }
    if (code > 0) body = http.getString();
    http.end();
    return code;
}

String urlencode(const String& s) {
    String out;
    const char* hex = "0123456789ABCDEF";
    for (size_t i = 0; i < s.length(); i++) {
        char c = s[i];
        if (isalnum((unsigned char)c) || c == '-' || c == '_' || c == '.') {
            out += c;
        } else {
            out += '%';
            out += hex[(c >> 4) & 15];
            out += hex[c & 15];
        }
    }
    return out;
}

void fetch() {
    AdminStatus next;
    next.configured = true;
    String body;
    int code = request(g_url, "", body);
    if (code == 200) {
        parse(body, next);
        next.ok = true;
    } else {
        next.error = code == -1 ? "No Wi-Fi" : code == -2 ? "Bad status link" : friendlyError(code);
    }
    std::lock_guard<std::mutex> lock(g_lock);
    next.version = g_status.version + 1;
    g_status = next;
    g_version.store(next.version);
}

void statusTask(void*) {
    uint32_t last = 0;
    for (;;) {
        uint32_t every = g_fast ? 5000 : 20000;
        if (g_now || last == 0 || millis() - last > every) {
            g_now = false;
            fetch();
            last = millis();
            if (last == 0) last = 1;
        }
        vTaskDelay(pdMS_TO_TICKS(200));
    }
}

}  // namespace

void status_begin(const String& url) {
    g_url = url;
    {
        std::lock_guard<std::mutex> lock(g_lock);
        g_status.configured = url.length() > 0;
    }
    if (url.length() == 0) return;
    xTaskCreatePinnedToCore(statusTask, "status", 12288, nullptr, 1, nullptr, 0);
}

AdminStatus status_get() {
    std::lock_guard<std::mutex> lock(g_lock);
    return g_status;
}

uint32_t status_version() {
    return g_version.load();
}

void status_refresh_now() {
    g_now = true;
}

void status_set_fast(bool fast) {
    if (fast && !g_fast) g_now = true;
    g_fast = fast;
}

bool status_conversation(const String& thread, Conversation& out) {
    out = Conversation();
    String body;
    int code = request(g_url + "&thread=" + urlencode(thread), "", body);
    if (code != 200) {
        out.error = code == 404 ? "This chat is gone" : friendlyError(code);
        return false;
    }
    int start = 0;
    while (start < (int)body.length()) {
        int end = body.indexOf('\n', start);
        if (end < 0) end = body.length();
        String line = body.substring(start, end);
        start = end + 1;
        int eq = line.indexOf('=');
        if (eq <= 0) continue;
        String key = line.substring(0, eq), value = line.substring(eq + 1);
        if (key != "thread") value = plain(value);
        if (key == "thread") out.thread = value;
        else if (key == "name") out.name = value;
        else if (key == "phone") out.phone = value;
        else if (key == "m" && out.count < 8) {
            String p[4];
            split(value, p, 4);
            Conversation::Message& m = out.messages[out.count++];
            m.in = p[0] == "in";
            m.time = p[1];
            m.author = p[2];
            m.text = p[3];
        }
    }
    out.ok = true;
    return true;
}

bool status_reply(const String& thread, const String& templateId, String& error) {
    String body;
    int code = request(g_url, "action=reply&thread=" + urlencode(thread) + "&template=" + urlencode(templateId), body);
    if (code == 200) {
        status_refresh_now();
        return true;
    }
    int at = body.indexOf("message=");
    error = at >= 0 ? body.substring(at + 8) : friendlyError(code);
    error.trim();
    return false;
}
