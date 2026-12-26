# Automatic promotion: start here

Everything below is built into your website. Once each part is switched on, it runs by itself.

| What | What it does by itself | Guide |
| --- | --- | --- |
| **A Google page for every car** | 181 pages like "Toyota Fortuner 2.8 tuning in Ranchi: 204 → 235 hp", each with figures, power graph, questions and a WhatsApp button. Google finds them through the sitemap, so people searching for their own car find you. | Live as soon as the server is updated. Nothing to set up. |
| **Retargeting (Meta Pixel and Google tag)** | Counts visits, car views and WhatsApp taps, so Instagram, Facebook and Google ads can reach those people again, and find more people like them. | `RETARGETING-SETUP.md` |
| **WhatsApp AI assistant** | Answers customers 24/7: car figures and power graph, visit booking, AI answers to questions, and a hand-over to your team. Includes an inbox in the admin panel, festival offers to past customers, and an automatic review request and 6-month service reminder after each job. | `WHATSAPP-ASSISTANT-SETUP.md` |
| **Instagram and Facebook auto-posting** | Posts from a queue every 2 days at 6:30 pm. 25 ready-made posts and Reels (about 7 weeks) are included, and you can add your own photos. | `SOCIAL-AUTOPOST-SETUP.md` |
| **"Comment your car" Reels** | Commenters get that car's figures by DM automatically (through ManyChat), and the comments push the Reel to more people. | `COMMENT-YOUR-CAR-REELS.md` |
| **Google Search ads** | Shows your ads only to people in Ranchi searching for tuning, their car, or ceramic coating. | `GOOGLE-ADS-KIT.md` |
| **Partners** | Dealers, accessory shops, tyre shops and car clubs send customers for ₹500 per tune, tracked by Refer & earn. | `PARTNER-KIT.md` |
| **Automatic routine** | A to-do list on Telegram every morning (chats waiting, enquiries to call, today's visits and posts, reviews to ask for) and a numbers report every Monday. One WhatsApp follow-up a day later to customers who looked at a car but didn't book. Festival posts that schedule themselves. **Admin → Growth** shows it all, and ticks the setup steps as you finish them. | `AUTOMATIC-ROUTINE.md` |
| **SEO: found on Google** | 10 service pages, a Jharkhand page and 5 city pages, an all-India ethanol tuning page, 13 guides and an About page, each with the structured data Google reads. Every page is in the sitemap, and `/llms.txt` is there for AI assistants. | `SEO-PLAYBOOK.md`: Search Console, Google Business Profile, reviews, listings and links |

## The order to do it in

1. **Update the server** (10 minutes): the command in `outputs/START-HERE.md`, step 2. Your website then has the car pages, the privacy page and all the new admin screens.
2. **Set the website address:** Admin → Settings → Website address = `https://unityperformance.co`, then save.
3. **Pixel and Google tag** (10 minutes): `RETARGETING-SETUP.md`, steps 1 and 2.
4. **Google Business Profile** (if you haven't yet): business.google.com. Add photos, hours, WhatsApp and the website, and ask happy customers for reviews.
5. **WhatsApp assistant** (about 1 hour): `WHATSAPP-ASSISTANT-SETUP.md`.
6. **Instagram and Facebook auto-posting** (20 minutes): `SOCIAL-AUTOPOST-SETUP.md`. Then press Fill the queue and switch it on.
7. **ManyChat comment replies** (30 minutes): `COMMENT-YOUR-CAR-REELS.md`. Do it before the 6th post goes out.
8. **Ads:**
   - The two Meta campaigns in `RETARGETING-SETUP.md`, step 4.
   - The Google Search campaign in `GOOGLE-ADS-KIT.md`.
   - Start small (₹350–750 a day in total) and keep what brings WhatsApp chats.
9. **Partners:** 5 visits a week for a month, with `PARTNER-KIT.md`.

## What only you can do

Some steps need your own logins and payments, so they stay with you:

- Creating the Meta app, Pixel, WhatsApp number, Google Analytics, Google Ads and ManyChat accounts.
- Adding a payment method in Meta and Google.
- Putting secret keys on the server.
- Approving any ad spend.

**Never paste a password, token or app secret into a chat.** The guides show where each one goes: the env file on your server or your admin panel. The IDs that aren't secret (Pixel ID, `G-…`, `AW-…`) go straight into Admin → Settings → Ads & tracking.

## Check before switching on

- **Offers in the ready-made posts:** "Buy one service, get one free", the franchise prices, Refer & earn ₹500 and the hiring post all go out automatically. Remove any post from the queue that's no longer true.
- **Figures:** car figures everywhere come from Admin → Vehicles. Change them there and every car page, WhatsApp reply and new DM list follows.
