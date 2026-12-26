// Pin blinker: checks that the ESP32-S3 pins used by the screen can still switch on and off.
// GPIO 7, 9, 10, 11, 12, 13, 15, 16 and 21 go on and off together, once a second (the RGB light blinks with them).
// Test: unplug USB, move the screen's LED wire from GPIO 21 onto one of these pins, plug USB in.
// The backlight blinks if that pin works. Do it for each pin; then put the LED wire back on GPIO 21.
const int PINS[] = {7, 9, 10, 11, 12, 13, 15, 16, 21};

void setup() {
    Serial.begin(115200);
    Serial0.begin(115200);
    for (int p : PINS) pinMode(p, OUTPUT);
}

void loop() {
    static bool on = false;
    on = !on;
    for (int p : PINS) digitalWrite(p, on);
    rgbLedWrite(48, 0, on ? 40 : 0, 0);
    rgbLedWrite(38, 0, on ? 40 : 0, 0);
    String s = on ? "pins ON  (backlight should be bright)\n" : "pins OFF (backlight should be dark)\n";
    Serial.print(s);
    Serial0.print(s);
    delay(700);
}
