import { ecus } from "../catalog.js";
import { db, settings } from "../db.js";
import { buildDynoCurves, renderStageChart } from "../dyno-chart.js";
import { FRANCHISE_BACKGROUNDS, activePackages, createFranchiseLead, franchiseText } from "../franchise.js";
import { MECHANIC_AVAILABILITY, MECHANIC_SKILLS, publicMechanics, registerMechanic } from "../mechanics.js";
import { createEnquiry, createOrder, orderText } from "../records.js";
import { findReferrer, registerReferrer, referrerStatus } from "../referrals.js";
import { AUTOTUNER_SOURCE, searchAutotuner } from "../tool-lists.js";
import { imageDataUrl, labelMatches } from "../ecu-label.js";
import * as tuningService from "../tuning-service.js";
import { aiEnabled, identifyVehicle } from "../tuning-service.js";
import { availableStages, brandsWithVehicles, getVehicle, searchVehicles, stageFigures, stageGain, vehicleEntries, vehiclesForBrand } from "../vehicles.js";
import { enquiryText, whatsappLink } from "../whatsapp.js";
import { HttpError, rateLimiter, readJson, sameOrigin, sendBuffer } from "./http.js";

const PUBLIC_SETTINGS = [
  "businessName", "tagline", "heroTitle", "heroSubtitle", "heroImage", "announcement", "currency", "shopNote", "deliveryFee", "whatsappNumber",
  "phone", "email", "address", "latitude", "longitude", "hours", "instagram", "facebook", "tiktok", "youtube", "stage2Note", "stage3Note",
  // Ad tracking IDs are public by design: they appear in every page that loads the pixel or tag.
  "metaPixelId", "googleAnalyticsId", "googleAdsId", "googleAdsLeadLabel"
];

// The "Our work" gallery shows the newest photos; older ones stay in the admin panel.
const MAX_SITE_PHOTOS = 24;

export function vehicleSummary(vehicle) {
  const { id, source, brand, brandId, model, generation, years, engine, fuel, aspiration, ecus: ecuIds = [], stock, stage1, tunable, confidence, notes } = vehicle;
  return {
    id, source, brand, brandId, model, generation, years, engine, fuel, aspiration, ecus: ecuIds, stock, stage1, tunable, confidence, notes,
    gain: tunable ? stageGain(vehicle, 1) : null,
    stages: availableStages(vehicle).map((stage) => ({ stage, ...stageFigures(vehicle, stage), gain: stageGain(vehicle, stage) }))
  };
}

const round = (value) => Math.round(value * 10) / 10;

// The headline numbers on the home page, worked out from the database so they stay true as it changes.
function siteStats() {
  const vehicles = vehicleEntries().map((entry) => getVehicle(entry.id));
  const best = (stage) => Math.max(0, ...vehicles.filter((vehicle) => availableStages(vehicle).includes(stage)).map((vehicle) => stageGain(vehicle, stage).hpPercent));
  return {
    vehicles: vehicles.length,
    // ECU families the workshop tunes, including those done on request.
    ecus: ecus().filter((ecu) => ecu.status !== "not_supported").length,
    stage1Best: best(1),
    stage3Best: best(3)
  };
}

// Stock and every available stage, sampled every 100 rpm (plenty for a smooth SVG line).
export function vehicleCurves(vehicle) {
  const sample = (curve) => {
    const keep = curve.rpm.map((rpm, i) => (rpm % 100 === 0 ? i : -1)).filter((i) => i >= 0);
    return { rpm: keep.map((i) => curve.rpm[i]), power: keep.map((i) => round(curve.power[i])), torque: keep.map((i) => round(curve.torque[i])) };
  };
  const stages = Object.fromEntries(availableStages(vehicle).map((stage) => [stage, buildDynoCurves(vehicle, stage)]));
  return { stock: sample(stages[1].stock), stages: Object.fromEntries(Object.entries(stages).map(([stage, curves]) => [stage, sample(curves.tuned)])) };
}

// Public POSTs must come from this site as JSON; each IP gets a modest allowance of accepted orders
// and enquiries (a rejected one holds no stock and sends no alert, so it isn't counted). An order
// holds its items' stock straight away, so orders get the tightest limit.
const tooMany = () => new HttpError(429, "Too many requests. Please wait a while and try again, or message us on WhatsApp.");

async function publicPost(req, ip, limiter) {
  if (!sameOrigin(req)) throw new HttpError(403, "Requests must come from this website.");
  if (limiter.blocked(ip)) throw tooMany();
  return readJson(req, 50_000);
}

// Checks the allowance again in the same step as saving: requests sent at the same moment all pass
// the check above while their bodies arrive, so only this one can be relied on.
function accept(limiter, ip, create) {
  if (limiter.blocked(ip)) throw tooMany();
  const result = create();
  limiter.hit(ip);
  return result;
}

// ai: the ECU label reader (replaceable in tests).
export function registerPublicRoutes(route, { botUsername, ai = tuningService }) {
  const orderLimiter = rateLimiter({ windowMs: 60 * 60_000, max: 5 });
  const enquiryLimiter = rateLimiter({ windowMs: 60 * 60_000, max: 10 });
  const franchiseLimiter = rateLimiter({ windowMs: 60 * 60_000, max: 3 });
  const signupLimiter = rateLimiter({ windowMs: 60 * 60_000, max: 5 });
  const lookupLimiter = rateLimiter({ windowMs: 15 * 60_000, max: 20 });
  const aiLimiter = rateLimiter({ windowMs: 60 * 60_000, max: 8 });
  const graphLimiter = rateLimiter({ windowMs: 60_000, max: 60 });

  route("GET", "/healthz", ({ res }) => sendBuffer(res, 200, Buffer.from("ok"), "text/plain; charset=utf-8", { "Cache-Control": "no-store" }));

  route("GET", "/api/site", () => {
    const current = settings();
    return {
      settings: { ...Object.fromEntries(PUBLIC_SETTINGS.map((key) => [key, current[key]])), telegramBot: current.telegramBot || botUsername() },
      brands: brandsWithVehicles().map(({ id, title }) => ({ id, title })),
      ecus: ecus().map(({ id, title, fuels, status, method, tools }) => ({ id, title, fuels, status, method, tools: tools ?? {} })),
      services: db().services.filter((service) => service.active),
      photos: db().photos.filter((photo) => photo.active).slice(0, MAX_SITE_PHOTOS).map(({ id, image, caption, link }) => ({ id, image, caption, link })),
      offers: db().offers.filter((entry) => entry.active).map(({ id, title, badge, description, terms, price, compareAtPrice }) => ({ id, title, badge, description, terms, price, compareAtPrice })),
      vehicleCount: vehicleEntries().length,
      stats: siteStats(),
      aiEnabled: aiEnabled()
    };
  });

  route("GET", "/api/vehicles", ({ url }) => {
    const query = (url.searchParams.get("q") ?? "").slice(0, 80);
    const brand = url.searchParams.get("brand");
    // limit lets the home page fetch just the cards it shows instead of the whole database.
    const limit = Number(url.searchParams.get("limit"));
    const entries = Number.isInteger(limit) && limit > 0 ? vehicleEntries().slice(0, limit) : vehicleEntries();
    const vehicles = query ? searchVehicles(query, 12) : brand ? vehiclesForBrand(brand) : entries.map((entry) => getVehicle(entry.id));
    return { vehicles: vehicles.map(vehicleSummary) };
  });

  // Registered before /api/vehicles/:id so "identify" isn't read as a vehicle id.
  route("GET", "/api/vehicles/identify", async ({ url, ip }) => {
    if (!aiEnabled()) throw new HttpError(404, "AI search isn't available.");
    const query = (url.searchParams.get("q") ?? "").trim().slice(0, 80);
    if (query.length < 3) throw new HttpError(400, "Describe your vehicle: make, model, engine and year.");
    if (!aiLimiter.hit(ip)) throw new HttpError(429, "You've reached the AI search limit. Please try again later or message us.");
    const vehicle = await identifyVehicle(`web:${ip}`, query);
    if (!vehicle) throw new HttpError(404, "We couldn't identify that vehicle. Try the make, model, engine size and year.");
    return { vehicle: vehicleSummary(vehicle), curves: vehicle.tunable ? vehicleCurves(vehicle) : null };
  });

  route("GET", "/api/vehicles/:id", ({ params }) => {
    const vehicle = getVehicle(params.id);
    if (!vehicle) throw new HttpError(404, "Vehicle not found.");
    return { vehicle: vehicleSummary(vehicle), curves: vehicleCurves(vehicle) };
  });

  route("GET", "/api/vehicles/:id/graph.png", ({ res, params, url, ip }) => {
    if (!graphLimiter.hit(ip)) throw new HttpError(429, "Too many graph requests. Please wait a minute.");
    const vehicle = getVehicle(params.id);
    const stage = Number(url.searchParams.get("stage") ?? 1);
    if (!vehicle) throw new HttpError(404, "Vehicle not found.");
    if (!availableStages(vehicle).includes(stage)) throw new HttpError(404, `No Stage ${stage} figures for this vehicle.`);
    sendBuffer(res, 200, renderStageChart(vehicle, { businessName: settings().businessName, stage }), "image/png", { "Cache-Control": "no-cache" });
  });

  // Autotuner's compatibility list, searched by ECU, brand or chip (Tool support page).
  route("GET", "/api/tool-list", ({ url }) => ({ source: AUTOTUNER_SOURCE, ...searchAutotuner(url.searchParams.get("q") ?? "", { limit: 60 }) }));

  // A photo of an ECU label, read by the AI and matched to the ECU lists and the car database.
  // Photos are resized in the browser, so a few megabytes is plenty.
  route("POST", "/api/ecu-label", async ({ req, ip }) => {
    if (!ai.aiEnabled()) throw new HttpError(404, "Photo checks aren't available. Send the photo to us on WhatsApp.");
    if (!sameOrigin(req)) throw new HttpError(403, "Requests must come from this website.");
    if (aiLimiter.blocked(ip)) throw new HttpError(429, "You've reached the photo check limit. Please try again later or send the photo on WhatsApp.");
    const body = await readJson(req, 4_000_000);
    const match = /^data:image\/[a-z]+;base64,([A-Za-z0-9+/=]+)$/.exec(String(body.image ?? ""));
    const image = match && imageDataUrl(Buffer.from(match[1], "base64"));
    if (!image) throw new HttpError(400, "Choose a JPEG, PNG or WebP photo.");
    aiLimiter.hit(ip);
    let label;
    try {
      label = await ai.readEcuLabel(`web:${ip}`, image, String(body.car ?? "").slice(0, 120));
    } catch (error) {
      if (error.status) throw error;
      console.error("ECU label read failed:", error.message);
      throw new HttpError(502, "We couldn't read that photo right now. Please try again, or send it to us on WhatsApp.");
    }
    if (!label.readable) return { label };
    const { family, autotuner, vehicles } = labelMatches(label);
    return {
      label,
      family: family && { id: family.id, title: family.title, status: family.status, method: family.method, tools: family.tools ?? {} },
      autotuner,
      vehicles: vehicles.map(vehicleSummary)
    };
  });

  route("GET", "/api/products", () => ({
    products: db()
      .products.filter((product) => product.active)
      .map(({ id, name, category, price, compareAtPrice, stock, description, features, image, featured }) => ({ id, name, category, price, compareAtPrice, stock, description, features, image, featured }))
  }));

  route("POST", "/api/orders", async ({ req, ip }) => {
    const input = await publicPost(req, ip, orderLimiter);
    const order = accept(orderLimiter, ip, () => createOrder(input));
    return {
      order: { number: order.number, items: order.items, subtotal: order.subtotal, deliveryFee: order.deliveryFee, total: order.total, currency: order.currency, fulfilment: order.fulfilment },
      whatsappUrl: whatsappLink(orderText(order, settings().businessName))
    };
  });

  route("POST", "/api/enquiries", async ({ req, ip }) => {
    const input = await publicPost(req, ip, enquiryLimiter);
    const { enquiry, vehicle, stage } = accept(enquiryLimiter, ip, () => createEnquiry(input));
    const text = enquiryText({
      vehicle,
      stage,
      ecu: enquiry.ecu,
      customer: { name: enquiry.customer.name },
      location: enquiry.location ? { text: enquiry.location } : undefined,
      message: [enquiry.vehicle?.source === "ai" ? `Vehicle: ${enquiry.vehicle.name} (AI estimate)` : "", enquiry.message, enquiry.referralCode ? `Referral code: ${enquiry.referralCode}` : ""].filter(Boolean).join(". ")
    });
    return { id: enquiry.id, whatsappUrl: whatsappLink(text) };
  });

  // The franchise page: packages, the "good to know" list and the application form.
  route("GET", "/api/franchise", () => {
    const current = settings();
    return {
      open: current.franchiseOpen,
      terms: current.franchiseTerms,
      packages: activePackages().map(({ id, name, price, items, note, featured }) => ({ id, name, price, items, note, featured })),
      backgrounds: FRANCHISE_BACKGROUNDS
    };
  });

  // Refer & earn: the rates and terms, sign-up, checking a code in the booking form, and earnings.
  route("GET", "/api/refer", () => {
    const { referralOpen, referralReward, referralDiscount, referralTerms } = settings();
    return { open: referralOpen, reward: referralReward, discount: referralDiscount, terms: referralTerms };
  });

  route("POST", "/api/refer", async ({ req, ip }) => {
    const input = await publicPost(req, ip, signupLimiter);
    const { referrer, existing } = accept(signupLimiter, ip, () => registerReferrer(input));
    return { code: referrer.code, existing };
  });

  route("GET", "/api/refer/check", ({ url, ip }) => {
    if (lookupLimiter.blocked(ip)) throw tooMany();
    lookupLimiter.hit(ip);
    const referrer = findReferrer(url.searchParams.get("code"));
    return referrer ? { valid: true, code: referrer.code, discount: settings().referralDiscount } : { valid: false };
  });

  route("POST", "/api/refer/status", async ({ req, ip }) => {
    const input = await publicPost(req, ip, lookupLimiter);
    lookupLimiter.hit(ip);
    return referrerStatus(input);
  });

  // Mechanic network: approved mechanics (no phone numbers) and sign-up.
  route("GET", "/api/mechanics", () => ({ open: settings().mechanicsOpen, mechanics: publicMechanics(), skills: MECHANIC_SKILLS, availability: MECHANIC_AVAILABILITY }));

  route("POST", "/api/mechanics", async ({ req, ip }) => {
    const input = await publicPost(req, ip, signupLimiter);
    const mechanic = accept(signupLimiter, ip, () => registerMechanic(input));
    return { id: mechanic.id };
  });

  route("POST", "/api/franchise", async ({ req, ip }) => {
    const input = await publicPost(req, ip, franchiseLimiter);
    const lead = accept(franchiseLimiter, ip, () => createFranchiseLead(input));
    return { id: lead.id, whatsappUrl: whatsappLink(franchiseText(lead, settings().businessName)) };
  });
}
