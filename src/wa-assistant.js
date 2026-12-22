import { settings } from "./db.js";
import { events } from "./events.js";
import { recordWhatsappEnquiry } from "./records.js";
import * as tuningService from "./tuning-service.js";
import { createCloud } from "./wa-cloud.js";
import { HANDOFF_MS, addMessage, botPaused, findContact, inWindow, updateContact } from "./wa-store.js";
import { availableStages, getVehicle, normalizeSearch, searchVehicles, stageFigures, stageGain } from "./vehicles.js";

// The WhatsApp assistant. Customers write to the business number; it answers at any hour:
//   • a car's name → that car's Stage 1 figures and power graph, with buttons to book or ask
//   • "book" → picks a day and a time, then records a visit request for the team to confirm
//   • "talk to the team" → hands the chat to a person (the admin panel's WhatsApp inbox) and goes quiet
//   • anything else → a short AI answer (or, without AI, a note that the team will reply)
//   • STOP / START → no more offers and reminders / offers again
// Customers in Ranchi mostly write Hinglish, so the fixed replies are in Hinglish; AI answers follow the
// customer's own language. Every message, in and out, is kept for the inbox.

const DAY_MS = 86_400_000;
const IST_OFFSET_MS = 5.5 * 60 * 60_000;

const GREETING = /^(hi+|hello+|hey+|hlo|helo|namaste|namaskar|menu|start over|restart|hii+|नमस्ते|नमस्कार|हाय|हेलो|मेनू)[\s!.🙏]*$/i;
const STOP = /^(stop|unsubscribe|stop offers|band karo|band|बंद|बंद करो)[\s!.]*$/i;
const START = /^(start|subscribe|resume)[\s!.]*$/i;
const BOOK = /\b(book|booking|appointment|slot|visit|aana|aaun|aau|आना|बुक)\b/i;
const PERSON = /\b(call|baat|human|person|team|owner|manager|agent|insaan|बात|कॉल)\b/i;
const WHERE = /\b(address|location|kahan|kaha|where|map|direction|jagah|पता|कहाँ|कहां)\b/i;

// Words that sit around a car's name in messages ("Hi, meri car ka price kya hai? Fortuner 2.8"). They're
// dropped before searching the model list; years and engine sizes stay.
const FILLER = new Set(
  (
    "hi hii hello hey namaste unity performance motorsports mujhe muje mujhko humko hume free tuning tune tuned tunning estimate chahiye chaiye chahie chahta chahti " +
    "meri mera mere apni apna car cars gaadi gadi gari gaari vehicle ki ka ke ko kya kia hai h hain he price rate cost charges charge kitna kitne kitni kitane " +
    "power hp bhp torque nm stage stage1 stage2 stage3 remap remapping ecu chip chiptuning please pls plz sir bhai ji bro the a an my i want need for of is what " +
    "how much about info details detail batao bataye bataiye bataye btao dijiye do karna karwana karana and or bhi aur se mein me main mai model my is it can you " +
    "ok okay haan han yes no nahi thik theek acha accha good morning evening afternoon sar sirji regarding wala wali wale"
  ).split(" ")
);

// Words that describe a car but don't name one: never searched on their own ("diesel" alone would list
// every diesel car), and a few model names that are also everyday words ("city").
const WEAK = new Set("diesel petrol gasoline turbo cng ev automatic manual at mt amt dct cvt new old top base variant facelift naturally aspirated".split(" "));
const NOT_ALONE = new Set("city one go plus pro max sport sports line smart edition gt rs".split(" "));
// Common Hindi words written in Roman letters, also dropped before searching.
for (const word of "pata pta malum maloom nhi dont know idk aap ap karte karta karti krte krta ho hota hoti hote sakte sakta sakti kar raha rahi rahe chalega milega milta milti tha thi the hoga hogi abhi kab kaise kyu kyun kaun kaunsa konsa wo woh ye yeh is us ranchi jharkhand".split(" ")) FILLER.add(word);

const meaningful = (text) =>
  normalizeSearch(text)
    .split(" ")
    .filter((token) => token && !FILLER.has(token) && (token.length > 1 || /\d/.test(token)));

const firstName = (name) => String(name ?? "").trim().split(/\s+/)[0] || "";
const signed = (value) => (value > 0 ? `+${value}` : String(value));

// The site's public address, for links and the power graph WhatsApp downloads. Only https works there.
function publicOrigin() {
  const configured = settings().siteUrl || process.env.PUBLIC_URL || process.env.RENDER_EXTERNAL_URL || "";
  const origin = configured.replace(/\/+$/, "");
  return /^https:\/\/[^\s/]+$/.test(origin) ? origin : "";
}

function mapLink() {
  const { latitude, longitude, address } = settings();
  if (Number.isFinite(latitude) && Number.isFinite(longitude)) return `https://maps.google.com/?q=${latitude},${longitude}`;
  return address ? `https://maps.google.com/?q=${encodeURIComponent(address)}` : "";
}

const carName = (vehicle) => `${vehicle.brand} ${vehicle.model}`;

// The car named in a message, if any: { vehicle } for one clear match, { choices } for several.
export function carsInMessage(text) {
  const tokens = meaningful(text);
  if (!tokens.length || tokens.length > 8) return null;
  const isYear = (token) => /^(19|20)\d\d$/.test(token);
  // An attempt needs at least one word that names something: not just "diesel" or "2019".
  const names = (list) => list.some((token) => !WEAK.has(token) && !isYear(token) && !/^\d+(\.\d+)?$/.test(token)) && !(list.length === 1 && NOT_ALONE.has(list[0]));
  const attempts = [tokens];
  // One word too many ("fortuner 2019 automatic"): try without each word in turn, then each word alone.
  if (tokens.length > 1) {
    for (let i = tokens.length - 1; i >= 0; i--) attempts.push(tokens.filter((_, j) => j !== i));
    for (const token of tokens) if (token.length >= 3) attempts.push([token]);
  }
  for (const query of attempts.filter(names).map((list) => list.join(" "))) {
    const results = searchVehicles(query, 10);
    if (!results.length) continue;
    if (results.length === 1) return { vehicle: results[0] };
    // Several engines of one model: the customer picks.
    return { choices: results };
  }
  return null;
}

// Workshop days to offer for a visit: Monday to Saturday, from today (if there's still time) for six days.
export function visitDays(now = Date.now()) {
  const local = new Date(now + IST_OFFSET_MS);
  const hour = local.getUTCHours();
  const days = [];
  for (let offset = hour < 16 ? 0 : 1; days.length < 6 && offset < 10; offset++) {
    const day = new Date(Date.UTC(local.getUTCFullYear(), local.getUTCMonth(), local.getUTCDate() + offset));
    if (day.getUTCDay() === 0) continue;
    const label = day.toLocaleDateString("en-IN", { weekday: "short", day: "numeric", month: "short", timeZone: "UTC" });
    const prefix = offset === 0 ? "Aaj · " : offset === 1 ? "Kal · " : "";
    days.push({ id: `day:${day.toISOString().slice(0, 10)}`, title: `${prefix}${label}`, date: day.toISOString().slice(0, 10), label });
  }
  return days;
}

const SLOTS = [
  { id: "time:morning", title: "Subah 9–12", label: "subah 9–12 baje", end: 12 },
  { id: "time:afternoon", title: "Dopahar 12–3", label: "dopahar 12–3 baje", end: 15 },
  { id: "time:evening", title: "Shaam 3–6", label: "shaam 3–6 baje", end: 18 }
];

function slotsFor(date, now = Date.now()) {
  const local = new Date(now + IST_OFFSET_MS);
  if (date !== local.toISOString().slice(0, 10)) return SLOTS;
  return SLOTS.filter((slot) => slot.end - 1 > local.getUTCHours());
}

const dayLabel = (date) => new Date(`${date}T00:00:00Z`).toLocaleDateString("en-IN", { weekday: "long", day: "numeric", month: "long", timeZone: "UTC" });

// What a message from the webhook is, reduced to what the assistant acts on.
export function readMessage(message) {
  switch (message.type) {
    case "text":
      return { kind: "text", text: String(message.text?.body ?? "") };
    case "interactive": {
      const reply = message.interactive?.button_reply ?? message.interactive?.list_reply;
      return { kind: "choice", id: String(reply?.id ?? ""), text: String(reply?.title ?? "") };
    }
    case "button":
      return { kind: "text", text: String(message.button?.text ?? message.button?.payload ?? "") };
    case "image":
      return { kind: "image", text: `📷 Photo${message.image?.caption ? `: ${message.image.caption}` : ""}` };
    case "audio":
      return { kind: "audio", text: "🎤 Voice note" };
    case "video":
      return { kind: "media", text: `🎬 Video${message.video?.caption ? `: ${message.video.caption}` : ""}` };
    case "document":
      return { kind: "media", text: `📄 ${message.document?.filename || "Document"}` };
    case "sticker":
      return { kind: "sticker", text: "Sticker" };
    case "location": {
      const { latitude, longitude, name, address } = message.location ?? {};
      return { kind: "location", text: `📍 ${[name, address].filter(Boolean).join(", ") || "Location"} https://maps.google.com/?q=${latitude},${longitude}` };
    }
    case "reaction":
      return { kind: "reaction", text: `Reacted ${message.reaction?.emoji ?? ""}`.trim() };
    default:
      return { kind: "other", text: `(${message.type ?? "unknown"} message)` };
  }
}

export function createAssistant({ cloud = createCloud(), ai = { enabled: tuningService.aiEnabled, answer: tuningService.whatsappAnswer }, now = () => Date.now() } = {}) {
  const seen = new Set();
  const queues = new Map();

  // One customer's messages are handled in order, even when they arrive together.
  function inOrder(waId, task) {
    const previous = queues.get(waId) ?? Promise.resolve();
    const next = previous.then(task, task).finally(() => {
      if (queues.get(waId) === next) queues.delete(waId);
    });
    queues.set(waId, next);
    return next;
  }

  const iso = () => new Date(now()).toISOString();

  // Sends a message and keeps a copy in the chat. kind is a method of the cloud client.
  async function deliver(waId, kind, args, text, by = "bot") {
    let id = "";
    let status = "sent";
    let error = "";
    try {
      id = await cloud[kind](waId, ...args);
    } catch (failure) {
      status = "failed";
      error = failure.message;
      console.error(`WhatsApp ${kind} to ${waId} failed:`, failure.message);
    }
    updateContact(waId, (contact) => addMessage(contact, { id, dir: "out", by, kind, text: String(text).slice(0, 2000), at: iso(), status, ...(error && { error }) }), iso());
    if (status === "failed") throw Object.assign(new Error(error), { sent: false });
    return id;
  }

  const say = (waId, text) => deliver(waId, "text", [text], text);
  const ask = (waId, body, buttons, options = {}) => deliver(waId, "buttons", [body, buttons, options], `${body}\n[${buttons.map((button) => button.title).join(" | ")}]`);
  const pick = (waId, body, label, rows) => deliver(waId, "list", [body, label, rows], `${body}\n[${rows.map((row) => row.title).join(" | ")}]`);

  const MAIN_BUTTONS = [
    { id: "find", title: "🚗 Car figures" },
    { id: "book", title: "📅 Book visit" },
    { id: "human", title: "👤 Team se baat" }
  ];

  function setState(waId, state) {
    updateContact(waId, (contact) => {
      contact.state = state;
    }, iso());
  }

  function needsTeam(waId, reason, text) {
    const contact = findContact(waId);
    const wasWaiting = contact?.needsReply;
    updateContact(waId, (entry) => {
      entry.needsReply = true;
    }, iso());
    if (!wasWaiting) events.emit("whatsappChat", { waId, name: contact?.name ?? "", reason, text: String(text ?? "").slice(0, 300) });
  }

  async function greet(waId, name) {
    const { businessName, address, hours } = settings();
    const hello = firstName(name) ? `Namaste ${firstName(name)} ji! 🙏` : "Namaste! 🙏";
    const body = [
      `${hello} *${businessName}, Ranchi* mein aapka swagat hai.`,
      "",
      "Apni car ka model likhiye (jaise *Fortuner 2.8* ya *Creta 1.5 turbo*), hum turant uske Stage 1 power figures bhejenge. ⚡",
      "",
      address ? `📍 ${address}` : null,
      hours ? `🕘 ${hours}` : null
    ].filter((line) => line !== null).join("\n");
    setState(waId, {});
    return ask(waId, body, MAIN_BUTTONS, { footer: "Offers band karne ke liye STOP likhein" });
  }

  async function showCar(waId, vehicle, { intro = "" } = {}) {
    const s1 = stageFigures(vehicle, 1);
    const gain = stageGain(vehicle, 1);
    const origin = publicOrigin();
    const page = origin ? `${origin}/tuning/${vehicle.id.replace(/_/g, "-")}` : "";
    const body = [
      intro || null,
      `*${carName(vehicle)}* (${vehicle.engine}${vehicle.years ? `, ${vehicle.years}` : ""})`,
      "Stage 1, sirf software se:",
      `⚡ Power: ${vehicle.stock.hp} → *${s1.hp} hp* (${signed(gain.hp)})`,
      `🔧 Torque: ${vehicle.stock.nm} → *${s1.nm} Nm* (${signed(gain.nm)})`,
      "_Healthy standard car ke liye estimate._",
      "",
      "✅ Pehle health check  ✅ Original file saved  ✅ Emission parts lage rehte hain",
      "Price aapki car ke ECU par depend karta hai: visit par check karke batate hain.",
      page ? `\nPoori details: ${page}` : null
    ].filter((line) => line !== null).join("\n");
    const buttons = [{ id: `book:${vehicle.id}`, title: "📅 Book visit" }];
    if (availableStages(vehicle).some((stage) => stage > 1)) buttons.push({ id: `stages:${vehicle.id}`, title: "⚙️ Stage 2 / 3" });
    buttons.push({ id: "human", title: "👤 Team se baat" });
    updateContact(waId, (contact) => {
      contact.state = { vehicleId: vehicle.id };
      // The cars each customer looked at, for the weekly "most asked about" list.
      contact.carsSeen = [...(contact.carsSeen ?? []), { id: vehicle.id, at: iso() }].slice(-20);
    }, iso());
    const imageUrl = origin ? `${origin}/api/vehicles/${encodeURIComponent(vehicle.id)}/graph.png?stage=1` : undefined;
    try {
      return await ask(waId, body, buttons, imageUrl ? { imageUrl } : {});
    } catch (error) {
      // A graph WhatsApp can't fetch shouldn't cost the customer their answer.
      if (imageUrl) return ask(waId, body, buttons);
      throw error;
    }
  }

  async function showChoices(waId, choices) {
    const rows = choices.slice(0, 10).map((vehicle) => ({
      id: `car:${vehicle.id}`,
      title: carName(vehicle),
      description: [vehicle.engine, vehicle.years, vehicle.generation].filter(Boolean).join(" · ")
    }));
    return pick(waId, "Aapki car kaunsi hai? Neeche list se chuniye 👇", "Car chuniye", rows);
  }

  async function showStages(waId, vehicle) {
    const lines = [`*${carName(vehicle)}*: har stage ke estimated figures`, ""];
    for (const stage of availableStages(vehicle)) {
      const figures = stageFigures(vehicle, stage);
      lines.push(`*Stage ${stage}*: ${figures.hp} hp · ${figures.nm} Nm (${signed(stageGain(vehicle, stage).hp)} hp)`);
    }
    lines.push("", "Stage 2 aur 3 mein software ke saath parts bhi lagte hain (intercooler, intake, exhaust, turbo). Car dekh kar sahi plan batayenge.");
    setState(waId, { vehicleId: vehicle.id });
    return ask(waId, lines.join("\n"), [{ id: `book:${vehicle.id}`, title: "📅 Book visit" }, { id: "human", title: "👤 Team se baat" }]);
  }

  async function askDay(waId, vehicleId) {
    setState(waId, { step: "day", vehicleId });
    const days = visitDays(now());
    return pick(waId, "Kis din aana chahenge? Workshop Monday se Saturday, 9 se 6 baje tak khula hai.", "Din chuniye", days.map(({ id, title }) => ({ id, title })));
  }

  async function startBooking(waId, vehicleId = "") {
    const vehicle = vehicleId ? getVehicle(vehicleId) : findContact(waId)?.state?.vehicleId ? getVehicle(findContact(waId).state.vehicleId) : null;
    if (vehicle) return askDay(waId, vehicle.id);
    setState(waId, { step: "bookCar" });
    return say(waId, "Zaroor! 📅 Pehle apni car ka model likhiye (jaise *Fortuner 2.8*, *Creta diesel*). Pata na ho to *pata nahi* likh dijiye.");
  }

  async function askTime(waId, date) {
    const state = findContact(waId)?.state ?? {};
    const slots = slotsFor(date, now());
    if (!slots.length) return askDay(waId, state.vehicleId ?? "");
    setState(waId, { ...state, step: "time", date });
    return ask(waId, `${dayLabel(date)}: kis time aana theek rahega?`, slots.map(({ id, title }) => ({ id, title })));
  }

  async function confirmVisit(waId, slotId) {
    const contact = findContact(waId);
    const state = contact?.state ?? {};
    const slot = SLOTS.find((entry) => entry.id === slotId);
    if (!state.date || !slot) return startBooking(waId, state.vehicleId);
    const vehicle = state.vehicleId ? getVehicle(state.vehicleId) : null;
    const when = `${dayLabel(state.date)}, ${slot.label}`;
    recordWhatsappEnquiry({ waId, name: contact?.name, vehicleId: vehicle?.id, vehicleText: state.carText, message: `Visit request (WhatsApp): ${when}`, visit: { date: state.date, slot: slot.id.slice(5) } });
    updateContact(waId, (entry) => {
      entry.state = { vehicleId: state.vehicleId };
      entry.needsReply = true;
      // A booked customer gets no "still interested?" follow-up.
      entry.bookedAt = iso();
    }, iso());
    const map = mapLink();
    const { address } = settings();
    const lines = [
      "✅ *Request mil gayi!*",
      `🗓 ${when}${vehicle ? `\n🚗 ${carName(vehicle)}` : ""}`,
      "",
      "Team jaldi message karke time confirm karegi.",
      address ? `📍 ${address}` : null,
      map ? `🗺️ ${map}` : null,
      "",
      "Kuch badalna ho to yahin likh dijiye. 🙏"
    ].filter((line) => line !== null);
    return say(waId, lines.join("\n"));
  }

  async function handOver(waId, text) {
    updateContact(waId, (contact) => {
      contact.botPausedUntil = new Date(now() + HANDOFF_MS).toISOString();
      contact.state = {};
    }, iso());
    needsTeam(waId, "asked for the team", text);
    const { hours } = settings();
    return say(waId, `Theek hai! 🙏 Hamari team ka member jaldi reply karega${hours ? ` (${hours})` : ""}.\nTab tak apni car ka model aur sawaal yahin likh dijiye.\n\nAssistant par wapas aane ke liye *menu* likhein.`);
  }

  async function sendWhere(waId) {
    const { address, hours } = settings();
    const map = mapLink();
    const body = [address ? `📍 *${address}*` : "📍 Argora, Ranchi", map || null, hours ? `🕘 ${hours}` : null, "", "Aane se pehle visit book kar lijiye, taaki aapka time free rahe."].filter((line) => line !== null).join("\n");
    return ask(waId, body, [{ id: "book", title: "📅 Book visit" }, { id: "human", title: "👤 Team se baat" }]);
  }

  async function answer(waId, text, contact) {
    if (ai.enabled()) {
      try {
        const vehicle = contact?.state?.vehicleId ? getVehicle(contact.state.vehicleId) : undefined;
        const history = (contact?.messages ?? []).slice(-7, -1).map((message) => `${message.dir === "in" ? "Customer" : "Assistant"}: ${message.text.slice(0, 200)}`);
        const reply = await ai.answer(`wa:${waId}`, text, { vehicle, history });
        if (reply) return ask(waId, reply, MAIN_BUTTONS);
      } catch (error) {
        console.error("WhatsApp AI answer failed:", error.message);
      }
    }
    needsTeam(waId, "asked something the assistant couldn't answer", text);
    return ask(waId, "Aapka message mil gaya 🙏 Team jaldi reply karegi.\nCar ke power figures ke liye apni car ka model likhiye, jaise *Fortuner 2.8*.", MAIN_BUTTONS);
  }

  async function onChoice(waId, id, contact) {
    const [action, value = ""] = id.split(":");
    if (action === "menu") return greet(waId, contact?.name);
    if (action === "find") {
      setState(waId, {});
      return say(waId, "Apni car ka model aur engine likhiye, jaise *Fortuner 2.8*, *Creta diesel* ya *Nexon petrol*. 🚗");
    }
    if (action === "book") return startBooking(waId, value);
    if (action === "human") return handOver(waId, "Pressed “Team se baat”");
    if (action === "car" || action === "stages") {
      const vehicle = getVehicle(value);
      if (!vehicle) return greet(waId, contact?.name);
      if (contact?.state?.step === "bookCar") return askDay(waId, vehicle.id);
      return action === "car" ? showCar(waId, vehicle) : showStages(waId, vehicle);
    }
    if (action === "day") return /^\d{4}-\d{2}-\d{2}$/.test(value) ? askTime(waId, value) : startBooking(waId);
    if (action === "time") return confirmVisit(waId, id);
    return greet(waId, contact?.name);
  }

  async function onText(waId, text, contact, isNew) {
    const trimmed = text.trim();
    if (GREETING.test(trimmed)) return greet(waId, contact?.name);
    const step = contact?.state?.step;
    const found = carsInMessage(trimmed);
    if (step === "bookCar") {
      if (found?.vehicle) return askDay(waId, found.vehicle.id);
      if (found?.choices) return showChoices(waId, found.choices);
      // A car we don't list, or "pata nahi": book anyway with what they wrote.
      setState(waId, { step: "day", carText: meaningful(trimmed).length ? trimmed.slice(0, 120) : "" });
      return pick(waId, "Koi baat nahi, car hum workshop par dekh lenge. Kis din aana chahenge?", "Din chuniye", visitDays(now()).map(({ id, title }) => ({ id, title })));
    }
    if (found?.vehicle) return showCar(waId, found.vehicle, { intro: isNew ? `Namaste${firstName(contact?.name) ? ` ${firstName(contact.name)} ji` : ""}! 🙏 Ye rahe aapki car ke figures:` : "" });
    if (found?.choices) return showChoices(waId, found.choices);
    // Only greetings and filler, e.g. the ad's pre-filled "Hi, mujhe free tuning estimate chahiye. Meri car:".
    if (!meaningful(trimmed).length && /[a-z]/i.test(trimmed) && !BOOK.test(trimmed) && !WHERE.test(trimmed) && !PERSON.test(trimmed)) {
      if (isNew) return greet(waId, contact?.name);
      return say(waId, "Apni car ka model likhiye, jaise *Fortuner 2.8* ya *Creta diesel*, figures turant bhejte hain. 🚗");
    }
    if (BOOK.test(trimmed)) return startBooking(waId);
    if (WHERE.test(trimmed)) return sendWhere(waId);
    if (PERSON.test(trimmed)) return handOver(waId, trimmed);
    if (isNew && trimmed.length < 25 && !/\?/.test(trimmed)) return greet(waId, contact?.name);
    return answer(waId, trimmed, contact);
  }

  async function onMessage(message, profileName) {
    const waId = String(message.from ?? "").replace(/\D/g, "");
    if (!waId || seen.has(message.id)) return;
    seen.add(message.id);
    if (seen.size > 5000) seen.delete(seen.values().next().value);
    // Meta retries a webhook it couldn't deliver; a message more than a day old is only recorded.
    const sentAt = Number(message.timestamp) * 1000;
    const stale = Number.isFinite(sentAt) && sentAt > 0 && now() - sentAt > DAY_MS;
    const incoming = readMessage(message);
    if (incoming.kind === "reaction") return;
    const before = findContact(waId);
    const isNew = !before || !before.messages.some((entry) => entry.dir === "in");
    if (before?.messages.some((entry) => entry.id === message.id)) return;
    updateContact(waId, (contact) => {
      if (profileName) contact.name = String(profileName).slice(0, 80);
      addMessage(contact, { id: message.id, dir: "in", by: "customer", kind: incoming.kind, text: incoming.text.slice(0, 2000), at: iso() });
    }, iso());
    if (stale) return;
    const contact = findContact(waId);
    cloud.markRead?.(message.id);

    if (incoming.kind === "text" && STOP.test(incoming.text.trim())) {
      updateContact(waId, (entry) => {
        entry.optedOut = true;
        entry.optedOutAt = iso();
      }, iso());
      return say(waId, "Theek hai, ab aapko offers aur reminders nahi bhejenge. 🙏 Dobara shuru karne ke liye *START* likhein. Sawaal ho to kabhi bhi message kijiye.");
    }
    if (incoming.kind === "text" && START.test(incoming.text.trim()) && contact.optedOut) {
      updateContact(waId, (entry) => {
        entry.optedOut = false;
      }, iso());
      return say(waId, "Welcome back! ✅ Offers aur reminders phir se milenge. Apni car ka model likhiye, figures bhejte hain.");
    }

    if (!settings().waAssistantOn) return needsTeam(waId, "sent a message", incoming.text);
    if (botPaused(contact, now())) {
      if (incoming.kind === "text" && GREETING.test(incoming.text.trim())) {
        updateContact(waId, (entry) => {
          entry.botPausedUntil = null;
        }, iso());
        return greet(waId, contact.name);
      }
      return needsTeam(waId, "wrote while the team has the chat", incoming.text);
    }

    if (incoming.kind === "choice") return onChoice(waId, incoming.id, contact);
    if (incoming.kind === "text") return onText(waId, incoming.text, contact, isNew);
    if (incoming.kind === "image" || incoming.kind === "media") {
      needsTeam(waId, "sent a photo or file", incoming.text);
      return ask(waId, "Mil gaya, shukriya! 👍 Team dekh kar reply karegi.\nTab tak apni car ka model likhiye, figures turant bhejte hain.", MAIN_BUTTONS);
    }
    if (incoming.kind === "audio") {
      needsTeam(waId, "sent a voice note", incoming.text);
      return ask(waId, "Voice note mil gaya 👍 Team sun kar reply karegi.\nJaldi jawab ke liye car ka model type kar dijiye, jaise *Creta diesel*.", MAIN_BUTTONS);
    }
    if (incoming.kind === "location") {
      needsTeam(waId, "shared a location", incoming.text);
      return say(waId, "Location mil gayi 📍 Team dekh kar reply karegi.");
    }
    if (isNew) return greet(waId, contact.name);
  }

  // Delivery updates for messages we sent: sent → delivered → read, or failed.
  function onStatus(status) {
    const waId = String(status.recipient_id ?? "").replace(/\D/g, "");
    if (!waId || !status.id || !findContact(waId)) return;
    updateContact(waId, (contact) => {
      const message = contact.messages.find((entry) => entry.id === status.id);
      if (!message) return;
      const order = ["sent", "delivered", "read"];
      if (status.status === "failed") {
        message.status = "failed";
        message.error = String(status.errors?.[0]?.message ?? status.errors?.[0]?.title ?? "Not delivered").slice(0, 200);
      } else if (order.indexOf(status.status) > order.indexOf(message.status)) message.status = status.status;
    }, iso());
  }

  // Messages the business sent from the WhatsApp Business app on the same number (coexistence):
  // they're shown in the chat, and the assistant leaves the chat to the person who wrote them.
  function onEcho(echo) {
    const waId = String(echo.to ?? "").replace(/\D/g, "");
    if (!waId || seen.has(echo.id)) return;
    seen.add(echo.id);
    updateContact(waId, (contact) => {
      addMessage(contact, { id: echo.id, dir: "out", by: "team (phone)", kind: echo.type ?? "text", text: String(echo.text?.body ?? `(${echo.type ?? "message"})`).slice(0, 2000), at: iso(), status: "sent" });
      contact.botPausedUntil = new Date(now() + HANDOFF_MS).toISOString();
      contact.needsReply = false;
    }, iso());
  }

  // Everything one webhook call carries. Each customer's messages are handled in order; one failing
  // doesn't stop the rest.
  async function handle(payload) {
    const tasks = [];
    for (const entry of payload?.entry ?? []) {
      for (const change of entry.changes ?? []) {
        const value = change.value ?? {};
        if (change.field === "smb_message_echoes") {
          for (const echo of value.message_echoes ?? []) onEcho(echo);
          continue;
        }
        if (change.field !== "messages") continue;
        const names = new Map((value.contacts ?? []).map((contact) => [String(contact.wa_id), contact.profile?.name ?? ""]));
        for (const status of value.statuses ?? []) onStatus(status);
        for (const message of value.messages ?? []) {
          const waId = String(message.from ?? "").replace(/\D/g, "");
          tasks.push(inOrder(waId, () => onMessage(message, names.get(String(message.from))).catch((error) => console.error("WhatsApp message failed:", error.message))));
        }
      }
    }
    await Promise.all(tasks);
  }

  // A reply typed by the team in the admin panel. WhatsApp only allows free text within 24 hours of
  // the customer's last message; after that, only an approved template.
  async function staffReply(waId, text, staffName) {
    const contact = findContact(waId);
    if (!contact) throw Object.assign(new Error("That chat doesn't exist."), { status: 404 });
    if (!inWindow(contact, now())) throw Object.assign(new Error("It's been more than 24 hours since their last message, so WhatsApp only allows an approved template. Send one from WhatsApp offers, or wait for them to write again."), { status: 400 });
    const body = String(text ?? "").trim();
    if (!body) throw Object.assign(new Error("Type a message first."), { status: 400 });
    if (body.length > 4000) throw Object.assign(new Error("That message is too long for WhatsApp."), { status: 400 });
    await deliver(waId, "text", [body], body, `staff:${String(staffName ?? "team").slice(0, 40)}`);
    updateContact(waId, (entry) => {
      entry.needsReply = false;
      entry.botPausedUntil = new Date(now() + HANDOFF_MS).toISOString();
    }, iso());
  }

  return { handle, staffReply, deliver };
}
