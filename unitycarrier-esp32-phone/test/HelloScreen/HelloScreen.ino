// "HELLO" on the desk phone's screen (2.4" ILI9341, pins as in the wiring diagram, RESET on 3V3 or GPIO 7).
// The board's RGB light blinks green while it runs, so you can tell a dead screen from a stopped board.
#include "display_setup.h"

LGFX lcd;

void setup() {
    pinMode(7, OUTPUT);  // RESET, if it is wired to GPIO 7 instead of 3V3
    digitalWrite(7, LOW);
    delay(20);
    digitalWrite(7, HIGH);
    delay(120);
    lcd.init();
    lcd.setRotation(0);
    lcd.setBrightness(255);
}

void loop() {
    static const uint32_t bg[] = {0x0F172A, 0x7F1D1D, 0x14532D, 0x1E3A8A};
    static int k = 0;
    int w = lcd.width(), h = lcd.height();
    lcd.fillScreen(bg[k]);
    lcd.setTextDatum(lgfx::textdatum_t::middle_center);
    lcd.setFont(&fonts::FreeSansBold24pt7b);
    lcd.setTextColor(0xFFFFFF);
    lcd.drawString("HELLO", w / 2, h / 2 - 20);
    lcd.setFont(&fonts::FreeSans12pt7b);
    lcd.setTextColor(0x22D3EE);
    lcd.drawString("Unity Carrier", w / 2, h / 2 + 30);
    k = (k + 1) % 4;
    for (int i = 0; i < 4; i++) {  // RGB light: green blink = the program runs
        rgbLedWrite(48, 0, i % 2 ? 0 : 40, 0);
        rgbLedWrite(38, 0, i % 2 ? 0 : 40, 0);
        delay(250);
    }
}
