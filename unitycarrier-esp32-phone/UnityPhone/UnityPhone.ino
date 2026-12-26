// Unity Carrier desk phone for ESP32-S3: a SIP phone with a touch screen, microphone and speaker that registers
// with your MagnusBilling SIP line, plus optional admin screens (customers in the panel, live and recent calls,
// money today, support chats with call-back and saved-message replies) and its own call history.
//
// Arduino IDE, for an ESP32-S3 N16R8 board (16 MB flash, 8 MB PSRAM): board "ESP32S3 Dev Module",
// Flash Size "16MB (128Mb)", PSRAM "OPI PSRAM", Partition Scheme "16M Flash (3MB APP/9.9MB FATFS)",
// USB CDC On Boot "Enabled", library "LovyanGFX". Other boards: see the README.
// Pins and parts: config.h. Everything else is set on the phone's setup page.
#include "audio.h"
#include "config.h"
#include "display_setup.h"
#include "settings.h"
#include "status_client.h"
#include "ui.h"
#include "src/core/sip_phone.h"

#include <WiFi.h>

SET_LOOP_TASK_STACK_SIZE(16 * 1024);  // the admin screens make HTTPS requests from loop()

LGFX lcd;
SipPhone phone;
PhoneSettings settings;
volatile bool needRegister = false;

static SipConfig sipConfig() {
    SipConfig c;
    c.server = settings.sipServer.c_str();
    c.port = settings.sipPort;
    c.user = settings.sipUser.c_str();
    c.password = settings.sipPass.c_str();
    c.displayName = settings.sipName.c_str();
    c.userAgent = "UnityPhone/1.1 (ESP32-S3)";
    return c;
}

// SIP runs on its own task on core 0 (next to Wi-Fi), so drawing on the screen never delays it.
static void sipTask(void*) {
    for (;;) {
        phone.poll();
        vTaskDelay(pdMS_TO_TICKS(2));
    }
}

static void onWifi(WiFiEvent_t event, WiFiEventInfo_t) {
    if (event == ARDUINO_EVENT_WIFI_STA_GOT_IP) needRegister = true;  // new address: register again
}

void setup() {
    Serial.begin(115200);
    settings_load(settings);

    lcd.init();
    lcd.setRotation(TFT_ROTATION);
    lcd.setBrightness(200);
    ui_init(&lcd);
#if UC_TOUCH_NEEDS_CALIBRATION
    if (settings.touchCalOk) lcd.setTouchCalibrate(settings.touchCal);
    else ui_calibrate(settings);
#endif
    ui_message(PHONE_NAME, "Starting...");

    if (!settings.ready()) setup_portal(settings, ui_setup_screen);  // first start: never returns, saving restarts

    audio_set_volume(settings.volume);
    audio_set_mic_gain(settings.micGain);
    audio_set_echo_reduction(settings.echoReduction);
    if (!audio_begin(&phone)) {
        ui_message("Audio problem", "Check the mic and speaker", "pins in config.h");
        delay(4000);
    }

    WiFi.mode(WIFI_STA);
    WiFi.setSleep(false);  // Wi-Fi power saving delays voice packets
    WiFi.setAutoReconnect(true);
    WiFi.onEvent(onWifi);
    WiFi.begin(settings.wifiSsid.c_str(), settings.wifiPass.c_str());
    configTime(0, 0, "pool.ntp.org", "time.google.com");  // the clock, for "5m ago" in the call history
    ui_message(PHONE_NAME, "Connecting to Wi-Fi", settings.wifiSsid);
    for (int i = 0; i < 100 && WiFi.status() != WL_CONNECTED; i++) delay(200);
    if (WiFi.status() != WL_CONNECTED) {
        ui_message("No Wi-Fi yet", "Still trying " + settings.wifiSsid, "Menu > Wi-Fi & SIP setup to change it");
        delay(3000);
    }

    xTaskCreatePinnedToCore(sipTask, "sip", 12288, nullptr, 18, nullptr, 0);
    status_begin(settings.statusUrl);
    ui_begin(&lcd, &phone, &settings);
}

void loop() {
    static uint32_t lastRssi = 0;
    if (millis() - lastRssi > 2000) {
        bool up = WiFi.status() == WL_CONNECTED;
        ui_set_wifi(up, up ? WiFi.RSSI() : -100);
        lastRssi = millis();
    }
    if (needRegister) {
        needRegister = false;
        phone.begin(sipConfig());
    }
    ui_loop();
    if (ui_setup_requested()) {
        phone.end();
        setup_portal(settings, ui_setup_screen);  // restarts the phone when saved
    }
    delay(8);
}
