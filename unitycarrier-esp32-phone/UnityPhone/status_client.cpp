#include "status_client.h"
#include "root_certs.h"

#include <HTTPClient.h>
#include <NetworkClientSecure.h>
#include <WiFi.h>
#include <mutex>

namespace {

String g_url;
AdminStatus g_status;
std::mutex g_lock;
volatile bool g_now = false;

// Reads the gateway's simple "key=value" lines (see device.php).
void parse(const String& body, AdminStatus& s) {
    int start = 0;
    s.visitorCount = 0;
    while (start < (int)body.length()) {
        int end = body.indexOf('\n', start);
        if (end < 0) end = body.length();
        String line = body.substring(start, end);
        start = end + 1;
        line.trim();
        int eq = line.indexOf('=');
        if (eq <= 0) continue;
        String key = line.substring(0, eq), value = line.substring(eq + 1);
        if (key == "online") s.online = value.toInt();
        else if (key == "admins") s.admins = value.toInt();
        else if (key == "today") s.today = value.toInt();
        else if (key == "live") s.live = value.toInt();
        else if (key == "calls_today") s.callsToday = value.toInt();
        else if (key == "minutes_today") s.minutesToday = value.toInt();
        else if (key == "support") s.support = value.toInt();
        else if (key == "updated") s.updated = value;
        else if (key == "c" && s.visitorCount < 8) {
            int a = value.indexOf('|'), b = value.indexOf('|', a + 1);
            AdminStatus::Visitor& v = s.visitors[s.visitorCount++];
            v.user = a < 0 ? value : value.substring(0, a);
            v.device = a < 0 ? "" : value.substring(a + 1, b < 0 ? value.length() : b);
            v.device.replace("\xC2\xB7", "/");  // the screen fonts have no middle dot
            v.device.replace(" / ", "/");
            v.minutes = b < 0 ? 0 : value.substring(b + 1).toInt();
        }
    }
}

void fetch() {
    AdminStatus next;
    next.configured = true;
    if (WiFi.status() != WL_CONNECTED) {
        next.error = "No Wi-Fi";
    } else {
        NetworkClientSecure client;
        client.setCACert(kRootCerts);
        HTTPClient http;
        http.setTimeout(8000);
        http.setUserAgent("UnityPhone/1.0");
        if (!http.begin(client, g_url)) {
            next.error = "Bad status link";
        } else {
            int code = http.GET();
            if (code == 200) {
                parse(http.getString(), next);
                next.ok = true;
            } else if (code == 401 || code == 403) {
                next.error = "Status link refused: make a new one in the admin panel";
            } else if (code < 0) {
                next.error = "Cannot reach the website";
            } else {
                next.error = "Website answered " + String(code);
            }
            http.end();
        }
    }
    std::lock_guard<std::mutex> lock(g_lock);
    next.version = g_status.version + 1;
    g_status = next;
}

void statusTask(void*) {
    uint32_t last = 0;
    for (;;) {
        if (g_now || last == 0 || millis() - last > 20000) {
            g_now = false;
            fetch();
            last = millis();
            if (last == 0) last = 1;
        }
        vTaskDelay(pdMS_TO_TICKS(250));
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

void status_refresh_now() {
    g_now = true;
}
