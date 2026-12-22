// Renders the festival posts the auto-poster schedules by itself (src/social.js, SEASONAL_POSTS) as
// 1080 × 1350 JPEGs in outputs/ads/social. Needs Playwright with Chromium.
//   node scripts/seasonal-posts/render.cjs
const { chromium } = require("playwright");
const path = require("path");

const POSTS = [
  ["season-roadtrip", "Year-end drives", "Netarhat. Patratu.|Betla.", "Get the car checked before the trip: a fault scan, tyres, brakes, coolant and battery."],
  ["season-newyear", "Happy New Year", "Happy New Year|2027", "Thank you, Ranchi, for trusting us with your cars. Here's to a year of smooth, strong drives."],
  ["season-sankranti", "Makar Sankranti", "Happy Makar|Sankranti", "Makar Sankranti aur Tusu Parab ki dher saari shubhkamnayein, aapko aur aapke parivaar ko."],
  ["season-republic", "26 January", "Happy|Republic Day", "Proud to serve the drivers of Jharkhand, from our workshop in Argora, Ranchi."],
  ["season-wedding", "Wedding season", "Shaadi-ready|shine", "Ceramic coating and detailing for wedding and family cars, at our Argora workshop."],
  ["season-holi", "After Holi", "Holi ke baad,|chamak wapas", "Colour stains on the paint? A proper wash first, then ceramic coating to protect it."]
];

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1080, height: 1350 }, deviceScaleFactor: 1 });
  const template = path.join(__dirname, "template.html");
  for (const [name, eyebrow, title, sub] of POSTS) {
    const query = new URLSearchParams({ eyebrow, title, sub });
    await page.goto(`file://${template}?${query}`);
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(150);
    const overflow = await page.evaluate(() => [...document.querySelectorAll(".board > :not(.streak)")].some((el) => el.getBoundingClientRect().bottom > 1350 - 40));
    const out = path.join(__dirname, "../../outputs/ads/social", `${name}.jpg`);
    await page.screenshot({ path: out, type: "jpeg", quality: 90 });
    console.log(name, overflow ? "OVERFLOW" : "ok");
  }
  await browser.close();
})();
