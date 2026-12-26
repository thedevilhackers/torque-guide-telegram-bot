# MagnusBilling × OxaPay top-up gateway

A small PHP website, JSON API and Telegram bot. Customers use it to add balance to their MagnusBilling account with crypto through OxaPay.

```
Customer enters username + amount  (website, Telegram or your own app via the API)
        │
        ▼
Gateway checks the username in MagnusBilling ──► creates an OxaPay invoice ──► redirects to OxaPay
        │
        ▼
OxaPay calls webhook.php (HMAC-signed) ──► gateway re-checks the payment with OxaPay's API
        │
        ▼
Gateway adds the credit in MagnusBilling (a "refill"), exactly once ──► Telegram notifications
```

Features:

- **Website**: a black-and-gold "luxury" top-up page (or a light "classic" theme) with:
  - a live username check, quick amounts and a bonus preview
  - an optional promo banner
  - accepted-coin badges and an FAQ
  - a "Check a payment" box
  - a remembered username
- **Status page**: updates itself and has an invoice countdown, copy order ID, print receipt and **Notify me on Telegram**.
- **Prefilled links**: `https://pay.unitycarrier.com/pay/?username=100234&amount=25`
- **JSON API**: create payments and check order status from WHMCS, your CRM, another bot or your main website.
- **Telegram bot**:
  - Customers get a menu (Top up · My payments · Help), one-tap repeat top-ups, and a message when the credit is added.
  - Admins get payment alerts. They can also look up orders, add or remove balance, credit an order by hand, and change SIP caller IDs, each with a Confirm button.
- **Automatic jobs** run every 5 minutes:
  - unpaid orders are re-checked, so a payment whose OxaPay notice was missed still gets credited
  - **low-balance alerts** go to linked customers
  - a **daily report** goes to admins
  - **health alerts** fire when MagnusBilling or OxaPay stop answering
- **Customer extras**:
  - 🆘 support chat
  - 🏦 bank transfer with receipt approval
  - 🎟 promo codes on the website and in the bot
  - 📞 call history, and for customers you choose: every call, failed calls and call recordings to download
- **Admin extras**:
  - block or unblock accounts
  - new SIP password
  - WebRTC on or off per SIP line, so customers can call from the browser
  - call recording and detailed call records (CDR) on or off per customer
  - change plan
  - live calls
  - recent and failed calls: who called, which country, and why calls failed
  - promo code management
  - view-only admins
- **Settings in one file**: name, colours, currency, min/max, preset amounts, credit rate, bonus tiers, invoice lifetime, who pays the fee, and more.
- **Safe crediting**: webhooks are checked with HMAC and re-checked with OxaPay's API. Each order is credited once, even if OxaPay sends the webhook several times or MagnusBilling times out mid-request.
- No Composer and no framework: plain PHP 7.4+ with the `curl` extension and either SQLite or MySQL.

## Upgrading an existing install

This adds the new admin commands and redesign. It keeps your settings, payment records and HTTPS:

```bash
cd /root/unitycarrier-src && git pull
```

```bash
bash /root/unitycarrier-src/magnus-oxapay-gateway/install.sh --yes
```

The installer also gives the gateway's MagnusBilling API key the **update** permission that `/callerid` needs, and adds the new options (`theme`, `announcement`, `coins`) to `config.php`.

## 1. Install on your MagnusBilling server (one command)

`install.sh` installs the gateway on a server that already runs MagnusBilling 7 or 8 on Debian 11, 12 or 13, for example Unity Carrier's server `212.113.119.248`. It doesn't modify MagnusBilling's files, Asterisk or the firewall, and you can safely run it again.

Before you start, have these ready:

- **OxaPay merchant API key**: OxaPay dashboard → Merchant Service → Generate API key. You can also add it later.
- **Optional:** a domain for HTTPS, for example `pay.unitycarrier.com`, with a DNS **A record** pointing to `212.113.119.248`.
- **Optional:** a Telegram bot token from [@BotFather](https://t.me/BotFather).

Log in to the server as root over SSH and download the code. GitHub asks for your username and a personal access token if the repository is private.

```bash
cd /root
git clone -b claude/inspiring-euler-lb921s https://github.com/thedevilhackers/torque-guide-telegram-bot.git unitycarrier-src
```

Alternatively, download the branch as a ZIP from GitHub, upload it to `/root` with WinSCP, and unzip it.

Run the installer and answer its questions. Pressing Enter accepts the value in brackets.

```bash
bash /root/unitycarrier-src/magnus-oxapay-gateway/install.sh
```

```
==> Checking the server
  ✓ Debian GNU/Linux 13 (trixie)
  ✓ MagnusBilling, Apache and PHP 8.4 found
==> Settings
  Company name [Unity Carrier]:
  Public IP of this server [212.113.119.248]:
  Domain for the payment page (leave empty to use the IP): pay.unitycarrier.com
  OxaPay merchant API key (can be added later): ********
  Start in OxaPay test mode (sandbox, no real money)? [y/N]: y
  Telegram bot token: ********
==> Configuring (MagnusBilling API key, OxaPay, Telegram)
  ✓ Created a MagnusBilling API key for admin 'root' (create + read, 127.0.0.1 only)
  ✓ MagnusBilling API works at http://127.0.0.1/mbilling
...
Unity Carrier top-up gateway is installed.
  Payment page:     https://pay.unitycarrier.com/pay/
```

What the installer does:

| Step | Details |
| --- | --- |
| Files | Copies the app to `/var/www/unitycarrier-pay`. Only its `public/` folder is published, at `/pay`, through the link `/var/www/html/pay`. `config.php` (mode 640) and `data/` (www-data, mode 750) stay out of reach of the web. |
| MagnusBilling | Adds one API key to **Settings → API** with **create + read** permission, usable from `127.0.0.1` only. The installer reads the database login from `/etc/asterisk/res_config_mysql.conf`. |
| Domain | If the domain resolves to this server, it adds an Apache site for it and offers a free Let's Encrypt certificate. No redirect is added, and the existing IP access and `/mbilling` keep working. Without a domain, the page runs at `http://212.113.119.248/pay/`. |
| Telegram | With HTTPS the bot uses a webhook. Without HTTPS, the installer creates a `unitycarrier-pay-bot` systemd service that uses long polling. |
| Check | Ends with `bin/cli.php check`, which tests the database, MagnusBilling API, OxaPay key and Telegram. |

Common follow-ups. The installed copy includes the installer, so you can run these from anywhere as `bash /var/www/unitycarrier-pay/install.sh ...`:

- **Change settings** (amounts, bonus, colours, test/live): edit `/var/www/unitycarrier-pay/config.php`, then run the installer again. Your edits are kept.
- **Go live after testing**:

  ```bash
  bash install.sh --live
  ```

- **Add HTTPS later**:

  ```bash
  bash install.sh --domain pay.unitycarrier.com
  ```

- **Update to a newer version**: run `git pull` in `/root/unitycarrier-src`, then run `/root/unitycarrier-src/magnus-oxapay-gateway/install.sh` again.
- **Remove it**: this removes the page, the bot service and the Magnus API key, and keeps the payment records.

  ```bash
  bash install.sh --uninstall
  ```

  Add `--purge` to delete the records too.

- **Unattended install**:

  ```bash
  bash install.sh --yes --company "Unity Carrier" --ip 212.113.119.248 --oxapay-key KEY --sandbox
  ```

### Manual install

If you'd rather not use the installer:

1. Copy the folder to `/var/www/unitycarrier-pay` and run `cp config.example.php config.php`.
2. Fix ownership and permissions:

   ```bash
   chown -R www-data:www-data data
   chmod 750 data
   chown root:www-data config.php
   chmod 640 config.php
   ```

3. Link only `public/`:

   ```bash
   ln -s /var/www/unitycarrier-pay/public /var/www/html/pay
   ```

4. Create the API key yourself: **Settings → API → Add**, with these settings:
   - user `root`
   - a random key and a different random secret, 15+ characters, no spaces
   - action `cr`
   - allowed IPs `127.0.0.1`
   - status active

   Then put the key and secret in `config.php` under `magnus`.

> Never put the whole folder inside `/var/www/html`. Only `public/` may be reachable from the web.

## 3. Create the OxaPay merchant key

In the OxaPay dashboard, open **Merchant Service** and generate a **Merchant API key**. Put it in `oxapay.merchant_api_key`. You don't need to set a callback URL in the dashboard: the gateway sends `https://www.unitycarrier.com/pay/webhook.php` with every invoice.

Set `'sandbox' => true` while you test. In sandbox mode, invoices use OxaPay's test environment and no real coins move.

## 4. Check the setup

The installer runs this check at the end. Run it again any time with:

```bash
php /var/www/unitycarrier-pay/bin/cli.php check
```

```
[ OK ] Database - sqlite
[ OK ] Public URL - https://www.unitycarrier.com/pay
[ OK ] MagnusBilling API - user + refill read OK, sample user 100234
[ OK ] OxaPay API key - accepted
[ OK ] Telegram bot - @UnityCarrierBot
```

Open `https://www.unitycarrier.com/pay/`, enter a username and an amount, and pay a sandbox invoice. The balance in MagnusBilling should go up, and the refill appears under **Billing → Refills** with the description `OxaPay top-up #<order> (track <id>)`.

## 5. Telegram bot (optional)

1. Message [@BotFather](https://t.me/BotFather), send `/newbot`, and copy the token.
2. Run `bash install.sh` and paste the token when asked. The installer connects the bot: through a webhook with HTTPS, or through the `unitycarrier-pay-bot` service without it.
3. Send `/id` to your bot. Run `bash install.sh` again and enter that number as the admin chat ID. That chat then gets payment alerts and the admin commands.

| Who | Command | What it does |
| --- | --- | --- |
| Everyone | `/topup` | Asks for the username, then the amount (buttons or typed), and returns a **Pay** button |
| Everyone | `/topup 100234 25` | Same, in one line |
| Everyone | Menu buttons **💳 Top up**, **🧾 My payments**, **❓ Help** | Always shown under the chat box |
| Everyone | `/myorders` | This chat's last 5 payments, with **Pay** buttons for unpaid ones |
| Everyone | `/status <order>` | Payment status |
| Everyone | `/cancel`, `/help`, `/id` | |
| Admin | `/recent`, `/find <username>` | Latest orders, or all orders of one account |
| Admin | `/order <id>` | Order details, including OxaPay status and the last error |
| Admin | `/retry <id>` | Re-checks with OxaPay, or retries the credit for a paid order |
| Admin | `/markpaid <id>` | Credits an order by hand, for example after the customer paid you another way |
| Admin | `/balance <username>` | Current MagnusBilling balance |
| Admin | `/addcredit <username> <amount> [note]` | Adds balance (a MagnusBilling refill noted "Telegram admin @you: note") |
| Admin | `/removecredit <username> <amount> [note]` | Removes balance the same way |
| Admin | `/sip <sip or username>` | Lists SIP accounts with their caller ID |
| Admin | `/callerid <sip> <number>` | Changes a SIP account's caller ID (digits, optional +). MagnusBilling regenerates its SIP config right away. |
| Admin | `/recording <username> [on\|off]` | Shows or changes call recording for all SIP lines of a customer. See [Call recording](#call-recording-and-call-records-per-customer). |
| Admin | `/cdr <username> [on\|off]` | Shows or changes the detailed call records (with recordings) in that customer's bot |
| Admin | `/cidaccess <username> [on\|off]` | Lets that customer change the caller ID of their own SIP lines (panel and bot), or locks it again. See [Caller ID changes by customers](#caller-id-changes-by-customers) |
| Admin | `/webrtc <sip or username> [on\|off]` | Shows or changes WebRTC (browser calling) for SIP lines. See [WebRTC from the bot](#webrtc-browser-calling-from-the-bot). |
| Admin | `/stats` | Credited totals for today, 7 days and 30 days |

**Admin panel (buttons, no typing):** admins see a **🛠 Admin panel** button in the bot menu (or send `/admin`). It opens these buttons:

| Button | What it does |
| --- | --- |
| 📋 Recent orders | Latest orders. Tap one to open it with **Re-check**, **Mark paid** and **Account** buttons. |
| 📊 Stats | Credited totals |
| 👤 Account | Asks for a username, then shows balance, SIP accounts, caller IDs and latest top-ups, with **Add credit**, **Remove credit**, **Caller ID** and **All orders** buttons |
| 🔍 Find orders | All orders of an account |
| ➕ Add credit / ➖ Remove credit | Asks for the username, then offers amount buttons (5, 10, 25, 50, 100). You can also type an amount with a note, e.g. `25 bank transfer`. |
| ☎️ SIP accounts / 📞 Caller ID | Asks for a SIP or account username, then for the new caller ID |
| ✅ Mark an order paid | Lists unpaid orders to tap, or accepts an order ID |
| 🌐 WebRTC | Asks for a SIP or account username, then shows each line's WebRTC setting with an **Enable** or **Disable** button |
| 🎙 Recording & CDR | Asks for a username, then shows whether that customer's calls are recorded and whether their bot shows call records, with a button to switch each |
| ⚙️ Settings | Change the **minimum** and **maximum** top-up and the **currency** (EUR, USD or GBP), or reset to `config.php`. Changes apply to the website and bot immediately. |

Settings changed in Telegram are stored in the gateway's database and take priority over `config.php`. Tap **↩️ Reset to config.php** to go back to the file's values. `php bin/cli.php check` shows the values in use.

**👥 Customers:**

- **➕ New customer** creates the MagnusBilling account and its SIP account in four steps. It asks for the username (or automatic), password (or generated), email and plan, then shows a Confirm step.
- After creating the account, the bot shows the login details and a **Telegram invite link** with a **📤 Share invite** button.
- **🔗 Telegram invite** makes the same kind of link for an existing account. You'll also find it on every 👤 Account card.
- When the customer opens the link, their Telegram is linked to that account. Links work once and expire after 7 days, so nobody can attach themselves to someone else's account.
- Linked customers get **👤 My account** (balance, caller IDs, latest top-ups, one-tap **Top up this account**, **Unlink**, and **📞 Change caller ID** when you allowed it). They also get a message for every credit added to their account, including payments made on the website.
- **📇 Linked customers** lists who is linked, with a quick **✉️ Message** button.

**📣 Send message:**

- Choose **👤 One customer** (by username, if linked), **🔗 All linked customers**, or **👥 Everyone who used the bot**.
- Type the message, check the preview, then tap **Confirm**.
- The bot reports how many people received it. People who blocked the bot are skipped next time.

By default, MagnusBilling only creates accounts through the API when the email is unique, and an empty email counts as one. If you create customers without an email, set **Settings → Configuration → "API allow multiple user/email" = 1** in MagnusBilling.

Payment alerts carry buttons too:

- **New top-up**: **Account**
- **Credit failed** and **Held for review**: **Re-check** and **Mark paid**

**More admin panel buttons:**

| Button | What it does |
| --- | --- |
| 📞 Live calls | Calls in progress: SIP account, number dialled, duration, status. Has a **Refresh** button. |
| 📜 Recent calls | The latest answered calls (`pkg_cdr`), 10 at a time with **⬅️ Older**. Each call shows the time, the customer (and their SIP account if it differs), the country with its flag and the plan's destination name, the number, the length and the cost. The top line has today's totals and the share of calls answered. `/calls username` shows one customer. |
| ❌ Failed calls | The latest failed calls (`pkg_cdr_failed`): who, which country, the number, why it failed (busy, no answer, congestion, unavailable, plus the hangup cause such as "34: no circuit available") and the trunk it went through. `/failed username` shows one customer. **🌍 By country today** lists each country's answered calls, minutes, cost, failed calls and answer rate. |
| 🎟 Promo codes | Lists codes with how often each was used. **➕ New promo code** asks for code, percent, number of uses and days valid. Share a code as `https://…/pay/?promo=CODE`. |
| 🏦 Bank transfers | Transfers waiting for approval, with **Approve** and **Reject**. Turn bank transfer on in ⚙️ Settings → 🏦 Bank details. |
| 📊 Report now | Sends the daily report immediately |
| ⚙️ Settings | Minimum, maximum, currency, 🪫 low-balance alert threshold (0 = off; customers can choose their own level in the panel), 📊 daily report hour (or off), 🏦 bank details (or off) |

**Account card buttons:** ⛔ Block / ✅ Unblock, 🔑 SIP password (type one or generate), 🌐 Enable / Disable WebRTC (next to each line's caller ID), 🎙 Enable / Disable recording, 📜 Enable / Disable CDR, 📦 Change plan, 📞 Calls, 🔗 Telegram invite, ✉️ Message.

#### WebRTC (browser calling) from the bot

MagnusBilling 8 has a **WebRTC** setting on each SIP line. With it on, the customer can call from the browser: in the customer panel, **SIP Users** → select the line → **Webphone**. Admins can turn it on or off from the account card, the **🌐 WebRTC** panel button or `/webrtc 100234 on`. Every change asks for confirmation.

- **SIP apps on that line stop working while it's on.** WebRTC makes Asterisk require encrypted browser audio on the line. Zoiper, MicroSIP and similar apps can still log in, but their calls fail. If a customer wants both, give the browser a separate SIP line (MagnusBilling → SIP Users → Add).
- **Codecs are fixed if needed.** If the line only has codecs a browser can't use (such as `g729` or `gsm`), turning WebRTC on adds `alaw,ulaw`. Lines that already have `opus`, `alaw`, `ulaw` or `g722` are not changed.
- **The customer is told.** Linked customers get a Telegram message with how to open the Webphone and an **Open the panel** button. Other admins are told too.
- **The server must be ready once.** If the Webphone says *Unable to connect to WSS*, run `magnus-webphone/setup.sh` on the server (see `magnus-webphone/README.md`).
- On MagnusBilling versions without the setting, the bot says so and changes nothing.

#### Call recording and call records per customer

Both are off for everyone until an admin turns them on for a customer: on the account card (**🎙 Enable recording**, **📜 Enable CDR**), with the **🎙 Recording & CDR** panel button, or with `/recording 100234 on` and `/cdr 100234 on`. Every change asks for confirmation, and the customer is told on Telegram if their Telegram is linked.

- **🎙 Recording** sets MagnusBilling's **Record call** on every SIP line of that customer. Asterisk then saves each call in `/var/spool/asterisk/monitor/<username>/`. Turning it off keeps the recordings made so far.
- **📜 CDR** changes the customer's **📞 My calls** in the bot. Instead of the short list, they see every answered call page by page, with the country, length and cost, and a ❌ **Failed calls** page that says why calls failed. Recorded calls get a 🎙 number to tap for the recording. Customers only ever see and download their own calls, up to 30 recordings an hour.
- **Admins** see the 🎙 numbers in `/calls` too, and can tap them to get any recording. View-only admins see which calls are recorded, but can't download recordings or change anything.
- **Playing the files.** If `ffmpeg` is installed on the server (`apt-get install -y ffmpeg`), the bot sends each recording as a small MP3 that plays inside Telegram. Without it, the bot sends the file as MagnusBilling saved it. In that case, turning recording on also changes the customer's recording format from GSM to WAV, so the files play on phones. WAV takes about 1 MB per call minute.
- **Size.** Telegram bots can send files up to 50 MB. A longer recording can still be downloaded in the MagnusBilling panel (**CDR** → select the call → **Download REC**).
- **Disk and backups.** Recordings use disk space on the MagnusBilling server and are **not** in the nightly backup. MagnusBilling can limit the space per customer (Users → Disk space).
- **The law.** Some countries require telling the other person that a call is recorded. Make sure your customers know when their calls are recorded.

Two optional settings under `magnus` in `config.php`: `recordings_dir` (default `/var/spool/asterisk/monitor`) and `ffmpeg` (path to ffmpeg; `''` never converts; by default `/usr/bin/ffmpeg` is used if it exists).

#### Caller ID changes by customers

Customers cannot change their caller ID until an admin allows it for their account:

- **In the bot:** the account card's **📞 Let customer change caller ID** button (it then reads **📞 Lock caller ID**), or `/cidaccess 100234 on` / `off`. It asks for confirmation, and the customer is told on Telegram.
- **In the panel:** **📞 Allow caller ID** / **📞 Lock caller ID** on the customer in 👥 Customers. A **📞 Own caller ID** badge shows who may change it.

What the customer can then do:

- **In the panel:** ☎️ SIP lines shows **✏️ Change** next to the caller ID of each of their lines.
- **In the bot:** 👤 My account → **📞 Change caller ID**. They pick the line, if they have several, and type the number.
- The number must be 3 to 20 digits and may start with +. Spaces, brackets and dashes are removed.
- They can change only their own lines, at most 10 times an hour.
- Every change goes to the admins in Telegram (old number → new number) and into 🧾 Activity.

Locking it keeps the current caller ID. Only allow it for customers you trust, because they can show any number.

Admins can also change any customer's caller ID themselves: `/callerid <sip> <number>` in the bot, or **✏️** next to a SIP line in the panel's **👤 Details** card (this needs "update" on SIP Users).

**For customers:**

- 🆘 **Support**: customers write a message or send a photo or file. Admins get it with a **↩️ Reply** button, and the customer can reply back.
- 🏦 **Bank transfer** (when bank details are set):
  1. The customer chooses the amount.
  2. They get your bank details and a reference code, and send a photo or PDF of the receipt.
  3. Admins get the receipt with **Approve** and **Reject** buttons.
  4. Approving credits the account and tells the customer.
- 🎟 **Promo code**: entered while topping up in the bot, or on the website ("Have a promo code?"). It adds extra credit on top of the bonus tiers.
- 📞 **My calls**: under 👤 My account, the latest calls with duration and cost. Customers you turn 📜 CDR on for see all their calls, failed calls and the 🎙 recordings to download (see [Call recording](#call-recording-and-call-records-per-customer)).
- 🔑 **Panel password** (under 👤 My account, or `/password`): customers whose Telegram is linked to their account can get a new customer-panel password, either random or one they type. A typed password is deleted from the chat straight away. Their SIP password and phones aren't changed, and two-step login stays on. There's a limit of 5 changes per account per day, and admins are told each time (never the password). Link `https://t.me/<bot>?start=pw` from your website or login page as "Forgot password?".
- 🪫 **Low-balance alert**: linked customers get a message with a **Top up now** button when their balance drops below the threshold. It is sent once per drop.

**View-only admins:** to let someone see orders, accounts, stats, live calls and call records without changing anything, run:

```bash
bash install.sh --telegram-viewers 123456789 --yes
```

**Scheduled jobs:** the installer adds `/etc/cron.d/unitycarrier-pay`, which runs `bin/cli.php cron` every 5 minutes as www-data. To run it by hand:

```bash
php /var/www/unitycarrier-pay/bin/cli.php cron
```

To send today's report now:

```bash
php /var/www/unitycarrier-pay/bin/cli.php report
```

Admin safety:

- Every change (`/addcredit`, `/removecredit`, `/markpaid`, `/callerid`, `/webrtc`) first shows a summary with **Confirm** and **Cancel** buttons. The button works once and expires after 5 minutes.
- After the change, the bot shows the result, writes it to `data/gateway.log` with the admin's Telegram name, and tells the other admins.
- Put only **private** chat IDs in `admin_chat_ids`. A group ID would let everyone in that group use these commands.
- Changing caller IDs needs the **update** permission on the gateway's MagnusBilling API key. The installer grants it when you run it again.

Website links that open the bot:

- `t.me/<bot>?start=u_<username>` starts a top-up for that account.
- `t.me/<bot>?start=o_<order>` sends that order's updates to the chat. The status page's **Notify me on Telegram** button uses this.

Bot service logs: `journalctl -u unitycarrier-pay-bot -f`.

### Bot profile: description, About text and command menu

The gateway fills in the bot's Telegram profile for you. Every install and update sends it again, so you don't need to type anything into @BotFather.

- **Description**: the "What can this bot do?" text people see in an empty chat, before they press **Start**. It can be up to 512 characters.
- **About**: the short text on the bot's profile page and in shared links. It can be up to 120 characters.
- **Command menu**: the **/** menu. Customers see the customer commands. Admins and view-only admins also see their own commands, but only in their own chats.

The standard texts are built from your company name (without "LLC", "Ltd" and similar), your coins and your website address:

```text
⚡ Instant top-ups for your UNITY CARRIER VoIP account.

💳 Pay with USDT, BTC, ETH and more. Your balance updates automatically once the payment confirms.
🧾 Track every payment and get a message the moment your credit lands.
👤 Link your account to check your balance, SIP lines and caller ID.
🆘 Chat with our support team right here.
🌐 pay.unitycarrier.com

Tap START to top up.
```

```text
Instant crypto top-ups for your UNITY CARRIER VoIP account. Balance, payments and support in one chat.
```

There are three ways to use your own texts:

- **From Telegram:** open **🛠 Admin panel → ⚙️ Settings → 🤖 Bot profile**. Tap **✏️ Description** or **✏️ About text**, send the new text, then confirm. It is sent to Telegram right away. Send `default` to go back to the standard text.
- **In `config.php`:** set `telegram.description` and `telegram.short_description`. You can also set `telegram.name` to change the bot's display name (for example `'UNITY PAY'`). Then run:

  ```bash
  php /var/www/unitycarrier-pay/bin/cli.php telegram:profile
  ```

  That command prints both texts and sends the whole profile to Telegram.
- **By hand in @BotFather:** use `/setdescription`, `/setabouttext` and `/setcommands`. The next install or update replaces these with the gateway's texts. To keep your own text, use one of the two ways above.

Telegram shows the description only in an empty chat. To check it, open the bot from an account that has never used it, or delete the chat and open it again.

## One-tap top-up and referrals

**One-tap top-up:** Telegram low-balance alerts show amount buttons, for example **💳 €10 · €25 · €50**. A tap creates the payment and replies with a **Pay** button, with no typing. The "payment confirmed" message also offers **⚡ the same amount again**.

**Referrals:**

- **Where customers find their link:** in the panel add-on (**Top up → 🎁 Invite friends**, with a Copy button) and with `/invite` in the bot (with a Share button).
- **Link formats:** `https://…/pay/?ref=CODE` for the website, `https://t.me/<bot>?start=r_CODE` for Telegram. The website remembers the invite for 30 days, and so does the bot for that chat.
- **The bonus:** when the invited friend makes their first top-up of at least `min_amount` (default 10), both get bonus credit in MagnusBilling. The inviter gets `percent` (default 5%) and the friend gets `friend_percent` (5%), each up to `max_bonus` (20). Both are told in Telegram, and admins see each one.
- **Fixed bonus for bigger customers:** once the friend's paid top-ups reach `milestone_amount` in total (default 100), the inviter also gets `milestone_bonus` credit (default 15). It's paid once per friend, and every top-up counts, not just the first. Set `milestone_bonus` to 0 to turn it off.
- **Rules against abuse:**
  - no inviting yourself;
  - only friends who never paid before;
  - only MagnusBilling accounts newer than `max_account_age_days` (30);
  - at most `max_per_month` (20) rewards per inviter in 30 days;
  - each bonus is paid once.
  If a bonus fails, admins get the details to add it by hand.
- **Settings:** in **🛠 Admin panel → ⚙️ Settings → 🎁 Referrals** you can turn it on or off, change both percentages, the top-up total and the fixed bonus (**🏁** buttons), and see the latest referrals. The other values are under `referral` in `config.php`.

## Minute bundles

Customers can buy your MagnusBilling **Offers** (minute packages) with crypto: in the panel add-on (**Top up → 📦 Minute bundles**) and with `/bundles` in the bot.

**Set it up once:**

1. In MagnusBilling, open **Rates → Offers** and create a bundle. Pick a package type (**Free seconds**, **Unlimited calls** or **Number free calls**), the free time in seconds (30000 = 500 minutes), the billing type (monthly or weekly) and the price.
2. Still in MagnusBilling, set **Package offer = Yes** on the tariffs the bundle should cover (**Rates → Tariffs** of the customers' plan). Free minutes only count on those tariffs.
3. In the bot, open **🛠 Admin panel → ⚙️ Settings → 📦 Bundles** and tap **▶️ Sell** next to each bundle you want to offer.

**How payment works:**

- **A new bundle:** after the crypto payment confirms, the gateway gives the customer that Offer. MagnusBilling counts the first period as paid.
- **Renewals:** MagnusBilling's own daily job (`cron.php PlanCheck`, 23:01) renews the bundle from the customer's balance each period. If the balance is too low, the bundle ends.
- **Buying the active bundle again:** the price is added to the balance, so the next renewal is already paid.
- **Buying a different bundle:** it replaces the active one.
- **Price:** the Offer price in MagnusBilling, converted with `credit_rate`. Promo codes and bonus tiers do not apply to bundles.

## Fraud guard

Every 5 minutes the gateway reads MagnusBilling's call records. It only reads them and never changes them. If it sees one of the warning signs below, admins get a Telegram alert. A stolen SIP password can run up a large bill in hours, and this catches it early.

| Check | Default | |
| --- | --- | --- |
| 💸 Calls cost more than this per customer per day | 50 | Give one customer a different limit with `/limit username 200` (`off` or `default` also work) |
| ⏱ … or more than this in the last hour | 20 | Catches sudden spikes |
| 🌍 A call costs more than this per minute | 1.00 | Expensive destinations |
| 📡 Calls to premium or satellite ranges | 870, 881, 882, 883, 979 | Set in `config.php` (`fraud.risky_prefixes`) |
| 📞 More calls at the same time than this | 10 | |

- Each alert has **⛔ Block**, **🙈 OK today** and **👤 Account** buttons. Alerts are sent once per customer and period. Numbers are partly hidden, for example `4790•••5678`.
- **⛔ Auto-block** is off by default. When it is on, a customer who goes over the daily or hourly limit is blocked straight away through the MagnusBilling API. They get a message in Telegram, and admins can tap **✅ Unblock**.
- Change the limits in **🛠 Admin panel → ⚙️ Settings → 🛡 Fraud guard**, or with `/fraud`. Amounts are in MagnusBilling credit, and `off` (or 0) turns a check off.

## Nightly backups

Every night at 03:17, `bin/backup.sh` backs up the server:

- **What:** the MagnusBilling database (without call history, unless `backup.include_calls` is on), `/etc/asterisk`, and the gateway's `config.php` and database.
- **Encryption:** AES-256, with the key in `/root/unitycarrier-backups/backup.key`.
- **Copies:** the last 7 are kept in `/root/unitycarrier-backups/nightly/`. Each one is also sent to the Telegram admin chats, which is the copy off the server. Backups over 45 MB are sent in parts.
- **Problems:** if a backup fails, admins get a Telegram message. If it worked but some admin chats could not get it, the others get a ⚠️ message naming those chats and why. Usually that person never pressed **Start** in the bot, or the chat ID in `telegram.admin_chat_ids` is wrong.

**Save the key somewhere safe, off the server (a password manager).** Without it nobody can open the backups, not even you. The installer shows it once. To show it again:

```bash
bash /var/www/unitycarrier-pay/bin/backup.sh --show-key
```

To make a backup now:

```bash
bash /var/www/unitycarrier-pay/bin/backup.sh --now
```

To open a backup, run the command below. It decrypts the backup into a folder and prints the restore steps. For a backup downloaded from Telegram in parts, give it the first file (`….part-aa`) and it joins the parts itself.

```bash
bash /var/www/unitycarrier-pay/bin/backup.sh --restore /root/unitycarrier-backups/nightly/backup-….tar.gz.enc
```

To change the time, the number of copies kept, the Telegram copy or call history, edit `backup` in `config.php`, then run `install.sh --yes`. The log is in `/var/log/unitycarrier-backup.log`.

## Buy rates from a carrier rate deck

`bin/buy-rates.php` loads a carrier's rate deck (for example Voxbeam's `VOXBEAM_PLATINUM.csv`) as a provider's buy rates in MagnusBilling, under **Providers → Provider Rates**. MagnusBilling uses these for the cost of each call and for LCR trunk groups. It reads carrier files with a header (prefix, destination, rate, first block, increment, currency) and MagnusBilling's own import order.

Copy the file to the server, then preview. Nothing is saved yet:

```bash
php /root/unitycarrier-src/magnus-oxapay-gateway/bin/buy-rates.php /root/VOXBEAM_PLATINUM.csv
```

The provider is picked from the file name ("VOXBEAM_…" matches a provider or trunk named Voxbeam). Otherwise add `--provider NAME`, or `--providers` to list them. Run the same command with `--apply` to save it.

- **Changes:** new prefixes are added with the deck's names, changed rates are updated, existing destination names are kept, and other providers are not touched.
- **Backup:** before saving, the provider's current rates are saved in `/root/unitycarrier-backups/buy-rates-*.csv`. The output shows the command that puts them back.
- `--remove-missing` also deletes this provider's rates for prefixes the new deck no longer has. Use it when the deck is a full A–Z list.
- `--multiply 0.92` converts the rates, for a USD deck in a MagnusBilling that bills in another currency.
- `--create` creates the provider if it doesn't exist yet. Then choose it as the **Provider** of your trunk in MagnusBilling.

Buy rates are only your cost. What customers pay comes from the plan's sell rates.

## Customer-panel add-on (Dashboard, support, calls, top up, Telegram, two-step login)

This adds up to three items to the MagnusBilling 8 panel menu. Customers also get a desktop icon for each. Admins get a desktop icon for **Dashboard & support**, and find the other two in the menu.

You can also open the page straight away while logged in to the panel: `https://<your panel domain>/pay/panel/` (admins land on the admin dashboard).

Opened on its own (not inside MagnusBilling), the page is a full customer portal in the same look and colours as the payment page (`site.theme`): a top bar with the logo, the balance (a link to Top up), **Log out**, and for admins **⚙️ MagnusBilling**. Customers who are not logged in are sent to the website's login page (`/login/?next=…`), which brings them back after login. Inside MagnusBilling's window the top bar is hidden.

- **📊 Dashboard & support**: one page with tabs. Admins and customers see different tabs (below).
- **💳 Top up**: the customer's balance, a crypto top-up (amount buttons, promo codes) and their recent payments. It works like the payment website, but the account is always the logged-in customer's own.
- **🔐 Telegram & security**:
  - **Connect Telegram** links the customer's Telegram to their account in one tap. They then get payment messages and low-balance alerts from the bot.
  - **🔔 Low-balance alert**: customers choose their own level (off, 1, 2, 5, 10, 20, 50 or 100). Below it the bot warns them in Telegram (once per drop) and Home shows **⚠️ Your balance is low** with a Top up button. Until they choose, your `payments.low_balance` is used.
  - **🔑 Change password**: the panel password, after typing the current one (5 tries per 15 minutes). SIP passwords do not change.
  - **Two-step login** lets customers turn on a login code from Google Authenticator (or a similar app) themselves. They scan a QR code, type one code, and it is on. MagnusBilling then asks for the code at their first login each day and from new IP addresses. They can turn it off with a current code.

If only one Extra slot is free, only **Dashboard & support** is added. Top up and Telegram & security are also tabs on that page, so nothing is lost.

### What customers see

| Tab | What it shows |
| --- | --- |
| 🏠 Home | Balance, shortcuts, and announcements from you (they can hide them). With call records on: calls and spend today / 7 days / 30 days, a 14-day chart, calls running now and the 5 latest calls |
| 📞 Calls | Only with call records on: their call history with prices, search by number, failed calls, ▶ recordings and a CSV download of 30 days |
| ☎️ SIP lines | Each of their SIP accounts with what a phone, softphone or PBX needs: username, password (hidden until **Show**), server, port, caller ID, codecs, and whether it is connected now. **Copy** buttons on each. **✏️ Change** next to the caller ID when you allowed it for the account. Only their own lines; up to 30 password views per 10 minutes |
| 💬 Support | A chat with you. Replies arrive here and in Telegram if they have linked it. Up to 8 messages per 10 minutes |
| 💳 Top up, 🔐 Telegram & security | As above |

### What admins see

| Tab | What it does |
| --- | --- |
| 📊 Dashboard | How many customers (total, active, waiting for activation, blocked, new today / this week, low balance, linked to Telegram, called this week), the total balance, the newest sign-ups waiting for activation, **🟢 who is in the panel now**, calls and profit today / 7 days / 30 days, a 14-day chart, live calls, top customers today, top countries, top-ups, and unanswered support chats. It refreshes every minute |
| 👥 Customers | Filter (🟢 in panel now, active, pending, blocked, low balance, Telegram, new) and search by username, name, email or phone. Each customer shows their last call and last login. Buttons: **👤 Details**, **Activate**, **Block / Unblock**, **± Credit** (adds or removes balance with a note), **✉️ Message**, **📞 Calls**, **📜 Show / Hide calls**, **📞 Allow / Lock caller ID**. **⬇ CSV** downloads the list as you filtered it. Below the list: **🧹 Set balances of inactive accounts to 0** |
| 💬 Inbox | Every support chat, from the panel and from the bot, in one list. Reply here and the answer goes to the panel and to the customer's Telegram. Telegram users who have no account yet show with their Telegram name. Saved replies sit above the reply box: one click fills it in |
| 📣 Send message | Send to one customer, all active customers, customers with a low balance, or everyone who uses the bot. The form shows how many will get it. Choose a panel announcement (1–90 days), a Telegram message, or both. Telegram messages go out in the background with a progress bar. **⚡ Saved messages** fill the text and pick who gets it in one click |
| 📞 Calls | All calls with profit, filter by customer and number, failed calls, ▶ recordings and a CSV download |
| 🧾 Activity | Every change made by admins, in the panel and in the bot: credit, blocks, activations, call records, recordings, caller IDs, SIP and panel passwords, plans, messages, notes, balances set to 0. Who did it, for which account, when, and the details (amount, note…). Search by admin, account or action. Kept for a year |

**🟢 Who is in the panel now.** The Dashboard lists the customers who have the panel open right now, with their balance, since when, the device (for example "Safari · iPhone") and the IP address, and which admins are online. Someone counts as online while the panel is open on their screen (the page checks in every minute) until they press **Log out** or close it for 3 minutes. **🟢 In panel now** in 👥 Customers shows the same customers with all their buttons. Only a short device label is kept, never the whole browser string.

**📟 Desk phone status.** Under 🔐 Security, **Make a link** gives a secret link for the Unity Carrier desk phone (`unitycarrier-esp32-phone`, an ESP32 touch-screen SIP phone). Its admin screens then show who is in the customer panel, live and recent calls, revenue, profit and top-ups today, sign-ups waiting, low balances and the support chats with their messages, and it chimes when a support message, top-up or sign-up comes in. Tick **Let the phone answer support chats with a saved message** to allow **Reply** on the phone: it can send only the saved messages for one customer (or with no audience), up to 30 in 10 minutes, and each reply is in the activity list as "Desk phone". Without the tick the link only reads. The link is shown once; only a hash is kept. **Make a new link** stops the old one, **Turn off** stops it altogether, and the card shows when a phone last read it. It needs "read" on Users. The link answers `key=value` lines at `/pay/panel/device.php?k=…` (one chat with `&thread=`, replies by POST) and never shows IP addresses or passwords.

**👤 Details** opens a customer card under the customer: plan, join date, last call, panel visits (or last login), Telegram, calls and profit today / 7 / 30 days, each SIP line with whether a phone is connected now (with the phone's name and IP, from MagnusBilling's registrations) and its caller ID (**✏️** changes it; needs "update" on SIP Users), whether the customer may change their own caller ID, the latest balance changes, and a private **🗒 Admin note** (only admins see it; saving needs "update" on Users).

**Call records are hidden until you turn them on.** Customers do not see their calls or call prices (no 📞 Calls tab, no call figures on Home, no CSV) until an admin turns call records on for the account: **📜 Show calls** on the customer in 👥 Customers, or **📜 Enable CDR** in the bot. It is the same switch, so it changes the panel and the bot together; **📜 Hide calls** turns it off again. Customers with Telegram are told when it is turned on. Admins always see all calls.

**🧹 Set balances of inactive accounts to 0.** At the bottom of 👥 Customers. Choose which accounts:

- **Blocked (inactive) accounts**: status inactive in MagnusBilling, with credit left.
- **No calls and no top-ups for** 30, 60, 90, 180 or 365 days: any status, with credit left, no call and no paid top-up in that time, and created before that time (newer accounts are left alone).
- **Not logged in for** 30, 60, 90, 180 or 365 days: the same, and also no panel login in that time (MagnusBilling's login log, `pkg_log`, and visits to this panel). Customers who call are always kept, even if they never log in, because many use only their phone. If MagnusBilling's login log does not reach back that far yet, it says so and changes nothing.

**Check which accounts** lists them with their balance and the total, and nothing changes yet. **Set these N balances to 0** asks you to confirm, then takes each balance off with a MagnusBilling refill (note: "balance cleared, inactive account", "balance cleared, no calls for N days" or "balance cleared, no login or calls for N days"), 15 accounts at a time with a progress bar. Each account is checked again just before its balance is removed, and is only done once even if the page is opened twice. When it ends you can download a CSV of who was set to 0 and how much was removed. To give a balance back, use **± Credit**. It needs "create" on Refill, and does at most 5000 accounts and 5 runs an hour per admin.

**Saved messages.** Ten ready-made texts come with it: 💰 Low balance, 🛠 Maintenance, ⚠️ Route problem, ✅ Service restored, 📲 Connect Telegram (for all customers), and 👋 Welcome, 👀 Checking it, 📞 Call details, 🔧 Fixed, 💳 How to top up (for one customer). Change them, delete them or add your own (up to 60) in the **Saved messages** box on 📣 Send message, or write a message and press **💾 Save this text as a saved message**. They are shared by all admins. In the text, `{pay}` becomes the top-up page address, `{panel}` the panel address, `{bot}` the Telegram bot link and `{site}` your site name. Deleted starter texts do not come back on updates.

Notes:

- Everything follows the admin's MagnusBilling rights. Seeing 👥 Customers needs "read" on Users, 📞 Calls, recordings and call figures "read" on CDR, 🧾 Activity "read" on Log Users. **Block**, **📜 Show / Hide calls** and notes need "update" on Users, **± Credit** and **🧹 Set balances to 0** need "create" on Refill. Tabs and buttons the admin may not use are not shown. Admins with full rights see everything.
- Changes go through the MagnusBilling API, the same way as the bot's admin buttons, so they show in MagnusBilling's own logs. When a pending account is activated, its linked Telegram chats are told.
- Recordings and CSV downloads need the page's own token, so a link cannot be reused from another site. Recordings play as MP3 when `ffmpeg` is installed.
- Telegram support messages to the bot also appear in the Inbox. Admins still get them in Telegram, and **✍️ Reply** there works as before.
- "Low balance" uses the same level as the bot's low-balance alerts (`payments.low_balance`, default 2, changeable in the bot under ⚙️ Settings). If alerts are turned off (0), the panel uses 1.00.
- Large Telegram sends continue in the 5-minute cron job (`php bin/cli.php cron`), up to 2000 messages per run. Chats that blocked the bot are skipped next time.
- Admins who were logged in before the update must log out and in once, so the page knows their MagnusBilling rights.
- Security: every page tells the browser to run only this site's own scripts and to be framed only by this site (Content-Security-Policy), and to use HTTPS for a year once it has seen it (HSTS). Each two-step code works once. Payment and Telegram links open only when they are real web addresses. Recordings are limited to 120 per 10 minutes per login, CSV downloads to 10.

### How it fits in

- The pages are served by the gateway (`public/panel/`), on the same domain as the panel. That way the browser sends the panel login with each request.
- MagnusBilling's own files are not changed. In its database, the add-on only fills MagnusBilling's free "Extra" menu slots, names them, and lets customer groups open them. It never touches a slot that is already used for something else.
- The pages only work for someone fully logged in to the panel, including the two-step code if that is on. Every action applies to that person's own account.
- The QR code is drawn in the browser, so the secret key is never sent to an outside service.

**Sign-up activation in Telegram (website).** The Unity Carrier website's sign-up page (branch `claude/festive-mendel-491a6v`, folder `unitycarrier-site`) asks for the customer's Telegram username. Right after MagnusBilling creates the account (status "pending", waiting for confirmation), the page logs it in and calls two add-on actions:

- `activate_telegram` (with `telegram`, the username) returns a one-time link `t.me/<bot>?start=a_<token>`. It works once, for 7 days, and only the newest link of an account works. Up to 10 links per 10 minutes.
- `activation_status` returns `active` and `linked`, so the page can show when it is done.

In the bot, the customer presses **Start** and gets "Welcome to …" with **✅ Activate my account**. The bot only accepts it from the Telegram username typed on the form; anyone else is told whose link it is. The button turns the account on in MagnusBilling (`active = 1`, the same API call as ✅ Unblock), links the chat to it, and tells the admins: "🆕 New account … activated through Telegram by @…". If the account was already confirmed by email, the button only connects Telegram. Blocked accounts are refused. MagnusBilling's own email confirmation link keeps working too.

Install it after updating the gateway:

```bash
cd /root/unitycarrier-src && git pull
```

```bash
bash /root/unitycarrier-src/magnus-oxapay-gateway/install.sh --yes
```

Then use the address you open the panel with. The `--check` run shows what would change and changes nothing:

```bash
bash /var/www/unitycarrier-pay/panel-addon.sh --panel-url https://www.unitycarrier.com/panel/ --check
```

```bash
bash /var/www/unitycarrier-pay/panel-addon.sh --panel-url https://www.unitycarrier.com/panel/
```

Before it changes anything, `panel-addon.sh` makes a full backup in `/root/unitycarrier-backups/panel-<date>/`:

| File | Contents |
| --- | --- |
| `magnus-database.sql.gz` | the whole MagnusBilling database |
| `web-files.tar.gz` | `/var/www/html` (the panel) |
| `asterisk-etc.tar.gz` | `/etc/asterisk` |
| `gateway.tar.gz` | the gateway's `config.php` and `data/` |
| `RESTORE.txt` | how to restore |

If there is not enough disk space for the whole database plus 1 GB to spare, it leaves out the call-history tables and says so. To leave them out anyway, add `--skip-call-records`.

Customers and admins see the new items the next time they log in, because MagnusBilling builds the menu at login.

### Direct portal: customers never see MagnusBilling's desktop

With `--direct`, customers who open the panel address (`/panel/`) get the portal (`/pay/panel/`) instead of MagnusBilling's desktop. The website's login page already opens the portal after login (and asks for the two-step code itself), so customers only ever see your own pages. It needs the Unity Carrier website (`/login/`) on the same server:

```bash
bash /var/www/unitycarrier-pay/panel-addon.sh --panel-url https://www.unitycarrier.com/panel/ --direct
```

- It is one Apache file, `/etc/apache2/conf-available/unitycarrier-portal.conf`. It only sends a browser that opens `/panel/` itself (a page load, nothing after `?`). MagnusBilling's own requests (`/panel/index.php/…`, scripts, images) are never touched. MagnusBilling's files are not changed either, so MagnusBilling updates keep working and do not undo it.
- The file is tested with `apache2ctl configtest` before Apache reloads; if Apache does not accept it, it is taken out again.
- Admins open MagnusBilling with **⚙️ MagnusBilling** at the top of the portal. That sets a cookie (`uc_classic`) in that browser, and from then on `/panel/` opens MagnusBilling there as before. `/panel/?classic` always opens it.
- Turn it off again (the menu items stay):

```bash
bash /var/www/unitycarrier-pay/panel-addon.sh --direct-off
```

To remove the items, run this. It puts the exact previous menu settings back, keeps everything else that has changed since, and keeps the backups (it also turns the direct portal off):

```bash
bash /var/www/unitycarrier-pay/panel-addon.sh --uninstall
```

If a customer loses their phone, turn two-step login off for them (MagnusBilling 8 has no menu for this by default):

```bash
php /var/www/unitycarrier-pay/bin/cli.php twostep:off <username>
```

## JSON API

Base URL: `https://www.unitycarrier.com/pay/api.php`. Every response looks like this:

```json
{ "ok": true,  "data": { ... } }
{ "ok": false, "error": { "code": "unknown_user", "message": "No account found with that username." } }
```

| Action | Method | Parameters | Notes |
| --- | --- | --- | --- |
| `config` | GET | – | Public settings: currency, min/max, presets, bonus tiers |
| `check_user` | GET | `username` | `{ "exists": true, "username": "100234" }` |
| `quote` | GET | `amount` | Credit and bonus for an amount |
| `create_payment` | POST | `username`, `amount`, `email`?, `reference`*, `return_url`* | Returns the order with `payment_url`. Send the customer there. |
| `order` | GET | `order_id` | Order status. Also re-checks OxaPay at most every 15 s. |
| `user` | GET | `username` | **API key only.** Returns the current balance. |

\* `reference` (your own invoice ID) and `return_url` (where OxaPay sends the customer afterwards) only work with an API key.

Public calls are rate-limited per IP (`api.rate_limits`). Calls with an API key are not. Generate a key with `php bin/cli.php secret` and add it to `api.keys`:

```php
'api' => ['keys' => ['6bb8bcde...'=> 'whmcs']],
```

Send it as `X-Api-Key: <key>` or `Authorization: Bearer <key>`.

**Create a payment (curl)**

```bash
curl -X POST 'https://www.unitycarrier.com/pay/api.php?action=create_payment' \
  -H 'Content-Type: application/json' -H 'X-Api-Key: YOUR_KEY' \
  -d '{"username":"100234","amount":25,"reference":"INV-1001","return_url":"https://www.unitycarrier.com/thanks"}'
```

```json
{
  "ok": true,
  "data": {
    "order_id": "1c8243d0f76d7786e4b9e72c",
    "username": "100234",
    "amount": "25.00",
    "credit": "25.00",
    "status": "pending",
    "payment_url": "https://pay.oxapay.com/.../500000",
    "status_url": "https://www.unitycarrier.com/pay/status.php?order=1c8243d0f76d7786e4b9e72c",
    "reference": "INV-1001"
  }
}
```

**PHP**

```php
$ch = curl_init('https://www.unitycarrier.com/pay/api.php?action=create_payment');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Api-Key: YOUR_KEY'],
    CURLOPT_POSTFIELDS => json_encode(['username' => '100234', 'amount' => 25]),
]);
$result = json_decode(curl_exec($ch), true);
header('Location: ' . $result['data']['payment_url']);
```

**Button on your main website (no code)**

```html
<a href="https://www.unitycarrier.com/pay/?username=100234&amount=25">Top up with crypto</a>
```

To call the API from JavaScript on another domain, add that origin to `api.cors_origins`. Do not put API keys in browser code. Public calls do not need one.

Order statuses: `pending` → `paying` → `credited`. Other outcomes are `expired`, `underpaid`, `refunded`, `failed`, and `credit_failed`/`review`, which mean the payment arrived but needs a retry or an admin.

## Admin command line

```bash
cd /var/www/unitycarrier-pay
php bin/cli.php orders 20
php bin/cli.php order <id>
php bin/cli.php retry <id>
php bin/cli.php check
php bin/cli.php telegram:profile   # send the bot description, About text and command menus again
```

When you run these as root, they switch to the `www-data` user by themselves, so the database files keep the right owner.

Everything is logged as JSON lines to `data/gateway.log`.

## How double credit is prevented

1. `webhook.php` rejects any request whose `HMAC` header is not the HMAC-SHA512 of the raw body with your merchant API key.
2. With `verify_with_api` (on by default), the gateway ignores the status in the webhook body. It asks OxaPay's payment-information API for the real status of that `track_id`.
3. Each order is locked with an atomic database update (`pending → crediting`) before MagnusBilling is called. Repeated or parallel webhooks cannot both get the lock.
4. Each refill's description contains the order ID. Before adding credit, the gateway searches MagnusBilling for that ID. If an earlier attempt succeeded but its reply was lost, nothing is added a second time.
5. If MagnusBilling is down, the order becomes `credit_failed` and the webhook answers HTTP 500. OxaPay then retries, and the status page retries too. Admins get one Telegram alert.

## Terms & Conditions page

The gateway serves **Unity Carrier's official Terms and Conditions** at `{payment page}/terms/`:

- The file is `public/terms/terms.html`, copied unchanged from the terms branch `claude/festive-mendel-491a6v`.
- The payment page links to it under the pay button and in the footer, and the bot links to it in its welcome message.
- If you update the terms, replace `public/terms/terms.html` with the new file and run the installer again.
- If the file is removed, a built-in template filled in from `config.php` is shown instead. It is not legal advice.

The links point to `site.terms_url`. Use **one** of these for `https://terms.unitycarrier.com/terms`; DNS can only point to one place:

**A. Host it on this server** (one command, no Render):

1. Add a DNS A record `terms.unitycarrier.com → 212.113.119.248`.
2. Run:

   ```bash
   bash install.sh --terms-domain terms.unitycarrier.com --yes
   ```

This creates an Apache site that serves only `/terms` and its styles (`/` redirects to the terms, and everything else returns 403), gets HTTPS, and sets the links.

**B. Host it on Render** (the other branch's `render.yaml`, with a CNAME to `unity-carrier-terms.onrender.com`). Once it is live, run:

```bash
bash install.sh --terms-url https://terms.unitycarrier.com/terms --yes
```

This only sets the links.

## Configuration notes

- **Billing in euros**: set it in Telegram under **Admin panel → ⚙️ Settings → 💱 Currency → € EUR**, or on the server with:

  ```bash
  bash install.sh --currency EUR --yes
  ```

  New invoices, the website and the bot then use €. Orders already created keep their own currency.
- **Credit amount**: MagnusBilling receives `amount × payments.credit_rate` credit. Keep `credit_rate` at `1` when MagnusBilling's own currency is the same as the one customers pay in.
- `site.theme`: the website's look. All five themes use the same layout: a top bar with a live status pill, a VoIP intro beside the top-up panel, and a 1-2-3 step indicator.

  | Theme | Look |
  | --- | --- |
  | `voip` | 🔵 Midnight Blue (default): navy, electric blue and cyan |
  | `emerald` | 🟢 Emerald Signal: black-green, emerald and lime |
  | `violet` | 🟣 Violet Pulse: deep purple, violet and pink |
  | `luxury` | 🟡 Gold Premium: black and champagne gold |
  | `light` | ⚪ Light Corporate: white, soft grey and blue |

  To switch, use Telegram (⚙️ Settings → 🎨 Website theme, where each theme has a 👀 Preview button) or run:

  ```bash
  bash install.sh --theme emerald --yes
  ```

  Anyone can preview a theme without changing it, e.g. `https://…/pay/?preview=violet`.
- `site.announcement`: a banner above the form, for example `'Get 5% bonus credit on top-ups from $100'`. Leave it empty to hide it.
- `site.logo_url`: your logo (square works best). It's also used as the browser tab icon.
- `payments.coins`: the coin badges shown on the page. The checkout itself lists every coin OxaPay supports.
- `payments.credit_rate`: MagnusBilling credit per 1 unit paid. Keep `1` if Magnus also bills in USD.
- `payments.bonus`: for example `[['min' => 100, 'percent' => 5]]` gives 5% extra credit on top-ups of 100 or more.
- `oxapay.fee_paid_by_payer`: `1` adds the OxaPay fee to the customer's amount. `0` means you pay it.
- `oxapay.under_paid_coverage`: accept payments up to this percentage short, for example `1` to absorb small wallet rounding.
- `oxapay.to_currency`: for example `USDT`, to auto-convert received coins.
- **MySQL instead of SQLite**: create a database and user, then set `database.dsn` to `mysql:host=127.0.0.1;dbname=oxapay_gateway;charset=utf8mb4` and fill in `username`/`password`. Tables are created automatically.
- `panel.site_login_url`: the website login page the portal sends logged-out visitors to. Empty = `/login/` when the Unity Carrier website is installed in the same web root, else the MagnusBilling panel.
- `panel.sip_server`, `panel.sip_port`: the SIP server and port shown on the ☎️ SIP lines tab. Empty server = the domain the page is opened on, without `www.`.
- `app.trust_proxy_headers`: set to `true` only behind Cloudflare or a reverse proxy, so rate limits see the real visitor IP.

## Security on the MagnusBilling server

Running the gateway on the Magnus server is supported and keeps the Magnus API on `127.0.0.1`, where it is never exposed to the internet. Keep in mind that it runs as the same Apache user as the Magnus panel, so a hole in either one exposes the same things. Checklist:

- Publish only `public/`. The rest of the folder, including `config.php` and `data/`, stays outside `/var/www/html`.
- Restrict the Magnus API key to **create + read** and **Allowed IPs `127.0.0.1`**. Then a leaked key is useless from outside the server. For least privilege, give the API key its own admin group that can only use *Users* and *Refills*.
- Use only an OxaPay **merchant** key here. A merchant key cannot send payouts. Never put a payout key on this server.
- Use SQLite in `data/` (the default) or a separate MySQL user. Never use the MariaDB root password or the `mbillingUser` account for the gateway's own data. The installer only reads that account once, to add the API key.
- MagnusBilling logs any request containing words such as `copy`, `print`, `eval` or `alert` as an SQL-injection attempt. After three of them it bans the caller's IP, which for this gateway is the server itself. The gateway never sends such values to MagnusBilling. As a result, accounts whose username contains one of those words can't be topped up here.
- Serve the site over HTTPS (`certbot --apache`).
- Pointing your public domain at this server makes `/mbilling` easier to find. Change the default `root` password, use a strong admin password, and keep fail2ban running.
- Back up `data/gateway.sqlite` together with your Magnus backups.

The gateway itself has a small attack surface. It has no file uploads, no shell commands and no web admin login (admin is done through the CLI or Telegram). Every SQL query is parameterised, and all input is validated and all output escaped.

## Hosting it elsewhere

The gateway can run on any PHP 7.4+ host. It does not have to run on the Magnus server.

- Set `magnus.url` to `https://<magnus-server>/mbilling`, and put the host's outgoing IP in the API key's **Allowed IPs**.
- Point the web root of a domain or subdomain (for example `pay.unitycarrier.com`) at the `public/` folder, and set `site.base_url` to match.
- For nginx, use `root /var/www/unitycarrier-pay/public;` with the usual `location ~ \.php$` block for PHP-FPM.

## Troubleshooting

| Message | Meaning |
| --- | --- |
| `MagnusBilling API error: invalid API access` | Wrong key or secret, or the API key is inactive |
| `MagnusBilling API error: invalid IP` | The gateway's IP is not in the API key's **Allowed IPs** |
| `MagnusBilling API error: invalid API action` | The API key lacks the create or read permission |
| `OxaPay error (HTTP 401)` | Wrong merchant API key |
| Payment made but status stays "Waiting" | Make sure `https://.../pay/webhook.php` is reachable from the internet. Check `data/gateway.log`. Opening the status page also re-checks OxaPay. |
| Bot says "MagnusBilling: Request to 127.0.0.1 failed: Operation timed out" or "took a while to answer" | MagnusBilling saves the change, then emails the customer before it replies. If its mail server is slow or blocked, the reply is late. The gateway now checks whether the change was saved and never applies it twice. Fix the cause in MagnusBilling under **Settings → SMTP**: correct the host, port and password, or clear them if you don't send emails. Many VPS providers block outgoing ports 25, 465 and 587. |
| `credit_failed` | Paid, but MagnusBilling refused or was unreachable. See `last_error` with `php bin/cli.php order <id>`, fix the cause, then `retry <id>`. |

## Tests

```bash
php tests/run.php
```

The suite runs the whole flow against in-memory fakes of MagnusBilling, OxaPay and Telegram: order creation, signatures, duplicate and forged webhooks, outages, lost replies, Telegram conversations and admin commands. The fake MagnusBilling checks request signatures the same way MagnusBilling's own `ApiAccess` component does.

The MagnusBilling integration was written against the MagnusBilling 7 source (`ApiAccess`, `RefillController`, `UserCreditManager`). It uses the same `user` and `refill` API modules as the official `magnusbilling-api-php` client. Run `php bin/cli.php check` on your version 8 server to confirm the API answers the same way before you go live.
