import { InputError } from "./records.js";

// Validates admin-panel input and converts it to the stored shape. Throws InputError with a
// message the admin can act on.

const SERVICE_ICONS = ["bolt", "gauge", "wave", "scan", "chip", "wrench", "shield", "sparkle"];
const ECU_STATUSES = ["supported", "on_request", "not_supported"];
// The tools the workshop reads ECUs with, and the ways each can read one.
const TOOL_IDS = ["autotuner", "kess3"];
const READ_METHODS = ["obd", "bench", "boot"];
const FUELS = ["petrol", "diesel"];
const ASPIRATIONS = ["turbo", "supercharged", "naturally_aspirated"];
const UPLOAD_PATH = /^\/uploads\/[a-f0-9]{32}\.(png|jpg|webp)$/;
// Gallery photos that ship with the website (public/gallery).
const BUNDLED_PHOTO = /^\/gallery\/[a-z0-9-]{1,60}\.(png|jpg|webp)$/;

export function slugify(value, separator = "-") {
  return String(value ?? "")
    .toLowerCase()
    .normalize("NFD")
    .replace(/[̀-ͯ]/g, "")
    .replace(/[^a-z0-9]+/g, separator)
    .replace(new RegExp(`^\\${separator}+|\\${separator}+$`, "g"), "")
    .slice(0, 48);
}

function text(value, label, { max = 120, required = false } = {}) {
  const result = String(value ?? "").trim();
  if (required && !result) throw new InputError(`${label} is required.`);
  if (result.length > max) throw new InputError(`${label} must be ${max} characters or fewer.`);
  return result;
}

function number(value, label, { min = -Infinity, max = Infinity, integer = false, optional = false } = {}) {
  if (optional && (value === "" || value === null || value === undefined)) return null;
  const result = Number(value);
  if (value === "" || value === null || value === undefined || !Number.isFinite(result)) throw new InputError(`${label} must be a number.`);
  if (integer && !Number.isInteger(result)) throw new InputError(`${label} must be a whole number.`);
  if (result < min || result > max) throw new InputError(`${label} must be between ${min} and ${max}.`);
  return result;
}

const bool = (value) => value === true || value === "true" || value === "on" || value === 1;

// Accepts an array or newline/comma-separated text.
function list(value, label, { max = 10, itemMax = 120, split = /\r?\n/ } = {}) {
  const items = (Array.isArray(value) ? value : String(value ?? "").split(split)).map((item) => String(item).trim()).filter(Boolean);
  if (items.length > max) throw new InputError(`${label} can have at most ${max} entries.`);
  for (const item of items) if (item.length > itemMax) throw new InputError(`Each entry in ${label} must be ${itemMax} characters or fewer.`);
  return items;
}

function oneOf(value, label, options) {
  if (!options.includes(value)) throw new InputError(`${label} must be one of: ${options.join(", ")}.`);
  return value;
}

function uploadedImage(value, label) {
  const image = text(value, label, { max: 80 });
  if (image && !UPLOAD_PATH.test(image)) throw new InputError(`${label}: upload the image with the Upload button.`);
  return image;
}

function httpsUrl(value, label) {
  const url = text(value, label, { max: 200 });
  if (url && !/^https:\/\/[^\s]+$/i.test(url)) throw new InputError(`${label} must be a link starting with https://`);
  return url;
}

// IDs for ad tracking, each checked against the format its dashboard shows, so a typo can't break the
// site's security policy or load a script from somewhere else.
function trackingId(value, label, pattern, example) {
  const id = text(value, label, { max: 40 }).replace(/\s+/g, "");
  if (id && !pattern.test(id)) throw new InputError(`${label} should look like ${example}.`);
  return id;
}

// WhatsApp message template names are lowercase letters, digits and underscores, as WhatsApp Manager
// creates them; languages are codes such as en, hi or en_US.
export function templateName(value, label) {
  const name = text(value, label, { max: 512 });
  if (name && !/^[a-z0-9_]+$/.test(name)) throw new InputError(`${label} must be the template's name exactly as in WhatsApp Manager: lowercase letters, numbers and underscores.`);
  return name;
}

// The code from a search engine's "HTML tag" verification: the content="…" part, or the whole tag pasted.
function verificationCode(value, label) {
  const raw = text(value, label, { max: 300 });
  const code = (/content=["']([^"']+)["']/.exec(raw)?.[1] ?? raw).trim();
  if (code && !/^[A-Za-z0-9_-]{8,100}$/.test(code)) throw new InputError(`${label} should be the code from the verification tag: letters, numbers, - and _.`);
  return code;
}

// A time of day, 24-hour, in India: "18:30".
function postingTime(value) {
  const time = text(value, "Posting time", { max: 5 }) || "18:30";
  const match = /^([01]?\d|2[0-3]):([0-5]\d)$/.exec(time);
  if (!match) throw new InputError("Posting time must be a 24-hour time such as 18:30.");
  return `${match[1].padStart(2, "0")}:${match[2]}`;
}

export function templateLanguage(value) {
  const code = text(value, "Template language", { max: 10 }) || "en";
  if (!/^[a-z]{2,3}(_[A-Z]{2})?$/.test(code)) throw new InputError("Template language must be a code such as en, hi or en_US.");
  return code;
}

function upiId(value) {
  const id = text(value, "UPI ID", { max: 80 });
  if (id && !/^[A-Za-z0-9._-]{2,64}@[A-Za-z][A-Za-z0-9.-]{1,30}$/.test(id)) throw new InputError("UPI ID must look like name@bank, e.g. unityperformance@okaxis.");
  return id;
}

export function validateProduct(input) {
  const price = Math.round(number(input.price, "Price", { min: 0, max: 10_000_000 }) * 100) / 100;
  const compareAtPrice = number(input.compareAtPrice, "Compare-at price", { min: 0, max: 10_000_000, optional: true });
  if (compareAtPrice !== null && compareAtPrice <= price) throw new InputError("Compare-at price must be higher than the price (or left empty).");
  const image = uploadedImage(input.image, "Image");
  return {
    name: text(input.name, "Name", { required: true, max: 100 }),
    category: text(input.category, "Category", { required: true, max: 40 }),
    price,
    compareAtPrice,
    stock: number(input.stock, "Stock", { min: 0, max: 1_000_000, integer: true, optional: true }),
    description: text(input.description, "Description", { max: 2000 }),
    features: list(input.features, "Features"),
    image,
    featured: bool(input.featured),
    active: bool(input.active)
  };
}

// The Stage 1 graph can only match both peaks inside these limits (see dyno-chart.js tests).
function checkPowerTorque(hp, nm, label) {
  const ratio = nm / hp;
  if (ratio < 0.8 || ratio > 3.5) throw new InputError(`${label}: torque (Nm) must be between 0.8× and 3.5× the power (hp). Check the figures.`);
}

// Stage 2 and 3 are optional; each needs both figures and must beat the stage before it.
function optionalStage(input, stage, previous, stock) {
  const hp = number(input[`stage${stage}Hp`], `Stage ${stage} power`, { min: 40, max: 4000, integer: true, optional: true });
  const nm = number(input[`stage${stage}Nm`], `Stage ${stage} torque`, { min: 50, max: 6000, integer: true, optional: true });
  if (hp === null && nm === null) return undefined;
  if (hp === null || nm === null) throw new InputError(`Enter both Stage ${stage} power and torque, or leave both empty.`);
  if (!previous) throw new InputError(`Add Stage ${stage - 1} figures before Stage ${stage}.`);
  if (hp < previous[0] * 1.02 || nm < previous[1] * 1.02) throw new InputError(`Stage ${stage} must be at least 2% above Stage ${stage - 1}.`);
  if (hp > stock[0] * 3 || nm > stock[1] * 3) throw new InputError(`Stage ${stage} figures above 3× stock aren't realistic. Check the figures.`);
  checkPowerTorque(hp, nm, `Stage ${stage}`);
  return [hp, nm];
}

export function validateVehicle(input, { brandIds, ecuIds }) {
  const fuel = oneOf(input.fuel, "Fuel", FUELS);
  const aspiration = fuel === "diesel" ? "turbo" : oneOf(input.aspiration, "Aspiration", ASPIRATIONS);
  const yearFrom = number(input.yearFrom, "Year from", { min: 1950, max: 2100, integer: true });
  const yearTo = number(input.yearTo, "Year to", { min: yearFrom, max: 2100, integer: true, optional: true });
  const stock = [number(input.stockHp, "Stock power", { min: 40, max: 1500, integer: true }), number(input.stockNm, "Stock torque", { min: 50, max: 2500, integer: true })];
  const stage1 = [number(input.stage1Hp, "Stage 1 power", { min: 40, max: 2400, integer: true }), number(input.stage1Nm, "Stage 1 torque", { min: 50, max: 4000, integer: true })];
  if (stage1[0] < stock[0] * 1.03 || stage1[1] < stock[1] * 1.03) throw new InputError("Stage 1 power and torque must be at least 3% above stock.");
  if (stage1[0] > stock[0] * 1.6 || stage1[1] > stock[1] * 1.6) throw new InputError("Stage 1 gains above 60% aren't realistic for software only. Check the figures.");
  checkPowerTorque(stock[0], stock[1], "Stock");
  checkPowerTorque(stage1[0], stage1[1], "Stage 1");
  const stage2 = optionalStage(input, 2, stage1, stock);
  const stage3 = optionalStage(input, 3, stage2, stock);
  const redline = number(input.redline, "Redline", { min: 3000, max: 10000, integer: true, optional: true });
  const torqueFrom = number(input.torqueFrom, "Peak torque from", { min: 1200, max: 7000, integer: true, optional: true });
  if (redline && torqueFrom && torqueFrom > redline - 1000) throw new InputError("Peak torque must start at least 1,000 rpm below the redline.");
  const brand = text(input.brand, "Brand", { required: true });
  if (!brandIds.includes(brand)) throw new InputError("Choose a brand from the list (add new brands under Brands).");
  const ecus = list(input.ecus, "ECUs", { split: /[\n,]/ });
  for (const ecu of ecus) if (!ecuIds.includes(ecu)) throw new InputError(`Unknown ECU "${ecu}".`);
  return {
    brand,
    model: text(input.model, "Model", { required: true, max: 40 }),
    generation: text(input.generation, "Generation", { max: 30 }),
    years: yearTo ? [yearFrom, yearTo] : [yearFrom],
    engine: text(input.engine, "Engine", { required: true, max: 50 }),
    fuel,
    aspiration,
    stock,
    stage1,
    ...(stage2 && { stage2 }),
    ...(stage3 && { stage3 }),
    ecus,
    keywords: text(input.keywords, "Search keywords", { max: 120 }),
    ...(redline && { redline }),
    ...(torqueFrom && { torqueFrom })
  };
}

export function validateEcu(input) {
  const fuels = list(input.fuels, "Fuels", { split: /[\n,]/ }).filter((fuel) => FUELS.includes(fuel));
  if (!fuels.length) throw new InputError("Choose at least one fuel.");
  // Tool support comes from the admin form (autotuner, kess3) or a stored record (tools). Records from
  // before it existed have none, so the catalogue update can add it.
  const given = TOOL_IDS.some((tool) => input[tool] !== undefined) || (input.tools && typeof input.tools === "object");
  const methods = (value) => {
    const chosen = list(value, "Read methods", { split: /[\n,]/ });
    return READ_METHODS.filter((method) => chosen.includes(method));
  };
  return {
    title: text(input.title, "Name", { required: true, max: 60 }),
    fuels,
    status: oneOf(input.status, "Status", ECU_STATUSES),
    method: text(input.method, "Method", { max: 120 }),
    ...(given && { tools: Object.fromEntries(TOOL_IDS.map((tool) => [tool, methods(input[tool] ?? input.tools?.[tool])])) })
  };
}

export function validateBrand(input) {
  return {
    title: text(input.title, "Name", { required: true, max: 40 }),
    aliases: list(input.aliases, "Search aliases", { split: /[\n,]/, itemMax: 40 }).map((alias) => alias.toLowerCase())
  };
}

export function validateService(input) {
  return {
    title: text(input.title, "Title", { required: true, max: 60 }),
    summary: text(input.summary, "Summary", { required: true, max: 300 }),
    priceLabel: text(input.priceLabel, "Price label", { max: 40 }),
    icon: oneOf(input.icon, "Icon", SERVICE_ICONS),
    active: bool(input.active)
  };
}

// A picture in the home page's "Our work" gallery, optionally linking to its Instagram post.
export function validatePhoto(input) {
  const path = String(input.image ?? "").trim();
  const image = BUNDLED_PHOTO.test(path) ? path : uploadedImage(path, "Photo");
  if (!image) throw new InputError("Upload a photo.");
  return {
    image,
    caption: text(input.caption, "Caption", { max: 100 }),
    link: httpsUrl(input.link, "Link"),
    active: bool(input.active)
  };
}

// Tuning file service: options priced in credits, and the credit packs customers buy.
export const TUNE_OPTION_KINDS = ["tune", "addon"];

const creditAmount = (value, label) => Math.round(number(value, label, { min: 0, max: 100 }) * 100) / 100;

// An option's price for each tuning type it's offered with ({ "stage-1": 0.5, … }). Empty means every
// tuning type, at the option's own credits. tuneIds, when given, are the tuning types that exist.
function optionPrices(value, tuneIds) {
  if (value === undefined || value === null || value === "") return {};
  if (typeof value !== "object" || Array.isArray(value)) throw new InputError("Prices per tuning type are damaged.");
  const prices = {};
  for (const [id, price] of Object.entries(value)) {
    if (!/^[a-z0-9][a-z0-9-]{0,59}$/.test(id) || (tuneIds && !tuneIds.includes(id))) continue;
    prices[id] = creditAmount(price, "A price per tuning type");
  }
  return prices;
}

export function validateTuneOption(input, tuneIds) {
  const kind = String(input.kind ?? "");
  if (!TUNE_OPTION_KINDS.includes(kind)) throw new InputError("Choose whether this is a tuning type or an option.");
  return {
    name: text(input.name, "Name", { required: true, max: 60 }),
    kind,
    // Up to two decimals, e.g. 1.20 credits.
    credits: creditAmount(input.credits, "Credits"),
    description: text(input.description, "Description", { max: 200 }),
    ...(kind === "addon" && { prices: optionPrices(input.prices, tuneIds) }),
    active: bool(input.active)
  };
}

export function validateCreditPack(input) {
  return {
    name: text(input.name, "Name", { required: true, max: 60 }),
    credits: number(input.credits, "Credits", { min: 1, max: 1000, integer: true }),
    price: Math.round(number(input.price, "Price", { min: 1, max: 10_000_000 }) * 100) / 100,
    note: text(input.note, "Note", { max: 120 }),
    active: bool(input.active)
  };
}

export function validateOffer(input) {
  const price = number(input.price, "Price", { min: 0, max: 10_000_000, optional: true });
  const compareAtPrice = number(input.compareAtPrice, "Usual price", { min: 0, max: 10_000_000, optional: true });
  if (compareAtPrice !== null && (price === null || compareAtPrice <= price)) throw new InputError("The usual price must be higher than the offer price (or left empty).");
  return {
    title: text(input.title, "Title", { required: true, max: 80 }),
    badge: text(input.badge, "Label", { max: 30 }),
    description: text(input.description, "Description", { max: 300 }),
    terms: text(input.terms, "Terms", { max: 300 }),
    price: price === null ? null : Math.round(price),
    compareAtPrice: compareAtPrice === null ? null : Math.round(compareAtPrice),
    active: bool(input.active)
  };
}

export function validateFranchisePackage(input) {
  return {
    name: text(input.name, "Name", { required: true, max: 60 }),
    price: Math.round(number(input.price, "Price", { min: 1, max: 1_000_000_000 })),
    items: list(input.items, "What's included", { max: 20, itemMax: 120 }),
    note: text(input.note, "Note", { max: 160 }),
    featured: bool(input.featured),
    active: bool(input.active)
  };
}

export function validateSettings(input) {
  const telegramBot = text(input.telegramBot, "Telegram bot username", { max: 40 }).replace(/^@/, "");
  if (telegramBot && !/^[A-Za-z0-9_]{5,32}$/.test(telegramBot)) throw new InputError("Telegram bot username can only contain letters, numbers and underscores.");
  const currency = text(input.currency, "Currency", { required: true, max: 3 }).toUpperCase();
  if (!/^[A-Z]{3}$/.test(currency)) throw new InputError("Currency must be a 3-letter code such as USD, EUR or LKR.");
  const latitude = number(input.latitude, "Latitude", { min: -90, max: 90, optional: true });
  const longitude = number(input.longitude, "Longitude", { min: -180, max: 180, optional: true });
  if ((latitude === null) !== (longitude === null)) throw new InputError("Enter both latitude and longitude, or neither.");
  return {
    businessName: text(input.businessName, "Business name", { required: true, max: 60 }),
    ownerName: text(input.ownerName, "Owner / founder name", { max: 60 }),
    ownerTitle: text(input.ownerTitle, "Owner's title", { max: 60 }),
    tagline: text(input.tagline, "Tagline", { max: 80 }),
    heroTitle: text(input.heroTitle, "Headline", { required: true, max: 60 }),
    heroSubtitle: text(input.heroSubtitle, "Sub-headline", { max: 200 }),
    heroImage: uploadedImage(input.heroImage, "Hero image"),
    stage2Note: text(input.stage2Note, "Stage 2 note", { max: 400 }),
    stage3Note: text(input.stage3Note, "Stage 3 note", { max: 400 }),
    alertOrders: bool(input.alertOrders),
    alertEnquiries: bool(input.alertEnquiries),
    alertFiles: bool(input.alertFiles),
    fileServiceOpen: bool(input.fileServiceOpen),
    fileServiceNote: text(input.fileServiceNote, "File service note", { max: 300 }),
    upiId: upiId(input.upiId),
    upiName: text(input.upiName, "UPI payee name", { max: 60 }),
    franchiseOpen: bool(input.franchiseOpen),
    franchiseTerms: list(input.franchiseTerms, "Good to know", { max: 12, itemMax: 200 }),
    referralOpen: bool(input.referralOpen),
    referralReward: Math.round(number(input.referralReward, "Reward per tune", { min: 0, max: 100_000 })),
    referralDiscount: Math.round(number(input.referralDiscount, "Discount for the customer", { min: 0, max: 100_000 })),
    referralTerms: list(input.referralTerms, "Refer & earn terms", { max: 10, itemMax: 200 }),
    mechanicsOpen: bool(input.mechanicsOpen),
    maintenanceMode: bool(input.maintenanceMode),
    maintenanceMessage: text(input.maintenanceMessage, "Maintenance message", { max: 300 }),
    siteUrl: httpsUrl(input.siteUrl, "Website address").replace(/\/+$/, ""),
    announcement: text(input.announcement, "Announcement bar", { max: 140 }),
    currency,
    shopNote: text(input.shopNote, "Shop note", { max: 200 }),
    deliveryFee: number(input.deliveryFee, "Delivery fee", { min: 0, max: 100_000 }),
    whatsappNumber: text(input.whatsappNumber, "WhatsApp number", { max: 30 }).replace(/\D/g, ""),
    telegramBot,
    phone: text(input.phone, "Phone", { max: 30 }),
    email: text(input.email, "Email", { max: 120 }),
    address: text(input.address, "Address", { max: 200 }),
    latitude,
    longitude,
    hours: text(input.hours, "Opening hours", { max: 120 }),
    instagram: httpsUrl(input.instagram, "Instagram"),
    facebook: httpsUrl(input.facebook, "Facebook"),
    tiktok: httpsUrl(input.tiktok, "TikTok"),
    youtube: httpsUrl(input.youtube, "YouTube"),
    metaPixelId: trackingId(input.metaPixelId, "Meta Pixel ID", /^\d{10,20}$/, "a 15- or 16-digit number from Meta Events Manager"),
    googleAnalyticsId: trackingId(String(input.googleAnalyticsId ?? "").toUpperCase(), "Google Analytics ID", /^G-[A-Z0-9]{4,20}$/, "G-ABC123XYZ9"),
    googleAdsId: trackingId(String(input.googleAdsId ?? "").toUpperCase(), "Google Ads ID", /^AW-\d{6,15}$/, "AW-123456789"),
    googleAdsLeadLabel: trackingId(input.googleAdsLeadLabel, "Google Ads conversion label", /^[A-Za-z0-9_-]{4,40}$/, "AbC-D_efGhIjKlMnOp"),
    waAssistantOn: bool(input.waAssistantOn),
    waReviewTemplate: templateName(input.waReviewTemplate, "Review request template"),
    waReminderTemplate: templateName(input.waReminderTemplate, "Service reminder template"),
    waReminderMonths: Math.round(number(input.waReminderMonths ?? 6, "Service reminder after (months)", { min: 1, max: 24 })),
    waTemplateLanguage: templateLanguage(input.waTemplateLanguage),
    socialAutoPost: bool(input.socialAutoPost),
    socialEveryDays: Math.round(number(input.socialEveryDays ?? 2, "Post every (days)", { min: 1, max: 7 })),
    socialTime: postingTime(input.socialTime),
    socialSeasonal: bool(input.socialSeasonal ?? true),
    growthDigest: bool(input.growthDigest ?? true),
    growthWeekly: bool(input.growthWeekly ?? true),
    waNudgeOn: bool(input.waNudgeOn ?? true),
    googleSiteVerification: verificationCode(input.googleSiteVerification, "Google Search Console code"),
    bingSiteVerification: verificationCode(input.bingSiteVerification, "Bing Webmaster code")
  };
}

// Stored vehicles → the flat shape the admin form edits.
export function vehicleFormValues(entry) {
  return {
    ...entry,
    yearFrom: entry.years[0],
    yearTo: entry.years[1] ?? "",
    stockHp: entry.stock[0],
    stockNm: entry.stock[1],
    stage1Hp: entry.stage1[0],
    stage1Nm: entry.stage1[1],
    stage2Hp: entry.stage2?.[0] ?? "",
    stage2Nm: entry.stage2?.[1] ?? "",
    stage3Hp: entry.stage3?.[0] ?? "",
    stage3Nm: entry.stage3?.[1] ?? "",
    redline: entry.redline ?? "",
    torqueFrom: entry.torqueFrom ?? ""
  };
}
