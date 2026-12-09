# WhatsApp AI assistant: setup

The assistant answers customers on WhatsApp at any hour:

- **Car figures.** A customer types their car ("Fortuner 2.8", "Creta diesel", or the pre-filled message from your ads). They get its Stage 1 power and torque, the power graph and a link to the car's page on your website.
- **Visit booking.** They pick a day (Monday to Saturday) and a time slot. The request appears in **Admin → Enquiries** and you get a Telegram alert, so you can confirm the time.
- **Talking to a person.** "Team se baat" hands the chat to you. The assistant goes quiet for 12 hours and you get a Telegram alert. Photos, voice notes and questions it can't answer also come to you.
- **Questions.** Short AI answers in the customer's own language (Hinglish, Hindi or English). It never quotes prices, never mentions a dyno, and never offers to remove emissions equipment.
- **STOP and START.** STOP turns off offers and reminders for that customer; START turns them back on.
- **Inbox.** Every chat is in **Admin → WhatsApp inbox**, where you read and reply, on your phone or computer.
- **Offers and follow-ups.** **Admin → WhatsApp offers** sends festival offers. When you mark a job done in the inbox, the customer automatically gets a review request the next day and a service reminder after 6 months.

The setup takes about an hour.

## Before you start: use a second number

Use a **new number** (a new SIM) for the assistant, not 87096 47229:

- A number on Meta's WhatsApp API can't also be used in the WhatsApp Business app.
- Meta's way to use both at once ("coexistence") is only open to businesses that go through a Meta Solution Partner.
- Keep 87096 47229 on your phone as it is. Put the new number on the website and in your ads, so new customers reach the assistant.

The new SIM only has to receive one SMS or call, for verification. If it already has WhatsApp, delete that WhatsApp account first.

## Part 1: Create the Meta app (on a laptop)

1. Go to **developers.facebook.com** and sign in with the Facebook account that manages your Unity Performance page.
2. Go to **My Apps → Create app**. Choose the use case for WhatsApp ("Connect with customers through WhatsApp"), then pick your **Unity Performance business portfolio**.
3. In the app, open **WhatsApp → API Setup** (on some versions, **Quickstart**):
   1. Press **Add phone number** and enter the new number.
   2. Set the display name to **Unity Performance** and the category to **Automotive**.
   3. Verify the number with the code by SMS.
   4. Copy the **Phone number ID** shown there. This is `WHATSAPP_PHONE_NUMBER_ID`.
4. Go to **App settings → Basic**, press **Show** next to **App secret** and copy it. This is `WHATSAPP_APP_SECRET`.

## Part 2: A permanent access key

The key on the API Setup page expires in 24 hours. Make a permanent one:

1. Go to **business.facebook.com → Settings → Users → System users** and press **Add**. Name it "Website" and give it the **Admin** role.
2. Press **Assign assets**:
   1. Add your **app** with full control.
   2. Add your **WhatsApp account** with full control.
3. Press **Generate new token**:
   1. Choose your app.
   2. Set the expiry to **Never**.
   3. Tick the permissions `whatsapp_business_messaging` and `whatsapp_business_management`.
4. Copy the token. This is `WHATSAPP_TOKEN`. Meta shows it only once.

Keep these values private:

- Only put them in the server file in Part 3.
- Never put them in a chat, an email or GitHub.
- If a token ever leaks, delete it in System users and make a new one.

## Part 3: Put the four values on the server

1. **Update the server** first, with the command in `outputs/START-HERE.md`, step 2.
2. **Make up a verify token**: any phrase of letters and numbers only, e.g. `UnityRanchiAssistant2026`. This is `WHATSAPP_VERIFY_TOKEN`.
3. **Open the settings file** on the server:
   ```bash
   ssh root@81.19.137.7
   nano /etc/unity-performance/env
   ```
4. **Fill in these four lines** at the bottom (add them if missing):
   ```
   WHATSAPP_TOKEN=your-permanent-token
   WHATSAPP_PHONE_NUMBER_ID=your-phone-number-id
   WHATSAPP_APP_SECRET=your-app-secret
   WHATSAPP_VERIFY_TOKEN=UnityRanchiAssistant2026
   ```
5. **Save and restart.** In nano, press Ctrl+O, Enter, then Ctrl+X. Then run:
   ```bash
   systemctl restart unity-performance
   ```

## Part 4: Connect Meta to your website

1. In the Meta app, open **WhatsApp → Configuration**.
2. Under **Webhook**, press **Edit**:
   - **Callback URL:** `https://unityperformance.co/api/whatsapp/webhook`
   - **Verify token:** the same phrase as `WHATSAPP_VERIFY_TOKEN`
3. Press **Verify and save**.
4. Under **Webhook fields**, press **Manage** and subscribe to **messages**.

If verifying fails:

- Check that the server was restarted after saving the env file.
- Check that the verify token matches exactly.

## Part 5: Test it

1. **Check the connection.** Open **Admin → WhatsApp inbox → Send a test** and enter your own WhatsApp number. Meta's "hello world" message should arrive in under a minute.
2. **Chat with it.** From another phone, send **Hi** to the new number. The assistant replies with the greeting and three buttons. Try these:
   - `Fortuner 2.8`, which should send the figures and graph.
   - **Book visit**, which should create a request in Admin → Enquiries and send a Telegram alert.
   - **Team se baat**, which should hand the chat to you, with a Telegram alert.
3. **Reply from the inbox.** In **Admin → WhatsApp inbox**, reply to that chat. The reply arrives on the phone.

Then finish the setup:

1. **Business profile.** In **WhatsApp Manager → Phone numbers → profile**, add your logo, address, hours, website and a short description.
2. **Payment method.** Add one in **WhatsApp Manager → Payment settings**. Replies to customers who wrote to you in the last 24 hours are free; offers, reminders and review requests are charged per message by Meta. See the current India rates in WhatsApp Manager.
3. **Switch the website and ads to the new number.**
   - **Admin → Settings → WhatsApp number:** enter the new number, so every WhatsApp button on the website goes to the assistant.
   - **Ads:** in your "Send WhatsApp message" ads, choose the new number. It must be connected to your Facebook page first: Page settings → Linked accounts → WhatsApp.

## Part 6: Message templates (for offers and follow-ups)

Messages you start yourself must use templates that Meta has approved. Create them in **WhatsApp Manager → Message templates → Create template**, using the names below. Approval usually takes minutes to a day.

`{{1}}` is the customer's first name; the website fills it in.

### review_request (category: Marketing, language: English)

```
Namaste {{1}} ji! 🙏 Thank you for choosing Unity Performance.

How is your car feeling after the tune? If you're happy, a Google review helps other car owners in Ranchi find us: [your Google review link]

Reply here anytime if something doesn't feel right. Reply STOP to stop these messages.
```

Get your review link from **Google Business Profile → Ask for reviews**. Then set **Admin → Settings → WhatsApp assistant → Review request template** to `review_request`.

### service_reminder (category: Utility or Marketing, language: English)

```
Namaste {{1}} ji! It's been about 6 months since your car's visit to Unity Performance.

Time for a quick health check: we scan for faults and check boost, fuel and temperatures. Reply BOOK and we'll find you a time.

📍 L-12, Argora Housing Colony, Ranchi · Mon–Sat 9–6
Reply STOP to stop these messages.
```

Set **Service reminder template** to `service_reminder`. The default is 6 months; you can change it.

If Meta asks for a button, add a **Quick reply** button "Book a visit". When a customer taps it, the assistant starts the booking.

### festival_offer (category: Marketing, language: English)

```
Namaste {{1}} ji! 🪔 Festival offer at Unity Performance, Ranchi.

[Write the offer here, e.g. a free health check with every Stage 1 this week.]

Reply with your car's model and we'll send its power figures. Reply STOP to stop offers.
```

Send it from **Admin → WhatsApp offers → Send an offer**:

1. Type the template name.
2. Tick "{{1}} for the first name".
3. Choose who it goes to.

### Hindi templates

Create the same templates again with the language **Hindi**, with the text written in Hindi. Then set **Template language** to `hi`. Use one language at a time.

## Everyday use

- **Answering chats.** Chats waiting for you show a number on **WhatsApp inbox** in the admin menu, and you get a Telegram alert.
- **Marking jobs done.** Press **Job done** in the chat when a car leaves the workshop. That schedules the review request (next day) and the service reminder.
- **Pausing the assistant.** Use **Pause the assistant** on a chat if you're handling it yourself. It also pauses automatically for 12 hours when you reply. The customer can type **menu** to get it back.
- **Switching it off.** To have every message wait for you (for example on holiday), untick **Settings → WhatsApp assistant → Let the assistant answer customers automatically**.
- **AI answers** need `OPENAI_API_KEY` on the server, which is already set if the website's AI search works. Without it, questions go to you instead.

## If something goes wrong

| Problem | Fix |
| --- | --- |
| Meta says the webhook couldn't be verified | Check that the verify token matches exactly and the server was restarted. Open `https://unityperformance.co/api/whatsapp/webhook`: "Not found" means the four values aren't all set. |
| Customers get no reply | Run `journalctl -u unity-performance -n 50` on the server and look for "WhatsApp". Check that **messages** is subscribed under Webhook fields. |
| "Re-engagement message" when replying | It's been more than 24 hours since the customer last wrote. Only a template can be sent; ask them to message you, or send a template. |
| An offer shows "failed" for everyone | The template isn't approved yet, or its name or language doesn't match WhatsApp Manager. |
| The power graph doesn't show in WhatsApp | **Admin → Settings → Website address** must be `https://unityperformance.co`. |
