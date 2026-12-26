#!/usr/bin/env python3
"""Draws the desk phone's wiring diagram (SVG), matching config.h. Usage: make_wiring.py OUT.svg"""
import itertools
import sys

W, H = 1900, 1236

# ------------------------------------------------------------------ the ESP32-S3-DevKitC-1 headers (top to bottom)
LEFT = ["3V3", "3V3", "RST", "GPIO 4", "GPIO 5", "GPIO 6", "GPIO 7", "GPIO 15", "GPIO 16", "GPIO 17", "GPIO 18",
        "GPIO 8", "GPIO 3", "GPIO 46", "GPIO 9", "GPIO 10", "GPIO 11", "GPIO 12", "GPIO 13", "GPIO 14", "5V", "GND"]
RIGHT = ["GND", "TX", "RX", "GPIO 1", "GPIO 2", "GPIO 42", "GPIO 41", "GPIO 40", "GPIO 39", "GPIO 38", "GPIO 37",
         "GPIO 36", "GPIO 35", "GPIO 0", "GPIO 45", "GPIO 48", "GPIO 47", "GPIO 21", "GPIO 20", "GPIO 19", "GND", "GND"]
BX0, BX1, BY0, BY1 = 1040, 1340, 130, 1110
LPAD, RPAD = 1056, 1324


def py(i):
    return 205 + i * 40


def lpin(name):
    return LEFT.index(name)


def rpin(name):
    return RIGHT.index(name)


# ------------------------------------------------------------------ the screen's 14-pin header (top to bottom)
SCREEN = ["VCC", "GND", "CS", "RESET", "DC / RS", "SDI (MOSI)", "SCK", "LED", "SDO (MISO)", "T_CLK", "T_CS", "T_DIN",
          "T_DO", "T_IRQ"]
SX0, SX1, SY0, SY1 = 60, 400, 120, 700
SPAD = 388


def sy(k):
    return 175 + k * 36


C = {
    "CS": "#1E88E5", "RESET": "#8E24AA", "DC": "#00897B", "MOSI": "#F4511E", "SCK": "#C79100", "LED": "#43A047",
    "MISO": "#795548", "T_CS": "#D81B60", "T_IRQ": "#283593", "MIC": "#00ACC1", "SPK": "#546E7A",
}

# wire: name, screen pin, board pin (left header) or None (LED: right header), colour, label at the board
WIRES = [
    ("CS", "CS", "GPIO 10", C["CS"], "screen CS"),
    ("RESET", "RESET", "GPIO 14", C["RESET"], "screen RESET"),
    ("DC", "DC / RS", "GPIO 9", C["DC"], "screen DC"),
    ("MOSI", "SDI (MOSI)", "GPIO 11", C["MOSI"], "SDI + T_DIN"),
    ("SCK", "SCK", "GPIO 12", C["SCK"], "SCK + T_CLK"),
    ("LED", "LED", None, C["LED"], ""),
    ("MISO", "SDO (MISO)", "GPIO 13", C["MISO"], "SDO + T_DO"),
    ("T_CS", "T_CS", "GPIO 15", C["T_CS"], "touch T_CS"),
    ("T_IRQ", "T_IRQ", "GPIO 16", C["T_IRQ"], "touch T_IRQ"),
]
JOINS = [("T_DIN", "MOSI"), ("T_CLK", "SCK"), ("T_DO", "MISO")]
LED_BOTTOM = 1205


def ys_of(w):
    return sy(SCREEN.index(w[1]))


def yt_of(w):
    return py(lpin(w[2])) if w[2] else LED_BOTTOM


# ------------------------------------------------------------------ choose the channel order with the fewest crossings
CH = [450 + i * 62 for i in range(len(WIRES))]


def crossings(order):
    xs = {w[0]: CH[i] for i, w in enumerate(order)}
    horiz, vert = [], []
    for w in order:
        x, ys, yt = xs[w[0]], ys_of(w), yt_of(w)
        horiz.append((w[0], ys, SPAD, x))
        if w[2]:
            horiz.append((w[0], yt, x, LPAD))
        vert.append((w[0], x, min(ys, yt), max(ys, yt)))
    for j, target in JOINS:
        horiz.append((target, sy(SCREEN.index(j)), SPAD, xs[target]))
    n = 0
    for hn, y, x1, x2 in horiz:
        for vn, x, y1, y2 in vert:
            if hn != vn and x1 < x < x2 and y1 < y < y2:
                n += 1
    return n


best = min(itertools.permutations(WIRES), key=crossings)
XS = {w[0]: CH[i] for i, w in enumerate(best)}

# ------------------------------------------------------------------ drawing helpers
out = []


def add(s):
    out.append(s)


def esc(t):
    return t.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")


def text(x, y, t, size=15, color="#0F172A", anchor="start", weight="normal", extra=""):
    add(f'<text x="{x}" y="{y}" font-size="{size}" fill="{color}" text-anchor="{anchor}" font-weight="{weight}" '
        f'dominant-baseline="middle" {extra}>{esc(t)}</text>')


def wire(points, color, width=4.5):
    d = " ".join(f"{x},{y}" for x, y in points)
    add(f'<polyline points="{d}" fill="none" stroke="#FFFFFF" stroke-width="{width + 3}" stroke-linejoin="round" '
        f'stroke-linecap="round"/>')
    add(f'<polyline points="{d}" fill="none" stroke="{color}" stroke-width="{width}" stroke-linejoin="round" '
        f'stroke-linecap="round"/>')


def dot(x, y, color):
    add(f'<circle cx="{x}" cy="{y}" r="7" fill="{color}" stroke="#FFFFFF" stroke-width="2"/>')


def pad(x, y, used=True):
    add(f'<circle cx="{x}" cy="{y}" r="7" fill="{"#E2B714" if used else "#6B7280"}" stroke="#1F2937" stroke-width="2"/>')


TAG = {"3V3": ("#DC2626", "#FFFFFF"), "5V": ("#EA580C", "#FFFFFF"), "GND": ("#111827", "#FFFFFF")}


def tag(x, y, kind, anchor="start", label=None):
    fill, fg = TAG[kind]
    t = label or kind
    w = 12 + 9.2 * len(t)
    x0 = x if anchor == "start" else x - w
    add(f'<rect x="{x0}" y="{y - 13}" width="{w}" height="26" rx="13" fill="{fill}"/>')
    text(x0 + w / 2, y + 1, t, 14, fg, "middle", "bold")


add(f'<svg xmlns="http://www.w3.org/2000/svg" width="{W}" height="{H}" viewBox="0 0 {W} {H}" '
    f'font-family="Inter, Segoe UI, Helvetica, Arial, sans-serif">')
add(f'<rect width="{W}" height="{H}" fill="#FFFFFF"/>')
text(60, 50, "Unity Carrier desk phone: wiring", 30, "#0F172A", weight="bold")
text(60, 86, "ESP32-S3 N16R8 (DevKitC-1 pin order) + 2.4\" SPI touch screen (ILI9341 + XPT2046) + MAX9814 mic "
     "+ PAM8403 amplifier. Pins as in config.h.", 17, "#475569")

# ------------------------------------------------------------------ the screen
add(f'<rect x="{SX0}" y="{SY0}" width="{SX1 - SX0}" height="{SY1 - SY0}" rx="14" fill="#B91C1C"/>')
add(f'<rect x="{SX0 + 22}" y="{SY0 + 40}" width="200" height="{SY1 - SY0 - 80}" rx="6" fill="#0B1220"/>')
text(SX0 + 122, SY0 + 260, "2.4\" TFT", 24, "#E2E8F0", "middle", "bold")
text(SX0 + 122, SY0 + 292, "ILI9341", 17, "#94A3B8", "middle")
text(SX0 + 122, SY0 + 316, "+ XPT2046 touch", 17, "#94A3B8", "middle")
text(SX0 + 122, SY0 + 20, "SCREEN (back side: pins)", 14, "#FEE2E2", "middle", "bold")
for k, name in enumerate(SCREEN):
    pad(SPAD, sy(k))
    text(SPAD - 14, sy(k), name, 14, "#FFFFFF", "end", "bold")
tag(SPAD + 16, sy(0), "3V3")
tag(SPAD + 16, sy(1), "GND")

# ------------------------------------------------------------------ the board
add(f'<rect x="{BX0}" y="{BY0}" width="{BX1 - BX0}" height="{BY1 - BY0}" rx="14" fill="#111827"/>')
add(f'<rect x="1138" y="{BY0 + 12}" width="104" height="238" rx="6" fill="#9CA3AF"/>')
add(f'<rect x="1146" y="{BY0 + 64}" width="88" height="178" rx="4" fill="#D1D5DB"/>')
add(f'<path d="M1150 {BY0 + 24} h80 v14 h-70 v12 h70" fill="none" stroke="#374151" stroke-width="3"/>')
for i, t in enumerate(["ESP32-S3", "WROOM-1", "N16R8", "", "16 MB flash", "8 MB PSRAM"]):
    text(1190, BY0 + 88 + i * 27, t, 14 if i < 3 else 12, "#111827", "middle", "bold" if i < 3 else "normal")
# buttons and USB ports
for x, t in ((1158, "BOOT"), (1222, "RST")):
    add(f'<rect x="{x - 20}" y="985" width="40" height="34" rx="6" fill="#374151"/>')
    add(f'<circle cx="{x}" cy="1002" r="10" fill="#E5E7EB"/>')
    text(x, 1034, t, 12, "#E5E7EB", "middle", "bold")
for x, t in ((1150, "USB"), (1230, "COM")):
    add(f'<rect x="{x - 26}" y="{BY1 - 12}" width="52" height="26" rx="8" fill="#9CA3AF" stroke="#4B5563" stroke-width="2"/>')
    text(x, BY1 + 30, t, 13, "#475569", "middle", "bold")
text(1190, BY1 + 52, "USB-C ports (either one for upload)", 13, "#64748B", "middle")

USED_L = {"3V3", "GPIO 4", "GPIO 5", "GPIO 9", "GPIO 10", "GPIO 11", "GPIO 12", "GPIO 13", "GPIO 14", "GPIO 15",
          "GPIO 16", "5V", "GND"}
USED_R = {"GND", "GPIO 21"}
for i, name in enumerate(LEFT):
    used = name in USED_L
    pad(LPAD, py(i), used)
    col = "#FFFFFF" if used else "#6B7280"
    if name in TAG:
        tag(LPAD + 14, py(i), name)
    else:
        text(LPAD + 16, py(i), name, 14, col, weight="bold" if used else "normal")
for i, name in enumerate(RIGHT):
    used = name in USED_R
    pad(RPAD, py(i), used)
    col = "#FFFFFF" if used else "#6B7280"
    if name in TAG:
        tag(RPAD - 14, py(i), name, "end")
    else:
        text(RPAD - 16, py(i), name, 14, col, "end", "bold" if used else "normal")
# pins to keep free
text(LPAD + 72, py(lpin("GPIO 6")), "leave free", 12, "#F59E0B", weight="bold")
for n in ("GPIO 35", "GPIO 36", "GPIO 37"):
    text(RPAD - 84, py(rpin(n)), "PSRAM", 11, "#F59E0B", "end")

# ------------------------------------------------------------------ screen wires
for w in best:
    name, spin, bpin, color, label = w
    x, ys = XS[name], ys_of(w)
    if bpin:
        yt = py(lpin(bpin))
        wire([(SPAD, ys), (x, ys), (x, yt), (LPAD, yt)], color)
        text(LPAD - 22, yt - 13, label, 12, color, "end", "bold")
    else:  # LED: under the board to GPIO 21 on the right header
        yt = py(rpin("GPIO 21"))
        wire([(SPAD, ys), (x, ys), (x, LED_BOTTOM), (1372, LED_BOTTOM), (1372, yt), (RPAD, yt)], color)
        text(1380, yt - 14, "screen LED", 12, color, "start", "bold")
for j, target in JOINS:
    color = next(w[3] for w in WIRES if w[0] == target)
    y = sy(SCREEN.index(j))
    wire([(SPAD, y), (XS[target], y)], color)
    dot(XS[target], y, color)
for k in range(len(SCREEN)):
    pad(SPAD, sy(k))

# ------------------------------------------------------------------ microphone (pins in the board's order)
MX0, MY0, MX1, MY1 = 1500, 140, 1830, 345
MPAD = 1514
MIC = [("AR", None), ("OUT", "GPIO 4"), ("GAIN", "GND"), ("VDD", "3V3"), ("GND", "GND")]


def my(k):
    return 180 + k * 36


add(f'<rect x="{MX0}" y="{MY0}" width="{MX1 - MX0}" height="{MY1 - MY0}" rx="14" fill="#5B21B6"/>')
add(f'<circle cx="{MX1 - 70}" cy="{MY0 + 100}" r="44" fill="#1F2937" stroke="#A78BFA" stroke-width="5"/>')
text(MX1 - 70, MY0 + 100, "MIC", 15, "#E5E7EB", "middle", "bold")
text(MX1 - 70, MY0 + 172, "MAX9814", 15, "#EDE9FE", "middle", "bold")
for k, (name, to) in enumerate(MIC):
    pad(MPAD, my(k), to is not None)
    text(MPAD + 16, my(k), name, 14, "#FFFFFF", weight="bold")
    if to in TAG:
        tag(MPAD + 72, my(k), to)
    elif to is None:
        text(MPAD + 72, my(k), "not connected", 12, "#C4B5FD")

# GPIO 4 (mic) and GPIO 5 (speaker) leave the left header and go over the top of the board.
g4, g5 = py(lpin("GPIO 4")), py(lpin("GPIO 5"))
wire([(LPAD, g4), (1022, g4), (1022, 116), (1410, 116), (1410, my(1)), (MPAD, my(1))], C["MIC"])
wire([(LPAD, g5), (1006, g5), (1006, 100), (1450, 100), (1450, 760), (1490, 760)], C["SPK"])
text(1456, 400, "GPIO 5  →  sound", 13, C["SPK"], weight="bold")
text(1456, 418, "(through the filter)", 12, C["SPK"])
pad(MPAD, my(1))
pad(LPAD, g4)
pad(LPAD, g5)

# ------------------------------------------------------------------ the filter, the amplifier and the speaker
FY = 760
# 1 kΩ resistor
add(f'<rect x="1490" y="{FY - 13}" width="70" height="26" rx="4" fill="#F5DEB3" stroke="#78350F" stroke-width="2"/>')
for x, c in ((1504, "#78350F"), (1516, "#111827"), (1528, "#DC2626")):
    add(f'<rect x="{x}" y="{FY - 13}" width="6" height="26" fill="{c}"/>')
text(1525, FY - 30, "1 kΩ", 15, "#0F172A", "middle", "bold")
wire([(1560, FY), (1600, FY)], C["SPK"])
dot(1600, FY, C["SPK"])
# 1 µF in series to the amplifier input
wire([(1600, FY), (1628, FY)], C["SPK"])
add(f'<line x1="1630" y1="{FY - 18}" x2="1630" y2="{FY + 18}" stroke="#0F172A" stroke-width="5"/>')
add(f'<line x1="1642" y1="{FY - 18}" x2="1642" y2="{FY + 18}" stroke="#0F172A" stroke-width="5"/>')
text(1636, FY - 32, "1 µF", 15, "#0F172A", "middle", "bold")
wire([(1644, FY), (1712, FY)], C["SPK"])
# 22 nF from the middle to GND
wire([(1600, FY), (1600, FY + 34)], C["SPK"])
add(f'<line x1="1582" y1="{FY + 36}" x2="1618" y2="{FY + 36}" stroke="#0F172A" stroke-width="5"/>')
add(f'<line x1="1582" y1="{FY + 48}" x2="1618" y2="{FY + 48}" stroke="#0F172A" stroke-width="5"/>')
text(1626, FY + 42, "22 nF", 15, "#0F172A", weight="bold")
add(f'<line x1="1600" y1="{FY + 50}" x2="1600" y2="{FY + 74}" stroke="#111827" stroke-width="4"/>')
tag(1600, FY + 88, "GND", "start")

AX0, AY0, AX1, AY1 = 1712, 690, 1870, 960
APAD = 1726
add(f'<rect x="{AX0}" y="{AY0}" width="{AX1 - AX0}" height="{AY1 - AY0}" rx="14" fill="#15803D"/>')
text((AX0 + AX1) / 2, AY0 + 24, "PAM8403", 16, "#FFFFFF", "middle", "bold")
text((AX0 + AX1) / 2, AY0 + 44, "amplifier", 13, "#DCFCE7", "middle")
for y, name, to in ((FY, "L-IN", None), (FY + 40, "GND", "GND"), (FY + 80, "5V", "5V"), (FY + 120, "GND", "GND")):
    pad(APAD, y)
    text(APAD + 16, y, name, 14, "#FFFFFF", weight="bold")
    if to:
        tag(APAD + 64, y, to)
# outputs to the speaker
for x, name in ((1762, "L+"), (1834, "L−")):
    pad(x, AY1 - 18)
    text(x, AY1 - 40, name, 14, "#FFFFFF", "middle", "bold")
wire([(1762, AY1 - 18), (1762, 1010)], "#DC2626", 4)
wire([(1834, AY1 - 18), (1834, 1010)], "#111827", 4)
add('<circle cx="1798" cy="1070" r="58" fill="#1F2937" stroke="#9CA3AF" stroke-width="5"/>')
add('<circle cx="1798" cy="1070" r="24" fill="#4B5563"/>')
text(1798, 1148, "Speaker 3 W, 4 or 8 Ω", 14, "#0F172A", "middle", "bold")
text(1880, 1172, "Never connect a speaker wire to GND.", 13, "#B91C1C", "end", "bold")
text(1880, 1196, "Hum when loud? 220 to 470 µF across the amp's 5V and GND.", 13, "#475569", "end")

# ------------------------------------------------------------------ notes
NX, NY, NW = 40, 730, 392
add(f'<rect x="{NX}" y="{NY}" width="{NW}" height="470" rx="14" fill="#F1F5F9" stroke="#CBD5E1" stroke-width="2"/>')
text(NX + 20, NY + 32, "How to read it", 20, "#0F172A", weight="bold")
y = NY + 72
for kind, t in [("3V3", "to a 3V3 pin of the ESP32"), ("5V", "to the 5V pin of the ESP32"),
                ("GND", "to any GND pin (all GNDs together)"), ("dot", "two wires on one ESP32 pin"),
                ("x", "crossing without a dot: not joined")]:
    if kind in TAG:
        tag(NX + 20, y, kind)
    elif kind == "dot":
        dot(NX + 40, y, "#F4511E")
    else:
        add(f'<line x1="{NX + 22}" y1="{y}" x2="{NX + 58}" y2="{y}" stroke="#1E88E5" stroke-width="4"/>')
        add(f'<line x1="{NX + 40}" y1="{y - 16}" x2="{NX + 40}" y2="{y + 16}" stroke="#8E24AA" stroke-width="4"/>')
    text(NX + 82, y, t, 15, "#0F172A")
    y += 38
y += 4
for t in ["• Unplug the USB cable while you wire.",
          "• Follow the pin names printed on your board:",
          "   some boards order the pins differently.",
          "• T_DIN, T_CLK and T_DO share the wire",
          "   of SDI, SCK and SDO.",
          "• GPIO 6: leave free. GPIO 35, 36, 37: PSRAM.",
          "• MAX4466 mic: VCC 3V3, GND, OUT to GPIO 4.",
          "• Screen VCC: 3V3 (5V only if it has a regulator)."]:
    text(NX + (34 if t.startswith("   ") else 20), y, t.strip(), 14, "#334155")
    y += 24

add("</svg>")
open(sys.argv[1], "w").write("\n".join(out))
print("crossings:", crossings(best), "order:", [w[0] for w in best])
