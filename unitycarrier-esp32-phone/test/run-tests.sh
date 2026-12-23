#!/usr/bin/env bash
# Tests the phone core against a real Asterisk on this computer (PJSIP and MagnusBilling-style chan_sip).
#   sudo apt-get install -y asterisk g++     then     bash run-tests.sh [-v]
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
RUN="$(mktemp -d)"
trap 'asterisk -C "$RUN/asterisk.conf" -rx "core stop now" >/dev/null 2>&1 || true; sleep 1; rm -rf "$RUN"' EXIT
mkdir -p "$RUN/etc" "$RUN/db" "$RUN/spool" "$RUN/run" "$RUN/log"
cp "$HERE"/asterisk/*.conf "$RUN/etc/"
MODDIR="$(dirname "$(find /usr/lib -name chan_pjsip.so -path '*asterisk*' | head -n1)")"
cat > "$RUN/asterisk.conf" <<CONF
[directories]
astetcdir => $RUN/etc
astmoddir => $MODDIR
astvarlibdir => /var/lib/asterisk
astdbdir => $RUN/db
astkeydir => /var/lib/asterisk
astdatadir => /usr/share/asterisk
astagidir => /usr/share/asterisk/agi-bin
astspooldir => $RUN/spool
astrundir => $RUN/run
astlogdir => $RUN/log
astsbindir => /usr/sbin
[options]
documentation_language = en_US
CONF
cp "$RUN/asterisk.conf" "$RUN/etc/asterisk.conf"
asterisk -C "$RUN/asterisk.conf" -vvvv
for i in $(seq 1 30); do
  asterisk -C "$RUN/asterisk.conf" -rx "core waitfullybooted" >/dev/null 2>&1 && break
  sleep 1
done
echo "Asterisk $(asterisk -V | cut -d' ' -f2) is running (PJSIP on 5070, chan_sip on 5080)"
g++ -std=c++17 -O1 -Wall -Wextra -pthread -o "$RUN/phone_test" "$HERE/phone_test.cpp" "$HERE"/../UnityPhone/src/core/*.cpp
asterisk -C "$RUN/asterisk.conf" -rx "core set verbose 5" >/dev/null
status=0
ASTERISK_CMD="asterisk -C $RUN/asterisk.conf" "$RUN/phone_test" "$@" || status=$?
if [ "$status" -ne 0 ]; then
  echo; echo "Asterisk log (last lines):"; grep -E "DTMF end .received|601@|Read|Executing|digits" "$RUN/log/full" | grep -v "declined" | tail -n 40 || true
fi
exit "$status"
