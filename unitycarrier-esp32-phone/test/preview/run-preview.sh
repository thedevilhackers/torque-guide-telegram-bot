#!/usr/bin/env bash
# Draws every screen of the desk phone into PNG pictures, using the real UI and phone code against a test Asterisk.
#   sudo apt-get install -y asterisk g++ libsdl2-dev python3-pil     then     bash run-preview.sh OUTPUT_DIR
# Needs the LovyanGFX library (Arduino IDE: Library Manager).
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
OUT="$(mkdir -p "${1:-$HERE/out}" && cd "${1:-$HERE/out}" && pwd)"
LGFX_SRC="${LGFX_SRC:-$(find "$HOME/Arduino/libraries" -maxdepth 3 -type d -path '*LovyanGFX/src' | head -n1)}"
[ -d "$LGFX_SRC" ] || { echo "LovyanGFX not found: set LGFX_SRC=/path/to/LovyanGFX/src"; exit 1; }
WORK="$(mktemp -d)"
trap 'asterisk -C "$WORK/asterisk.conf" -rx "core stop now" >/dev/null 2>&1 || true; sleep 1; rm -rf "$WORK"' EXIT

echo "Building LovyanGFX for this computer (about a minute)..."
mkdir -p "$WORK/obj"
for c in "$LGFX_SRC"/lgfx/utility/*.c "$LGFX_SRC"/lgfx/Fonts/efont/*.c "$LGFX_SRC"/lgfx/Fonts/IPA/*.c; do
  [ -f "$c" ] && gcc -O0 -DLGFX_SDL -I"$LGFX_SRC" -c "$c" -o "$WORK/obj/$(basename "$c").o"
done
for cpp in lgfx_v1 lgfx_v1_panel lgfx_v1_platforms lgfx_v1_touch lgfx_fonts LGFXBase; do
  g++ -std=c++17 -O1 -DLGFX_SDL -I"$LGFX_SRC" $(sdl2-config --cflags) -c "$LGFX_SRC/lgfx/v1/$cpp.cpp" -o "$WORK/obj/$cpp.o"
done
g++ -std=c++17 -O1 -DLGFX_SDL -DUC_HOST_PREVIEW='"host_lgfx.h"' -I"$HERE" -I"$LGFX_SRC" $(sdl2-config --cflags) -pthread \
  "$HERE/preview.cpp" "$HERE/stubs.cpp" "$HERE/../../UnityPhone/ui.cpp" "$HERE"/../../UnityPhone/src/core/*.cpp \
  "$WORK"/obj/*.o -o "$WORK/preview" $(sdl2-config --libs)

# The same test Asterisk as run-tests.sh.
mkdir -p "$WORK/etc" "$WORK/db" "$WORK/spool" "$WORK/run" "$WORK/log"
cp "$HERE"/../asterisk/*.conf "$WORK/etc/"
MODDIR="$(dirname "$(find /usr/lib -name chan_pjsip.so -path '*asterisk*' | head -n1)")"
cat > "$WORK/asterisk.conf" <<CONF
[directories]
astetcdir => $WORK/etc
astmoddir => $MODDIR
astvarlibdir => /var/lib/asterisk
astdbdir => $WORK/db
astkeydir => /var/lib/asterisk
astdatadir => /usr/share/asterisk
astagidir => /usr/share/asterisk/agi-bin
astspooldir => $WORK/spool
astrundir => $WORK/run
astlogdir => $WORK/log
astsbindir => /usr/sbin
CONF
asterisk -C "$WORK/asterisk.conf"
for i in $(seq 1 30); do asterisk -C "$WORK/asterisk.conf" -rx "core waitfullybooted" >/dev/null 2>&1 && break; sleep 1; done

"$WORK/preview" "$OUT"
python3 - "$OUT" <<'PY'
import glob, os, sys
from PIL import Image
for f in glob.glob(os.path.join(sys.argv[1], "*.ppm")):
    Image.open(f).save(f[:-4] + ".png")
    os.remove(f)
PY
echo "Pictures in $OUT"
