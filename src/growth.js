import { broadcast } from "./alerts.js";
import { whatsappConfigured } from "./config.js";
import { db, settings, transact } from "./db.js";
import { aiEnabled } from "./openai.js";
import { socialTargets } from "./social.js";
import { escapeHtml as h } from "./telegram.js";
import { getVehicle } from "./vehicles.js";

// The growth plan's routine, done by the website: the numbers for each week worked out from its own
// records, the setup steps ticked from its own settings, a to-do list sent to the team's Telegram every
// morning, and a report every Monday. Ad spend and Google reviews live in Meta's, Google's and Google
// Maps' own dashboards, so they're the only numbers left to fill in by hand.

const IST_OFFSET_MS = 5.5 * 60 * 60_000;
const DAY_MS = 86_400_000;

// A moment in India: its date ("2026-12-24"), hour, minute and weekday (0 = Sunday).
export function india(at) {
  const local = new Date(at + IST_OFFSET_MS);
  return { date: local.toISOString().slice(0, 10), hour: local.getUTCHours(), minute: local.getUTCMinutes(), weekday: local.getUTCDay() };
}

// Midnight in India at the start of the day, or of the Monday-to-Sunday week, that contains `at`.
const dayStart = (at) => Date.parse(`${india(at).date}T00:00:00Z`) - IST_OFFSET_MS;
export const weekStart = (at) => dayStart(at) - ((india(at).weekday + 6) % 7) * DAY_MS;

const SLOT_LABELS = { morning: "9–12", afternoon: "12–3", evening: "3–6" };

// What happened between `from` and `to` (milliseconds), from the website's own records.
export function periodNumbers(data, from, to) {
  const within = (iso) => {
    const at = Date.parse(iso ?? "");
    return Number.isFinite(at) && at >= from && at < to;
  };
  const contacts = data.waContacts ?? [];
  const enquiries = (data.enquiries ?? []).filter((entry) => within(entry.createdAt));
  return {
    newChats: contacts.filter((contact) => within(contact.createdAt) && contact.messages.some((message) => message.dir === "in")).length,
    activeChats: contacts.filter((contact) => contact.messages.some((message) => message.dir === "in" && within(message.at))).length,
    enquiries: enquiries.length,
    visitRequests: enquiries.filter((entry) => entry.source === "whatsapp").length,
    websiteEnquiries: enquiries.filter((entry) => entry.source === "website").length,
    jobsDone: contacts.filter((contact) => within(contact.jobDoneAt)).length,
    referrals: (data.referrals ?? []).filter((entry) => within(entry.createdAt)).length,
    newPartners: (data.referrers ?? []).filter((entry) => within(entry.createdAt)).length,
    postsPublished: (data.socialPosts ?? []).filter((post) => within(post.postedAt)).length,
    orders: (data.orders ?? []).filter((order) => within(order.createdAt) && order.status !== "cancelled").length
  };
}

// The cars people asked about most: cars the WhatsApp assistant showed, and cars in enquiries.
export function topCars(data, from, to, limit = 5) {
  const counts = new Map();
  const add = (name) => name && counts.set(name, (counts.get(name) ?? 0) + 1);
  for (const contact of data.waContacts ?? []) {
    for (const seen of contact.carsSeen ?? []) {
      const at = Date.parse(seen.at);
      if (at >= from && at < to) {
        const vehicle = getVehicle(seen.id);
        add(vehicle ? `${vehicle.brand} ${vehicle.model}` : "");
      }
    }
  }
  for (const enquiry of data.enquiries ?? []) {
    const at = Date.parse(enquiry.createdAt);
    if (at >= from && at < to && enquiry.source !== "whatsapp") add(enquiry.vehicle?.name?.replace(/\s+\(.*\)$/, ""));
  }
  return [...counts].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0])).slice(0, limit).map(([name, count]) => ({ name, count }));
}

// The setup steps of the growth plan that the website can check for itself. section is where in the
// admin panel each is done.
export function setupChecklist(data = db()) {
  const current = settings();
  const targets = socialTargets();
  const queued = (data.socialPosts ?? []).filter((post) => post.status === "queued").length;
  return [
    { id: "site", title: "Website address set", done: /^https:\/\//.test(current.siteUrl ?? ""), section: "settings" },
    { id: "alerts", title: "Telegram alerts connected", done: (data.alertChats ?? []).length > 0, section: "settings" },
    { id: "pixel", title: "Meta Pixel on", done: Boolean(current.metaPixelId), section: "settings" },
    { id: "gtag", title: "Google tag on", done: Boolean(current.googleAnalyticsId || current.googleAdsId), section: "settings" },
    { id: "offer", title: "An offer on the website", done: (data.offers ?? []).some((offer) => offer.active), section: "offers" },
    { id: "wa", title: "WhatsApp assistant connected", done: whatsappConfigured(), section: "whatsapp" },
    { id: "ai", title: "AI answers on WhatsApp", done: aiEnabled(), section: "whatsapp" },
    { id: "review", title: "Review request after each job", done: Boolean(current.waReviewTemplate), section: "settings" },
    { id: "reminder", title: "Service reminder after each job", done: Boolean(current.waReminderTemplate), section: "settings" },
    { id: "instagram", title: "Instagram connected", done: targets.instagram, section: "social" },
    { id: "facebook", title: "Facebook connected", done: targets.facebook, section: "social" },
    { id: "autopost", title: "Auto-posting switched on", done: Boolean(current.socialAutoPost), section: "settings" },
    { id: "queue", title: "10 or more posts waiting in the queue", done: queued >= 10, section: "social" },
    { id: "partners", title: "5 Refer & earn partners signed up", done: (data.referrers ?? []).length >= 5, section: "referrers" }
  ];
}

// Reminders tied to Ranchi's calendar, by month and day (inclusive; a range can run over New Year).
export const SEASON_HOOKS = [
  { from: "12-20", to: "01-05", text: "Year-end road trips to Netarhat, Patratu and Betla: remind customers to get the car checked before they go." },
  { from: "01-08", to: "01-14", text: "Makar Sankranti is on 14 January: a good week to send past customers a festive offer from WhatsApp offers." },
  { from: "01-18", to: "01-26", text: "Republic Day week: announce it now if you're running a Stage 1 week." },
  { from: "01-06", to: "02-28", text: "Wedding season: push ceramic coating and detailing for wedding and family cars." },
  { from: "03-01", to: "03-31", text: "Before summer and after Holi: AC checks, washes and paint protection." }
];

export function seasonHooks(at) {
  const today = india(at).date.slice(5);
  return SEASON_HOOKS.filter(({ from, to }) => (from <= to ? today >= from && today <= to : today >= from || today <= to)).map((hook) => hook.text);
}

const firstName = (name) => String(name ?? "").trim().split(/\s+/)[0] || "Customer";
const ago = (iso, now) => {
  const hours = Math.max(0, Math.floor((now - Date.parse(iso)) / 3_600_000));
  return hours < 24 ? `${hours} h ago` : `${Math.floor(hours / 24)} d ago`;
};

// Today's to-do list, from what's waiting in the website.
export function todayTodo(data, now) {
  const today = india(now).date;
  const tomorrow = india(now + DAY_MS).date;
  const current = settings();
  const yesterdayFrom = dayStart(now) - DAY_MS;
  const visits = (data.enquiries ?? []).filter((entry) => entry.visit?.date === today && entry.status !== "closed");
  const posts = (data.socialPosts ?? []).filter((post) => post.status === "queued");
  const timedToday = posts.filter((post) => post.scheduledAt && india(Date.parse(post.scheduledAt)).date === today);
  const nextAt = data.socialState?.nextAt ? Date.parse(data.socialState.nextAt) : NaN;
  const inTurn = current.socialAutoPost && Number.isFinite(nextAt) && india(nextAt).date === today ? posts.find((post) => !post.scheduledAt) : null;
  return {
    date: today,
    waiting: (data.waContacts ?? []).filter((contact) => contact.needsReply).map((contact) => ({ name: contact.name || `+${contact.waId}`, waId: contact.waId })),
    newEnquiries: (data.enquiries ?? [])
      .filter((entry) => entry.status === "new")
      .map((entry) => ({ name: entry.customer?.name ?? "", phone: entry.customer?.phone ?? "", car: entry.vehicle?.name ?? "", source: entry.source, createdAt: entry.createdAt })),
    visitsToday: visits.map((entry) => ({ name: entry.customer?.name ?? "", phone: entry.customer?.phone ?? "", car: entry.vehicle?.name ?? "", slot: SLOT_LABELS[entry.visit.slot] ?? "" })),
    visitsTomorrow: (data.enquiries ?? []).filter((entry) => entry.visit?.date === tomorrow && entry.status !== "closed").length,
    postsToday: [...timedToday.map((post) => ({ title: post.title, at: post.scheduledAt })), ...(inTurn ? [{ title: inTurn.title, at: data.socialState.nextAt }] : [])],
    // Customers whose job was marked done yesterday: the review request goes by itself when its template is set.
    reviewAsks: (data.waContacts ?? []).filter((contact) => {
      const done = Date.parse(contact.jobDoneAt ?? "");
      return done >= yesterdayFrom && done < dayStart(now);
    }).map((contact) => contact.name || `+${contact.waId}`),
    reviewsAutomatic: Boolean(current.waReviewTemplate) && whatsappConfigured(),
    season: seasonHooks(now),
    nextSetup: setupChecklist(data).find((step) => !step.done)?.title ?? ""
  };
}

const list = (items, limit, format) => [...items.slice(0, limit).map(format), items.length > limit ? `   …and ${items.length - limit} more` : null].filter(Boolean);

// The morning message for the team's Telegram.
export function digestText(data, now) {
  const todo = todayTodo(data, now);
  const lines = [`☀️ <b>Good morning! Today at ${h(settings().businessName)}</b>`];
  const section = (title, rows) => rows.length && lines.push("", title, ...rows);
  section(`💬 <b>${todo.waiting.length} WhatsApp chat${todo.waiting.length === 1 ? "" : "s"} waiting for a reply</b>`, list(todo.waiting, 5, (chat) => `   • ${h(chat.name)}`));
  section(`📞 <b>Call ${todo.newEnquiries.length} new enquir${todo.newEnquiries.length === 1 ? "y" : "ies"}</b>`, list(todo.newEnquiries, 6, (entry) => `   • ${h(entry.name || "Customer")} ${h(entry.phone)}${entry.car ? ` · ${h(entry.car)}` : ""} · ${ago(entry.createdAt, now)}`));
  section(`🚗 <b>${todo.visitsToday.length} visit${todo.visitsToday.length === 1 ? "" : "s"} requested for today</b>`, list(todo.visitsToday, 8, (visit) => `   • ${visit.slot} · ${h(visit.name || "Customer")} ${h(visit.phone)}${visit.car ? ` · ${h(visit.car)}` : ""}`));
  if (todo.visitsTomorrow) lines.push("", `📅 ${todo.visitsTomorrow} visit${todo.visitsTomorrow === 1 ? "" : "s"} requested for tomorrow: confirm the times today.`);
  section("📸 <b>Going out on Instagram and Facebook today</b>", todo.postsToday.map((post) => `   • ${h(post.title)}, ${new Date(Date.parse(post.at) + IST_OFFSET_MS).toISOString().slice(11, 16)}`));
  if (todo.reviewAsks.length) {
    lines.push("", todo.reviewsAutomatic ? `⭐ Review requests go out automatically today to ${todo.reviewAsks.map(firstName).map(h).join(", ")}.` : `⭐ <b>Ask for a Google review:</b> ${todo.reviewAsks.map(h).join(", ")} (job done yesterday).`);
  }
  section("🗓 <b>This time of year</b>", todo.season.map((text) => `   • ${h(text)}`));
  lines.push("", "✅ <b>Every day</b>: one Story, film every car, ask each happy customer for a review and their Refer &amp; earn link.");
  if (todo.nextSetup) lines.push(`🔧 Next setup step: ${h(todo.nextSetup)} (Admin → Growth).`);
  return lines.join("\n");
}

const change = (now, before) => {
  if (!before && !now) return "";
  if (!before) return " 🆕";
  const percent = Math.round(((now - before) / before) * 100);
  return percent === 0 ? " (same)" : ` (${percent > 0 ? "▲" : "▼"} ${Math.abs(percent)}%)`;
};

// The Monday report: last week against the week before.
export function weeklyText(data, now) {
  const thisWeek = weekStart(now);
  const last = periodNumbers(data, thisWeek - 7 * DAY_MS, thisWeek);
  const before = periodNumbers(data, thisWeek - 14 * DAY_MS, thisWeek - 7 * DAY_MS);
  const cars = topCars(data, thisWeek - 7 * DAY_MS, thisWeek);
  const row = (label, key) => `   ${label}: <b>${last[key]}</b>${change(last[key], before[key])}`;
  return [
    `📊 <b>Last week at ${h(settings().businessName)}</b>`,
    "",
    row("New WhatsApp chats", "newChats"),
    row("Enquiries", "enquiries"),
    row("Visit requests on WhatsApp", "visitRequests"),
    row("Jobs marked done", "jobsDone"),
    row("Referrals", "referrals"),
    row("Posts published", "postsPublished"),
    cars.length ? `\n🚗 <b>Most asked about</b>: ${cars.map((car) => `${h(car.name)} (${car.count})`).join(", ")}` : "",
    "",
    "Add last week's ad spend and Google reviews to the scorecard in the growth plan. Then put more money on the ad that brought the cheapest chats."
  ].filter((line) => line !== "").join("\n");
}

// Sends the morning list (Monday to Saturday, from 9:30 in India) and the Monday report (from 9:35),
// once each, remembering what it sent in the database so a restart doesn't send them twice. A server
// that was down all morning skips that day rather than sending at night.
export function createGrowthReports({ send, now = () => Date.now() } = {}) {
  async function tick() {
    const at = now();
    const { date, hour, minute, weekday } = india(at);
    const current = settings();
    const minutes = hour * 60 + minute;
    const sent = { digest: false, weekly: false };
    const state = db().growthState ?? {};
    if (current.growthDigest && weekday !== 0 && minutes >= 9 * 60 + 30 && minutes < 12 * 60 && state.digestDate !== date) {
      transact((data) => (data.growthState = { ...(data.growthState ?? {}), digestDate: date }));
      await broadcast({ text: digestText(db(), at) }, send);
      sent.digest = true;
    }
    if (current.growthWeekly && weekday === 1 && minutes >= 9 * 60 + 35 && minutes < 12 * 60 && state.weeklyDate !== date) {
      transact((data) => (data.growthState = { ...(data.growthState ?? {}), weeklyDate: date }));
      await broadcast({ text: weeklyText(db(), at) }, send);
      sent.weekly = true;
    }
    return sent;
  }
  function start() {
    const run = () => tick().catch((error) => console.error("Growth report failed:", error.message));
    const timer = setInterval(run, 5 * 60_000);
    timer.unref?.();
    return () => clearInterval(timer);
  }
  return { tick, start };
}

// For the admin panel's Growth page.
export function growthOverview(now = Date.now()) {
  const data = db();
  const thisWeek = weekStart(now);
  const current = settings();
  return {
    setup: setupChecklist(data),
    thisWeek: periodNumbers(data, thisWeek, now + 1),
    lastWeek: periodNumbers(data, thisWeek - 7 * DAY_MS, thisWeek),
    topCars: topCars(data, now - 30 * DAY_MS, now + 1, 8),
    today: todayTodo(data, now),
    automations: {
      digest: current.growthDigest,
      weekly: current.growthWeekly,
      telegram: (data.alertChats ?? []).length > 0,
      nudges: current.waNudgeOn && whatsappConfigured(),
      nudgedThisWeek: (data.waContacts ?? []).filter((contact) => Date.parse(contact.nudgedAt ?? "") >= thisWeek).length,
      seasonal: current.socialSeasonal && current.socialAutoPost,
      reviews: Boolean(current.waReviewTemplate) && whatsappConfigured(),
      reminders: Boolean(current.waReminderTemplate) && whatsappConfigured()
    }
  };
}
