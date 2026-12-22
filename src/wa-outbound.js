import { randomUUID } from "node:crypto";
import { db, settings, transact } from "./db.js";
import { getVehicle } from "./vehicles.js";
import { botPaused, updateContact, waContacts } from "./wa-store.js";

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

  // One gentle follow-up to a customer who looked at a car but didn't book: about 20–23 hours after
  // their last message, still inside WhatsApp's free 24-hour window, so it's a reply, not an offer.
  // Never to anyone who booked, asked for the team, has a chat waiting for the team, replied STOP, or
  // had a follow-up in the last 14 days.
  async function runNudges() {
    const current = settings();
    if (!current.waNudgeOn || !current.waAssistantOn || !sendingHours(now())) return 0;
    let sent = 0;
    for (const contact of waContacts()) {
      const last = Date.parse(contact.lastInboundAt ?? "");
      const vehicle = contact.state?.vehicleId ? getVehicle(contact.state.vehicleId) : null;
      if (!vehicle || contact.optedOut || contact.needsReply || botPaused(contact, now())) continue;
      if (!Number.isFinite(last) || now() - last < 20 * 3_600_000 || now() - last > 23 * 3_600_000) continue;
      if (Date.parse(contact.bookedAt ?? "") >= last - DAY_MS) continue;
      if (Date.parse(contact.nudgedAt ?? "") > now() - 14 * DAY_MS) continue;
      // Our own last message must be older than theirs: a chat we've already followed up stays quiet.
      if (Date.parse(contact.lastOutboundAt ?? "") > last + 10 * 60_000) continue;
      const name = String(contact.name ?? "").trim().split(/\s+/)[0];
      const body = [
        `Namaste${name ? ` ${name} ji` : ""}! 🙏 Kal aapne *${vehicle.brand} ${vehicle.model}* ke power figures dekhe the.`,
        "",
        "Visit book karna chahenge? Pehle health check karke aapki car ka sahi estimate denge. Workshop Mon–Sat, 9 se 6 khula hai."
      ].join("\n");
      updateContact(contact.waId, (entry) => (entry.nudgedAt = new Date(now()).toISOString()), new Date(now()).toISOString());
      try {
        await deliver(contact.waId, "buttons", [body, [{ id: `book:${vehicle.id}`, title: "📅 Book visit" }, { id: "human", title: "👤 Team se baat" }]], `${body}\n[📅 Book visit | 👤 Team se baat]`, "follow-up:nudge");
        sent++;
      } catch {
        // Recorded in the chat as not delivered; not retried.
      }
    }
    return sent;
  }

  // Checks for due follow-ups every hour. Returns a function that stops it.
  function startFollowUps() {
    const tick = () =>
      Promise.all([runFollowUps(), runNudges()]).catch((error) => console.error("WhatsApp follow-ups failed:", error.message));
    const first = setTimeout(tick, 60_000);
    const timer = setInterval(tick, 60 * 60_000);
    first.unref?.();
    timer.unref?.();
    return () => {
      clearTimeout(first);
      clearInterval(timer);
    };
  }

  return { startCampaign, runFollowUps, runNudges, startFollowUps, campaigns: () => db().waCampaigns ?? [] };
}
