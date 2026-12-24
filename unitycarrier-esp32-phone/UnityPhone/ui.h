// The touch screen: dial pad, call screens, menu and the live admin status screen.
#pragma once
#include "display_setup.h"
#include "settings.h"

class SipPhone;

void ui_init(LGFX* lcd);              // right after the screen starts: the start-up, setup and calibration screens use it
void ui_begin(LGFX* lcd, SipPhone* phone, PhoneSettings* settings);
void ui_loop();                       // call often from loop()
void ui_message(const String& title, const String& line1, const String& line2 = "");
void ui_setup_screen(const String& ap, const String& password, const String& url);
void ui_calibrate(PhoneSettings& settings);
bool ui_setup_requested();            // the menu's "Setup page" was pressed
void ui_set_wifi(bool connected, int rssi);
