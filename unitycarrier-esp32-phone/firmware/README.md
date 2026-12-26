# Ready-made firmware (ESP32-S3 N16R8)

Built from this folder's code with the default `config.h` (2.4" ILI9341 + XPT2046 screen, analog mic and amplifier, pins as in the wiring diagram), for an ESP32-S3 with 16 MB flash and OPI PSRAM.

| File | Use it for | Flash address |
| --- | --- | --- |
| `UnityPhone-N16R8-full.bin` | the first install over USB (bootloader, partition table and phone in one file) | `0x0` |
| `UnityPhone-N16R8-full-slow-screen.bin` | the same with the screen at 16 MHz instead of 40 MHz: try it if the screen flickers or stays blank with long jumper wires | `0x0` |
| `UnityPhone-N16R8-full-reset-gpio7.bin` | screen **RESET on GPIO 7** instead of GPIO 14 (for a board whose GPIO 14 is damaged), screen at 27 MHz | `0x0` |
| `ScreenTest-N16R8-full.bin` | screen test (`test/ScreenTest`): checks each screen wire, blinks the backlight, reads the screen chip's ID and fills it red, green, blue, white; the report is on the Serial Monitor at 115200. Screen RESET on GPIO 7 | `0x0` |
| `PinFinder-N16R8-full.bin` | screen pin finder (`test/PinFinder`): tries every way the screen's SCK, SDI, SDO, CS and DC wires could sit on the board and reports the pins where the screen answers | `0x0` |
| `PinBlink-N16R8-full.bin` | pin blinker (`test/PinBlink`): GPIO 7, 9–13, 15, 16 and 21 switch on and off once a second; move the screen's LED wire onto each pin to see that it works | `0x0` |
| `TouchTest-N16R8-full.bin` | touch chip test (`test/TouchTest`): reads the XPT2046 over the shared SCK/SDI/SDO wires, to tell wiring faults from a faulty screen | `0x0` |
| `UnityPhone-N16R8-update.bin` | later updates from the phone's setup page (**Firmware update**) | — |

**Flash from Chrome or Edge, no Arduino IDE needed:** open https://espressif.github.io/esptool-js/, plug in the board, Baudrate 921600, **Connect**, pick the port, Flash Address `0x0`, choose `UnityPhone-N16R8-full.bin`, **Program**. When it says done, press **RESET** on the board.

If you changed pins or parts in `config.h`, build your own with Arduino IDE instead (see the main README).
