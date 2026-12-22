# The automatic routine

Once the server is updated, the website does the daily and weekly parts of the growth plan by itself. You only need Telegram alerts connected (**Admin → Settings → Telegram alerts**); the WhatsApp parts also need the WhatsApp assistant connected.

## Every morning, on Telegram

Monday to Saturday at 9:30, every linked chat gets a to-do list:

- **WhatsApp chats waiting** for a reply, by name.
- **New enquiries to call**: name, phone number, car, and how long ago they came in.
- **Today's visits** booked on WhatsApp, with the time slot, and how many are booked for tomorrow.
- **What goes out today** on Instagram and Facebook.
- **Who to ask for a Google review**: customers whose job you marked done yesterday. If the review template is set, the request goes automatically and the list just tells you.
- **This time of year**: the season's reminder, such as year-end road trips or the Makar Sankranti offer week.
- **The next setup step** still to do.

To get it any time, press **Admin → Growth → Send today's list to Telegram**.

## Every Monday, on Telegram

At 9:35, a report of last week against the week before:

- New WhatsApp chats
- Enquiries
- Visit requests
- Jobs marked done
- Referrals
- Posts published
- The cars asked about most

Ad spend and Google reviews live in Meta, Google and Google Maps, so add those two to the scorecard in the growth plan.

## WhatsApp follow-up for customers who didn't book

When someone looks at a car's figures on WhatsApp but doesn't book, the assistant sends one friendly message about a day later. It offers a visit with a health check, with **Book visit** and **Team se baat** buttons.

- It goes inside WhatsApp's free 24-hour window, so it costs nothing, and only between 10 am and 7 pm.
- It's sent once at most every 14 days per customer.
- It's never sent to anyone who booked, asked for your team, has a chat waiting for you, or replied STOP.

## Festival posts

While auto-posting is on, these join the Instagram and Facebook queue by themselves, three weeks before their day:

| Day | Post |
| --- | --- |
| 26 December, 10:30 | Year-end drives: get the car checked before Netarhat, Patratu or Betla |
| 1 January, 10:30 | Happy New Year 2027 |
| 10 January, 6:30 pm | Wedding season: ceramic coating and detailing |
| 14 January, 9:30 | Happy Makar Sankranti and Tusu Parab |
| 26 January, 9:30 | Happy Republic Day |
| 7 February, 6:30 pm | Wedding season, again |
| 24 March, 6:30 pm | After Holi: a wash, then paint protection |

They greet and remind; none promises a price or an offer. Remove any you don't want from **Admin → Instagram & Facebook**; a removed one isn't added again. To turn them off, untick **Settings → Instagram & Facebook → Add festival posts by themselves**. The images are in `outputs/ads/social/season-*.jpg`, made with `scripts/seasonal-posts/render.cjs`.

## Switching parts off

**Admin → Settings → Automatic routine** has a switch for each: the morning list, the Monday report and the WhatsApp follow-up.

## What still needs you

Going out and meeting people can't be automated:

- Google Business Profile photos and replies to reviews
- Partner visits and model days
- Filming the cars
- Calling the enquiries on the morning list

The growth plan page has these steps, and the morning list reminds you of them.
