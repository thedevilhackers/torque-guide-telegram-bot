// =====================================================================================================
//  Unity Carrier desk phone — the only file you normally change.
//  Pick your screen, touch and audio parts, and the pins you wired. Wi-Fi and the SIP login are entered
//  on the phone's own setup page (no need to put passwords here).
//
//  Set up for an ESP32-S3 N16R8 (or N8R8) board with a 2.4" SPI touch screen (ILI9341 + XPT2046): the
//  defaults below work as wired in the README. On these boards GPIO 35, 36 and 37 belong to the PSRAM and
//  19/20 to USB: do not use them for anything else.
// =====================================================================================================
#pragma once

// ---------------------------------------------------------------- screen
// 1 = ILI9341 (most 2.4" and 2.8" touch screens, 240x320)
// 2 = ST7789  (240x320)
// 3 = ST7796  (3.5", 320x480)
// 4 = ILI9488 (3.5", 320x480)
#define UC_PANEL 1

#define TFT_SCLK 12
#define TFT_MOSI 11
#define TFT_MISO 13      // -1 if your screen has no MISO / SDO pin
#define TFT_CS   10
#define TFT_DC    9
#define TFT_RST  -1      // screen RESET wired to 3V3 (or to GPIO 7: works too)
#define TFT_BL   21      // backlight (LED pin); -1 if wired to 3.3 V
#define TFT_SPI_HZ 20000000
#define TFT_INVERT false // set true if colours look inverted (common on ST7789)
#define TFT_ROTATION 0   // 0 = upright (portrait); 2 = upside down

// ---------------------------------------------------------------- touch
// 1 = XPT2046 (resistive, on the same SPI bus: T_CLK, T_DIN, T_DO shared with the screen)
// 2 = FT6236 / FT6206 / FT5x06 (capacitive, I2C)
// 3 = CST816S (capacitive, I2C)
// 4 = GT911 (capacitive, I2C)
#define UC_TOUCH 1

#define TOUCH_CS   15    // XPT2046 T_CS
#define TOUCH_IRQ  16    // XPT2046 T_IRQ, or the I2C chip's INT; -1 if not connected
#define TOUCH_SDA   8    // I2C touch only
#define TOUCH_SCL  18    // I2C touch only
#define TOUCH_RST  -1    // I2C touch only

// ---------------------------------------------------------------- audio
// 1 = analog: electret mic module (MAX9814 / MAX4466) into the ADC, and a small amplifier (PAM8403 / LM386)
//     fed from one pin through a resistor + capacitor (see the wiring guide). ESP32-S3 has no DAC, so the
//     sound leaves as a fast pulse stream (PDM) that the filter turns back into an audio signal.
// 2 = digital I2S: INMP441 microphone and MAX98357A amplifier (better sound, no filter needed).
#define UC_AUDIO 1

// Analog
#define MIC_ADC_PIN       4   // mic module OUT. Must be an ADC1 pin: GPIO 1-10
#define SPEAKER_PDM_PIN   5   // through 1 kΩ + 22 nF (and 1 µF in series) to the amplifier's input
#define SPEAKER_PDM_CLK   6   // the PDM clock pin: leave it unconnected
// Digital I2S
#define I2S_MIC_SCK   39
#define I2S_MIC_WS    40
#define I2S_MIC_SD    17
#define I2S_AMP_BCLK  41
#define I2S_AMP_LRC   42
#define I2S_AMP_DIN    2

#define AMP_ENABLE_PIN -1     // amplifier SD / mute pin, if wired: high = sound on

// ---------------------------------------------------------------- defaults for the setup page
#define DEFAULT_SIP_SERVER "unitycarrier.com"
#define DEFAULT_SIP_PORT   5060
// Optional admin screens (customers in the panel, live and recent calls, money today, support chats). The setup
// page asks for the link the admin panel shows under 🔐 Security → 📟 Desk phone status.
#define DEFAULT_STATUS_URL ""

#define PHONE_NAME "Unity Desk Phone"
