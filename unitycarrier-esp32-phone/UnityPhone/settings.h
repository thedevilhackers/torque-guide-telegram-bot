// Settings kept in the ESP32's flash (NVS), and the setup page that fills them in.
#pragma once
#include <Arduino.h>
#include <vector>

struct PhoneSettings {
    String wifiSsid, wifiPass;
    String sipServer, sipUser, sipPass, sipName;
    uint16_t sipPort = 5060;
    String statusUrl;          // optional: the admin panel's 📟 desk phone status link
    int volume = 6;            // 0..10
    int micGain = 5;           // 1..10
    bool echoReduction = true;
    uint16_t touchCal[8] = {0};
    bool touchCalOk = false;

    bool ready() const { return wifiSsid.length() > 0 && sipServer.length() > 0 && sipUser.length() > 0; }
};

// The phone's own call history (newest first, at most 20).
struct CallRecord {
    char type = 'o';           // o = outgoing, i = incoming answered, m = missed or declined
    String number, name;
    uint32_t when = 0;         // Unix time, 0 when the clock was not set yet
};
void settings_load_history(std::vector<CallRecord>& out);
void settings_save_history(const std::vector<CallRecord>& list);

void settings_load(PhoneSettings& s);
void settings_save(const PhoneSettings& s);
void settings_save_audio(const PhoneSettings& s);
void settings_save_touch(const uint16_t cal[8]);
void settings_forget_touch();

// Starts the phone's own Wi-Fi network with the setup page and never returns: saving restarts the phone.
// show() is called once with the network name, its password and the page address, for the screen.
void setup_portal(PhoneSettings& s, void (*show)(const String& ap, const String& password, const String& url));
