#include "settings.h"
#include "config.h"

#include <DNSServer.h>
#include <Preferences.h>
#include <Update.h>
#include <WebServer.h>
#include <WiFi.h>

namespace {

const char* kNs = "unityphone";

String esc(const String& s) {
    String out;
    out.reserve(s.length() + 8);
    for (size_t i = 0; i < s.length(); i++) {
        char c = s[i];
        if (c == '&') out += "&amp;";
        else if (c == '<') out += "&lt;";
        else if (c == '>') out += "&gt;";
        else if (c == '"') out += "&quot;";
        else if (c == '\'') out += "&#39;";
        else out += c;
    }
    return out;
}

const char* kStyle =
    "<style>body{margin:0;background:#050a14;color:#e2e8f0;font:16px/1.5 system-ui,sans-serif}"
    "main{max-width:480px;margin:0 auto;padding:20px 16px 40px}h1{font-size:22px;margin:0 0 4px}"
    "p.m{color:#94a3b8;margin:0 0 18px;font-size:14px}fieldset{border:1px solid #1e293b;border-radius:14px;margin:0 0 16px;padding:14px}"
    "legend{padding:0 6px;color:#22d3ee;font-weight:600}label{display:block;margin:10px 0 4px;font-size:14px;color:#cbd5e1}"
    "input{width:100%;box-sizing:border-box;padding:11px 12px;border-radius:10px;border:1px solid #334155;background:#0f172a;color:#f8fafc;font:inherit}"
    "small{color:#94a3b8}button{width:100%;padding:14px;border:0;border-radius:12px;background:linear-gradient(90deg,#22d3ee,#a78bfa);"
    "color:#04111d;font:600 17px system-ui;margin-top:6px}</style>";

}  // namespace

void settings_load(PhoneSettings& s) {
    Preferences p;
    p.begin(kNs, true);
    s.wifiSsid = p.getString("wssid", "");
    s.wifiPass = p.getString("wpass", "");
    s.sipServer = p.getString("server", DEFAULT_SIP_SERVER);
    s.sipPort = p.getUShort("port", DEFAULT_SIP_PORT);
    s.sipUser = p.getString("user", "");
    s.sipPass = p.getString("pass", "");
    s.sipName = p.getString("name", "");
    s.statusUrl = p.getString("status", DEFAULT_STATUS_URL);
    s.volume = p.getInt("vol", 6);
    s.micGain = p.getInt("mic", 5);
    s.echoReduction = p.getBool("echo", true);
    s.touchCalOk = p.getBytes("touch", s.touchCal, sizeof(s.touchCal)) == sizeof(s.touchCal);
    p.end();
}

void settings_save(const PhoneSettings& s) {
    Preferences p;
    p.begin(kNs, false);
    p.putString("wssid", s.wifiSsid);
    p.putString("wpass", s.wifiPass);
    p.putString("server", s.sipServer);
    p.putUShort("port", s.sipPort);
    p.putString("user", s.sipUser);
    p.putString("pass", s.sipPass);
    p.putString("name", s.sipName);
    p.putString("status", s.statusUrl);
    p.end();
    settings_save_audio(s);
}

void settings_save_audio(const PhoneSettings& s) {
    Preferences p;
    p.begin(kNs, false);
    p.putInt("vol", s.volume);
    p.putInt("mic", s.micGain);
    p.putBool("echo", s.echoReduction);
    p.end();
}

void settings_load_history(std::vector<CallRecord>& out) {
    out.clear();
    Preferences p;
    p.begin(kNs, true);
    String all = p.getString("hist", "");
    p.end();
    int start = 0;
    while (start < (int)all.length() && out.size() < 20) {
        int end = all.indexOf('\n', start);
        if (end < 0) end = all.length();
        String line = all.substring(start, end);
        start = end + 1;
        int a = line.indexOf('|'), b = line.indexOf('|', a + 1), c = line.indexOf('|', b + 1);
        if (a != 1 || b < 0 || c < 0) continue;
        CallRecord r;
        r.type = line[0];
        r.number = line.substring(a + 1, b);
        r.name = line.substring(b + 1, c);
        r.when = (uint32_t)line.substring(c + 1).toInt();
        out.push_back(r);
    }
}

void settings_save_history(const std::vector<CallRecord>& list) {
    String all;
    for (size_t i = 0; i < list.size() && i < 20; i++) {
        String name = list[i].name;
        name.replace("|", " ");
        name.replace("\n", " ");
        all += String(list[i].type) + "|" + list[i].number + "|" + name + "|" + String((unsigned long)list[i].when) + "\n";
    }
    Preferences p;
    p.begin(kNs, false);
    p.putString("hist", all);
    p.end();
}

void settings_save_touch(const uint16_t cal[8]) {
    Preferences p;
    p.begin(kNs, false);
    p.putBytes("touch", cal, sizeof(uint16_t) * 8);
    p.end();
}

void settings_forget_touch() {
    Preferences p;
    p.begin(kNs, false);
    p.remove("touch");
    p.end();
}

void setup_portal(PhoneSettings& s, void (*show)(const String& ap, const String& password, const String& url)) {
    uint8_t mac[6];
    WiFi.macAddress(mac);
    char name[32];
    snprintf(name, sizeof(name), "UnityPhone-%02X%02X", mac[4], mac[5]);
    char pass[12];
    snprintf(pass, sizeof(pass), "%08lu", (unsigned long)(esp_random() % 100000000UL));

    WiFi.mode(WIFI_AP_STA);
    WiFi.softAP(name, pass);
    IPAddress ip = WiFi.softAPIP();
    String url = "http://" + ip.toString() + "/";
    show(name, pass, url);

    // Nearby networks, to pick from on the page.
    String options;
    int found = WiFi.scanNetworks();
    for (int i = 0; i < found && i < 20; i++) options += "<option value=\"" + esc(WiFi.SSID(i)) + "\">";

    DNSServer dns;
    dns.start(53, "*", ip);  // any address opens the page (captive portal)
    WebServer web(80);

    auto page = [&]() {
        String h = "<!doctype html><html><head><meta charset=utf-8><meta name=viewport content=\"width=device-width,initial-scale=1\">"
                   "<title>" PHONE_NAME " setup</title>";
        h += kStyle;
        h += "</head><body><main><h1>" PHONE_NAME "</h1><p class=m>Fill this in once. The phone saves it, restarts and connects.</p>"
             "<form method=post action=/save>"
             "<fieldset><legend>Wi-Fi</legend><label>Network name</label><input name=ssid list=nets required value=\"" + esc(s.wifiSsid) +
             "\"><datalist id=nets>" + options + "</datalist><label>Password</label><input name=wpass type=password placeholder=\"" +
             String(s.wifiPass.length() ? "Leave empty to keep the saved one" : "") + "\"></fieldset>"
             "<fieldset><legend>SIP line</legend><small>From your customer panel: ☎️ SIP lines.</small>"
             "<label>Server</label><input name=server required value=\"" + esc(s.sipServer) + "\">"
             "<label>Port</label><input name=port inputmode=numeric value=\"" + String(s.sipPort) + "\">"
             "<label>SIP username</label><input name=user required autocomplete=off value=\"" + esc(s.sipUser) + "\">"
             "<label>SIP password</label><input name=pass type=password placeholder=\"" +
             String(s.sipPass.length() ? "Leave empty to keep the saved one" : "") + "\">"
             "<label>Name on calls (optional)</label><input name=name value=\"" + esc(s.sipName) + "\"></fieldset>"
             "<fieldset><legend>Admin screen (optional)</legend><small>Admins only: the link from the admin panel, "
             "🔐 Security → 📟 Desk phone status. It shows who is in the panel and the calls running.</small>"
             "<label>Status link</label><input name=status type=url placeholder=\"https://…\" value=\"" + esc(s.statusUrl) + "\"></fieldset>"
             "<button>Save and restart</button></form>"
             "<form method=post action=/update enctype=multipart/form-data style=\"margin-top:22px\"><fieldset><legend>Firmware update</legend>"
             "<small>A new UnityPhone.ino.bin from Arduino IDE (Sketch → Export Compiled Binary). Works when the phone was "
             "first installed over USB with an OTA partition scheme: \"16M Flash (3MB APP/9.9MB FATFS)\" on 16 MB boards, "
             "\"Minimal SPIFFS (1.9MB APP with OTA)\" on others.</small><label>File</label><input type=file name=fw accept=.bin required>"
             "<button>Update firmware</button></fieldset></form></main></body></html>";
        web.send(200, "text/html; charset=utf-8", h);
    };
    web.on("/", HTTP_GET, page);
    web.on("/save", HTTP_POST, [&]() {
        String ssid = web.arg("ssid"), server = web.arg("server"), user = web.arg("user");
        ssid.trim();
        server.trim();
        user.trim();
        if (ssid.isEmpty() || server.isEmpty() || user.isEmpty()) {
            web.send(400, "text/plain; charset=utf-8", "Wi-Fi network, server and SIP username are needed. Go back and fill them in.");
            return;
        }
        s.wifiSsid = ssid;
        if (web.arg("wpass").length()) s.wifiPass = web.arg("wpass");
        s.sipServer = server;
        long port = web.arg("port").toInt();
        s.sipPort = (uint16_t)(port > 0 && port < 65536 ? port : 5060);
        s.sipUser = user;
        if (web.arg("pass").length()) s.sipPass = web.arg("pass");
        s.sipName = web.arg("name");
        s.sipName.trim();
        s.statusUrl = web.arg("status");
        s.statusUrl.trim();
        if (s.statusUrl.length() && !s.statusUrl.startsWith("https://")) s.statusUrl = "";  // only over HTTPS
        settings_save(s);
        web.send(200, "text/html; charset=utf-8",
                 String("<!doctype html><meta charset=utf-8><meta name=viewport content=\"width=device-width\">") + kStyle +
                     "<main><h1>Saved ✓</h1><p class=m>The phone restarts now and connects to " + esc(s.wifiSsid) +
                     ". You can close this page and go back to your own Wi-Fi.</p></main>");
        delay(1500);
        ESP.restart();
    });
    // Firmware update: the new app is written to the other app slot, then the phone restarts into it.
    web.on("/update", HTTP_POST, [&]() {
        bool ok = !Update.hasError();
        web.send(ok ? 200 : 500, "text/html; charset=utf-8",
                 String("<!doctype html><meta charset=utf-8><meta name=viewport content=\"width=device-width\">") + kStyle +
                     (ok ? "<main><h1>Updated ✓</h1><p class=m>The phone restarts with the new firmware.</p></main>"
                         : "<main><h1>Update failed</h1><p class=m>" + esc(Update.errorString()) +
                               ". Install once over USB with the partition scheme \"16M Flash (3MB APP/9.9MB FATFS)\" "
                               "(16 MB boards), then try again.</p></main>"));
        if (ok) {
            delay(1500);
            ESP.restart();
        }
    }, [&]() {
        HTTPUpload& up = web.upload();
        if (up.status == UPLOAD_FILE_START) {
            Update.begin(UPDATE_SIZE_UNKNOWN);
        } else if (up.status == UPLOAD_FILE_WRITE) {
            if (Update.isRunning()) Update.write(up.buf, up.currentSize);
        } else if (up.status == UPLOAD_FILE_END) {
            if (Update.isRunning()) Update.end(true);
        } else if (up.status == UPLOAD_FILE_ABORTED) {
            Update.abort();
        }
    });
    web.onNotFound([&]() {
        web.sendHeader("Location", url, true);
        web.send(302, "text/plain", "");
    });
    web.begin();
    for (;;) {
        dns.processNextRequest();
        web.handleClient();
        delay(2);
    }
}
