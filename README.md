# Unity Performance: website, tuning file service, shop, admin panel and Telegram bot

One Node.js app runs four things that share one database:

- **Home page** (`/`): the "Find your car" search with interactive Stage 1 power and torque charts, Stage 1 booking, services, an "Our work" photo gallery, supported ECUs, the tuning file service and a visit section.
- **Tuning file service** (`/files`): tuners and workshops open an account, buy credits, upload an original ECU read, choose a tune and add-ons priced in credits, and download the finished file.
- **Tool support** (`/tools`): customers search their car to see its usual ECU and how Autotuner and KESS3 read it (OBD, bench or boot), with the full support list by ECU family.
- **Shop** (`/shop`): products with categories, search and sorting, a bag and checkout. Orders are saved, and the customer sends the order to you on WhatsApp in one tap.
- **Admin panel** (`/admin`): full access to orders, enquiries, file orders, customers and their credits, payments, tune options, credit packs, products (with photo upload), the Stage 1 vehicle database, ECUs, brands, services, gallery photos, site settings and backups.
- **Telegram bot**: vehicle search, Stage 1, 2 and 3 graphs, location, ECU check and a WhatsApp summary. Every customer who reaches the summary appears under Admin → Enquiries.
- **Instant alerts**: the bot messages you on Telegram the moment an order, enquiry, file order or UPI payment arrives.

It has no npm dependencies. The Stage 1 graphs are drawn in plain JavaScript, so there's nothing native to install.

## What customers see

**Home page.** The hero and the "Read. Calibrate. Verify." story animate as you scroll, with a live power counter and a curve that draws itself. **Find your car** searches the database as you type, or browses by brand. It shows Stage 1 figures and an interactive chart, where you hover or use the arrow keys to read values; power and torque are separate panels on a shared rpm axis, and there's also a table view. A **Stage 1 / 2 / 3** switch shows each stage's figures, chart, the hardware it needs and a downloadable power graph. **Book Stage 1** saves an enquiry and hands it to WhatsApp. If a car isn't listed and AI is on, "Ask AI to identify it" estimates it; the estimate is clearly labelled and kept within your gain limits. A **Tuning file service** section explains the four steps and links to `/files`. Links to `/finder` (where this page was for a while) forward to the home page.

**Tuning file service** (`/files`). For tuners and workshops who read ECUs themselves:

1. **Account.** Name, workshop, email, WhatsApp number and a password. Signed-in sessions last 30 days. There's no email sending, so a customer who forgets their password asks you on WhatsApp, and you send them a one-time link from **Admin → Customers**.
2. **Credits.** Customers buy a credit pack (Admin → Credit packs). By **UPI**: they pay your UPI ID (the page opens their UPI app on a phone), then enter the transaction reference (UTR); you check it arrived and confirm it in **Admin → Payments**, which adds the credits. **Online** (optional): with Razorpay keys on the server, a "Card / UPI online" button sends them to Razorpay's payment page, and the credits are added automatically when Razorpay confirms the payment. Until you add a pack, the page asks them to buy credits on WhatsApp, and you add credits by hand in Admin → Customers.
3. **New file.** Laid out like a file service's order page:
   - **Tuning file**: the untouched original read (up to 40 MB), the tool it was read with (KESS3, KTAG, Autotuner, Flex, CMDFlash and others), **master or slave**, and the read method (OBD, bench, boot).
   - **Vehicle**: search the vehicle list (as in Find your car) to fill in the make, model, generation, engine, fuel, power and usual ECU, or choose the make from a list and type the rest. Make, model and engine are required; vehicle type, generation, fuel, octane, year, gearbox, number plate, VIN, power, ECU and the hardware and software numbers are optional.
   - **Tuning**: one tuning type, then its options, each with its price in credits (up to two decimals, e.g. 1.20).
   - **Service**: whether the car has modified parts, when the file is needed, any info, up to 5 extra files (a photo of the ECU label, a log) and a tick to confirm the read is original.
   - A bar at the bottom shows the total, the balance before and after, and what's still missing; the credits are taken when the order is placed.
4. **Download.** When you upload the tuned file to the order, it shows as **Ready** with a download button, along with any message you wrote. Customers can cancel an order (and get the credits back) until you start on it; if you reject or cancel an order, the credits go back automatically.

Every credit change (purchase, order, refund, adjustment) is recorded in the customer's credit history. Tune options don't include, and the page says the workshop doesn't do, removal of emissions equipment (DPF, EGR, AdBlue, catalysts) or immobilisers.

**Tool support.** A separate page, linked from the menu on every page and from each car in Find your car. Search a car to see its usual ECU, whether you tune it, and how Autotuner and KESS3 read it: OBD (through the diagnostic port), bench or boot. Below it, the whole support list by ECU family, filtered by petrol or diesel. Cars without a known ECU ask for a photo of the ECU label on WhatsApp. The bot has the same check under **Can you read my car?** (or `/read`).

**ECU label photo (AI).** Customers send a photo of the sticker on their ECU, to the bot (any photo, or **📷 ECU label photo** / `/label`) or on the Tool support page. The AI copies the ECU type and its hardware, software and part numbers (it leaves out anything it can't read rather than guess), works out the car where it can, and the reply shows how Autotuner and KESS3 read that ECU, whether you tune it, and buttons for the matching car's Stage 1 gains. If the car isn't clear it asks which car it is and searches for the answer. In the bot, the ECU from the label is kept for the enquiry, and the label details go into the WhatsApp message and Admin → Enquiries. It needs `OPENAI_API_KEY` and a model that accepts images (the default does); website photos are resized in the browser and limited per address.

The page also searches **Autotuner's compatibility list** by ECU, car brand or chip (e.g. `EDC17C57`, `MG1`, `Hyundai`), showing how Autotuner reads each ECU: OBD, bench, boot, beta and unlock. Typing an ECU name into the bot's read check searches it too. The list lives in `src/data/autotuner-compatibility.json` (2,254 ECUs, exported 2 October 2026 from autotuner.com). Autotuner updates often, so customers are pointed to autotuner.com to confirm, and to Alientech's own KESS3 vehicle list for KESS3.

**Our work.** A sideways-scrolling gallery of your builds, newest first. It starts with four pictures from the workshop's Instagram; each opens the post you link it to, or your Instagram page. A **Follow** button and an Instagram icon in the menu bar link to your Instagram on every page.

**Shop.** Customers add items to the bag and choose collection or delivery. They get an order number (UP-1001, UP-1002, …) and a **Send order on WhatsApp** button with the order already written. Prices and stock always come from the server, and stock goes down when an order is placed.

There are no card payments: customers pay on collection or delivery once you confirm on WhatsApp. An online payment gateway (for example Stripe or PayHere) can be added later.

**Telegram bot.** Customers find their vehicle and get the Stage 1 graph, with buttons for the Stage 2 and 3 graphs. Then they add their location and check their ECU. Finally they send the full details to you on WhatsApp. The enquiry is for the last stage they looked at. The main menu also links to WhatsApp and your Instagram.

**Sharing and search.** Links to the site shared on WhatsApp, Instagram or Facebook show a preview with your banner. Pages carry your business details for search engines, along with `robots.txt` and `sitemap.xml`; the admin panel stays out of search results.

**Franchise** (`/franchise`, "Franchise" in the menu on every page and a "Get a franchise" panel on the home page). Shows the franchise packages with their price in lakh and what each includes, a "good to know" list (training, agreement term and so on), the four steps from application to opening, and an application form: name, WhatsApp number, email, city, package and what the applicant does today. An application is saved in **Admin → Franchise** (statuses New, Contacted, Meeting set, Signed, Closed, with private notes), alerted on Telegram with the enquiry alerts, and the applicant gets a **Send on WhatsApp** button with the details written out. The packages are edited in **Admin → Franchise packages**; the "good to know" list and an on/off switch for applications are in **Admin → Settings → Franchise**. An application keeps the package name and price it was made with.

**Offers** (`/offers`, "Offers" in the menu, and an Offers section on the home page). Each offer has a label, title, description, optional price (or "Free") with a struck-through usual price, small print and a **Book on WhatsApp** button. It starts with: buy one service and get one free, a road-trip health check, coffee with every wash, and an engine oil change from budget to premium. Edit them in **Admin → Offers**; the home section hides itself when there are none.

**Refer & earn** (`/refer`). Anyone signs up with their name, WhatsApp number, city and an optional UPI ID and gets a code such as `RAVIKU135`, with **Share on WhatsApp** and **Copy link** buttons. The link (`/?ref=CODE`) remembers the code in the visitor's browser and fills it into **Book Stage 1**; customers can also type it. A booking with a valid code records a referral (a code can't be used by its owner, and a paused code is refused). In **Admin → Referrals**, set a referral to "Earned, to pay" once the tune is done; **Admin → Refer & earn sign-ups** shows each person's bookings, what they're owed and what's been paid, with a **Mark as paid** button after paying them by UPI. Code owners check their earnings on the page with their code and phone number. The reward per tune, the customer's discount, the terms and an on/off switch are in **Settings → Refer & earn** (₹500 and ₹500 to start); each referral keeps the amounts that applied when it was made.

**Mechanic network** (`/mechanics`). Mechanics sign up with their area, kinds of work, price per session, experience and availability. Once you've called them and set them to **Listed** in **Admin → Mechanics**, they appear on the page by first name and area (never their phone number), filterable by area and kind of work; customers book them through you on WhatsApp.

**Parts and accessories.** The shop has engine oils from budget mineral to premium fully synthetic, filters and brake pads, an OBD2 scanner, a smart battery charger, a tyre inflator, floor mats, microfibre cloths, an air freshener and a coffee mug, at typical Indian prices to check in **Admin → Products**. The first sample products, which still had their original dollar prices (a ₹350 Stage 1 voucher, a ₹25 cap), are hidden where you hadn't edited them.

New franchise applications, Refer & earn sign-ups and mechanic sign-ups are alerted on Telegram with the enquiry alerts.

**Local search (SEO).** The home page's title, description and sub-headline name car tuning and ECU remapping in Ranchi. Its **About** section presents the workshop as an organised tuning startup from Ranchi, with the owner's name and title once they're set in **Admin → Settings → Business**, and a **Questions** section answers what people search for (cost, safety, diesel cars, going back to stock, Kolkata and Shillong). Three city pages target local searches: `/car-tuning-ranchi`, `/car-tuning-kolkata` and `/car-tuning-shillong`. The Kolkata and Shillong pages say plainly that the workshop is in Ranchi, and offer a visit by appointment or the online file service. Search engines also get the business as structured data: the postal address, areas served (Ranchi, Kolkata, Shillong, Jharkhand, West Bengal, Meghalaya, India), price level, founder and the questions and answers. The questions live in `src/web/seo.js`, which sends the same text to the page and to search engines. The wording avoids claims the site can't back up ("best in India", "cheapest", dyno results, emissions removal); a test checks for them.

## Instant alerts

1. In **Admin → Settings → Telegram alerts**, press **Connect a Telegram chat**.
2. Open the link on the phone that should get alerts and press **Start** (or send the bot the `/alerts CODE` message shown). The link works once and expires after 15 minutes.
3. Press **Send test alert** to check it. You can connect several people, and remove any of them from the same card.

Each new order, website enquiry and Telegram enquiry then arrives as a message showing the customer, vehicle, stage, figures, ECU and location. It has buttons to WhatsApp the customer (or message them on Telegram) and to open the record in the admin panel. The admin-panel button needs your public https address: Render provides it automatically; elsewhere, set **Website address** in Settings. Switch order or enquiry alerts off under **Alert settings**, and send `/stopalerts` to the bot to stop alerts on a phone. Alerts need `TELEGRAM_BOT_TOKEN`.

## Quick start

```bash
cp .env.example .env      # then set ADMIN_PASSWORD (10+ characters) at least
npm test
npm start
```

Open http://localhost:3000 for the site and http://localhost:3000/admin for the admin panel. Sign in with `ADMIN_USERNAME` (default `admin`) and `ADMIN_PASSWORD`.

| Setting | Required | Purpose |
| --- | --- | --- |
| `ADMIN_PASSWORD` | For the admin panel | At least 10 characters. The panel stays locked without it. |
| `ADMIN_USERNAME` | No | Defaults to `admin`. |
| `TELEGRAM_BOT_TOKEN` | For the bot | From [@BotFather](https://t.me/BotFather). Without it the website runs and the bot is off. |
| `OPENAI_API_KEY` | No | Turns on AI vehicle search (website and bot), AI Stage 1 reports and the bot's Ask AI. |
| `OPENAI_MODEL` | No | Defaults to `gpt-5.6-terra`. |
| `AI_DAILY_LIMIT` | No | Most AI requests a day across all customers (default 400). Each customer also gets 20 an hour; past either limit the bot uses its built-in answers. |
| `BUSINESS_NAME`, `WHATSAPP_NUMBER`, `WORKSHOP_ADDRESS`, `WORKSHOP_LATITUDE`, `WORKSHOP_LONGITUDE` | No | Starting values for your business details. After the first run, manage them in **Admin → Settings**; empty settings fall back to these. |
| `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET` | No | Online payments for credit packs through [Razorpay payment links](https://razorpay.com/docs/api/payments/payment-links/). Without them customers pay by UPI and you confirm. |
| `MAX_ECU_FILE_MB` | No | Largest ECU file a customer can upload (default 40). |
| `WHATSAPP_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN` | For the WhatsApp assistant | From your Meta app (WhatsApp Cloud API). All four are needed; see `outputs/marketing/WHATSAPP-ASSISTANT-SETUP.md`. |
| `META_GRAPH_VERSION` | No | Meta Graph API version for WhatsApp, Instagram and Facebook (default `v26.0`). |
| `META_SOCIAL_TOKEN`, `META_PAGE_ID`, `META_IG_USER_ID` | For auto-posting | A Meta System User token with your Facebook Page and Instagram account assigned (falls back to `WHATSAPP_TOKEN`), the Page's id and the Instagram account's id. See `outputs/marketing/SOCIAL-AUTOPOST-SETUP.md`. |
| `FCF_API_URL`, `FCF_API_KEY` | No | fast-chiptuningfiles.com API details, for when automatic sending is written (see Admin panel below). |
| `DATA_DIR` | No | Where the database, uploads and ECU files live (default `./data`). |
| `PORT` | No | Web port (default 3000). |

## Admin panel

- **Growth**: the setup steps, ticked by themselves as each is done; this week's numbers against last week's (WhatsApp chats, enquiries, visit requests, jobs, referrals, posts); the most asked-about cars; today's to-do list; and what runs automatically. **Send today's list to Telegram** sends the morning list on demand. Settings → Automatic routine switches the morning list (Monday to Saturday, 9:30 India time), the Monday report and the WhatsApp follow-up on or off.
- **Settings → Search engines**: paste the ownership tag from Google Search Console or Bing Webmaster Tools; it is added to every page. The site has service pages (`/services`), area pages (`/car-tuning-jharkhand` and cities), guides (`/guides`), `/about`, a sitemap with last-changed dates and `/llms.txt`. Page text lives in `src/web/content/`; see `outputs/marketing/SEO-PLAYBOOK.md`.
- **WhatsApp inbox**: every chat with the WhatsApp assistant. Read and reply (within WhatsApp's 24-hour window), pause or resume the assistant for a chat, mark a job done (which schedules the review request and service reminder), and stop offers for a customer. Chats waiting for a person show a count in the menu and send a Telegram alert.
- **WhatsApp offers**: send an approved template to everyone who has messaged the number, those active recently, or customers with a job done. People who replied STOP are always left out.
- **Instagram & Facebook**: a queue of posts that go out automatically every few days at a set time (Settings → Instagram & Facebook). **Fill the queue** adds the ready-made photo posts and voiced Reels from `outputs/ads` with their captions; add your own photos, edit captions, reorder, set a time, or post now.
- **Settings → WhatsApp assistant** switches automatic answers on or off and names the review and reminder templates. **Settings → Ads & tracking** takes the Meta Pixel and Google tag IDs.

- **Dashboard**: revenue and orders for the last 30 days, open orders, new enquiries, new file orders, UPI payments to check, a 14-day revenue chart, low stock, and recent orders and enquiries.
- **File orders**: every tuning file order with the customer, vehicle, ECU, tool, tune and notes. Download the original, upload the tuned file (the order becomes Ready for the customer), write a message the customer sees, keep private notes, and reject or cancel (which refunds the credits). A **Tell the customer on WhatsApp** button opens a ready-made message.
- **Sending files to fast-chiptuningfiles.com.** Their reseller API isn't publicly documented, so for now each file goes by hand, and the order screen lists the steps: download the original, upload it on fast-chiptuningfiles.com, type their order number into the order (it then shows In progress), and upload the file they send back. To send files automatically, get the API documentation and an API key from fast-chiptuningfiles.com; the key goes in the server's env file as `FCF_API_URL` and `FCF_API_KEY` (never in the code or a chat), and `src/providers/fast-chiptuningfiles.js` is where the sending is written from their documentation.
- **Payments**: credit purchases. Confirm a UPI payment once the money has arrived (check the reference in your bank or UPI app), cancel one, or ask Razorpay about an online one.
- **Customers**: accounts with their credits and history. Add or take away credits with a reason (for cash payments, goodwill or corrections), edit details, switch an account off, or make a one-time password reset link to send on WhatsApp.
- **Tune options and Credit packs**: what a file order can include and its cost in credits, and the packs customers buy. Customers choose one tuning type, then press **+ Add options** to add options for that type. The starting tuning types follow fast-chiptuningfiles.com's list and prices: Car tuning Stage 1 (1), Stage 2 (1.20) and Stage 3 (3), TCU tuning Stage 1 (1), Truck / agriculture Stage 1 (1), "only options" for car, TCU and truck / agriculture (0, at least one option needed), E85 conversion (2), Back to stock (0.20), Tuning file review (0.20) and ECU clone service (0.50). Each option has its own price per tuning type, from their stage 0 (only options, car), 1, 2 and 3 lists: anti-lag, launch control, pop & bang maps, hard cut, V-Max, E85 FlexFuel, injector scaling, MAP sensor, start/stop, DSG farts, idle and neutral RPM and more. Gearbox (TCU) tuning has its own options (launch control, DSG farts, kickdown off, manual mode hold, higher shift points, faster shifts and raised torque limits, the last two included with TCU Stage 1), and so do trucks and tractors (idle RPM, PTO / work RPM, cruise control, rev limiter, hot / cold start fix); these are priced like their car equivalents, so check them against fast-chiptuningfiles.com. Options without per-type prices go with every tuning type. **New tuning type** and **Add option** create them, and an option's form has a price box for each tuning type. Left out on purpose: anything that removes or hides emissions equipment (AdBlue/SCR, DPF, EGR, OPF, decat, cat heating, lambda/O2, NOx, EVAP, secondary air, Eolys/FAP, swirl flaps, readiness, smoke maps, DTC or MAF removal), immobiliser removal, warranty patches, and speed limiter removal on trucks (required on transport vehicles in India). The packs are Single, Starter, Tuner and Workshop: 1, 2, 5 and 10 credits at ₹9,599 a credit.
- **Orders**: filter, search, change status (New → Confirmed → Ready → Completed) and keep private notes. You can call or WhatsApp the customer from the order. **Cancelling an order returns its items to stock**; reopening takes them out again.
- **Enquiries**: Stage 1 requests from the website and the Telegram bot, with vehicle, figures, ECU and location, plus status and notes.
- **Products**: name, category, price, compare-at (offer) price, stock (empty = unlimited), description, features, photo, featured, and shown/hidden.
- **Vehicles**: the Stage 1, 2 and 3 database used by the website, the bot and the graphs, with a graph preview for each stage. Stage 2 and 3 are optional per vehicle. Validation keeps the figures realistic (Stage 1 at least 3% above stock, each later stage at least 2% above the one before, torque between 0.8× and 3.5× the power), so every graph is exact. Stage 3 graphs build peak torque a little later, like a bigger turbo.
- **ECUs, Brands, Services**: the ECU support list (including how Autotuner and KESS3 read each ECU family), brands and search aliases, and the service cards. The tool support that ships with the site is typical for each ECU family; adjust it to what you see on your own tools.
- **Photos**: the Our work gallery. Upload a photo, add a caption and, optionally, the link to its Instagram post. New photos go first; untick **Show on the website** to hide one. The website shows the newest 24.
- **Settings**: business name, headline, hero photo, announcement bar, contact details, WhatsApp number, map location, opening hours, currency, delivery fee, the file service (open or closed, a note for customers, your UPI ID and payee name), social links, the Stage 2 and 3 descriptions, and Telegram alerts. UPI and online payments need the currency set to **INR**.
- **Backup**: download everything as one JSON file, or restore a backup. It includes file service accounts with their password hashes, so keep it private. Uploaded photos (`DATA_DIR/uploads`) and ECU files (`DATA_DIR/ecu-files`) are separate files; the VPS's daily backup includes them.

**The included vehicles, Stage 1, 2 and 3 figures, ECU statuses and products are sample data.** Replace them with your own figures, ECU statuses, prices and photos before launch.

### Admin panel power features

- **Grouped menu** (Sales, File service, Website, Admin) with counts of new items, and a **To do** card on the dashboard listing everything waiting: new orders and enquiries, file orders, UPI payments to check, franchise applications, mechanics to call, referral rewards to pay, low stock.
- **Search everything**: press **Ctrl+K** (⌘K on a Mac) or **/** to find orders, enquiries, customers, file orders, payments, franchise applications, Refer & earn sign-ups, mechanics, products, vehicles, ECUs and offers, and jump straight to one.
- **Delete anything, safely**: every list can delete, including file orders, payments and customers. Deleted items go to the **Recycle bin** for 30 days, with **Undo** on the message after each delete. A customer goes with their credit history, payments and file orders, and comes back with them. Restoring puts records back in the same place; an ECU goes back on its vehicles.
- **Bulk actions**: tick rows (or tick all) to set a status, show or hide on the website, or delete many at once. A bulk change is all or nothing.
- **Export CSV** on every list, for Excel or Google Sheets.
- **Duplicate** any product, offer, package, vehicle or other catalogue item from its editor.
- **Staff logins** (Admin → Staff, owner only). The owner signs in with `ADMIN_USERNAME` / `ADMIN_PASSWORD`. Each partner or employee gets their own login with a role:
  - **Manager**: everything except staff, settings and backups.
  - **Staff**: sees everything except those, and updates orders, enquiries, franchise applications and file orders; can't delete or edit the catalogue.

  Turning an account off or setting a new password signs that person out at once. Staff change their own password from the menu.
- **Activity log** (managers and the owner): every change and sign-in, with who, when and from which address, including failed sign-ins. The newest 3,000 are kept.
- **Automatic backups**: one a day on the server (and one before any restore), the newest 14 kept in `DATA_DIR/backups`. Download or restore them from Admin → Backup, or make one now.
- **Maintenance mode** (Settings → Maintenance mode): visitors see a short notice (HTTP 503, so search engines come back later); signed-in admins still see the site, and the panel shows a reminder banner.

## Security

- The admin session is an HttpOnly, SameSite=Strict cookie. Every change must come from the admin panel itself (custom header plus same-origin check), and failed sign-ins are limited to 5 per 15 minutes per address.
- Public order and enquiry forms accept JSON from this site only. Each address can place 5 orders and 10 enquiries an hour, and an order can hold up to 20 of each item, because an order holds stock as soon as it is placed.
- Power graph images are drawn once and reused, and each address can request 60 a minute, so a burst of requests can't stall the site.
- AI requests are limited to 20 an hour per customer and `AI_DAILY_LIMIT` (default 400) a day in total; Stage 1 reports for a car are reused for a week. Past a limit, the bot uses its built-in answers.
- A Telegram chat raises at most 5 new enquiries (and alerts) a day; after that its latest enquiry is updated.
- Backups are checked with the same rules as the admin forms before they replace anything.
- File service passwords are stored only as scrypt hashes. The customer's sign-in is an HttpOnly cookie (SameSite=Lax, so it survives the return from Razorpay); every change must carry the file page's own header from this site. Failed sign-ins are limited per address and per account, sign-ups to 5 an hour per address, uploads to 30 an hour per customer.
- Credit prices always come from the server, balances can't go below zero, and every change to a balance is written to the history in the same step. A Razorpay payment only adds credits when Razorpay's signature checks out (or Razorpay's API says the link was paid in full), and only once.
- ECU files are stored under random names outside the website folder and only sent, as downloads, to the customer who uploaded them and to the admin. Files nobody ordered with are deleted after a day.
- Uploads are checked to be real PNG, JPEG or WebP files, saved under random names, and served with a strict content type.
- Every page is sent with a strict Content Security Policy, all customer-entered text is inserted as text, never as HTML, and links that would run script are dropped.

## Host it on your own VPS

Any VPS running Ubuntu 22.04 or 24.04, or Debian 12, works; 1 vCPU and 1 GB of memory is plenty. `deploy/vps/install.sh` sets up:

- Node.js 22, with the app as a systemd service that restarts on failure and starts on boot. It listens only on `127.0.0.1`, behind Caddy.
- [Caddy](https://caddyserver.com/docs/install#debian-ubuntu-raspbian) for HTTPS, with certificates issued and renewed automatically.
- A firewall that leaves only SSH, HTTP and HTTPS open.
- A daily backup of all data, keeping the last 14 days.

1. Add a DNS **A** record pointing your domain (e.g. `shop.example.com`) to the VPS's IP address. For a main domain, add one for `www` too: once both point at the server, the installer sets up `www.` as well and sends it to the main address.
2. Put the code in `/opt/unity-performance`, either from a zip or with git.

   **From a zip (simplest).** Upload `unity-performance-vps.zip` to the server. From a Mac or Linux terminal, or Windows PowerShell, use the command below; WinSCP or FileZilla over SFTP also work. Use the username your provider gave you, e.g. `root` or `ubuntu`.

   ```bash
   scp unity-performance-vps.zip root@YOUR_SERVER_IP:~/
   ```

   Then, on the server:

   ```bash
   sudo apt-get update && sudo apt-get install -y unzip
   sudo unzip -q ~/unity-performance-vps.zip -d /opt
   ```

   **With git (updates with one command).** Connect with SSH. For a private repository, give the server a read-only deploy key:

   ```bash
   sudo apt-get update && sudo apt-get install -y git
   sudo ssh-keygen -t ed25519 -N "" -C unity-vps -f /root/.ssh/unity_deploy
   sudo cat /root/.ssh/unity_deploy.pub
   ```

   In GitHub, open the repository → **Settings → Deploy keys → Add deploy key**, paste the key and leave write access off. Then:

   ```bash
   sudo git -c core.sshCommand="ssh -i /root/.ssh/unity_deploy" clone -b claude/unity-performance-ai-vehicle-search-fw2o30 git@github.com:thedevilhackers/torque-guide-telegram-bot.git /opt/unity-performance
   sudo git -C /opt/unity-performance config core.sshCommand "ssh -i /root/.ssh/unity_deploy"
   ```

   Type `yes` if asked to trust github.com. For a public repository, `sudo git clone -b claude/unity-performance-ai-vehicle-search-fw2o30 https://github.com/thedevilhackers/torque-guide-telegram-bot.git /opt/unity-performance` is enough. Once this branch is merged, use `main` instead.
3. Run the installer with your domain:

   ```bash
   sudo bash /opt/unity-performance/deploy/vps/install.sh shop.example.com
   ```

   It asks for the WhatsApp number, Telegram bot token, OpenAI key and admin password (press Enter to have one created), checks the app on the server, starts it, and prints the addresses. Without a domain it serves plain HTTP on the server's IP, which is fine for a first look but sends the admin password unencrypted.
4. Stop any other copy that uses the same Telegram token (Render, your computer): only one copy can run the bot.

Day to day:

- **Update**: with git, `sudo bash /opt/unity-performance/deploy/vps/update.sh`. With a zip, upload the new zip and run `sudo bash /opt/unity-performance/deploy/vps/update.sh ~/unity-performance-vps.zip`. Either way it checks the new version in a separate copy first, switches only if the checks pass, and goes back to the previous version if the new one doesn't start. Your settings and data live outside the code folder, so updates never touch them.
- **Switch back to the IP address** (for example after trying a domain that isn't ready): `sudo bash /opt/unity-performance/deploy/vps/install.sh --ip`. Run without a domain, the installer keeps the domain from last time only if it points at the server.
- **Change keys or the admin password**: `sudo nano /etc/unity-performance/env`, then `sudo systemctl restart unity-performance`.
- **Logs and status**: `sudo journalctl -u unity-performance -f` and `systemctl status unity-performance`.
- **Backups**: `/var/backups/unity-performance`. Copy them off the server now and then, or turn on your provider's snapshots, because a backup on the same server is lost with it. To restore one:

  ```bash
  sudo systemctl stop unity-performance
  sudo tar -xzf /var/backups/unity-performance/unity-performance-YYYY-MM-DD.tar.gz -C /var/lib/unity-performance
  sudo chown -R unity:unity /var/lib/unity-performance
  sudo systemctl start unity-performance
  ```

- **Moving from another copy**: on the old copy, **Admin → Backup → Download backup**; on the new one, **Admin → Backup → Restore** with that file. That moves everything except uploaded photos. To bring the photos too, restore the old copy's whole data folder the same way as a backup.

## Host it on Render (24/7)

`render.yaml` defines a single **web service** with a 1 GB **persistent disk** mounted at `/var/data` (`DATA_DIR`). The disk lets orders, products, settings and uploads survive redeploys.

1. Put this project in a private GitHub repository. Do not upload `.env`.
2. In [Render](https://dashboard.render.com/), create a **Blueprint** from the repository.
3. Enter `ADMIN_PASSWORD`, `TELEGRAM_BOT_TOKEN`, `OPENAI_API_KEY` and `WHATSAPP_NUMBER` in Render's secret fields.
4. Deploy. The log shows `Unity Performance website is running…` and, with a token, the bot line. Your site is at the `onrender.com` address Render shows, and you can add your own domain in Render's settings.
5. Telegram allows only one process to read a bot's messages. Stop any local `npm start` that uses the same token. If you created the earlier background-worker version of this bot on Render, delete that service.

Web services with disks need a paid instance type (the blueprint uses Starter). Check the price Render shows before creating it. Keep one instance, because the database is a file on the disk.

## Customise

- **Content and catalogue**: use the admin panel. The first-run defaults live in `src/seed-data.js`.
- **Look**: `public/css/site.css` (colour tokens at the top), `public/css/lux.css` (the file service, in the same colours) and `public/admin/admin.css`.
- **Telegram PNG graph**: `THEME` in `src/dyno-chart.js`.
- **AI gain limits**: `STAGE1_GAINS` in `src/vehicles.js`.

## Home page and file service

The home page is `public/index.html` with `public/js/home.js` and `public/css/site.css`. The city pages are `public/car-tuning-*.html` with `public/js/city.js`; their questions, and the structured data for every page, are in `src/web/seo.js`. The file service is `public/files.html` with `public/js/files.js`, `public/js/lux.js` and `public/css/lux.css`. A fiery landing page and a black-and-gold page were tried as the home page and removed; they remain in the git history.

## Brand

The logo and icons were cut from the Unity Motorsports Performance banner; the original banner and poster are in `brand/source/`. The logo is chrome and red artwork with a transparent background, made for dark backgrounds, which is why the header stays dark on every page.

- `public/brand/logo.webp`: the site header and the home page. `public/brand/logo.png`: the top of every power graph image. `public/brand/share.jpg`: the picture shown when someone shares a link to the site.
- `public/brand/icon-32.png` and `public/brand/apple-touch-icon.png`: the browser tab, phone home screen and admin panel.
- `brand/logo-transparent.png` and `brand/turbo-symbol-transparent.png`: for print and social posts.
- Telegram pictures, set in [@BotFather](https://t.me/BotFather) under `/mybots` → your bot → **Edit Bot**:
  - **Edit Botpic**: send `brand/telegram-profile-photo.png`.
  - **Edit Description Picture**: send `brand/telegram-description-picture.png` (640×360, shown before a customer presses Start).

To change the logo later, replace `public/brand/logo.webp` and `public/brand/logo.png` with new files of the same names.

**Employee ID card** (`brand/id-card/`): a standard ID card size (54 × 85.6 mm, upright) in a dark, futuristic style, with the logo, a cut-corner photo frame, and boxes for the name, designation (job title) and employee code; the back has the workshop address, phone, a QR code to the website and a signature box.

- `unity-id-card.html`: open it in Chrome or Safari on a computer to type a name, designation (pick one from the list or type your own) and employee code, add a photo and print, on A4 paper to cut out and laminate, or on an ID card printer. Leave the fields empty to print blank cards and fill them in by hand.
- `unity-id-card-blank.pdf` (card size, front and back) and `unity-id-card-blank-a4.pdf` (A4 with cut marks) are the blank card ready to print; `unity-id-card-front.png` and `unity-id-card-back.png` are each side at 600 dpi for a print shop.
- To change the design, edit `source/card.html`, then run `node brand/id-card/source/build.mjs`. `source/export.cjs` remakes the PDFs and pictures; it needs [Playwright](https://playwright.dev). The card uses the site's fonts plus Orbitron (`source/fonts/`, SIL Open Font License).

## Project layout

```
src/server.js           starts the website + bot
src/web/                HTTP router, public API, file service API, admin API, auth
src/db.js               JSON database (DATA_DIR/db.json)
src/seed-data.js        first-run vehicles, ECUs, brands, services, products, settings
src/records.js          orders and enquiries
src/file-service.js     tuning file service: accounts, credits, ECU files, file orders, payments
src/razorpay.js         Razorpay payment links (optional online payments)
src/providers/          fast-chiptuningfiles.com (sending by hand for now)
src/alerts.js           Telegram alerts: link codes, alert chats, messages
src/validation.js       admin input validation
src/conversation.js     Telegram conversation flow
src/dyno-chart.js       Stage 1 curves + PNG graph
public/                 website, shop and admin panel (no build step)
public/brand/           logo, icons and link-preview picture used by the site and the power graphs
deploy/vps/             VPS installer and updater (systemd, Caddy, firewall, backups)
brand/                  brand kit: originals, transparent logo, Telegram pictures, employee ID card
test/                   node --test suites
```

## Official references

- [Telegram: creating a bot with BotFather](https://core.telegram.org/bots/tutorial)
- [Telegram Bot API](https://core.telegram.org/bots/api)
- [Render Blueprints](https://render.com/docs/blueprint-spec) and [persistent disks](https://render.com/docs/disks)
- [OpenAI API keys](https://platform.openai.com/api-keys)
