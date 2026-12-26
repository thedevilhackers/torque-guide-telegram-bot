// Simple RGB light: the board's own RGB LED (GPIO 48, or 38 on some boards) fades through the rainbow.
void setup() {}

void loop() {
    for (int h = 0; h < 360; h += 2) {
        // hue to RGB
        int x = (h % 60) * 255 / 60, r, g, b;
        if (h < 60) { r = 255; g = x; b = 0; }
        else if (h < 120) { r = 255 - x; g = 255; b = 0; }
        else if (h < 180) { r = 0; g = 255; b = x; }
        else if (h < 240) { r = 0; g = 255 - x; b = 255; }
        else if (h < 300) { r = x; g = 0; b = 255; }
        else { r = 255; g = 0; b = 255 - x; }
        rgbLedWrite(48, r / 4, g / 4, b / 4);
        rgbLedWrite(38, r / 4, g / 4, b / 4);
        delay(15);
    }
}
