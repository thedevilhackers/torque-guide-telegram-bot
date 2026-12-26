// Touch chip test: the XPT2046 on the screen board shares SCK (GPIO 12), SDI (GPIO 11) and SDO (GPIO 13) with the
// screen and has its own T_CS (GPIO 15). If it answers, those wires reach the screen board and work; a blank screen
// is then down to the screen's own CS (10), DC (9), SDI/SCK solder joints, or the screen itself.
// Report on both USB-C ports at 115200, twice a second. RGB light: green = touch chip answers, red = no answer.
#include <SPI.h>
const int SCK_ = 12, MOSI_ = 11, MISO_ = 13, T_CS = 15, LCD_CS = 10;
SPIClass spi(FSPI);

void out(const String& s) { Serial.print(s); Serial0.print(s); }
void rgb(uint8_t r, uint8_t g, uint8_t b) { rgbLedWrite(48, r, g, b); rgbLedWrite(38, r, g, b); }

uint16_t xpt(uint8_t cmd) {
    spi.beginTransaction(SPISettings(1000000, MSBFIRST, SPI_MODE0));
    digitalWrite(T_CS, LOW);
    spi.transfer(cmd);
    uint16_t v = ((uint16_t)spi.transfer(0) << 8) | spi.transfer(0);
    digitalWrite(T_CS, HIGH);
    spi.endTransaction();
    return v >> 3;  // 12 bits
}

void setup() {
    Serial.begin(115200);
    Serial0.begin(115200);
    pinMode(LCD_CS, OUTPUT); digitalWrite(LCD_CS, HIGH);  // screen chip off the bus
    pinMode(T_CS, OUTPUT); digitalWrite(T_CS, HIGH);
    spi.begin(SCK_, MISO_, MOSI_, -1);
    delay(1500);
}

void loop() {
    uint16_t temp = xpt(0x84), vbat = xpt(0xA4), z1 = xpt(0xB1), x = xpt(0xD1), y = xpt(0x91);
    bool alive = temp > 50 && temp < 4040 && vbat < 4090;
    rgb(alive ? 0 : 40, alive ? 40 : 0, 0);
    char buf[200];
    snprintf(buf, sizeof(buf), "touch chip: temp=%u vbat=%u  |  pressure=%u x=%u y=%u  ->  %s\n", temp, vbat, z1, x, y,
             alive ? (z1 > 100 ? "ANSWERS, and you are touching the screen" : "ANSWERS (touch the screen: pressure goes up)")
                   : "NO ANSWER: check T_CS->15, T_CLK/SCK->12, T_DIN/SDI->11, T_DO/SDO->13 and their solder joints");
    out(buf);
    delay(500);
}
