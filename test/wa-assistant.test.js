import test from "node:test";
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { createServer } from "node:http";

process.env.ADMIN_PASSWORD = "correct-horse-battery";
process.env.WHATSAPP_TOKEN = "test-token";
process.env.WHATSAPP_PHONE_NUMBER_ID = "1234567890";
process.env.WHATSAPP_APP_SECRET = "test-app-secret";
process.env.WHATSAPP_VERIFY_TOKEN = "verify-me";

const { createApp } = await import("../src/web/app.js");
const { createWhatsapp, forgetChat } = await import("../src/web/whatsapp-api.js");
const { carsInMessage, visitDays } = await import("../src/wa-assistant.js");
const { LIMITS, build, createCloud, validSignature } = await import("../src/wa-cloud.js");
const { findContact } = await import("../src/wa-store.js");
const { db, transact } = await import("../src/db.js");
const { events } = await import("../src/events.js");

// Wednesday 9 December 2026, 11:00 in India.
const START = Date.parse("2026-12-09T05:30:00Z");

// A stand-in for Meta's API that records every message the assistant sends.
function fakeCloud() {
  const sent = [];
  let next = 0;
  const record = (kind) => async (to, ...args) => {
    if (fakeCloud.failNext) {
      fakeCloud.failNext = false;
      throw new Error("WhatsApp refused the message: test");
    }
    sent.push({ kind, to, args });
    return `wamid.out.${++next}`;
  };
  return { sent, text: record("text"), buttons: record("buttons"), list: record("list"), image: record("image"), template: record("template"), markRead: () => Promise.resolve() };
}

// start: the simulated time; tests that go through the admin panel, which reads the real clock, use now.
function setup({ aiEnabled = false, answer = async () => "AI answer", start = START } = {}) {
  const cloud = fakeCloud();
  const clock = { now: start };
  const asked = [];
  const ai = {
    enabled: () => aiEnabled,
    answer: async (...args) => {
      asked.push(args);
      return answer(...args);
    }
  };
  const whatsapp = createWhatsapp({ cloud, ai, now: () => clock.now, pause: async () => {} });
  let counter = 0;
  const message = (from, body, extra = {}) => ({ from, id: `wamid.in.${from}.${++counter}.${Math.random()}`, timestamp: String(Math.floor(clock.now / 1000)), type: "text", text: { body }, ...extra });
  const payload = (messages, { name = "Rahul Kumar", statuses = [] } = {}) => ({
    object: "whatsapp_business_account",
    entry: [{ changes: [{ field: "messages", value: { metadata: { phone_number_id: "1234567890" }, contacts: messages.map((m) => ({ wa_id: m.from, profile: { name } })), messages, statuses } }] }]
  });
  const send = (from, body, options) => whatsapp.assistant.handle(payload([message(from, body)], options));
  const choose = (from, id, title = id) => whatsapp.assistant.handle(payload([message(from, "", { type: "interactive", text: undefined, interactive: { type: "button_reply", button_reply: { id, title } } })]));
  const last = () => cloud.sent.at(-1);
  return { cloud, clock, whatsapp, message, payload, send, choose, last, asked };
}

let numberSeed = 1000;
const newNumber = () => `91987654${++numberSeed}`;

const bodyOf = (sent) => (sent.kind === "text" ? sent.args[0] : sent.args[0]);
const buttonIds = (sent) => sent.args[1].map((button) => button.id);

test.before(() => {
  transact((data) => Object.assign(data.settings, { siteUrl: "https://unityperformance.co", waAssistantOn: true }));
});

test("a first hello gets the greeting with three buttons, and the customer's name is kept", async () => {
  const { send, last } = setup();
  const from = newNumber();
  await send(from, "Hi");
  assert.equal(last().kind, "buttons");
  assert.match(bodyOf(last()), /Namaste Rahul ji!/);
  assert.match(bodyOf(last()), /L-12, Argora Housing Colony/);
  assert.deepEqual(buttonIds(last()), ["find", "book", "human"]);
  assert.equal(last().args[2].footer, "Offers band karne ke liye STOP likhein");
  assert.equal(findContact(from).name, "Rahul Kumar");
  assert.equal(findContact(from).messages.length, 2);
});

test("the ad's pre-filled message with a car gets that car's figures and power graph", async () => {
  const { send, last } = setup();
  await send(newNumber(), "Hi Unity Performance, mujhe free tuning estimate chahiye. Meri car: Fortuner 2.8");
  assert.equal(last().kind, "buttons");
  const body = bodyOf(last());
  assert.match(body, /Toyota Fortuner 2\.8/);
  assert.match(body, /204 → \*235 hp\* \(\+31\)/);
  assert.match(body, /500 → \*580 Nm\* \(\+80\)/);
  assert.match(body, /https:\/\/unityperformance\.co\/tuning\/toyota-fortuner-28/);
  assert.equal(last().args[2].imageUrl, "https://unityperformance.co/api/vehicles/toyota_fortuner_28/graph.png?stage=1");
  assert.deepEqual(buttonIds(last()), ["book:toyota_fortuner_28", "stages:toyota_fortuner_28", "human"]);
  assert.doesNotMatch(body, /₹|dyno/i);
});

test("the pre-filled message without a car, or a bare model with several engines, asks which", async () => {
  const { send, last, choose } = setup();
  const from = newNumber();
  await send(from, "Hi Unity Performance, mujhe free tuning estimate chahiye. Meri car: ");
  assert.deepEqual(buttonIds(last()), ["find", "book", "human"]);
  await send(from, "creta");
  assert.equal(last().kind, "list");
  const rows = last().args[2];
  assert.ok(rows.length >= 2 && rows.length <= 10);
  assert.ok(rows.every((row) => row.id.startsWith("car:hyundai_creta")));
  await choose(from, "car:hyundai_creta_crdi");
  assert.match(bodyOf(last()), /Hyundai Creta Diesel/);
});

test("booking: day, then time, then a visit request the team confirms", async () => {
  const { choose, last } = setup();
  const from = newNumber();
  const alerts = [];
  const onEnquiry = (enquiry) => alerts.push(enquiry);
  events.on("enquiry", onEnquiry);
  try {
    await choose(from, "book:toyota_fortuner_28");
    assert.equal(last().kind, "list");
    const days = last().args[2];
    assert.equal(days[0].title, "Aaj · Wed, 9 Dec");
    assert.equal(days[1].title, "Kal · Thu, 10 Dec");
    assert.ok(!days.some((day) => /Sun/.test(day.title)), "no Sundays");
    assert.ok(days.every((day) => day.title.length <= LIMITS.rowTitle));
    await choose(from, days[0].id);
    // At 11:00 the morning slot has passed.
    assert.deepEqual(buttonIds(last()), ["time:afternoon", "time:evening"]);
    await choose(from, "time:evening");
    assert.match(bodyOf(last()), /Request mil gayi/);
    assert.match(bodyOf(last()), /Wednesday, 9 December, shaam 3–6 baje/);
    assert.match(bodyOf(last()), /Toyota Fortuner 2\.8/);
    assert.equal(alerts.length, 1);
    assert.equal(alerts[0].source, "whatsapp");
    assert.equal(alerts[0].customer.phone, `+${from}`);
    assert.equal(alerts[0].vehicle.name.startsWith("Toyota Fortuner 2.8"), true);
    assert.match(alerts[0].message, /Wednesday, 9 December/);
    assert.equal(findContact(from).needsReply, true);
    // Booking again the same day updates the request instead of alerting twice.
    await choose(from, "book:toyota_fortuner_28");
    await choose(from, last().args[2][1].id);
    await choose(from, "time:morning");
    assert.equal(alerts.length, 1);
    assert.equal(db().enquiries.filter((entry) => entry.customer?.waId === from).length, 1);
  } finally {
    events.off("enquiry", onEnquiry);
  }
});

test("booking without a car asks for it, and \"pata nahi\" still books", async () => {
  const { send, choose, last } = setup();
  const from = newNumber();
  await send(from, "mujhe visit book karna hai");
  assert.match(bodyOf(last()), /Pehle apni car ka model likhiye/);
  await send(from, "pata nahi");
  assert.equal(last().kind, "list");
  await choose(from, last().args[2][1].id);
  await choose(from, "time:morning");
  const enquiry = db().enquiries.find((entry) => entry.customer?.waId === from);
  assert.equal(enquiry.vehicle, null);
});

test("asking for the team hands the chat over: one alert, then quiet until \"menu\"", async () => {
  const { send, choose, last, cloud } = setup();
  const from = newNumber();
  const alerts = [];
  const onChat = (chat) => alerts.push(chat);
  events.on("whatsappChat", onChat);
  try {
    await choose(from, "human");
    assert.match(bodyOf(last()), /team ka member jaldi reply karega/);
    assert.equal(alerts.length, 1);
    assert.equal(alerts[0].waId, from);
    const count = cloud.sent.length;
    await send(from, "Fortuner 2.8 ka kitna hoga?");
    assert.equal(cloud.sent.length, count, "the assistant stays quiet");
    assert.equal(alerts.length, 1, "no second alert while still waiting");
    assert.equal(findContact(from).needsReply, true);
    await send(from, "menu");
    assert.deepEqual(buttonIds(last()), ["find", "book", "human"]);
    assert.equal(findContact(from).botPausedUntil, null);
  } finally {
    events.off("whatsappChat", onChat);
  }
});

test("STOP opts out of offers and START opts back in", async () => {
  const { send, last } = setup();
  const from = newNumber();
  await send(from, "STOP");
  assert.equal(findContact(from).optedOut, true);
  assert.match(bodyOf(last()), /offers aur reminders nahi bhejenge/);
  await send(from, "start");
  assert.equal(findContact(from).optedOut, false);
});

test("questions go to the AI with the customer's chat, and without AI the team is asked", async () => {
  const withAi = setup({ aiEnabled: true, answer: async () => "Haan ji, diesel cars bhi tune karte hain. Model batayiye?" });
  const from = newNumber();
  await withAi.send(from, "Kya aap diesel tuning karte ho? Warranty ka kya hoga?");
  assert.equal(withAi.asked.length, 1);
  assert.equal(withAi.asked[0][0], `wa:${from}`);
  assert.match(bodyOf(withAi.last()), /diesel cars bhi tune karte hain/);
  assert.equal(findContact(from).needsReply, false);

  const without = setup({ aiEnabled: false });
  const other = newNumber();
  await without.send(other, "Kya aap diesel tuning karte ho? Warranty ka kya hoga?");
  assert.match(bodyOf(without.last()), /Team jaldi reply karegi/);
  assert.equal(findContact(other).needsReply, true);

  const failing = setup({ aiEnabled: true, answer: async () => Promise.reject(new Error("AI down")) });
  const third = newNumber();
  await failing.send(third, "Kya aap diesel tuning karte ho? Warranty ka kya hoga?");
  assert.match(bodyOf(failing.last()), /Team jaldi reply karegi/);
});

test("the same message delivered twice is answered once, and day-old retries only recorded", async () => {
  const { whatsapp, payload, message, cloud, clock } = setup();
  const from = newNumber();
  const once = message(from, "Hi");
  await whatsapp.assistant.handle(payload([once]));
  await whatsapp.assistant.handle(payload([once]));
  assert.equal(cloud.sent.length, 1);
  const old = message(newNumber(), "Hi");
  old.timestamp = String(Math.floor((clock.now - 2 * 86_400_000) / 1000));
  await whatsapp.assistant.handle(payload([old]));
  assert.equal(cloud.sent.length, 1);
  assert.equal(findContact(old.from).messages.length, 1);
});

test("delivery updates mark messages delivered, read or failed", async () => {
  const { send, whatsapp, payload } = setup();
  const from = newNumber();
  await send(from, "Hi");
  const sentId = findContact(from).messages.at(-1).id;
  await whatsapp.assistant.handle(payload([], { statuses: [{ id: sentId, recipient_id: from, status: "read" }] }));
  assert.equal(findContact(from).messages.at(-1).status, "read");
  // An older "delivered" arriving late doesn't move it back.
  await whatsapp.assistant.handle(payload([], { statuses: [{ id: sentId, recipient_id: from, status: "delivered" }] }));
  assert.equal(findContact(from).messages.at(-1).status, "read");
});

test("with the assistant switched off, messages wait for the team", async () => {
  const { send, cloud } = setup();
  transact((data) => (data.settings.waAssistantOn = false));
  try {
    const from = newNumber();
    await send(from, "Hi");
    assert.equal(cloud.sent.length, 0);
    assert.equal(findContact(from).needsReply, true);
  } finally {
    transact((data) => (data.settings.waAssistantOn = true));
  }
});

test("voice notes and photos are passed to the team with a short reply", async () => {
  const { whatsapp, payload, message, last } = setup();
  const from = newNumber();
  await whatsapp.assistant.handle(payload([message(from, "", { type: "audio", text: undefined, audio: { id: "a1" } })]));
  assert.match(bodyOf(last()), /Voice note mil gaya/);
  assert.equal(findContact(from).needsReply, true);
  assert.equal(findContact(from).messages[0].text, "🎤 Voice note");
});

test("the team's reply works within 24 hours, pauses the assistant, and is refused after", async () => {
  const { send, whatsapp, clock, cloud } = setup();
  const from = newNumber();
  await send(from, "Hi");
  await whatsapp.assistant.staffReply(from, "Kal 11 baje aa jaiye.", "Priya");
  assert.equal(cloud.sent.at(-1).args[0], "Kal 11 baje aa jaiye.");
  assert.equal(findContact(from).messages.at(-1).by, "staff:Priya");
  assert.ok(Date.parse(findContact(from).botPausedUntil) > clock.now);
  clock.now += 25 * 3_600_000;
  await assert.rejects(whatsapp.assistant.staffReply(from, "Hello?", "Priya"), /more than 24 hours/);
});

test("a message sent from the WhatsApp Business app on the same number shows in the chat and pauses the assistant", async () => {
  const { whatsapp } = setup();
  const from = newNumber();
  await whatsapp.assistant.handle({ object: "whatsapp_business_account", entry: [{ changes: [{ field: "smb_message_echoes", value: { message_echoes: [{ from: "918709647229", to: from, id: "wamid.echo.1", type: "text", text: { body: "Main Rohit, kal milte hain" } }] } }] }] });
  const contact = findContact(from);
  assert.equal(contact.messages[0].by, "team (phone)");
  assert.ok(Date.parse(contact.botPausedUntil) > START);
});

test("car detection ignores everyday words and lone fuel words", () => {
  assert.equal(carsInMessage("kya aap diesel tuning karte ho"), null);
  assert.equal(carsInMessage("ranchi city mein kahan ho"), null);
  assert.equal(carsInMessage("ceramic coating kitna hai"), null);
  assert.equal(carsInMessage("fortuner 2.8").vehicle.id, "toyota_fortuner_28");
  assert.equal(carsInMessage("XUV700 diesel").vehicle.id, "mahindra_xuv700_22d");
  assert.ok(carsInMessage("honda city").choices.length >= 2);
});

test("visit days skip Sundays and start tomorrow late in the day", () => {
  // Saturday 12 December, 17:00 in India.
  const days = visitDays(Date.parse("2026-12-12T11:30:00Z"));
  assert.equal(days[0].date, "2026-12-14");
  assert.equal(days.length, 6);
  assert.ok(days.every((day) => new Date(`${day.date}T00:00:00Z`).getUTCDay() !== 0));
});

test("message shapes follow WhatsApp's limits", () => {
  const long = "A very long car name that goes on and on";
  const buttons = build.buttons("91", "x".repeat(2000), [{ id: "a", title: long }, { id: "b", title: "B" }, { id: "c", title: "C" }, { id: "d", title: "D" }], { imageUrl: "https://e.x/g.png", footer: "f" });
  assert.equal(buttons.interactive.action.buttons.length, 3);
  assert.ok(buttons.interactive.action.buttons[0].reply.title.length <= 20);
  assert.ok(buttons.interactive.body.text.length <= 1024);
  assert.deepEqual(buttons.interactive.header, { type: "image", image: { link: "https://e.x/g.png" } });
  const list = build.list("91", "Pick", "Car chuniye", Array.from({ length: 14 }, (_, i) => ({ id: `r${i}`, title: long, description: long.repeat(3) })));
  assert.equal(list.interactive.action.sections[0].rows.length, 10);
  assert.ok(list.interactive.action.sections[0].rows.every((row) => row.title.length <= 24 && row.description.length <= 72));
  assert.deepEqual(build.template("91", "service_reminder", "en", ["Rahul"]).template, { name: "service_reminder", language: { code: "en" }, components: [{ type: "body", parameters: [{ type: "text", text: "Rahul" }] }] });
});

test("the Cloud API client posts to the phone number's messages endpoint with the token", async () => {
  const calls = [];
  const cloud = createCloud({ fetchImpl: async (url, options) => (calls.push({ url, options }), { ok: true, json: async () => ({ messages: [{ id: "wamid.X" }] }) }) });
  assert.equal(await cloud.text("919876543210", "Hello"), "wamid.X");
  assert.equal(calls[0].url, "https://graph.facebook.com/v26.0/1234567890/messages");
  assert.equal(calls[0].options.headers.Authorization, "Bearer test-token");
  assert.deepEqual(JSON.parse(calls[0].options.body).text, { body: "Hello", preview_url: false });
  const refusing = createCloud({ fetchImpl: async () => ({ ok: false, status: 400, json: async () => ({ error: { code: 131047, message: "Re-engagement message" } }) }) });
  await assert.rejects(refusing.text("91", "x"), (error) => error.code === 131047 && /Re-engagement/.test(error.message));
});

test("webhook signatures are checked", () => {
  const body = Buffer.from('{"object":"whatsapp_business_account"}');
  const good = `sha256=${createHmac("sha256", "test-app-secret").update(body).digest("hex")}`;
  assert.equal(validSignature(body, good), true);
  assert.equal(validSignature(body, good.replace(/.$/, (c) => (c === "0" ? "1" : "0"))), false);
  assert.equal(validSignature(body, "sha256=abc"), false);
  assert.equal(validSignature(body, undefined), false);
});

// ---------- Through the website: webhook and admin panel ----------

async function startApp(whatsapp) {
  const server = createServer(createApp({ whatsapp }));
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  const base = `http://127.0.0.1:${server.address().port}`;
  let cookie = "";
  const request = async (path, { method = "GET", body, raw, headers = {}, admin = false } = {}) => {
    const response = await fetch(base + path, {
      method,
      headers: { "x-forwarded-for": "10.7.0.1", ...(body !== undefined && { "content-type": "application/json" }), ...(admin && { "x-requested-with": "unity-admin" }), ...(cookie && { cookie }), ...headers },
      body: raw ?? (body !== undefined ? JSON.stringify(body) : undefined)
    });
    const setCookie = response.headers.get("set-cookie");
    if (setCookie) cookie = setCookie.split(";")[0];
    const type = response.headers.get("content-type") ?? "";
    return { status: response.status, data: type.includes("json") ? await response.json() : await response.text() };
  };
  const login = () => request("/api/admin/login", { method: "POST", admin: true, body: { username: "admin", password: "correct-horse-battery" } });
  return { request, login, close: () => server.close() };
}

test("Meta's webhook check and signed deliveries work; unsigned ones are refused", async (t) => {
  const kit = setup();
  const { request, close } = await startApp(kit.whatsapp);
  t.after(close);
  assert.equal((await request("/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=12345")).data, "12345");
  assert.equal((await request("/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=12345")).status, 403);
  const from = newNumber();
  const raw = JSON.stringify(kit.payload([kit.message(from, "Hi")]));
  const signature = `sha256=${createHmac("sha256", "test-app-secret").update(raw).digest("hex")}`;
  assert.equal((await request("/api/whatsapp/webhook", { method: "POST", raw, headers: { "content-type": "application/json", "x-hub-signature-256": "sha256=" + "0".repeat(64) } })).status, 401);
  assert.equal(findContact(from), undefined);
  const ok = await request("/api/whatsapp/webhook", { method: "POST", raw, headers: { "content-type": "application/json", "x-hub-signature-256": signature } });
  assert.equal(ok.status, 200);
  await kit.whatsapp.idle();
  assert.equal(findContact(from).messages.length, 2);
});

test("the admin inbox lists chats, replies, marks jobs done and sends offers only to people who haven't opted out", async (t) => {
  const kit = setup({ start: Date.now() });
  const { request, login, close } = await startApp(kit.whatsapp);
  t.after(close);
  // A clean slate of chats for counting.
  for (const contact of [...db().waContacts]) forgetChat(contact.waId);
  const a = newNumber();
  const b = newNumber();
  await kit.send(a, "Hi");
  await kit.send(b, "Hi");
  await kit.send(b, "STOP");
  assert.equal((await request("/api/admin/whatsapp")).status, 401);
  await login();
  const inbox = await request("/api/admin/whatsapp");
  assert.equal(inbox.status, 200);
  assert.equal(inbox.data.configured, true);
  assert.match(inbox.data.webhookUrl, /\/api\/whatsapp\/webhook$/);
  assert.equal(inbox.data.contacts.length, 2);
  const chat = await request(`/api/admin/whatsapp/chats/${a}`);
  assert.equal(chat.data.contact.waId, a);
  assert.equal(chat.data.inWindow, true);
  const reply = await request(`/api/admin/whatsapp/chats/${a}/reply`, { method: "POST", admin: true, body: { text: "Namaste! Kal aa jaiye." } });
  assert.equal(reply.status, 200);
  assert.equal(kit.cloud.sent.at(-1).args[0], "Namaste! Kal aa jaiye.");
  assert.equal((await request(`/api/admin/whatsapp/chats/${a}/action`, { method: "POST", admin: true, body: { action: "jobDone" } })).status, 200);
  assert.ok(findContact(a).jobDoneAt);
  const campaigns = await request("/api/admin/whatsapp/campaigns");
  assert.deepEqual(campaigns.data.counts, { all: 1, recent: 1, customers: 1 });
  const before = kit.cloud.sent.length;
  const started = await request("/api/admin/whatsapp/campaigns", { method: "POST", admin: true, body: { template: "diwali_offer", language: "en", withName: true, audience: "all" } });
  assert.equal(started.status, 200);
  assert.equal(started.data.campaign.total, 1);
  await new Promise((resolve) => setTimeout(resolve, 50));
  const templates = kit.cloud.sent.slice(before).filter((entry) => entry.kind === "template");
  assert.deepEqual(templates.map((entry) => entry.to), [a]);
  assert.deepEqual(templates[0].args, ["diwali_offer", "en", ["Rahul"]]);
  assert.equal(db().waCampaigns[0].sent, 1);
  assert.equal(db().waCampaigns[0].status, "done");
  const bad = await request("/api/admin/whatsapp/campaigns", { method: "POST", admin: true, body: { template: "Diwali Offer!", audience: "all" } });
  assert.equal(bad.status, 400);
  const test = await request("/api/admin/whatsapp/test", { method: "POST", admin: true, body: { to: "+91 98765 00000" } });
  assert.equal(test.status, 200);
  assert.deepEqual(kit.cloud.sent.at(-1).args, ["hello_world", "en_US", []]);
  // The dashboard and the restore of a backup know about WhatsApp.
  const dashboard = await request("/api/admin/dashboard");
  assert.equal(typeof dashboard.data.whatsappWaiting, "number");
});

test("follow-ups: a review request the next day and a service reminder months later, once each", async () => {
  const kit = setup();
  transact((data) => Object.assign(data.settings, { waReviewTemplate: "review_request", waReminderTemplate: "service_reminder", waReminderMonths: 6, waTemplateLanguage: "en" }));
  try {
    for (const contact of [...db().waContacts]) forgetChat(contact.waId);
    const from = newNumber();
    await kit.send(from, "Hi");
    transact((data) => (data.waContacts.find((contact) => contact.waId === from).jobDoneAt = new Date(kit.clock.now).toISOString()));
    const templates = () => kit.cloud.sent.filter((entry) => entry.kind === "template").map((entry) => entry.args[0]);
    assert.deepEqual(await kit.whatsapp.outbound.runFollowUps(), { review: 0, reminder: 0 });
    kit.clock.now += 24 * 3_600_000;
    assert.deepEqual(await kit.whatsapp.outbound.runFollowUps(), { review: 1, reminder: 0 });
    assert.deepEqual(await kit.whatsapp.outbound.runFollowUps(), { review: 0, reminder: 0 });
    // Nothing goes out at night (02:00 in India).
    kit.clock.now = Date.parse("2027-06-10T20:30:00Z");
    assert.deepEqual(await kit.whatsapp.outbound.runFollowUps(), { review: 0, reminder: 0 });
    kit.clock.now = Date.parse("2027-06-10T06:30:00Z");
    assert.deepEqual(await kit.whatsapp.outbound.runFollowUps(), { review: 0, reminder: 1 });
    assert.deepEqual(await kit.whatsapp.outbound.runFollowUps(), { review: 0, reminder: 0 });
    assert.deepEqual(templates(), ["review_request", "service_reminder"]);
  } finally {
    transact((data) => Object.assign(data.settings, { waReviewTemplate: "", waReminderTemplate: "" }));
  }
});
