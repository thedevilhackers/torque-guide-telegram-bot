import { randomUUID } from "node:crypto";
import { db, settings, transact } from "./db.js";
import { updateContact, waContacts } from "./wa-store.js";

// Messages the business starts: offers sent from the admin panel to everyone who has messaged the
// WhatsApp number, and two automatic follow-ups after a job is marked done (a review request the next
// day, a service reminder some months later). WhatsApp allows these only as templates approved in
// WhatsApp Manager, and only to people who haven't replied STOP.

const DAY_MS = 86_400_000;
const IST_OFFSET_MS = 5.5 * 60 * 60_000;
const MAX_CAMPAIGNS = 100;
export const AUDIENCES = { all: "Everyone who has messaged us", recent: "People who messaged in the last N days", customers: "Customers whose job is marked done" };

const firstName = (name) => String(name ?? "").trim().split(/\s+/)[0] || "ji";

// Who an offer would go to. Only people who have written to the number themselves, and haven't opted out.
export function audienceFor(kind, days = 30, now = Date.now()) {
  return waContacts().filter((contact) => {
    if (contact.optedOut || !contact.lastInboundAt) return false;
    if (kind === "recent") return now - Date.parse(contact.lastInboundAt) <= days * DAY_MS;
    if (kind === "customers") return Boolean(contact.jobDoneAt);
    return true;
  });
}

export const audienceCounts = (days = 30, now = Date.now()) => Object.fromEntries(Object.keys(AUDIENCES).map((kind) => [kind, audienceFor(kind, days, now).length]));

// Business hours in India, so nobody gets an offer at midnight.
export function sendingHours(now = Date.now()) {
  const hour = new Date(now + IST_OFFSET_MS).getUTCHours();
  return hour >= 10 && hour < 19;
}

export function createOutbound({ deliver, now = () => Date.now(), pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms)) }) {
  const sendTemplate = (contact, name, language, withName, by) =>
    deliver(contact.waId, "template", [name, language, withName ? [firstName(contact.name)] : []], `[Template: ${name}]`, by);

  function saveCampaign(id, change) {
    transact((data) => {
      const campaign = data.waCampaigns.find((entry) => entry.id === id);
      if (campaign) change(campaign);
    });
  }

  // Starts sending and returns at once with the campaign; its counts update as messages go out.
  function startCampaign({ template, language, withName = false, audience = "all", days = 30, user = "admin" }) {
    const recipients = audienceFor(audience, days, now());
    const campaign = {
      id: randomUUID(),
      createdAt: new Date(now()).toISOString(),
      createdBy: String(user).slice(0, 60),
      template,
      language,
      withName: Boolean(withName),
      audience,
      days: audience === "recent" ? days : null,
      total: recipients.length,
      sent: 0,
      failed: 0,
      status: recipients.length ? "sending" : "done",
      errors: []
    };
    transact((data) => {
      data.waCampaigns ??= [];
      data.waCampaigns.unshift(campaign);
      data.waCampaigns.length = Math.min(data.waCampaigns.length, MAX_CAMPAIGNS);
    });
    const done = (async () => {
      for (const contact of recipients) {
        // Someone who replied STOP while the offer was going out is skipped.
        if (waContacts().find((entry) => entry.waId === contact.waId)?.optedOut) continue;
        try {
          await sendTemplate(contact, template, language, withName, `offer:${template}`);
          saveCampaign(campaign.id, (entry) => entry.sent++);
        } catch (error) {
          saveCampaign(campaign.id, (entry) => {
            entry.failed++;
            if (entry.errors.length < 5 && !entry.errors.includes(error.message)) entry.errors.push(String(error.message).slice(0, 200));
          });
        }
        // Well under WhatsApp's sending rate, and gentle on this small server.
        await pause(250);
      }
      saveCampaign(campaign.id, (entry) => (entry.status = "done"));
    })().catch((error) => console.error("WhatsApp offer stopped:", error.message));
    return { campaign, done };
  }

  // The automatic follow-ups. Each goes once per job; a failure is recorded and not retried, so a
  // broken template can't send a customer the same message every hour.
  async function runFollowUps() {
    const current = settings();
    if (!sendingHours(now())) return { review: 0, reminder: 0 };
    const counts = { review: 0, reminder: 0 };
    const language = current.waTemplateLanguage || "en";
    for (const contact of waContacts()) {
      if (contact.optedOut || !contact.jobDoneAt) continue;
      const done = Date.parse(contact.jobDoneAt);
      if (current.waReviewTemplate && !contact.reviewSentAt && now() - done >= 20 * 60 * 60_000 && now() - done < 14 * DAY_MS) {
        const ok = await sendTemplate(contact, current.waReviewTemplate, language, true, "follow-up:review").then(() => true, () => false);
        updateContact(contact.waId, (entry) => (entry.reviewSentAt = new Date(now()).toISOString()), new Date(now()).toISOString());
        if (ok) counts.review++;
      }
      const months = Number(current.waReminderMonths) || 6;
      const due = done + months * 30 * DAY_MS;
      const alreadySent = contact.reminderSentAt && Date.parse(contact.reminderSentAt) >= done;
      if (current.waReminderTemplate && !alreadySent && now() >= due && now() - due < 30 * DAY_MS) {
        const ok = await sendTemplate(contact, current.waReminderTemplate, language, true, "follow-up:reminder").then(() => true, () => false);
        updateContact(contact.waId, (entry) => (entry.reminderSentAt = new Date(now()).toISOString()), new Date(now()).toISOString());
        if (ok) counts.reminder++;
      }
    }
    return counts;
  }

  // Checks for due follow-ups every hour. Returns a function that stops it.
  function startFollowUps() {
    const tick = () => runFollowUps().catch((error) => console.error("WhatsApp follow-ups failed:", error.message));
    const first = setTimeout(tick, 60_000);
    const timer = setInterval(tick, 60 * 60_000);
    first.unref?.();
    timer.unref?.();
    return () => {
      clearTimeout(first);
      clearInterval(timer);
    };
  }

  return { startCampaign, runFollowUps, startFollowUps, campaigns: () => db().waCampaigns ?? [] };
}
