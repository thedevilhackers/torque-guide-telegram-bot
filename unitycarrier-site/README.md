# Unity Carrier website

The public website for Unity Carrier: a home page, a login page, a sign-up page and a browser webphone. It runs on the same server and domain as MagnusBilling (`https://www.unitycarrier.com`).

| Page | Address | What it does |
| --- | --- | --- |
| Home | `/` | What Unity Carrier is, founded 2020, based in the United States, how to use it, FAQ. Four quick boxes at the top: **Log in**, **Create account**, **Top up**, **Webphone**. |
| Log in | `/login/` | Logs in to MagnusBilling and opens the customer panel. **Forgot password?** opens the Telegram bot's password reset. |
| Create account | `/signup/` | Creates a MagnusBilling account and SIP line, using MagnusBilling's own sign-up. |
| Webphone | `/webphone/` | Makes and takes calls in the browser over WebRTC, with a dial pad, mute, hold, in-call keypad, incoming calls and recent calls. |
| SIP trunking | `/sip-trunking/` | For people searching for SIP trunks: Asterisk, FreePBX and 3CX, the trunk settings and where they go in each system. |
| Call center VoIP | `/call-center-voip/` | For call centers: SIP lines for dialers and PBXs, the browser webphone for agents, prepaid spending. |
| Pay with crypto | `/crypto-voip/` | For people looking for VoIP they can pay for with crypto: coins, how a top-up works, questions. |

All pages work on phones, tablets and computers. They support keyboard use and screen readers, and respect reduced motion, high contrast and Windows high-contrast mode.

## Install on the server

Run these as root on the MagnusBilling server. The first command downloads this folder, and the second installs it into the Apache web root:

```bash
cd /root && rm -rf uc-site && mkdir uc-site && curl -fsSL https://github.com/thedevilhackers/torque-guide-telegram-bot/archive/refs/heads/claude/festive-mendel-491a6v.tar.gz | tar -xz -C uc-site --strip-components=1
```

```bash
bash /root/uc-site/unitycarrier-site/install.sh --domain www.unitycarrier.com
```

The installer:

1. Finds the web root Apache uses for the domain (usually `/var/www/html`).
2. Finds the MagnusBilling panel (`/panel/` or `/mbilling/`) and writes it into `uc-assets/config.js`.
3. Shows what it will change and asks before going on.
4. Backs up anything it replaces to `/root/unitycarrier-site-backup-<date>.tar.gz`.
5. Copies `index.html`, `login/`, `signup/`, `webphone/` and `uc-assets/`. It never touches MagnusBilling, `pay/`, the terms site or Asterisk.
6. Checks every page, the panel connection and the webphone port.

To update later, run the same two commands again. Your `uc-assets/config.js` is kept. To undo, run the command the installer prints at the end, for example:

```bash
bash /root/uc-site/unitycarrier-site/install.sh --undo /root/unitycarrier-site-backup-20261211-150417.tar.gz
```

MagnusBilling's old `index.php` (which redirects to the panel) stays in place. Apache shows `index.html` first, so the new home page replaces the redirect.

### HTTPS for the domain without www

If `https://unitycarrier.com` (without www) shows "Not secure", the certificate covers only `www.unitycarrier.com`. This script gives the bare domain its own free Let's Encrypt certificate and sends every visit to `https://www.unitycarrier.com`:

```bash
bash /root/uc-site/unitycarrier-site/https-apex.sh
```

It backs up `/etc/apache2` first, adds one Apache site (`unitycarrier-apex.conf`), and takes `unitycarrier.com` out of another site's `ServerAlias` if it is there. It then tests the result. The certificate renews by itself. `--check` only shows what it would do; `--undo` removes the site again. The DNS of `unitycarrier.com` must point to the server, and port 80 must be open.

## Search engines (SEO)

What the website gives Google and other search engines:

- **Pages:** each page has its own title, description and canonical address. The login and webphone pages are kept out of search results (`noindex`).
- **Pages aimed at real searches:** `/sip-trunking/`, `/call-center-voip/` and `/crypto-voip/`. They link to each other, to sign-up and from the home page.
- **Structured data (schema.org):** your company (Unity Carrier, founded 2020, United States, the Telegram bot), your services, breadcrumbs and the FAQ questions. It is built from the text on the pages, so it always matches what visitors see.
- **Sharing:** a share image (`uc-assets/og-image.jpg`, 1200×630) and title for links posted in Telegram, WhatsApp, Facebook, X and LinkedIn.
- **Icons:** `favicon.ico`, `favicon.svg`, `apple-touch-icon.png` and `site.webmanifest`. Google shows the icon next to your site in its results.
- **`robots.txt` and `sitemap.xml`:** the sitemap lists the public pages. `robots.txt` keeps crawlers out of MagnusBilling and the gateway's private parts.
- **Your domain:** `install.sh --domain` puts your domain in the canonical links, the sitemap and `robots.txt` if it is not `www.unitycarrier.com`.

Nobody can promise a place in Google's results; Google decides. These steps, which only you can do, make the biggest difference:

1. **Google Search Console** (search.google.com/search-console): add the domain `unitycarrier.com` as a *Domain* property. Google shows a TXT record; add it at your domain registrar's DNS. Then open **Sitemaps** and submit `https://www.unitycarrier.com/sitemap.xml`. Search Console then shows which searches find you, and any page problems.
2. **Bing Webmaster Tools** (bing.com/webmasters): sign in and choose **Import from Google Search Console**. This also covers DuckDuckGo and Yahoo.
3. **Links from other sites.** Each one tells Google your site is trusted. Good places: VoIP and telecom directories, PBX and Asterisk/FreePBX forums and communities (answer questions there and mention you when it helps), your Telegram channel and posts, crypto-payment directories, business listings. Never buy links in bulk; Google punishes it.
4. **Keep adding pages.** One useful page a week or a month helps a lot. For example: how to set up a trunk in FreePBX step by step, how to call a given country, how to pay with USDT, your price list. Tell me the topic and I will write the page.
5. **Be patient.** New pages usually take a few weeks to show in Google, and a few months to climb. The niche searches (SIP trunk with crypto payment, prepaid SIP trunk, FreePBX SIP trunk provider) are where a smaller carrier can reach the top first.

## Settings

Edit `/var/www/html/uc-assets/config.js` on the server. You can change the panel path, payment page, terms link, Telegram bot, SIP server shown to customers, and the webphone server.

The home page lists what the customer panel and the Telegram bot can do. Some bot features are optional. If one is off in your bot, set it to `false` under `features` in `config.js` and its lines are hidden: `bankTransfer`, `bundles`, `referrals`, `callRecordings`. If your `config.js` is older and has no `features`, everything is shown. Changes show after a page refresh.

## What MagnusBilling needs

- **Login** uses `index.php/authentication/login`, with the same password hashing and security (CSRF) token as the panel. If two-step login (Google Authenticator) is on for the account, the login page asks for the 6-digit code itself (`authentication/check`, then `authentication/googleAuthenticator`). The first time, it shows the QR code and the key, drawn on the page, so the secret goes to no other website. MagnusBilling skips the code when the same IP already logged in that day.
- **After login** customers go straight to the customer portal of the payment gateway (`panelAddonPath`, `/pay/panel/`): balance, calls, SIP lines, support and top-up in the same look as the payment page. Without the gateway, or if it does not see the login, the classic MagnusBilling panel opens. A link to the portal from a logged-out browser comes back to the login page with `?next=` and returns there after login (only paths on this website are followed).
- **Sign-up** uses `index.php/signup/add`. In MagnusBilling, **Configuration → Config**, `enable_signup` must be `1`, and at least one plan must have **Signup = Yes**. With one plan, the form uses it without asking; with several, customers choose. Customers always choose their own username (5 to 20 letters, numbers, `_ . -`; it is suggested from their Telegram username). MagnusBilling creates the account (status pending) and a SIP line with the same username and password. MagnusBilling requires an email address on every account, so the form still asks for one, but the site sends no email.
- **Activation in Telegram.** New customers type their Telegram username on the sign-up form. After MagnusBilling creates the account, the page logs it in and asks the payment gateway's panel add-on (`/pay/panel/`, setting `panelAddonPath`) for a one-time link `t.me/<bot>?start=a_…`. In Telegram the customer presses **Start**, then **✅ Activate my account**. The bot activates the account, connects that chat to it and tells the admins. The link works once, for 7 days, and only from the Telegram username typed on the form. The page shows "Activated in Telegram" by itself. This needs the gateway version with sign-up activation and Telegram turned on in it. Without it, the page asks the customer to message the bot with their username so an admin can activate the account, and offers **Try again**. Set `panelAddonPath: ""` to hide the Telegram field.
- **Forgot password** sends the customer to the bot (`t.me/<bot>?start=pw`, also `/password` or **👤 My account → 🔑 Panel password**). From the Telegram connected to their account they get a new panel password (🎲) or type their own (✏️). Nothing is emailed.
- **No email.** To stop MagnusBilling from sending email (and from making sign-up wait up to 5 minutes when the mail server cannot be reached), clear its SMTP server: `mysql -u root -p mbilling -e "UPDATE pkg_smtp SET host = '';"`.

## Webphone

The webphone uses [JsSIP](https://jssip.net) 3.13.9 (MIT licence), bundled in `uc-assets/vendor/jssip.min.js`, so no outside script is loaded. It connects to `wss://<website domain>:8089/ws`. For it to work:

1. Asterisk must serve secure WebSockets on port 8089 with a valid certificate for the domain. Run `magnus-webphone/setup.sh --domain www.unitycarrier.com` once (it is on the `claude/inspiring-euler-lb921s` branch). Also open TCP 8089 in your hosting provider's firewall.
2. The customer's SIP line must have **WebRTC = yes** (MagnusBilling: SIP Users, or the Telegram bot's `/webrtc` command), and the line needs the `opus`, `alaw` or `ulaw` codec.

Customers sign in with their SIP username and password. The password is never stored. The username and recent calls are remembered in that browser only.

If Asterisk's certificate is for another name, such as `pay.unitycarrier.com`, the installer notices and points the webphone there. You can also set `webphoneWss` and `webphoneDomain` in `config.js`.
