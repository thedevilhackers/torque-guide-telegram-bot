// Pin finder for the desk phone's SPI screen: tries every way the screen's SCK, SDI (MOSI), SDO (MISO), CS and DC
// wires could sit on the ESP32-S3 pins below, and asks the screen chip for its ID each time. When it answers,
// it prints which pin each wire is really on, and fills the screen with colours using those pins.
// The board's RGB light: blue while searching, green when found, red when not found.
// Report on both USB-C ports at 115200, repeated every 5 seconds.
// GPIO 7 and 14 are the possible RESET pins: held high all the time, never tried for the other wires.
const int CAND[] = {9, 10, 11, 12, 13, 15, 16, 21, 46, 3, 8, 18, 17, 6};
const int RESETS[] = {7, 14};
const int N = sizeof(CAND) / sizeof(CAND[0]);
String report;
int fSCK = -1, fMOSI = -1, fMISO = -1, fCS = -1, fDC = -1;
const char* chip = "";

void out(const String& s) { Serial.print(s); Serial0.print(s); }
void line(const String& s) { report += s + "\n"; out(s + "\n"); }
void rgb(uint8_t r, uint8_t g, uint8_t b) { rgbLedWrite(48, r, g, b); rgbLedWrite(38, r, g, b); }

inline void w(int p, int v) { digitalWrite(p, v); }
uint8_t xfer(int sck, int mosi, int miso, uint8_t outb) {
    uint8_t in = 0;
    for (int i = 7; i >= 0; i--) {
        w(mosi, (outb >> i) & 1);
        w(sck, 1);
        in = (in << 1) | (miso >= 0 ? digitalRead(miso) : 0);
        w(sck, 0);
    }
    return in;
}

uint32_t readReg(int sck, int mosi, int miso, int cs, int dc, uint8_t reg) {
    w(cs, 0);
    w(dc, 0);
    xfer(sck, mosi, -1, reg);
    w(dc, 1);
    uint32_t v = 0;
    for (int i = 0; i < 4; i++) v = (v << 8) | xfer(sck, mosi, miso, 0);
    w(cs, 1);
    return v;
}

void allHigh() {  // every pin high: RESET released, touch chip quiet, CS lines idle
    for (int i = 0; i < N; i++) { pinMode(CAND[i], OUTPUT); digitalWrite(CAND[i], HIGH); }
    for (int p : RESETS) { pinMode(p, OUTPUT); digitalWrite(p, HIGH); }
}

bool tryCombo(int sck, int mosi, int miso, int cs, int dc) {
    bool ok = false;
    pinMode(miso, INPUT_PULLDOWN);
    w(sck, 0);
    uint32_t a = readReg(sck, mosi, miso, cs, dc, 0xD3);
    if ((a & 0xFFFF) == 0x9341 && readReg(sck, mosi, miso, cs, dc, 0xD3) == a) { chip = "ILI9341"; ok = true; }
    if (!ok) {
        uint32_t id = (readReg(sck, mosi, miso, cs, dc, 0x04) >> 7) & 0xFFFFFF;
        if ((id == 0x858552 || id == 0x8181B3 || id == 0x7C89F0) && ((readReg(sck, mosi, miso, cs, dc, 0x04) >> 7) & 0xFFFFFF) == id) {
            chip = id == 0x858552 ? "ST7789" : id == 0x8181B3 ? "ST7735" : "ST7796";
            ok = true;
        }
    }
    // Back to idle: every pin used in this try goes high again.
    pinMode(miso, OUTPUT);
    w(miso, 1); w(sck, 1); w(mosi, 1); w(cs, 1); w(dc, 1);
    return ok;
}

void cmd(uint8_t c) { w(fCS, 0); w(fDC, 0); xfer(fSCK, fMOSI, -1, c); w(fCS, 1); }
void dat(uint8_t d) { w(fCS, 0); w(fDC, 1); xfer(fSCK, fMOSI, -1, d); w(fCS, 1); }
void fill(uint16_t c) {
    cmd(0x2A); dat(0); dat(0); dat(0); dat(239);
    cmd(0x2B); dat(0); dat(0); dat(1); dat(63);
    cmd(0x2C);
    w(fCS, 0); w(fDC, 1);
    for (uint32_t i = 0; i < 240UL * 320UL; i++) { xfer(fSCK, fMOSI, -1, c >> 8); xfer(fSCK, fMOSI, -1, c & 0xFF); }
    w(fCS, 1);
}

void setup() {
    Serial.begin(115200);
    Serial0.begin(115200);
    rgb(0, 0, 40);
    delay(1500);
    line("");
    line("=== Unity Desk Phone: screen pin finder ===");
    // Reset the screen on either RESET pin (7 or 14), then leave everything high.
    allHigh();
    for (int p : RESETS) { w(p, 0); }
    delay(30);
    allHigh();
    delay(150);
    line("Searching (about 20 seconds)...");
    uint32_t tried = 0;
    bool found = false;
    for (int a = 0; a < N && !found; a++)
        for (int b = 0; b < N && !found; b++)
            for (int c = 0; c < N && !found; c++)
                for (int d = 0; d < N && !found; d++)
                    for (int e = 0; e < N && !found; e++) {
                        int s = CAND[a], mo = CAND[b], mi = CAND[c], cs = CAND[d], dc = CAND[e];
                        if (s == mo || s == mi || s == cs || s == dc || mo == mi || mo == cs || mo == dc || mi == cs || mi == dc || cs == dc) continue;
                        tried++;
                        if ((tried & 0x1FFF) == 0) { out("."); rgb(0, 0, (tried >> 14) & 1 ? 40 : 5); }
                        if (tryCombo(s, mo, mi, cs, dc)) { fSCK = s; fMOSI = mo; fMISO = mi; fCS = cs; fDC = dc; found = true; }
                    }
    out("\n");
    if (found) {
        rgb(0, 40, 0);
        line(String("FOUND: the screen is an ") + chip + ". Its wires are on:");
        line("  SCK        -> GPIO " + String(fSCK));
        line("  SDI (MOSI) -> GPIO " + String(fMOSI));
        line("  SDO (MISO) -> GPIO " + String(fMISO));
        line("  CS         -> GPIO " + String(fCS));
        line("  DC / RS    -> GPIO " + String(fDC));
        line("The phone expects SCK 12, SDI 11, SDO 13, CS 10, DC 9: move the wires that differ, or send this to support.");
        line("The screen should now fill red, green, blue, white.");
        allHigh();
        cmd(0x01); delay(150); cmd(0x11); delay(120); cmd(0x3A); dat(0x55); cmd(0x36); dat(0x48); cmd(0x29);
    } else {
        rgb(40, 0, 0);
        line("NOT FOUND after " + String(tried) + " tries. The screen chip never answered. Most likely:");
        line("  - the SDO (MISO) wire is not connected (needed for this search), or");
        line("  - the screen gets no data at all: a wire is not really connected (re-solder SCK, SDI, CS, DC), or");
        line("  - RESET is not on GPIO 7 or 14, or VCC/GND is wrong (try VCC on 5V).");
    }
}

void loop() {
    static uint32_t last = 0;
    static int k = 0;
    static const uint16_t colours[] = {0xF800, 0x07E0, 0x001F, 0xFFFF};
    if (fCS >= 0) { fill(colours[k]); k = (k + 1) % 4; }
    if (millis() - last > 5000) { out("\n(report again)\n" + report); last = millis(); }
    delay(300);
}
