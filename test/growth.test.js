import test from "node:test";
import assert from "node:assert/strict";
import { createServer } from "node:http";
import { existsSync } from "node:fs";

process.env.ADMIN_PASSWORD = "correct-horse-battery";
process.env.WHATSAPP_TOKEN = "t";
process.env.WHATSAPP_PHONE_NUMBER_ID = "1";
process.env.WHATSAPP_APP_SECRET = "s";
process.env.WHATSAPP_VERIFY_TOKEN = "v";
process.env.META_SOCIAL_TOKEN = "t";
process.env.META_PAGE_ID = "2";
process.env.META_IG_USER_ID = "3";

const { createApp } = await import("../src/web/app.js");
const { createWhatsapp } = await import("../src/web/whatsapp-api.js");
const { createGrowthReports, digestText, india, periodNumbers, seasonHooks, setupChecklist, todayTodo, topCars, weekStart, weeklyText } = await import("../src/growth.js");
const { SEASONAL_POSTS, checkPost, createSocial } = await import("../src/social.js");
const { db, transact } = await import("../src/db.js");
const { findContact } = await import("../src/wa-store.js");

// Tuesday 22 December 2026, 11:00 in India.
const NOW = Date.parse("2026-12-22T05:30:00Z");
const iso = (at) => new Date(at).toISOString();
const H = 3_600_000;
const DAY = 24 * H;

function resetData() {
  transact((data) => {
    data.waContacts = [];
    data.enquiries = [];
    data.referrals = [];
    data.referrers = [];
    data.socialPosts = [];
    data.orders = [];
    data.alertChats = [];
    data.growthState = {};
    data.socialState = { nextAt: null, signature: "" };
    Object.assign(data.settings, { siteUrl: "https://unityperformance.co", growthDigest: true, growthWeekly: true, waNudgeOn: true, waAssistantOn: true, socialSeasonal: true, socialAutoPost: false, metaPixelId: "", googleAnalyticsId: "", googleAdsId: "", waReviewTemplate: "", waReminderTemplate: "" });
  });
}

const contact = (waId, fields = {}) => ({
  waId, name: "", createdAt: iso(NOW - 2 * H), updatedAt: iso(NOW), lastInboundAt: iso(NOW - 2 * H), lastOutboundAt: iso(NOW - 2 * H + 5000),
  needsReply: false, botPausedUntil: null, optedOut: false, state: {}, jobDoneAt: null, reviewSentAt: null, reminderSentAt: null,
  messages: [{ id: `in-${waId}`, dir: "in", by: "customer", kind: "text", text: "Hi", at: iso(NOW - 2 * H) }], ...fields
});
const enquiry = (fields = {}) => ({ id: `e${Math.random()}`, createdAt: iso(NOW - H), updatedAt: iso(NOW - H), status: "new", source: "website", customer: { name: "Amit", phone: "+91 98111 11111" }, vehicle: { id: "toyota_fortuner_28", name: "Toyota Fortuner 2.8 AN160 facelift" }, ecu: "", location: "", message: "", notes: "", ...fields });

test("dates and weeks are worked out in Indian time", () => {
  assert.deepEqual(india(NOW), { date: "2026-12-22", hour: 11, minute: 0, weekday: 2 });
  // 00:30 on Monday in India is still Sunday in UTC; its week starts that Monday.
  assert.equal(iso(weekStart(Date.parse("2026-12-20T19:00:00Z"))), "2026-12-20T18:30:00.000Z");
  assert.equal(iso(weekStart(NOW)), "2026-12-20T18:30:00.000Z");
});

test("a period's numbers come from chats, enquiries, jobs, referrals and posts", () => {
  resetData();
  const data = structuredClone(db());
  data.waContacts = [contact("911"), contact("912", { createdAt: iso(NOW - 20 * DAY), jobDoneAt: iso(NOW - H) }), contact("913", { messages: [] })];
  data.enquiries = [enquiry(), enquiry({ source: "whatsapp" }), enquiry({ createdAt: iso(NOW - 9 * DAY) })];
  data.referrals = [{ id: "r1", createdAt: iso(NOW - H) }];
  data.socialPosts = [{ id: "p1", postedAt: iso(NOW - H) }, { id: "p2", postedAt: null }];
  const numbers = periodNumbers(data, NOW - DAY, NOW + 1);
  assert.deepEqual(numbers, { newChats: 1, activeChats: 2, enquiries: 2, visitRequests: 1, websiteEnquiries: 1, jobsDone: 1, referrals: 1, newPartners: 0, postsPublished: 1, orders: 0 });
});

test("the most asked-about cars count what the assistant showed and what was enquired about", () => {
  const data = { waContacts: [contact("921", { carsSeen: [{ id: "toyota_fortuner_28", at: iso(NOW - H) }, { id: "hyundai_creta_15t", at: iso(NOW - H) }] }), contact("922", { carsSeen: [{ id: "toyota_fortuner_28", at: iso(NOW - H) }] })], enquiries: [enquiry({ vehicle: { name: "Toyota Fortuner 2.8" } })] };
  assert.deepEqual(topCars(data, NOW - DAY, NOW + 1), [{ name: "Toyota Fortuner 2.8", count: 3 }, { name: "Hyundai Creta Turbo", count: 1 }]);
});

test("setup steps tick themselves from the website's settings", () => {
  resetData();
  const step = (id) => setupChecklist().find((entry) => entry.id === id).done;
  assert.equal(step("site"), true);
  assert.equal(step("pixel"), false);
  assert.equal(step("wa"), true);
  assert.equal(step("instagram"), true);
  transact((data) => (data.settings.metaPixelId = "123456789012345"));
  assert.equal(step("pixel"), true);
  assert.equal(step("autopost"), false);
});

test("the morning list names what's waiting, today's visits and posts, and is escaped for Telegram", () => {
  resetData();
  const data = structuredClone(db());
  data.waContacts = [contact("931", { name: "Ravi <b>", needsReply: true }), contact("932", { name: "Sunil Kumar", jobDoneAt: iso(NOW - 20 * H) })];
  data.enquiries = [enquiry({ customer: { name: "Amit", phone: "+91 98111 11111" } }), enquiry({ source: "whatsapp", status: "booked", customer: { name: "Neha", phone: "+919822222222" }, visit: { date: "2026-12-22", slot: "evening" } }), enquiry({ status: "booked", visit: { date: "2026-12-23", slot: "morning" } })];
  data.socialPosts = [{ id: "p", status: "queued", title: "Year-end drives (festival post)", scheduledAt: "2026-12-22T05:00:00.000Z" }];
  const todo = todayTodo(data, NOW);
  assert.equal(todo.waiting.length, 1);
  assert.equal(todo.newEnquiries.length, 1);
  assert.deepEqual(todo.visitsToday.map((visit) => [visit.name, visit.slot]), [["Neha", "3–6"]]);
  assert.equal(todo.visitsTomorrow, 1);
  assert.deepEqual(todo.reviewAsks, ["Sunil Kumar"]);
  const text = digestText(data, NOW);
  assert.match(text, /1 WhatsApp chat waiting for a reply/);
  assert.match(text, /Ravi &lt;b&gt;/);
  assert.doesNotMatch(text, /Ravi <b>/);
  assert.match(text, /Call 1 new enquiry/);
  assert.match(text, /3–6 · Neha/);
  assert.match(text, /1 visit requested for tomorrow/);
  assert.match(text, /Year-end drives \(festival post\), 10:30/);
  assert.match(text, /Ask for a Google review:<\/b> Sunil Kumar/);
  assert.match(text, /Netarhat, Patratu and Betla/);
});

test("season hooks follow the calendar, including over New Year", () => {
  assert.equal(seasonHooks(Date.parse("2027-01-02T05:30:00Z")).length >= 1, true);
  assert.match(seasonHooks(Date.parse("2027-01-12T05:30:00Z")).join(" "), /Makar Sankranti/);
  assert.equal(seasonHooks(Date.parse("2027-06-10T05:30:00Z")).length, 0);
});

test("the Monday report compares last week with the week before", () => {
  resetData();
  const monday = Date.parse("2026-12-28T04:30:00Z");
  const data = structuredClone(db());
  data.waContacts = [contact("941", { createdAt: iso(monday - 3 * DAY) }), contact("942", { createdAt: iso(monday - 2 * DAY) }), contact("943", { createdAt: iso(monday - 10 * DAY) })];
  const text = weeklyText(data, monday);
  assert.match(text, /New WhatsApp chats: <b>2<\/b> \(▲ 100%\)/);
  assert.match(text, /Enquiries: <b>0<\/b>/);
});

test("the morning list goes once a day from 9:30 (not Sundays), the report on Mondays, and both can be switched off", async () => {
  resetData();
  transact((data) => (data.alertChats = [{ chatId: "100", name: "Owner", linkedAt: iso(NOW) }]));
  const sent = [];
  const clock = { now: Date.parse("2026-12-28T03:30:00Z") }; // Monday 09:00
  const reports = createGrowthReports({ send: async (chatId, text) => sent.push(text), now: () => clock.now });
  assert.deepEqual(await reports.tick(), { digest: false, weekly: false });
  clock.now = Date.parse("2026-12-28T04:05:00Z"); // 09:35
  assert.deepEqual(await reports.tick(), { digest: true, weekly: true });
  assert.deepEqual(await reports.tick(), { digest: false, weekly: false });
  assert.equal(sent.length, 2);
  assert.match(sent[0], /Good morning/);
  assert.match(sent[1], /Last week at/);
  clock.now = Date.parse("2027-01-03T04:30:00Z"); // Sunday 10:00
  assert.deepEqual(await reports.tick(), { digest: false, weekly: false });
  clock.now = Date.parse("2027-01-04T07:00:00Z"); // Monday 12:30: too late, skipped
  assert.deepEqual(await reports.tick(), { digest: false, weekly: false });
  transact((data) => Object.assign(data.settings, { growthDigest: false, growthWeekly: false }));
  clock.now = Date.parse("2027-01-05T04:30:00Z");
  assert.deepEqual(await reports.tick(), { digest: false, weekly: false });
});

// ---------- WhatsApp: visit dates, cars seen and the follow-up ----------

function fakeCloud() {
  const sent = [];
  const record = (kind) => async (to, ...args) => (sent.push({ kind, to, args }), `wamid.${sent.length}`);
  return { sent, text: record("text"), buttons: record("buttons"), list: record("list"), image: record("image"), template: record("template"), markRead: async () => {} };
}

function kit(start = NOW) {
  const cloud = fakeCloud();
  const clock = { now: start };
  const whatsapp = createWhatsapp({ cloud, ai: { enabled: () => false, answer: async () => "" }, now: () => clock.now, pause: async () => {} });
  let n = 0;
  const say = (from, body, extra = {}) => whatsapp.assistant.handle({ object: "whatsapp_business_account", entry: [{ changes: [{ field: "messages", value: { contacts: [{ wa_id: from, profile: { name: "Rahul" } }], messages: [{ from, id: `m${from}${++n}${Math.random()}`, timestamp: String(Math.floor(clock.now / 1000)), type: "text", text: { body }, ...extra }] } }] }] });
  const choose = (from, id) => say(from, "", { type: "interactive", text: undefined, interactive: { type: "button_reply", button_reply: { id, title: id } } });
  return { cloud, clock, whatsapp, say, choose };
}

test("a WhatsApp booking keeps its day and slot, and the cars a customer looked at are noted", async () => {
  resetData();
  const { say, choose, cloud } = kit();
  await say("919800000001", "Fortuner 2.8");
  assert.equal(findContact("919800000001").carsSeen[0].id, "toyota_fortuner_28");
  await choose("919800000001", "book:toyota_fortuner_28");
  const day = cloud.sent.at(-1).args[2][1].id;
  await choose("919800000001", day);
  await choose("919800000001", "time:morning");
  const booked = db().enquiries.find((entry) => entry.customer?.waId === "919800000001");
  assert.deepEqual(booked.visit, { date: day.slice(4), slot: "morning" });
  assert.ok(findContact("919800000001").bookedAt);
});

test("the follow-up goes once, about a day later, only to people who looked at a car and didn't book", async () => {
  resetData();
  const { say, choose, cloud, clock, whatsapp } = kit(Date.parse("2026-12-21T07:30:00Z")); // Monday 13:00
  await say("919800000011", "Fortuner 2.8"); // looked, didn't book
  await say("919800000012", "Creta diesel"); // looked, then booked
  await choose("919800000012", "book:hyundai_creta_crdi");
  await choose("919800000012", cloud.sent.at(-1).args[2][1].id);
  await choose("919800000012", "time:evening");
  await say("919800000013", "Thar"); // asked something unclear, sees a list, never a car card
  await say("919800000014", "XUV700 diesel"); // looked, then said STOP
  await say("919800000014", "STOP");
  await say("919800000015", "Nexon petrol"); // looked, then asked for the team
  await choose("919800000015", "human");
  const before = cloud.sent.length;
  clock.now += 10 * H; // 23:00: too soon, and outside sending hours
  assert.equal(await whatsapp.outbound.runNudges(), 0);
  clock.now += 11 * H; // Tuesday 10:00, 21 hours later
  assert.equal(await whatsapp.outbound.runNudges(), 1);
  const nudge = cloud.sent.at(-1);
  assert.equal(nudge.to, "919800000011");
  assert.match(nudge.args[0], /Kal aapne \*Toyota Fortuner 2\.8\* ke power figures dekhe the/);
  assert.deepEqual(nudge.args[1].map((button) => button.id), ["book:toyota_fortuner_28", "human"]);
  assert.equal(cloud.sent.length, before + 1);
  assert.equal(await whatsapp.outbound.runNudges(), 0, "only once");
  transact((data) => (data.settings.waNudgeOn = false));
  assert.equal(await whatsapp.outbound.runNudges(), 0);
});

// ---------- Festival posts ----------

test("every festival post has its image and a caption within Instagram's limits", () => {
  for (const entry of SEASONAL_POSTS) {
    assert.ok(existsSync(new URL(`../outputs/ads/${entry.file}`, import.meta.url)), entry.file);
    assert.doesNotThrow(() => checkPost({ kind: "image", file: entry.file, caption: entry.caption, targets: { instagram: true, facebook: true } }), entry.id);
    assert.doesNotMatch(entry.caption, /₹|% off|free|dyno/i, `${entry.id} promises no offer`);
  }
});

test("festival posts join the queue three weeks ahead, once, and a removed one stays removed", () => {
  resetData();
  const clock = { now: NOW };
  const social = createSocial({ client: {}, now: () => clock.now });
  assert.equal(social.addSeasonal(), 3, "Year-end drives (26 Dec), New Year (1 Jan) and wedding season (10 Jan)");
  const queued = db().socialPosts;
  assert.deepEqual(queued.map((post) => post.seasonalId), ["roadtrip-2026", "newyear-2027", "wedding-2027-01"]);
  assert.equal(queued[0].scheduledAt, "2026-12-26T05:00:00.000Z");
  assert.equal(queued[0].file, "/social/season-roadtrip.jpg");
  assert.equal(social.addSeasonal(), 0);
  transact((data) => (data.socialPosts = data.socialPosts.filter((post) => post.seasonalId !== "newyear-2027")));
  assert.equal(social.addSeasonal(), 0, "removed by the owner: not added again");
  clock.now = Date.parse("2027-01-01T05:30:00Z");
  assert.equal(social.addSeasonal(), 1, "Makar Sankranti (14 Jan); Republic Day is still more than three weeks away");
  assert.ok(db().socialPosts.some((post) => post.seasonalId === "sankranti-2027"));
  transact((data) => (data.settings.socialSeasonal = false));
  clock.now = Date.parse("2027-01-20T05:30:00Z");
  assert.equal(social.addSeasonal(), 0);
});

test("the festival images are served for Instagram to fetch", async (t) => {
  const server = createServer(createApp());
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => server.close());
  const response = await fetch(`http://127.0.0.1:${server.address().port}/social/season-sankranti.jpg`);
  assert.equal(response.status, 200);
  assert.equal(response.headers.get("content-type"), "image/jpeg");
});

// ---------- Admin ----------

test("the Growth page shows the overview, and sending the list needs the Telegram bot", async (t) => {
  resetData();
  const server = createServer(createApp());
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => server.close());
  const base = `http://127.0.0.1:${server.address().port}`;
  let cookie = "";
  const request = async (path, { method = "GET", body } = {}) => {
    const response = await fetch(base + path, { method, headers: { "x-forwarded-for": "10.5.0.1", "x-requested-with": "unity-admin", ...(body !== undefined && { "content-type": "application/json" }), ...(cookie && { cookie }) }, body: body !== undefined ? JSON.stringify(body) : undefined });
    const setCookie = response.headers.get("set-cookie");
    if (setCookie) cookie = setCookie.split(";")[0];
    return { status: response.status, data: await response.json() };
  };
  assert.equal((await request("/api/admin/growth")).status, 401);
  await request("/api/admin/login", { method: "POST", body: { username: "admin", password: "correct-horse-battery" } });
  const growth = await request("/api/admin/growth");
  assert.equal(growth.status, 200);
  assert.ok(Array.isArray(growth.data.setup) && growth.data.setup.length >= 10);
  assert.equal(typeof growth.data.thisWeek.newChats, "number");
  assert.match(growth.data.digest, /Good morning/);
  assert.equal(growth.data.telegramRunning, false);
  const send = await request("/api/admin/growth/send", { method: "POST" });
  assert.equal(send.status, 400);
  assert.match(send.data.error, /Telegram bot isn't running/);
});
