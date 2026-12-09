import { config, whatsappConfigured } from "../config.js";
import { settings, transact } from "../db.js";
import { aiEnabled } from "../openai.js";
import { templateLanguage, templateName } from "../validation.js";
import { createAssistant } from "../wa-assistant.js";
import { createCloud, validSignature } from "../wa-cloud.js";
import { AUDIENCES, audienceCounts, audienceFor, createOutbound } from "../wa-outbound.js";
import { HANDOFF_MS, botPaused, contactSummaries, findContact, inWindow, updateContact } from "../wa-store.js";
import { HttpError, sendBuffer } from "./http.js";
import { siteOrigin } from "./pages.js";

// The WhatsApp assistant on the website's server: the webhook Meta calls with each customer message,
// and the admin panel's inbox and offers.

export function createWhatsapp({ cloud, ai, now, pause } = {}) {
  const assistant = createAssistant({ cloud: cloud ?? createCloud(), ...(ai && { ai }), ...(now && { now }) });
  const outbound = createOutbound({ deliver: assistant.deliver, ...(now && { now }), ...(pause && { pause }) });
  const pending = new Set();
  // Meta wants a quick 200; the replies (which may wait for the AI) are worked out afterwards.
  function process(payload) {
    const task = assistant.handle(payload).catch((error) => console.error("WhatsApp webhook failed:", error.message));
    pending.add(task);
    task.finally(() => pending.delete(task));
  }
  return { assistant, outbound, process, idle: () => Promise.all([...pending]), aiEnabled: () => (ai ? ai.enabled() : aiEnabled()) };
}

async function readRaw(req, limit = 2_000_000) {
  const chunks = [];
  let size = 0;
  for await (const chunk of req) {
    size += chunk.length;
    if (size > limit) throw new HttpError(413, "Too large.");
    chunks.push(chunk);
  }
  return Buffer.concat(chunks);
}

export function registerWhatsappWebhook(route, whatsapp) {
  // Meta checks the address once when it's saved in the app's webhook settings.
  route("GET", "/api/whatsapp/webhook", ({ res, url }) => {
    if (!whatsappConfigured()) throw new HttpError(404, "Not found.");
    const params = url.searchParams;
    if (params.get("hub.mode") !== "subscribe" || params.get("hub.verify_token") !== config.whatsappVerifyToken) throw new HttpError(403, "Verification failed.");
    sendBuffer(res, 200, Buffer.from(String(params.get("hub.challenge") ?? "")), "text/plain; charset=utf-8");
  });

  route("POST", "/api/whatsapp/webhook", async ({ req, res }) => {
    if (!whatsappConfigured()) throw new HttpError(404, "Not found.");
    const raw = await readRaw(req);
    // Only Meta knows the app secret, so a valid signature means the call is really from Meta.
    if (!validSignature(raw, req.headers["x-hub-signature-256"])) throw new HttpError(401, "Bad signature.");
    let payload;
    try {
      payload = JSON.parse(raw.toString("utf8"));
    } catch {
      throw new HttpError(400, "Bad JSON.");
    }
    sendBuffer(res, 200, Buffer.from("ok"), "text/plain; charset=utf-8");
    if (payload?.object === "whatsapp_business_account") whatsapp.process(payload);
  });
}

const WA_ID = /^\d{6,15}$/;
const ACTIONS = ["resume", "pause", "done", "jobDone", "optOut", "optIn"];

function chatFor(waId) {
  const contact = findContact(waId);
  if (!contact) throw new HttpError(404, "Chat not found.");
  return contact;
}

export function registerWhatsappAdmin(admin, whatsapp) {
  admin("GET", "/api/admin/whatsapp", ({ req }) => {
    const contacts = contactSummaries();
    return {
      configured: whatsappConfigured(),
      webhookUrl: `${siteOrigin(req)}/api/whatsapp/webhook`,
      assistantOn: settings().waAssistantOn,
      aiEnabled: whatsapp.aiEnabled(),
      waiting: contacts.filter((contact) => contact.needsReply).length,
      contacts
    };
  });

  admin("GET", "/api/admin/whatsapp/chats/:waId", ({ params }) => {
    if (!WA_ID.test(params.waId)) throw new HttpError(404, "Chat not found.");
    const contact = chatFor(params.waId);
    return { contact, inWindow: inWindow(contact), botPaused: botPaused(contact) };
  });

  // Anyone signed in can answer customers.
  admin(
    "POST",
    "/api/admin/whatsapp/chats/:waId/reply",
    async ({ params, body, user }) => {
      if (!WA_ID.test(params.waId)) throw new HttpError(404, "Chat not found.");
      chatFor(params.waId);
      try {
        await whatsapp.assistant.staffReply(params.waId, body.text, user.name || user.username);
      } catch (error) {
        throw new HttpError(error.status ?? 502, error.message);
      }
      return { ok: true, _log: `Replied on WhatsApp to +${params.waId}` };
    },
    { role: "staff" }
  );

  admin(
    "POST",
    "/api/admin/whatsapp/chats/:waId/action",
    ({ params, body }) => {
      if (!WA_ID.test(params.waId)) throw new HttpError(404, "Chat not found.");
      chatFor(params.waId);
      const action = String(body.action ?? "");
      if (!ACTIONS.includes(action)) throw new HttpError(400, "Unknown action.");
      const now = new Date().toISOString();
      updateContact(params.waId, (contact) => {
        if (action === "resume") contact.botPausedUntil = null;
        if (action === "pause") contact.botPausedUntil = new Date(Date.now() + HANDOFF_MS).toISOString();
        if (action === "done") contact.needsReply = false;
        if (action === "jobDone") {
          // A new job starts the follow-ups again.
          contact.jobDoneAt = now;
          contact.reviewSentAt = null;
          contact.needsReply = false;
        }
        if (action === "optOut") Object.assign(contact, { optedOut: true, optedOutAt: now });
        if (action === "optIn") contact.optedOut = false;
      }, now);
      const labels = { resume: "Turned the assistant back on for", pause: "Paused the assistant for", done: "Marked as answered:", jobDone: "Marked job done for", optOut: "Stopped offers to", optIn: "Allowed offers to" };
      return { ok: true, _log: `${labels[action]} WhatsApp +${params.waId}` };
    },
    { role: "staff" }
  );

  admin("GET", "/api/admin/whatsapp/campaigns", ({ url }) => {
    const days = Math.min(365, Math.max(1, Number(url.searchParams.get("days")) || 30));
    return { campaigns: whatsapp.outbound.campaigns(), audiences: AUDIENCES, counts: audienceCounts(days), language: settings().waTemplateLanguage, configured: whatsappConfigured() };
  });

  admin(
    "POST",
    "/api/admin/whatsapp/campaigns",
    ({ body, user }) => {
      if (!whatsappConfigured()) throw new HttpError(400, "Connect WhatsApp first (see the setup guide).");
      const template = templateName(body.template, "Template name");
      if (!template) throw new HttpError(400, "Enter the template's name from WhatsApp Manager.");
      const language = templateLanguage(body.language);
      const audience = Object.hasOwn(AUDIENCES, body.audience) ? body.audience : "all";
      const days = Math.min(365, Math.max(1, Math.round(Number(body.days) || 30)));
      if (!audienceFor(audience, days).length) throw new HttpError(400, "Nobody to send to: no one in that group has messaged the WhatsApp number yet, or they've all replied STOP.");
      const { campaign } = whatsapp.outbound.startCampaign({ template, language, withName: Boolean(body.withName), audience, days, user: user.name || user.username });
      return { campaign, _log: `Sent WhatsApp offer ${template} to ${campaign.total} people` };
    },
    { role: "manager" }
  );

  // Sends Meta's built-in hello_world template, to check the connection end to end.
  admin(
    "POST",
    "/api/admin/whatsapp/test",
    async ({ body }) => {
      if (!whatsappConfigured()) throw new HttpError(400, "Connect WhatsApp first (see the setup guide).");
      const to = String(body.to ?? "").replace(/\D/g, "");
      if (!WA_ID.test(to)) throw new HttpError(400, "Enter the number with its country code, e.g. 91 98765 43210.");
      try {
        await whatsapp.assistant.deliver(to, "template", ["hello_world", "en_US", []], "[Template: hello_world] Connection test", "test");
      } catch (error) {
        throw new HttpError(502, error.message);
      }
      return { ok: true, _log: `Sent a WhatsApp test message to +${to}` };
    },
    { role: "owner" }
  );
}

// For the dashboard and menu badge.
export const whatsappWaiting = () => contactSummaries().filter((contact) => contact.needsReply).length;

// Kept out of the store so tests can reset a chat cleanly.
export function forgetChat(waId) {
  transact((data) => {
    data.waContacts = (data.waContacts ?? []).filter((contact) => contact.waId !== waId);
  });
}
