// Pages for drivers across Jharkhand and nearby cities, and the company's About page. The workshop is
// in Ranchi only, so each city page says so plainly and explains the trip; distances and drive times
// are approximate.

const DATE = "2026-12-26";

const cityFaqs = (city, drive) => [
  [`Do you have a workshop in ${city}?`, `No. Our only workshop is in Argora, Ranchi. Drivers from ${city} book a time on WhatsApp and drive in; it's ${drive}.`],
  [`Can my car be tuned in a day if I come from ${city}?`, "Most Stage 1 tunes are finished the same day. Book ahead so we can check your car's ECU and keep the slot free; come early, and we'll tell you when it will be ready."],
  ["How much does it cost?", "It depends on the car and its ECU, so we check yours first and tell you the price before any work starts. Send your car's model, year and fuel on WhatsApp."],
  [`Can a tuner in ${city} use your files?`, "Yes. Tuners and workshops anywhere can order tuning files, including ethanol calibrations, from our online file service."]
];

const citySections = (city, extra) => [
  { h: `Coming from ${city}`, p: [extra, "Message us on WhatsApp with your car's model, year and fuel. We check which ECU it has, confirm what's possible and book a time, so the tools are ready when you arrive."] },
  { h: "What we do at the workshop", ul: ["Stage 1, 2 and 3 ECU tuning for petrol and diesel cars.", "Gearbox (TCU) tuning for automatics and DCTs.", "Ethanol tuning, from E20 to E85.", "Diagnostics and fault scanning.", "Ceramic coating, detailing and servicing."] },
  { h: "Every tune, the same way", ul: ["A health check of every module first.", "Your original file saved, so the car can go back to stock.", "Emissions equipment kept: catalyst, DPF, EGR and AdBlue.", "Road logs at full load, and the results explained at handover."] }
];

const CITIES = [
  { slug: "jamshedpur", city: "Jamshedpur", drive: "about 130 km, roughly three hours depending on traffic", extra: "Jamshedpur is about 130 km from our Argora workshop, roughly three hours by road. Come in the morning and, for most Stage 1 tunes, drive home tuned the same evening." },
  { slug: "dhanbad", city: "Dhanbad", drive: "about 160 km, roughly three and a half to four hours", extra: "Dhanbad is about 160 km from Ranchi, roughly three and a half to four hours. For a Stage 1, plan a full day, or tell us and we'll book the first slot of the morning." },
  { slug: "bokaro", city: "Bokaro", drive: "about 110 km, roughly two and a half to three hours", extra: "Bokaro Steel City is about 110 km from Ranchi, roughly two and a half to three hours by road." },
  { slug: "hazaribagh", city: "Hazaribagh", drive: "about 95 km, roughly two hours", extra: "Hazaribagh is about 95 km from Ranchi, roughly two hours, making it one of the easiest trips to the workshop." },
  { slug: "patna", city: "Patna", drive: "about 330 km, roughly seven to eight hours", extra: "Patna is about 330 km from Ranchi, a long day's drive. Book the first slot of the morning, or plan to stay the night; tell us your plan and we'll fit the job around it.", state: "Bihar" }
];

export const CITY_CONTENT = CITIES.map(({ slug, city, drive, extra, state = "Jharkhand" }) => ({
  path: `/car-tuning-${slug}`,
  title: `Car Tuning & ECU Remapping for ${city} | Unity Performance`,
  description: `Car tuning for ${city} drivers: Stage 1, 2 and 3 ECU remaps, diesel and ethanol tuning at our Ranchi workshop, ${drive.split(",")[0]} away. Book on WhatsApp.`,
  eyebrow: `${city}, ${state}`,
  h1: `Car tuning and ECU remapping for ${city}.`,
  lead: `Our workshop is in Argora, Ranchi. Drivers from ${city} book a time on WhatsApp and drive in for Stage 1, 2 and 3 tuning, diesel and ethanol tunes, diagnostics and ceramic coating.`,
  serviceType: "ECU remapping",
  area: city,
  region: state,
  sections: citySections(city, extra),
  faqs: cityFaqs(city, drive),
  cars: ["toyota_fortuner_28", "hyundai_creta_15t", "mahindra_thar_22d", "mahindra_scorpn_22d", "kia_seltos_15t", "tata_nexon_12t"],
  related: ["/car-tuning-jharkhand", "/car-tuning-ranchi", "/ecu-remapping-ranchi", "/ethanol-tuning"],
  cta: `Hello, I'm coming from ${city} and I'd like to book tuning. My car is: `,
  published: DATE,
  kind: "city"
}));

export const JHARKHAND_HUB = {
  path: "/car-tuning-jharkhand",
  title: "Car Tuning in Jharkhand: ECU Remapping in Ranchi | Unity Performance",
  description: "Car tuning for all of Jharkhand: Stage 1–3 ECU remaps, diesel and E20 ethanol tuning at our Ranchi workshop, for drivers from Jamshedpur, Dhanbad, Bokaro and Hazaribagh.",
  eyebrow: "Jharkhand",
  h1: "Car tuning for all of Jharkhand.",
  lead: "One workshop in Argora, Ranchi, for drivers from every corner of the state: Stage 1, 2 and 3 ECU tuning, diesel and ethanol tunes, diagnostics, ceramic coating and detailing.",
  serviceType: "ECU remapping",
  area: "Jharkhand",
  sections: [
    { h: "How far it is to the workshop", ul: ["Ranchi: the workshop is in Argora.", "Hazaribagh: about 95 km, roughly two hours.", "Bokaro: about 110 km, roughly two and a half to three hours.", "Jamshedpur: about 130 km, roughly three hours.", "Dhanbad: about 160 km, roughly three and a half to four hours."] },
    { h: "Why drivers travel for a tune", p: ["Jharkhand's roads ask a lot of an engine: ghats on the way to Netarhat, long highway runs, full cars and the AC on through the summer. A careful tune adds the mid-range pull that makes those drives easier, and every one of ours starts with a health check and ends with road logs."] },
    { h: "Without the trip", p: ["Workshops anywhere in Jharkhand with Autotuner, KESS3, KTAG, Flex or CMDFlash can order tuning files online from our file service, including ethanol calibrations."] }
  ],
  faqs: [
    ["Where is the workshop?", "L-12, Argora Housing Colony, Ranchi, Jharkhand 834002. Open Monday to Saturday, 9 to 6. Message us on WhatsApp before you come and we'll book a time."],
    ["Do you tune cars from anywhere in Jharkhand?", "Yes, by appointment at our Ranchi workshop. Most Stage 1 tunes are done the same day."],
    ["Do you remove DPF, EGR or AdBlue?", "No. We keep all emissions equipment in place and working, and we don't remove immobilisers."]
  ],
  cars: ["toyota_fortuner_28", "mahindra_thar_22d", "mahindra_scorpn_22d", "mahindra_xuv700_22d", "hyundai_creta_15t", "tata_harrier_20"],
  related: ["/car-tuning-ranchi", "/car-tuning-jamshedpur", "/car-tuning-dhanbad", "/car-tuning-bokaro", "/car-tuning-hazaribagh", "/guides/how-to-choose-a-car-tuner"],
  cta: "Hello, I'd like to book tuning. I'm coming from (city) with my car: ",
  published: DATE,
  kind: "city"
};

export const ABOUT_PAGE = {
  path: "/about",
  title: "About Unity Performance: Car Tuning Workshop, Ranchi",
  description: "Unity Performance (Unity Motorsports Performance) is a car tuning, detailing and servicing workshop in Argora, Ranchi, with an online tuning file service for India.",
  eyebrow: "About us",
  h1: "About Unity Performance.",
  lead: "Unity Performance, also known as Unity Motorsports Performance, is a car tuning and car care workshop in Argora, Ranchi, Jharkhand. We tune petrol and diesel cars, look after their paint and their health, and supply tuning files to workshops across India.",
  sections: [
    { h: "What we do", ul: ["ECU tuning: Stage 1, 2 and 3 for petrol and diesel cars, gearbox (TCU) tuning, and ethanol tunes from E20 to E85.", "Car care: ceramic coating, detailing, washing and servicing.", "Diagnostics: fault scans, live data and honest repair advice.", "An online tuning file service for tuners and workshops in India.", "A franchise programme for people who want to open a Unity Performance workshop in their city."] },
    { h: "How we work", ul: ["A health check before every tune; if a car isn't healthy, we don't tune it until it is.", "Your original file saved, so your car can go back to stock at any time.", "Every file built by hand for your car, fuel and parts, and checked with road logs.", "Figures are estimates for healthy, standard cars. We don't use a dyno, and we say so."] },
    { h: "What we won't do", ul: ["Remove or disable catalysts, DPF, EGR or AdBlue.", "Touch immobilisers or anti-theft systems, or change odometer readings.", "Disable ABS, airbags or stability control.", "Promise dyno numbers we haven't measured."] },
    { h: "Find us", p: ["L-12, Argora Housing Colony, Ranchi, Jharkhand 834002. Monday to Saturday, 9 am to 6 pm. WhatsApp +91 87096 47229. Instagram @unitytuners."] }
  ],
  faqs: [],
  related: ["/services", "/guides", "/tuning", "/franchise", "/refer"],
  cta: "Hello Unity Performance, I have a question: ",
  published: DATE,
  kind: "about"
};
