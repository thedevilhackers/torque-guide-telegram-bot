#!/usr/bin/env bash
#
# Makes the bare domain (unitycarrier.com, without www) secure: it gets its own free Let's Encrypt certificate,
# and every visit goes to https://www.unitycarrier.com. Browsers then stop saying "Not secure" for it.
#
# It adds one Apache site file (/etc/apache2/sites-available/unitycarrier-apex.conf) and one certificate, which
# renews by itself. If another site already lists the bare domain as a ServerAlias, that one word is taken out
# there (so this site answers for it). MagnusBilling, the website files and the www site are not changed.
# Before changing anything it backs up /etc/apache2 to /root/unitycarrier-backups/apache-<date>.tar.gz.
#
# Usage:
#   bash https-apex.sh                                        unitycarrier.com -> https://www.unitycarrier.com
#   bash https-apex.sh --domain example.com --to www.example.com
#   bash https-apex.sh --check                                show what would change, change nothing
#   bash https-apex.sh --undo                                 take the site file out again (the certificate is kept)
#
# Options: --yes (no questions)
#
# The domain's DNS (an A record for the bare domain) must point to this server, and port 80 must be open:
# Let's Encrypt checks the domain over plain http before it gives the certificate.

set -Eeuo pipefail

DOMAIN=unitycarrier.com
TARGET=""
ASSUME_YES=0
CHECK_ONLY=0
UNDO=0
APACHE_DIR=/etc/apache2
SITE=unitycarrier-apex
SITE_FILE=$APACHE_DIR/sites-available/$SITE.conf
ACME_ROOT=/var/www/letsencrypt
BACKUP_ROOT=/root/unitycarrier-backups
STAMP=$(date +%Y%m%d-%H%M%S)

if [[ -t 1 ]]; then
    c_blue=$'\e[34m' c_green=$'\e[32m' c_yellow=$'\e[33m' c_red=$'\e[31m' c_bold=$'\e[1m' c_off=$'\e[0m'
else
    c_blue="" c_green="" c_yellow="" c_red="" c_bold="" c_off=""
fi
step() { printf '\n%s==>%s %s\n' "$c_blue" "$c_off" "$*"; }
ok()   { printf '  %s✓%s %s\n' "$c_green" "$c_off" "$*"; }
warn() { printf '  %s!%s %s\n' "$c_yellow" "$c_off" "$*"; }
info() { printf '    %s\n' "$*"; }
die()  { printf '\n%sERROR:%s %s\n' "$c_red" "$c_off" "$*" >&2; exit 1; }
trap 'die "https-apex.sh stopped at line $LINENO."' ERR

usage() { sed -n '3,/^set -E/p' "$0" | sed -n 's/^# \{0,1\}//p'; exit "${1:-0}"; }
while [[ $# -gt 0 ]]; do
    case $1 in
        --domain) DOMAIN=${2:-}; shift 2 ;;
        --domain=*) DOMAIN=${1#*=}; shift ;;
        --to) TARGET=${2:-}; shift 2 ;;
        --to=*) TARGET=${1#*=}; shift ;;
        --check) CHECK_ONLY=1; shift ;;
        --undo) UNDO=1; shift ;;
        --yes|-y) ASSUME_YES=1; shift ;;
        -h|--help) usage 0 ;;
        *) printf 'Unknown option: %s\n\n' "$1" >&2; usage 1 ;;
    esac
done
DOMAIN=$(printf '%s' "$DOMAIN" | tr 'A-Z' 'a-z')
TARGET=$(printf '%s' "${TARGET:-www.$DOMAIN}" | tr 'A-Z' 'a-z')
NAME_RE='^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$'
[[ $DOMAIN =~ $NAME_RE ]] || die "Not a domain name: $DOMAIN"
[[ $TARGET =~ $NAME_RE ]] || die "Not a domain name: $TARGET"
[[ $DOMAIN != "$TARGET" ]] || die "--to must be another name than --domain."

confirm() {
    local reply
    [[ $ASSUME_YES -eq 1 ]] && return 0
    [[ -t 0 ]] || return 1
    read -r -p "  $1 [Y/n]: " reply
    [[ -z $reply || $reply =~ ^[Yy] ]]
}
reload_apache() { systemctl reload apache2 2>/dev/null || apache2ctl graceful; }
configtest() { apache2ctl configtest >/dev/null 2>&1; }

[[ $EUID -eq 0 ]] || die "Run as root: sudo bash $0"
command -v apache2ctl >/dev/null && command -v a2ensite >/dev/null && [[ -d $APACHE_DIR/sites-available ]] \
    || die "Apache (Debian/Ubuntu layout, $APACHE_DIR) was not found."

# ------------------------------------------------------------------ undo

if [[ $UNDO -eq 1 ]]; then
    printf '%sTake out the %s site%s\n' "$c_bold" "$DOMAIN" "$c_off"
    if [[ ! -e $SITE_FILE && ! -e $APACHE_DIR/sites-enabled/$SITE.conf ]]; then
        echo "Nothing to undo: $SITE_FILE is not there."
        exit 0
    fi
    confirm "Remove $SITE_FILE?" || { echo "Nothing changed."; exit 0; }
    a2dissite -q "$SITE" >/dev/null 2>&1 || rm -f "$APACHE_DIR/sites-enabled/$SITE.conf"
    mv "$SITE_FILE" "$SITE_FILE.removed-$STAMP"
    configtest && reload_apache
    ok "Removed (kept as $SITE_FILE.removed-$STAMP)."
    info "The certificate is kept. To delete it too: certbot delete --cert-name $DOMAIN"
    info "A ServerAlias this script took out elsewhere is not put back; your backups are in $BACKUP_ROOT."
    exit 0
fi

printf '%sSecure %s%s: certificate, then every visit goes to https://%s\n' "$c_bold" "$DOMAIN" "$c_off" "$TARGET"

# ------------------------------------------------------------------ checks

step "Apache"
configtest || die "Apache's settings have an error already (run: apache2ctl configtest). Fix that first. Nothing was changed."
ok "Settings are fine"

# The address the www site uses on each port (like *:443), from apache2ctl -S: "target <address> <file> <how>".
vhosts=$(apache2ctl -S 2>/dev/null | awk -v d="$DOMAIN" -v t="$TARGET" '
    function seen(name, how) {
        if (name == d) print "claim", addr, file, how
        if (name == t) print "target", addr, file, how
    }
    /^[^ \t]/ {
        addr = $1
        if ($2 != "is" && $3 ~ /^\(/) { file = $3; gsub(/[()]/, "", file); sub(/:[0-9]+$/, "", file); seen($2, "name") }
        next
    }
    $1 == "port" && $3 == "namevhost" { file = $5; gsub(/[()]/, "", file); sub(/:[0-9]+$/, "", file); seen($4, "name"); next }
    $1 == "alias" { seen($2, "alias") }
')
addr_for() { # $1 port: the address the www site uses on it, else *:port
    local a
    a=$(printf '%s\n' "$vhosts" | awk -v p=":$1" '$1 == "target" && substr($2, length($2) - length(p) + 1) == p { print $2; exit }')
    printf '%s' "${a:-*:$1}"
}
ADDR80=$(addr_for 80)
ADDR443=$(addr_for 443)
# Enabled Apache files that name the bare domain in a ServerName or ServerAlias line (other than this script's).
claims=""
while IFS= read -r f; do
    [[ $(basename "$f") == "$SITE.conf" ]] && continue
    claims+=$(awk -v d="$DOMAIN" -v f="$f" '
        tolower($1) == "servername" || tolower($1) == "serveralias" {
            for (i = 2; i <= NF; i++) if (tolower($i) == d || tolower($i) ~ "^" d ":[0-9]+$") { print (tolower($1) == "servername" ? "name " : "alias ") f; break }
        }' "$f")$'\n'
done < <(find -L "$APACHE_DIR/sites-enabled" "$APACHE_DIR/conf-enabled" -maxdepth 1 -name '*.conf' -type f 2>/dev/null; echo "$APACHE_DIR/apache2.conf")
claims=$(printf '%s' "$claims" | sed '/^$/d' | sort -u)
if printf '%s\n' "$claims" | grep -q '^name '; then
    die "Another site already has ServerName $DOMAIN:
$(printf '%s\n' "$claims" | sed -n 's/^name /         /p')
       That site answers for $DOMAIN, so this script would change nothing. Nothing was changed."
fi
alias_files=$(printf '%s\n' "$claims" | sed -n 's/^alias //p' | sort -u)
if [[ -n $alias_files ]]; then
    warn "$DOMAIN is a ServerAlias in: $(printf '%s ' $alias_files)"
    info "That word is taken out there, so the new site answers for $DOMAIN."
fi
ok "Uses addresses $ADDR80 and $ADDR443 (like $TARGET)"
if ! apache2ctl -M 2>/dev/null | grep -q 'ssl_module'; then
    warn "Apache's SSL module is off; it is turned on (a2enmod ssl)."
fi

step "DNS"
dns=$(getent ahostsv4 "$DOMAIN" 2>/dev/null | awk '{ print $1 }' | sort -u | xargs || true)
myips=$(hostname -I 2>/dev/null | xargs || true)
mine=" $myips "
if [[ -z $dns ]]; then
    die "$DOMAIN has no IPv4 address in DNS. Add an A record for it (the same IP as $TARGET) and run this again."
fi
match=0
for ip in $dns; do [[ $mine == *" $ip "* ]] && match=1; done
if [[ $match -eq 1 ]]; then
    ok "$DOMAIN points to this server ($dns)"
else
    warn "$DOMAIN points to $dns, which is not an address of this network card (${myips:-?})."
    info "That is fine behind NAT. If it is another server, Let's Encrypt will refuse and nothing else changes."
fi

if [[ -d /etc/letsencrypt/live/$DOMAIN ]]; then
    info "A certificate for $DOMAIN exists already; it is reused (and renewed when due)."
fi

if [[ $CHECK_ONLY -eq 1 ]]; then
    printf '\nCheck finished. Nothing was changed. Run again without --check to do it.\n'
    exit 0
fi
confirm "Back up Apache's settings, get the certificate and add the $DOMAIN site?" || { echo "Nothing changed."; exit 0; }

if ! command -v certbot >/dev/null; then
    step "Installing certbot"
    DEBIAN_FRONTEND=noninteractive apt-get install -y -q certbot >/dev/null || die "Could not install certbot. Nothing was changed."
    ok "certbot installed"
fi

# ------------------------------------------------------------------ backup

step "Backup"
mkdir -p "$BACKUP_ROOT" && chmod 700 "$BACKUP_ROOT"
BACKUP=$BACKUP_ROOT/apache-$STAMP.tar.gz
tar -czf "$BACKUP" -C / "${APACHE_DIR#/}"
chmod 600 "$BACKUP"
ok "$BACKUP"
info "Put it back with: tar -xzf $BACKUP -C / && systemctl reload apache2"

restore() {
    warn "$1"
    rm -rf "${APACHE_DIR:?}.failed-$STAMP"
    mv "$APACHE_DIR" "$APACHE_DIR.failed-$STAMP"
    tar -xzf "$BACKUP" -C /
    if configtest; then reload_apache; fi
    die "Apache's settings were put back as they were (the failed ones are in $APACHE_DIR.failed-$STAMP)."
}

# ------------------------------------------------------------------ site, step 1: http only

step "Site for $DOMAIN (http, for the certificate check)"
for f in $alias_files; do
    real=$(readlink -f "$f")
    # Take the one word out of ServerAlias lines; drop a line that is left empty.
    sed -i -E "/^[[:space:]]*ServerAlias([[:space:]]|$)/I { s/([[:space:]])${DOMAIN//./\\.}([[:space:]]|$)/\1\2/g; /^[[:space:]]*ServerAlias[[:space:]]*$/Id }" "$real"
    ok "Took $DOMAIN out of ServerAlias in $real"
done
mkdir -p "$ACME_ROOT/.well-known/acme-challenge"
site_http() {
    cat <<EOF
# $DOMAIN: every visit goes to https://$TARGET. Made by https-apex.sh (undo: bash https-apex.sh --undo).
# Let's Encrypt checks (/.well-known/acme-challenge/) are answered from $ACME_ROOT.
<VirtualHost $ADDR80>
    ServerName $DOMAIN
    DocumentRoot $ACME_ROOT
    <Directory $ACME_ROOT>
        Options None
        AllowOverride None
        Require all granted
    </Directory>
    RedirectMatch 301 "^/(?!\.well-known/acme-challenge/)(.*)\$" "https://$TARGET/\$1"
</VirtualHost>
EOF
}
site_http > "$SITE_FILE"
a2ensite -q "$SITE" >/dev/null
configtest || restore "Apache did not accept the new site."
reload_apache
sleep 2
token=uc-check-$STAMP
echo "$token" > "$ACME_ROOT/.well-known/acme-challenge/$token"
got=$(curl -s --noproxy '*' --max-time 10 --resolve "$DOMAIN:80:127.0.0.1" "http://$DOMAIN/.well-known/acme-challenge/$token" || true)
rm -f "$ACME_ROOT/.well-known/acme-challenge/$token"
if [[ $got == "$token" ]]; then
    ok "http://$DOMAIN answers from this site"
else
    restore "http://$DOMAIN is not answered by the new site (another Apache setting comes first)."
fi

# ------------------------------------------------------------------ certificate

step "Certificate from Let's Encrypt"
extra=()
compgen -G "/etc/letsencrypt/accounts/*/directory/*" >/dev/null || extra+=(--register-unsafely-without-email)
if ! certbot certonly --webroot -w "$ACME_ROOT" -d "$DOMAIN" --cert-name "$DOMAIN" --non-interactive --agree-tos \
        --keep-until-expiring --deploy-hook "systemctl reload apache2" "${extra[@]}"; then
    warn "Let's Encrypt did not give the certificate (its message is above)."
    info "Most often the DNS of $DOMAIN does not point here yet, or port 80 is closed in the firewall."
    info "http://$DOMAIN already goes to https://$TARGET. Run this script again once it is fixed."
    exit 1
fi
CERT=/etc/letsencrypt/live/$DOMAIN
[[ -f $CERT/fullchain.pem && -f $CERT/privkey.pem ]] || restore "The certificate files are missing in $CERT."
ok "Certificate in $CERT (renews by itself)"

# ------------------------------------------------------------------ site, step 2: https

step "Site for $DOMAIN (https)"
apache2ctl -M 2>/dev/null | grep -q 'ssl_module' || a2enmod -q ssl >/dev/null
{
    site_http
    cat <<EOF

<IfModule mod_ssl.c>
<VirtualHost $ADDR443>
    ServerName $DOMAIN
    SSLEngine on
    SSLCertificateFile $CERT/fullchain.pem
    SSLCertificateKeyFile $CERT/privkey.pem
EOF
    [[ -f /etc/letsencrypt/options-ssl-apache.conf ]] && echo "    Include /etc/letsencrypt/options-ssl-apache.conf"
    cat <<EOF
    Redirect permanent / https://$TARGET/
</VirtualHost>
</IfModule>
EOF
} > "$SITE_FILE"
configtest || restore "Apache did not accept the https part."
reload_apache
sleep 2

step "Test"
res=$(curl -s --noproxy '*' --max-time 15 --resolve "$DOMAIN:443:127.0.0.1" -o /dev/null -w '%{http_code} %{redirect_url}' "https://$DOMAIN/" 2>/dev/null || true)
if [[ $res == "301 https://$TARGET/" ]]; then
    ok "https://$DOMAIN has a valid certificate and goes to https://$TARGET/"
else
    warn "https://$DOMAIN answered \"${res:-no valid certificate}\"; expected a move to https://$TARGET/."
fi
res=$(curl -s --noproxy '*' --max-time 15 --resolve "$DOMAIN:80:127.0.0.1" -o /dev/null -w '%{http_code} %{redirect_url}' "http://$DOMAIN/terms?x=1" 2>/dev/null || true)
[[ $res == "301 https://$TARGET/terms?x=1" ]] && ok "http://$DOMAIN goes to https://$TARGET too" || warn "http://$DOMAIN answered \"$res\""
res=$(curl -s --noproxy '*' --max-time 15 --resolve "$TARGET:80:127.0.0.1" -o /dev/null -w '%{http_code} %{redirect_url}' "http://$TARGET/" 2>/dev/null || true)
if [[ $res != 30[1278]\ https://* ]]; then
    warn "http://$TARGET (without https) answered \"$res\" and does not move to https."
    info "To fix that too: certbot --apache -d $TARGET --redirect"
fi

cat <<EOF

${c_green}Done.${c_off} Open https://$DOMAIN: it goes to https://$TARGET with a padlock.
If Chrome still shows "Not secure", the warning was skipped once on that computer: in Chrome open the
padlock (or "Not secure") left of the address, Site settings, and turn warnings back on; or close and
reopen Chrome.

  Backup:  $BACKUP
  Undo:    bash $(cd "$(dirname "$0")" && pwd)/https-apex.sh --undo
EOF
