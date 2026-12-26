#!/usr/bin/env bash
# Installs the Unity Carrier website (home, solution pages, login, sign-up and webphone pages) into the Apache web root.
# It only adds or replaces: index.html, login/, signup/, webphone/, uc-assets/, the solution pages (sip-trunking/,
# call-center-voip/, crypto-voip/) and the files search engines read (robots.txt, sitemap.xml, icons).
# It never touches MagnusBilling (mbilling/ or panel/), the payment gateway (pay/) or the terms site.
#
#   bash install.sh --domain www.unitycarrier.com
#
# Options:
#   --domain NAME   Website domain (default: www.unitycarrier.com)
#   --root DIR      Web root folder (default: the DocumentRoot Apache uses for the domain, else /var/www/html)
#   --panel PATH    MagnusBilling panel path, such as /panel/ or /mbilling/ (default: found automatically)
#   --yes           Do not ask before installing
#   --undo FILE     Put back the files from a backup this script made, then exit
set -euo pipefail

DOMAIN="www.unitycarrier.com"
ROOT=""
PANEL=""
YES=0
UNDO=""
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ITEMS=(index.html login signup webphone uc-assets sip-trunking call-center-voip crypto-voip
  robots.txt sitemap.xml favicon.ico favicon.svg apple-touch-icon.png site.webmanifest)

say()  { printf '\033[1;36m==>\033[0m %s\n' "$*"; }
ok()   { printf '\033[1;32m OK\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m !!\033[0m %s\n' "$*"; }
die()  { printf '\033[1;31mERR\033[0m %s\n' "$*" >&2; exit 1; }

while [ $# -gt 0 ]; do
  case "$1" in
    --domain) DOMAIN="${2:?}"; shift 2 ;;
    --root) ROOT="${2:?}"; shift 2 ;;
    --panel) PANEL="${2:?}"; shift 2 ;;
    --yes|-y) YES=1; shift ;;
    --undo) UNDO="${2:?}"; shift 2 ;;
    -h|--help) sed -n '2,15p' "$0"; exit 0 ;;
    *) die "Unknown option: $1 (see --help)" ;;
  esac
done

[ "$(id -u)" -eq 0 ] || die "Run this as root (sudo bash install.sh ...)."
command -v curl >/dev/null || die "curl is missing: apt-get install -y curl"

# ------------------------------------------------------------------ web root
if [ -z "$ROOT" ]; then
  conf="$(grep -rlsiE "^\s*Server(Name|Alias)\s.*\b${DOMAIN//./\\.}\b" /etc/apache2/sites-enabled/ /etc/httpd/conf.d/ 2>/dev/null | head -n1 || true)"
  if [ -n "$conf" ]; then
    ROOT="$(awk 'tolower($1)=="documentroot"{gsub(/"/,"",$2); print $2; exit}' "$conf")"
    [ -n "$ROOT" ] && say "Apache site for $DOMAIN: $conf (web root $ROOT)"
  fi
  ROOT="${ROOT:-/var/www/html}"
fi
ROOT="${ROOT%/}"
[ -d "$ROOT" ] || die "Web root $ROOT does not exist. Use --root /path/to/webroot."

# ------------------------------------------------------------------ undo
if [ -n "$UNDO" ]; then
  [ -f "$UNDO" ] || die "Backup $UNDO not found."
  say "Restoring $UNDO into $ROOT"
  for item in "${ITEMS[@]}"; do rm -rf "${ROOT:?}/$item"; done
  tar -xzf "$UNDO" -C "$ROOT"
  ok "Restored. Files that were not there before the install have been removed."
  exit 0
fi

for item in "${ITEMS[@]}"; do
  [ -e "$SRC/$item" ] || die "Missing $SRC/$item. Run this script from the unitycarrier-site folder you downloaded."
done

# ------------------------------------------------------------------ panel path
probe() { # path -> 0 if the MagnusBilling settings script answers there
  local pattern='window\.(CSRF_TOKEN|lang)\s*='
  curl -sk --max-time 10 --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN${1}index.php" 2>/dev/null | grep -qE "$pattern" ||
    curl -s --max-time 10 --resolve "$DOMAIN:80:127.0.0.1" "http://$DOMAIN${1}index.php" 2>/dev/null | grep -qE "$pattern"
}
if [ -z "$PANEL" ]; then
  for candidate in /panel/ /mbilling/; do
    if probe "$candidate"; then PANEL="$candidate"; break; fi
  done
  if [ -z "$PANEL" ]; then
    PANEL="/panel/"
    warn "Could not reach MagnusBilling at https://$DOMAIN/panel/ or /mbilling/. Using /panel/; change panelPath in uc-assets/config.js if that is wrong."
  else
    ok "MagnusBilling panel found at https://$DOMAIN$PANEL"
  fi
fi
case "$PANEL" in /*/) ;; *) PANEL="/${PANEL#/}"; PANEL="${PANEL%/}/" ;; esac

# ------------------------------------------------------------------ webphone server certificate
WSS_DOMAIN=""
if [ -r /etc/asterisk/keys/webphone.crt ] && command -v openssl >/dev/null; then
  names="$(openssl x509 -in /etc/asterisk/keys/webphone.crt -noout -text 2>/dev/null | grep -oE 'DNS:[^,[:space:]]+' | sed 's/DNS://' || true)"
  if [ -n "$names" ] && ! printf '%s\n' "$names" | grep -qxF "$DOMAIN"; then
    WSS_DOMAIN="$(printf '%s\n' "$names" | head -n1)"
    warn "The webphone certificate is for $WSS_DOMAIN, not $DOMAIN. The webphone will connect to wss://$WSS_DOMAIN:8089/ws."
  fi
fi

# ------------------------------------------------------------------ confirm
existing=()
for item in "${ITEMS[@]}"; do [ -e "$ROOT/$item" ] && existing+=("$item"); done
echo
say "Install the Unity Carrier website"
echo "    From:        $SRC"
echo "    Into:        $ROOT"
echo "    Website:     https://$DOMAIN/"
echo "    Panel path:  $PANEL"
echo "    Replaces:    ${existing[*]:-nothing (all new)}"
echo "    Not touched: MagnusBilling, pay/, terms site, Asterisk"
if [ "$YES" -ne 1 ]; then
  read -r -p "Continue? [y/N] " answer
  case "$answer" in y|Y|yes|YES) ;; *) die "Cancelled. Nothing was changed." ;; esac
fi

# ------------------------------------------------------------------ backup and copy
stamp="$(date +%Y%m%d-%H%M%S)"
BACKUP="/root/unitycarrier-site-backup-$stamp.tar.gz"
if [ "${#existing[@]}" -gt 0 ]; then
  tar -czf "$BACKUP" -C "$ROOT" "${existing[@]}"
else
  tar -czf "$BACKUP" -T /dev/null
fi
ok "Backup saved: $BACKUP"

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
cp -R "${ITEMS[@]/#/$SRC/}" "$stage/"
# Settings for this server.
sed -i "s#panelPath: \"[^\"]*\"#panelPath: \"$PANEL\"#" "$stage/uc-assets/config.js"
# Search engines get this server's own address in canonical links, the sitemap and robots.txt.
if [ "$DOMAIN" != "www.unitycarrier.com" ]; then
  find "$stage" -type f \( -name '*.html' -o -name 'sitemap.xml' -o -name 'robots.txt' \) \
    -exec sed -i "s#https://www\.unitycarrier\.com#https://$DOMAIN#g" {} +
fi
if [ -n "$WSS_DOMAIN" ]; then
  sed -i "s#webphoneWss: \"[^\"]*\"#webphoneWss: \"wss://$WSS_DOMAIN:8089/ws\"#; s#webphoneDomain: \"[^\"]*\"#webphoneDomain: \"$WSS_DOMAIN\"#" "$stage/uc-assets/config.js"
fi
# On an update, keep this server's settings file (it may have your own changes).
if [ -f "$ROOT/uc-assets/config.js" ]; then
  cp "$ROOT/uc-assets/config.js" "$stage/uc-assets/config.js"
  warn "Kept your existing settings in $ROOT/uc-assets/config.js."
fi
find "$stage" -type d -exec chmod 755 {} +
find "$stage" -type f -exec chmod 644 {} +
for item in "${ITEMS[@]}"; do
  rm -rf "${ROOT:?}/$item"
  cp -R "$stage/$item" "$ROOT/$item"
done
ok "Files copied into $ROOT"

if [ -e "$ROOT/index.htm" ]; then
  warn "$ROOT/index.htm exists and Apache may show it instead of index.html. Rename it if the old page still shows."
fi

# ------------------------------------------------------------------ checks
check() { curl -sk --max-time 10 --resolve "$DOMAIN:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$DOMAIN$1" 2>/dev/null || true; }
echo
say "Checking"
for page in / /sip-trunking/ /call-center-voip/ /crypto-voip/ /login/ /signup/ /webphone/ /robots.txt /sitemap.xml /favicon.ico /uc-assets/vendor/jssip.min.js; do
  code="$(check "$page")"
  if [ "$code" = "200" ]; then ok "https://$DOMAIN$page"; else warn "https://$DOMAIN$page answered $code"; fi
done
if probe "$PANEL"; then ok "Login and sign-up can reach MagnusBilling at $PANEL"; else warn "MagnusBilling did not answer at https://$DOMAIN${PANEL}index.php"; fi
wss_host="${WSS_DOMAIN:-$DOMAIN}"
ws_code="$(curl -s --max-time 8 --resolve "$wss_host:8089:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$wss_host:8089/ws" 2>/dev/null || true)"
if [ "$ws_code" = "426" ]; then
  ok "Webphone server wss://$wss_host:8089/ws is ready"
else
  warn "Webphone server wss://$wss_host:8089/ws is not ready (answer: ${ws_code:-none})."
  warn "Run magnus-webphone/setup.sh --domain $wss_host once, and open TCP port 8089 in your firewall."
fi

echo
ok "Done. Open https://$DOMAIN/"
echo "    To undo: bash $SRC/install.sh --root $ROOT --undo $BACKUP"
