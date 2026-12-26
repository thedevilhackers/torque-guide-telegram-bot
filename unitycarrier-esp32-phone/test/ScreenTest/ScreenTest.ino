// Screen test for the desk phone wiring (ESP32-S3, 2.4" SPI ILI9341 screen, RESET on GPIO 7).
// No libraries: it talks to the screen directly, so it shows which wire or part is the problem.
//   1. Checks each screen wire: stuck at GND or 3V3, or touching another wire.
//   2. Blinks the backlight (GPIO 21) three times.
//   3. Asks the screen chip for its ID (needs SDO/MISO), then fills the screen red, green, blue, white.
// Open Serial Monitor at 115200 on either USB-C port: the report repeats every 5 seconds.
// The board's own RGB light (GPIO 48 or 38) cycles red, green, blue while the test runs.
#include <SPI.h>

const int P_SCLK = 12, P_MOSI = 11, P_MISO = 13, P_CS = 10, P_DC = 9, P_RST = 7, P_BL = 21, P_TCS = 15, P_TIRQ = 16;
struct Pin { int gpio; const char* name; bool drivenByScreen; };
const Pin PINS[] = {{P_CS, "CS", false}, {P_DC, "DC", false}, {P_RST, "RESET", false}, {P_MOSI, "SDI (MOSI)", false},
                    {P_SCLK, "SCK", false}, {P_MISO, "SDO (MISO)", true}, {P_BL, "LED", false}, {P_TCS, "T_CS", false},
                    {P_TIRQ, "T_IRQ", true}};
const int NPINS = sizeof(PINS) / sizeof(PINS[0]);

SPIClass spi(FSPI);
String report;

// Both USB-C ports: "USB" (the chip's own USB) and "COM" (the USB-serial chip on UART0).
void out(const String& s) { Serial.print(s); Serial0.print(s); }
void line(const String& s) { report += s + "\n"; out(s + "\n"); }
void rgb(uint8_t r, uint8_t g, uint8_t b) { rgbLedWrite(48, r, g, b); rgbLedWrite(38, r, g, b); }

void checkWires() {
    line("--- 1. Wires (each screen wire on its ESP32 pin) ---");
    int problems = 0;
    for (int i = 0; i < NPINS; i++) {
        const Pin& p = PINS[i];
        pinMode(p.gpio, INPUT_PULLUP);
        delay(5);
        bool high = digitalRead(p.gpio);
        pinMode(p.gpio, INPUT_PULLDOWN);
        delay(5);
        bool low = !digitalRead(p.gpio);
        String name = String(p.name) + " (GPIO " + p.gpio + ")";
        if (!high) { line("  PROBLEM: " + name + " is stuck at GND: a wire touches GND, or the pin is damaged"); problems++; }
        else if (!low && !p.drivenByScreen) { line("  PROBLEM: " + name + " is stuck at 3V3: a wire touches 3V3/5V, or the pin is damaged"); problems++; }
        pinMode(p.gpio, INPUT);
    }
    for (int a = 0; a < NPINS; a++) {
        pinMode(PINS[a].gpio, OUTPUT);
        digitalWrite(PINS[a].gpio, LOW);
        for (int b = 0; b < NPINS; b++) {
            if (b == a) continue;
            pinMode(PINS[b].gpio, INPUT_PULLUP);
            delay(2);
            if (!digitalRead(PINS[b].gpio) && a < b) {
                line(String("  PROBLEM: ") + PINS[a].name + " and " + PINS[b].name + " are touching each other");
                problems++;
            }
            pinMode(PINS[b].gpio, INPUT);
        }
        pinMode(PINS[a].gpio, INPUT);
    }
    line(problems ? "  -> fix the wires above first" : "  OK: no wire stuck or touching another");
}

void cmd(uint8_t c) { digitalWrite(P_DC, LOW); digitalWrite(P_CS, LOW); spi.transfer(c); digitalWrite(P_CS, HIGH); }
void dat(uint8_t d) { digitalWrite(P_DC, HIGH); digitalWrite(P_CS, LOW); spi.transfer(d); digitalWrite(P_CS, HIGH); }

uint32_t readReg(uint8_t c) {
    spi.beginTransaction(SPISettings(1000000, MSBFIRST, SPI_MODE0));
    digitalWrite(P_DC, LOW);
    digitalWrite(P_CS, LOW);
    spi.transfer(c);
    digitalWrite(P_DC, HIGH);
    uint32_t v = 0;
    for (int i = 0; i < 4; i++) v = (v << 8) | spi.transfer(0);
    digitalWrite(P_CS, HIGH);
    spi.endTransaction();
    return v;
}

void fill(uint16_t color) {
    spi.beginTransaction(SPISettings(10000000, MSBFIRST, SPI_MODE0));
    cmd(0x2A); dat(0); dat(0); dat(0); dat(239);
    cmd(0x2B); dat(0); dat(0); dat(1); dat(63);
    cmd(0x2C);
    digitalWrite(P_DC, HIGH);
    digitalWrite(P_CS, LOW);
    for (uint32_t i = 0; i < 240UL * 320UL; i++) spi.transfer16(color);
    digitalWrite(P_CS, HIGH);
    spi.endTransaction();
}

void setup() {
    Serial.begin(115200);
    Serial0.begin(115200);
    rgb(40, 40, 40);
    delay(1500);
    line("");
    line("=== Unity Desk Phone: screen test ===");
    checkWires();

    line("--- 2. Backlight (LED on GPIO 21): watch the screen blink 3 times ---");
    pinMode(P_BL, OUTPUT);
    for (int i = 0; i < 3; i++) { digitalWrite(P_BL, LOW); delay(400); digitalWrite(P_BL, HIGH); delay(400); }
    line("  If it did not light up and blink: check LED -> GPIO 21, VCC and GND of the screen");

    line("--- 3. Screen chip ---");
    pinMode(P_CS, OUTPUT); digitalWrite(P_CS, HIGH);
    pinMode(P_TCS, OUTPUT); digitalWrite(P_TCS, HIGH);  // keep the touch chip quiet
    pinMode(P_DC, OUTPUT);
    pinMode(P_RST, OUTPUT);
    digitalWrite(P_RST, HIGH); delay(20);
    digitalWrite(P_RST, LOW); delay(20);
    digitalWrite(P_RST, HIGH); delay(150);
    spi.begin(P_SCLK, P_MISO, P_MOSI, -1);
    spi.beginTransaction(SPISettings(10000000, MSBFIRST, SPI_MODE0));
    cmd(0x01); delay(150);          // software reset
    cmd(0x11); delay(120);          // sleep out
    cmd(0x3A); dat(0x55);           // 16-bit colour
    cmd(0x36); dat(0x48);           // portrait
    cmd(0x29); delay(20);           // display on
    spi.endTransaction();
    uint32_t id = readReg(0xD3);
    char buf[80];
    snprintf(buf, sizeof(buf), "  ID read (0xD3): %08lX", (unsigned long)id);
    line(buf);
    if ((id & 0xFFFF) == 0x9341) line("  OK: ILI9341 screen answers. SDI, SCK, SDO, CS, DC and RESET work.");
    else if (id == 0 || id == 0xFFFFFFFF) line("  No answer: check CS->10, DC->9, SCK->12, SDI->11, SDO->13, RESET->7, and VCC (try 5V)");
    else line("  Unknown answer: the screen may not be an ILI9341 (ST7789?): send this line to support");
    line("--- 4. Colours: the screen should now show red, green, blue, white in turn ---");
}

void loop() {
    static const uint16_t colours[] = {0xF800, 0x07E0, 0x001F, 0xFFFF};
    static int k = 0;
    static uint32_t lastReport = 0;
    static const uint8_t leds[4][3] = {{40, 0, 0}, {0, 40, 0}, {0, 0, 40}, {30, 30, 30}};
    rgb(leds[k][0], leds[k][1], leds[k][2]);
    fill(colours[k]);
    k = (k + 1) % 4;
    if (millis() - lastReport > 5000) {
        out("\n(report again)\n" + report);
        lastReport = millis();
    }
    delay(700);
}
