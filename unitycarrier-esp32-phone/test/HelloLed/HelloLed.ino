// "HELLO" on the board's RGB light in Morse code (short = dot, long = dash), each letter in its own colour,
// then a pause, again and again. Also prints "hello" on the USB serial port at 115200.
const char* MORSE[] = {"....", ".", ".-..", ".-..", "---"};  // H E L L O
const uint8_t COLOURS[][3] = {{60, 0, 0}, {60, 30, 0}, {0, 60, 0}, {0, 30, 60}, {40, 0, 60}};
const int UNIT = 180;  // ms

void led(uint8_t r, uint8_t g, uint8_t b) { rgbLedWrite(48, r, g, b); rgbLedWrite(38, r, g, b); }

void setup() {
    Serial.begin(115200);
    Serial0.begin(115200);
}

void loop() {
    Serial.println("hello");
    Serial0.println("hello");
    for (int i = 0; i < 5; i++) {
        for (const char* p = MORSE[i]; *p; p++) {
            led(COLOURS[i][0], COLOURS[i][1], COLOURS[i][2]);
            delay(*p == '.' ? UNIT : 3 * UNIT);
            led(0, 0, 0);
            delay(UNIT);
        }
        delay(2 * UNIT);  // gap between letters
    }
    delay(7 * UNIT);  // gap before the next "HELLO"
}
