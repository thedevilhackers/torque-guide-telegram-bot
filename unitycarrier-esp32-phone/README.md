# Unity Carrier desk phone (ESP32-S3)

A real desk phone you build yourself: an ESP32-S3, a touch screen, a microphone and a speaker. It registers with your Unity Carrier (MagnusBilling) SIP line like any SIP phone. You dial on the touch screen, see who is calling, and talk through the mic and speaker. For admins it is also a **desk console**: who is in the customer panel, live and recent calls, money today, sign-ups waiting, and the support chats, with a chime when a message or payment comes in, call-back and replies with saved messages.

![The phone's screens](docs/screens.png)

**Build guide (PDF, 8 pages):** [`docs/UnityPhone-build-guide.pdf`](docs/UnityPhone-build-guide.pdf): the wiring diagram, every connection, installing the software, uploading, the BOOT and RESET buttons, first start, the admin screens and fixes for common problems. Print it and keep it next to the parts.

## What it does

- **Calls:** dial pad (hold **0** for **+**, hold **Del** to clear), Call, End, incoming calls with **Answer** / **Decline** and the caller's name, call timer, **Mute**, **Keypad** for menus (sends the keys as RFC 4733 / RFC 2833 tones), **Vol −** / **Vol +**.
- **Line:** registers and keeps the registration alive, keeps the router's NAT path open, and answers the server's checks. It says why calls fail: "Busy", "Number not found", "Not enough credit", "Wrong SIP password" and so on. It registers again by itself when Wi-Fi comes back.
- **Sound:** G.711 (A-law and µ-law) at 8 kHz, ringtone, ringback, busy tone and key beeps. The other side's voice and announcements play while a call rings (early media). **Echo reduction** turns the mic down while the other side talks, so the speaker does not echo back.
- **Call history:** the last 20 calls (outgoing, incoming, missed) under **Menu → History**; tap one to put the number on the dial pad. The dial pad shows "1 missed call" until you look. **Call** with no number brings back the last number dialled.
- **Admin screens** (optional, see [below](#admin-screens)): tiles for customers in the panel, calls live, support chats waiting and calls today, which open their lists; revenue, top-ups and profit today; sign-ups waiting and customers with a low balance; the last top-up. Support chats open as a conversation with **Call** (the customer's phone number from MagnusBilling) and **Reply** (a saved message, when the link allows it). New support messages, top-ups and sign-ups chime and show on the dial pad. Everything goes over HTTPS with the certificate checked.
- **Setup without code:** on the first start the phone opens its own Wi-Fi network with a setup page for Wi-Fi, the SIP login and the status link. **Menu** has volume, mic level (with a live meter), echo reduction, touch calibration and the setup page. The setup page also takes **firmware updates** over Wi-Fi.

## Parts

| Part | Notes |
| --- | --- |
| ESP32-S3 board | e.g. ESP32-S3-DevKitC-1 **N16R8** (16 MB flash, 8 MB PSRAM: the settings below are for it) or N8R8. Boards without PSRAM work too. |
| Touch screen, SPI | 2.4" or 2.8" ILI9341 with XPT2046 touch (the common red board) works as wired below. ST7789, ST7796 3.5", ILI9488 and capacitive touch (FT6236, CST816S, GT911) work too: set `config.h`. |
| Microphone | MAX9814 module (recommended, it has automatic gain) or MAX4466 module |
| Amplifier + speaker | PAM8403 (5 V) or LM386 module, and a 3 W 4 Ω or 8 Ω speaker |
| Filter | one 1 kΩ resistor, one 22 nF capacitor, one 1 µF capacitor |
| Wires | Breadboard or soldered; keep the mic wires short |

Better sound, no filter: an **INMP441** I2S microphone and a **MAX98357A** I2S amplifier (about the same price). Set `UC_AUDIO 2` in `config.h` and wire the I2S pins listed there.

## Wiring (the defaults in `config.h`)

![Wiring diagram](docs/wiring.png)

The same picture as a printable SVG: [`docs/wiring.svg`](docs/wiring.svg) (drawn by `docs/make_wiring.py`). The tables below say the same.

**Screen and touch** (they share the SPI bus):

| Screen pin | ESP32-S3 |
| --- | --- |
| VCC | 3V3 (or 5V if your board has a regulator, marked J1 on many red boards) |
| GND | GND |
| CS | GPIO 10 |
| RESET | GPIO 14 |
| DC / RS | GPIO 9 |
| SDI (MOSI) and T_DIN | GPIO 11 |
| SCK and T_CLK | GPIO 12 |
| SDO (MISO) and T_DO | GPIO 13 |
| LED (backlight) | GPIO 21 |
| T_CS | GPIO 15 |
| T_IRQ | GPIO 16 |

**Microphone:**

| MAX9814 | ESP32-S3 |
| --- | --- |
| VDD | 3V3 |
| GND | GND |
| OUT | GPIO 4 (must be GPIO 1 to 10, the ADC1 pins) |
| GAIN | to GND (40 dB) for a desk phone; unconnected is 50 dB and picks up more of the room |

**Speaker:** the ESP32-S3 has no audio output (DAC), so the sound leaves GPIO 5 as a fast pulse stream (PDM). One resistor and one capacitor turn it back into audio for the amplifier:

```
 GPIO 5 ──[ 1 kΩ ]──┬──[ 1 µF ]──► PAM8403 L-IN  (or LM386 IN)
                    │
                  [22 nF]
                    │
 GND ───────────────┴────────────► PAM8403 GND ── ESP32 GND

 PAM8403 VCC ◄── 5V (the board's 5V / VBUS pin)
 PAM8403 L+ and L- ──► speaker   (never connect the speaker to GND)
 GPIO 6 = the PDM clock: leave it unconnected
```

If you hear a hum or crackle when the speaker is loud, put a 220 to 470 µF capacitor across the amplifier's 5 V and GND. If the board has a volume knob, start at half.

## Put the software on it (Arduino IDE)

1. Install **Arduino IDE 2**.
2. **File → Preferences → Additional boards manager URLs**: add `https://espressif.github.io/arduino-esp32/package_esp32_index.json`. Then **Tools → Board → Boards Manager**: install **esp32 by Espressif Systems** (tested with 4.0.0; 3.x works too).
3. **Tools → Manage Libraries**: install **LovyanGFX** (tested with 1.3.2).
4. Open `UnityPhone/UnityPhone.ino`. If your pins or parts differ from the tables above, change them in `config.h` (the only file you need to touch).
5. **Tools**, for an **ESP32-S3 N16R8**:
   - **Board**: ESP32S3 Dev Module
   - **Flash Size**: 16MB (128Mb)
   - **PSRAM**: OPI PSRAM
   - **Partition Scheme**: **16M Flash (3MB APP/9.9MB FATFS)**. It has room for two copies of the phone (1.4 MB), so later updates can go over Wi-Fi.
   - **USB CDC On Boot**: Enabled (to see the log on the USB port)

   Other boards: N8R8 with Flash Size 8MB, PSRAM OPI PSRAM and Partition Scheme **Minimal SPIFFS (1.9MB APP with OTA/128KB SPIFFS)**; a board without PSRAM with PSRAM Disabled.
6. **Upload.** If it cannot connect, hold **BOOT**, press **RESET**, release **BOOT**, then upload again.

With `arduino-cli` (N16R8):

```bash
arduino-cli compile --upload -p /dev/ttyACM0 --fqbn "esp32:esp32:esp32s3:FlashSize=16M,PSRAM=opi,PartitionScheme=app3M_fat9M_16MB,CDCOnBoot=cdc" UnityPhone
```

**Later updates over Wi-Fi:** in Arduino IDE choose **Sketch → Export Compiled Binary**, open the phone's setup page (**Menu → Wi-Fi & SIP**), and upload `UnityPhone.ino.bin` under **Firmware update**. The phone restarts with the new version and keeps its settings.

## First start

1. **Touch calibration** (resistive screens): touch the tip of each arrow, best with a fingernail or a stylus. It is saved. Do it again later under **Menu → Touch**.
2. **Setup page:** the screen shows a Wi-Fi network (`UnityPhone-XXXX`) and its password. Join it on your mobile; the setup page opens (otherwise open `http://192.168.4.1/`). Fill in:
   - your **Wi-Fi** name and password;
   - **Server** `unitycarrier.com`, port `5060`;
   - your **SIP username and password**, from the customer panel's **☎️ SIP lines**;
   - optionally a **name on calls**, and the **status link** (admins, see below).
3. **Save.** The phone restarts, joins your Wi-Fi and registers. The top bar shows a green dot and **Ready**.

To change anything later: **Menu → Wi-Fi & SIP**. Empty password fields keep the saved passwords.

## Your SIP line in MagnusBilling

- **Codecs:** the line must allow **alaw** or **ulaw** (MagnusBilling: SIP Users → the line → Codecs). Otherwise calls end with "Codec not accepted".
- **NAT:** `force_rport,comedia` (MagnusBilling's default). This lets the voice through your router.
- **DTMF:** RFC 2833 (the default), for menus such as "press 1".
- Give the desk phone **its own SIP line**. If the same line is also logged in elsewhere, incoming calls may go to the other device.

## Admin screens

1. Update the gateway on the server (the **📟 Desk phone status** card comes with it).
2. In the admin panel open **🔐 Security → 📟 Desk phone status**. Tick **Let the phone answer support chats with a saved message** if you want **Reply** on the phone, then **Make a link** and copy the link (it is shown once).
3. On the phone: **Menu → Wi-Fi & SIP**, paste it into **Status link**, Save.

The dial pad then shows a line like "7 in panel / 4 live / 2 waiting". Tap it (or **Menu → Admin**) for the admin screen:

| Screen | Shows |
| --- | --- |
| **Admin** | tiles: in the panel, calls live, support, calls today (tap one for its list); revenue and top-ups today; profit, sign-ups waiting, low balances; the last top-up |
| **Support** | chats waiting for a reply, newest first, with the last message. Tap one for the conversation: **Call** rings the customer's phone number (from their MagnusBilling account), **Reply** sends one of your saved messages to their panel and Telegram |
| **Live calls** | SIP line, number dialled, time and state of each call |
| **Recent calls** | the latest answered calls: number, time, length, cost, customer and country |
| **In the panel** | customers in the panel now, with device and time |

While an admin screen is open it updates every 5 seconds, otherwise every 20. A new support message, top-up or sign-up chimes (not during a call) and shows on the dial pad for a few seconds; tap the note to open the chats.

The link never shows IP addresses or passwords, and the phone can only send the saved messages you made for customers in the panel (**📨 Messages**), up to 30 in 10 minutes; each one is in the activity list as "Desk phone". **Make a new link** stops the old one, and **Turn off** stops it altogether.

## Good sound

- Keep the mic away from the speaker and point the speaker away from the mic. A rubber grommet or foam around the mic helps a lot.
- Leave **Echo reduction** on with a speaker. Set **Mic** in the menu so the meter moves to about the middle when you speak normally.
- If the other side hears an echo, lower the volume or the mic. If they hear you faintly, raise **Mic**.
- The analog mic with a pulse-stream speaker gives basic telephone sound. INMP441 + MAX98357A (`UC_AUDIO 2`) sounds clearly better.

## When something does not work

| You see | Do this |
| --- | --- |
| "Wrong SIP username or password" | Check the SIP login in ☎️ SIP lines; enter it again in the setup page |
| "SIP line refused: blocked or wrong password" | The line is blocked or the password changed: ask support |
| "The SIP server does not answer" | Internet or firewall: UDP 5060 out must be allowed |
| Calls connect but there is no sound one way | The line's NAT setting (see above); check the speaker wiring and filter |
| "Codec not accepted" | Allow alaw/ulaw on the SIP line |
| Touch is off | Menu → Touch, calibrate again |
| Colours look wrong | Set `TFT_INVERT true` in `config.h` |
| White or black screen | Check CS, DC, RESET, SCK, MOSI and the backlight pin; try `TFT_SPI_HZ 27000000` |
| "Status link refused" | The link was replaced or turned off: make a new one in the admin panel |
| "This link may not reply" | Make a new link with **Let the phone answer support chats** ticked |
| Firmware update fails | The phone was first installed with a partition scheme without OTA: install once over USB with the scheme above |

The USB log (115200 baud, with USB CDC On Boot enabled) shows every SIP message line by line, such as `SIP > REGISTER` and `SIP < 200 OK`.

## How it is built

- `UnityPhone/src/core/`: the phone itself in plain C++ with standard sockets (lwIP on the ESP32): SIP (RFC 3261) with digest login (with and without qop), registration, calls in both directions, CANCEL, BYE, re-INVITE and hold, retransmissions, keepalive; RTP voice with a jitter buffer; SDP; G.711; MD5.
- `UnityPhone/audio.cpp`: the mic through the ADC at 24 kHz, filtered down to 8 kHz; the speaker through PDM; tones; echo reduction. Or I2S parts.
- `UnityPhone/ui.cpp`: screens and touch (LovyanGFX). `settings.cpp`: saved settings and the setup page. `status_client.cpp`: the admin screens' data and replies.

### Tests

- `test/run-tests.sh` runs the phone core on a Linux computer against a real **Asterisk 20**, set up like MagnusBilling. It makes 54 checks:
  - registration, with digest with and without qop, and a wrong password;
  - echo test with voice in both directions, keypad tones, busy, unknown number and early media;
  - phone-to-phone calls with A-law/µ-law conversion, cancel, decline, missed call, and hanging up from either side;
  - the server's OPTIONS checks, on both PJSIP and chan_sip.
- `test/preview/run-preview.sh` draws every screen into pictures with the real UI code, while it places and receives real calls on the test Asterisk (that is where `docs/screens.png` comes from).

```bash
sudo apt-get install -y asterisk g++ libsdl2-dev python3-pil
```

```bash
bash test/run-tests.sh
```

### Limits

- One call at a time; no call waiting, transfer or conference.
- SIP over UDP, unencrypted, like most SIP phones on MagnusBilling. Keep it on a trusted Wi-Fi.
- Echo reduction is simple: it turns the mic down while the other side talks. For full duplex on speaker, use a handset or headset.
- The software has been tested against Asterisk and built for the ESP32-S3, but sound quality depends on your parts and wiring. Set the mic level and volume once it runs.
