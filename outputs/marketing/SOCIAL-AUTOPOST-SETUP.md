# Instagram and Facebook auto-posting: setup

Your website posts to Instagram and your Facebook Page by itself. It takes the next post from a queue every few days at a set time (every 2 days at 6:30 pm by default).

The queue starts with 25 ready-made posts, each with its caption:

- 18 photo posts (9 in English, 9 in Hindi).
- 7 Reels with a voiceover:
  - The Fortuner and Creta Reel in Hinglish, English and Hindi.
  - The "What's the secret?" explainer in English and Hindi.
  - The "comment your car" Reel in Hinglish and English.

At one post every 2 days, that's about 7 weeks of posts. You can add your own photos (workshop jobs, customer cars) at any time.

The silent Reels (Stage 1, Franchise and the 22-second "What's the secret?") aren't included. They need music added in the Instagram app, and posting through the API can't add music, so post those yourself.

## What you need

- **An Instagram professional account.** In the Instagram app, go to **Settings → Account type and tools → Switch to professional account → Business**.
- **Instagram linked to your Facebook Page.** In the Instagram app, go to **Settings → Accounts Center** and add your Facebook account. Or, in Meta Business Suite, go to **Settings → Instagram accounts → Connect**.
- **The Meta app and System User from the WhatsApp setup.** If you haven't done that yet, do parts 1 and 2 of `WHATSAPP-ASSISTANT-SETUP.md` first.

## Step 1: Give the System User the Page and the Instagram account

1. Go to **business.facebook.com → Settings → Users → System users** and choose "Website".
2. Press **Assign assets**:
   1. Under **Pages**, choose your Unity Performance page and turn on **full control**.
   2. Under **Instagram accounts**, choose @unitytuners and turn on **full control**.
3. Press **Generate new token**:
   1. Choose your app.
   2. Set the expiry to **Never**.
   3. Tick these permissions:
      - `pages_show_list`
      - `pages_read_engagement`
      - `pages_manage_posts`
      - `instagram_basic`
      - `instagram_content_publish`
      - `business_management`
      - the two WhatsApp permissions, so one token does everything.
4. Copy the token.

## Step 2: Find the two ids

1. **The Facebook Page id.** Go to **business.facebook.com → Settings → Accounts → Pages**, choose the page; the id is shown under its name.
2. **The Instagram account id.** Go to **business.facebook.com → Settings → Accounts → Instagram accounts**, choose @unitytuners; the id is shown there. It's a long number, usually starting with 178.

## Step 3: Put them on the server

1. Open the settings file, as for WhatsApp:
   ```bash
   ssh root@81.19.137.7
   nano /etc/unity-performance/env
   ```
2. Add these three lines. If you made one token with all the permissions above, you can replace `WHATSAPP_TOKEN` with it and leave out `META_SOCIAL_TOKEN`.
   ```
   META_SOCIAL_TOKEN=the-token-from-step-1
   META_PAGE_ID=your-page-id
   META_IG_USER_ID=your-instagram-account-id
   ```
3. Save (Ctrl+O, Enter, Ctrl+X) and restart:
   ```bash
   systemctl restart unity-performance
   ```

Keep the token private: only in this file, never in a chat, an email or GitHub.

## Step 4: Check, fill and switch on

1. Open **Admin → Instagram & Facebook** and press **Check connection**. It should show @unitytuners and your Page's name.
2. Check that **Admin → Settings → Website address** is `https://unityperformance.co`. Instagram fetches each photo and video from there.
3. Press **Fill the queue**. All 25 ready-made posts are added in a mixed order: English and Hindi, photos and Reels.
4. Test one post. Press **Post now** on the first post, then check Instagram and Facebook. Reels take a few minutes, because Instagram processes them first.
5. Switch on automatic posting. In **Admin → Settings → Instagram & Facebook**, tick **Post automatically**, then set:
   - **Post every (days):** 2.
   - **At:** 18:30.
   - Save.

## Everyday use

- **Add your own photos:** press **Add a post**, choose "My own photo", upload, write a caption and choose Instagram and/or Facebook. Instagram only accepts **JPEG** photos (.jpg); Facebook takes any.
- **Post at a set time:** fill in **Post at a set time** when adding or editing a post, for example a festival offer on the morning of Diwali.
- **Change the order:** use the ↑ ↓ buttons. Use **Edit** to change a caption, and **Remove** to drop a post.
- **If a post fails:** it shows **Failed** or **Partly posted** with Meta's reason. Fix the cause, then press **Try again**. It only posts where it failed, so nothing is posted twice.
- **Pausing:** untick **Post automatically** in Settings. The queue waits.

## Good to know

- Instagram allows 100 posts a day through the API, far more than you'll use.
- Captions can have up to 2,200 characters and 30 hashtags. The website checks both before a post is queued.
- The photos and Reels are served from your website at `/social/…`; only the ready-made files are there.
- **Comments and DMs** still come to the Instagram app. To reply automatically to comments like "Fortuner" with that car's figures, see `COMMENT-YOUR-CAR-REELS.md`.

## If something goes wrong

| Problem | Fix |
| --- | --- |
| "Instagram isn't connected on the server" | `META_IG_USER_ID` or the token is missing from the env file, or the server wasn't restarted. |
| "Set Settings → Website address…" | Set it to `https://unityperformance.co` and save. |
| "Only takes JPEG photos" | Save the photo as .jpg (on a phone, a screenshot of it works) and upload again. |
| Check connection shows a permissions error | Regenerate the token with all the permissions in step 1, with the Page and Instagram account assigned with full control. |
| A Reel fails with "couldn't process the video" | Instagram rejected the file. The ready-made Reels meet Instagram's rules (H.264, AAC, 9:16, under 90 seconds); for your own videos, post them in the app. |
