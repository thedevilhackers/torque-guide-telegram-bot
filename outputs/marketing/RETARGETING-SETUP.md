# Retargeting: reach again everyone who showed interest

Most people who see a Reel or visit the website don't message the first time. Retargeting keeps showing your ads to exactly those people for a few weeks, until they book. Because they already know you, these ads usually cost far less per WhatsApp chat than ads to strangers.

The website now reports these actions to Meta (Instagram and Facebook) and to Google, once their IDs are set:

- **Page visit:** every page.
- **Car viewed:** a car's page, or a car opened in the car finder. Sent to Meta as `ViewContent`.
- **Search:** typing a car in the finder.
- **WhatsApp tap:** any WhatsApp button on the site. Sent to Meta as `Contact`, and to Google as a conversion.
- **Enquiry sent:** the booking form, franchise application, mechanic sign-up or Refer & earn sign-up. Sent to Meta as `Lead`, and to Google as a conversion.

Nothing typed into a form (name, phone, email) is ever sent. The privacy page (`/privacy`) explains this to visitors.

## Step 1: Meta Pixel (5 minutes)

1. Go to **business.facebook.com → Events Manager → Connect data sources → Web → Meta Pixel**.
2. Name it "Unity Performance website" and enter `unityperformance.co`.
3. Copy the **Pixel ID**: 15 or 16 digits.
4. Enter it in **Admin → Settings → Ads & tracking → Meta Pixel ID** and save.
5. **Check it:** open your website on a phone and tap a WhatsApp button. Within about 20 minutes, Events Manager shows PageView and Contact events.

## Step 2: Google tag (5 minutes)

1. Go to **analytics.google.com → Admin → Create → Property** ("Unity Performance"), then **Web stream** for `unityperformance.co`. Copy the **Measurement ID** (`G-…`).
2. Enter it in **Admin → Settings → Ads & tracking → Google Analytics ID**.
3. If you run Google Ads, also add the Google Ads ID and conversion label (see `GOOGLE-ADS-KIT.md`).
4. In Google Analytics, link Google Ads: **Admin → Product links → Google Ads links**. This lets Google Ads retarget website visitors too.

## Step 3: The audiences (in Meta Ads Manager → Audiences)

Create these **Custom audiences**:

| Name | Source | Rule |
| --- | --- | --- |
| Website visitors, 30 days | Website | All website visitors, 30 days |
| Tapped WhatsApp, 30 days | Website | Event **Contact**, 30 days |
| Looked at a car, 30 days | Website | Event **ViewContent**, 30 days |
| Reel viewers, 30 days | Video | People who watched at least 50% of your Reels, 30 days |
| Instagram engagers, 90 days | Instagram account | Everyone who engaged with @unitytuners, 90 days |
| Messaged us, 90 days | Facebook Page + Instagram | People who sent a message, 90 days |

Then make one **Lookalike audience**:

- **Source:** "Tapped WhatsApp, 30 days". If that has fewer than 100 people at first, use "Website visitors, 30 days".
- **Location:** India. **Size:** 1%.
- In the ad set, narrow it to Ranchi + 40 km, so it finds people in Ranchi most like the ones who already tapped WhatsApp.

Audiences fill up as people visit. Website audiences need about 100 people before Meta will use them, which takes a week or two of posting and ads.

## Step 4: Two always-on campaigns

**A. Come back (retargeting)**

- **Objective:** Engagement → Messaging apps → WhatsApp. Choose the assistant's number once it's set up.
- **Audience:** Website visitors 30 days + Looked at a car + Reel viewers + Instagram engagers. **Exclude** "Messaged us, 90 days", so you don't pay to reach people already chatting.
- **Location:** Ranchi + 40 km.
- **Ads:**
  - The Fortuner and Creta Reel (Hinglish).
  - The Offers post.
  - The "What's the secret?" explainer.
- **Budget:** ₹150 a day.

**B. Find more people like them (lookalike)**

- **Objective:** Engagement → Messaging apps → WhatsApp.
- **Audience:** the 1% lookalike, location Ranchi + 40 km, ages 21–55.
- **Ads:** the "comment your car" Reel (Hinglish) and the Stage 1 post.
- **Budget:** ₹200 a day.

Run both for two weeks, then keep the ads with the lowest **cost per messaging conversation** and pause the rest.

## Google retargeting (optional)

Once the Google tag has run for a couple of weeks, Google Ads has an "All visitors" audience. Add it to your Search campaign as **Observation**: Audiences → Add → Your data. Then raise bids for those people by 20–30%. They're more likely to book.
