import { db, transact } from "./db.js";

// The WhatsApp assistant's records: one entry per customer who has messaged the business number,
// holding their recent messages, where they are in a booking, whether the team has taken over the
// chat, and whether they've asked for no more offers (STOP).

export const WINDOW_MS = 24 * 60 * 60_000;
const MAX_MESSAGES = 100;
const MAX_CONTACTS = 5000;
// After the team replies or the customer asks for a person, the assistant stays quiet this long.
export const HANDOFF_MS = 12 * 60 * 60_000;

export const waContacts = () => db().waContacts ?? [];
export const findContact = (waId) => waContacts().find((contact) => contact.waId === waId);

export const inWindow = (contact, now = Date.now()) => Boolean(contact?.lastInboundAt) && now - Date.parse(contact.lastInboundAt) < WINDOW_MS;
export const botPaused = (contact, now = Date.now()) => Boolean(contact?.botPausedUntil) && Date.parse(contact.botPausedUntil) > now;

function blankContact(waId, now) {
  return {
    waId,
    name: "",
    createdAt: now,
    updatedAt: now,
    lastInboundAt: null,
    lastOutboundAt: null,
    needsReply: false,
    botPausedUntil: null,
    optedOut: false,
    state: {},
    jobDoneAt: null,
    reviewSentAt: null,
    reminderSentAt: null,
    messages: []
  };
}

// Runs change(contact, data) on the stored contact, creating it first if needed. Returns what change returns.
export function updateContact(waId, change, now = new Date().toISOString()) {
  return transact((data) => {
    data.waContacts ??= [];
    let contact = data.waContacts.find((entry) => entry.waId === waId);
    if (!contact) {
      contact = blankContact(waId, now);
      data.waContacts.unshift(contact);
      // The oldest quiet chats make way once the list is full.
      if (data.waContacts.length > MAX_CONTACTS) {
        data.waContacts.sort((a, b) => Date.parse(b.updatedAt) - Date.parse(a.updatedAt));
        data.waContacts.length = MAX_CONTACTS;
      }
    }
    const result = change(contact, data);
    contact.updatedAt = now;
    if (contact.messages.length > MAX_MESSAGES) contact.messages.splice(0, contact.messages.length - MAX_MESSAGES);
    return result;
  });
}

export function addMessage(contact, message) {
  contact.messages.push(message);
  if (message.dir === "in") contact.lastInboundAt = message.at;
  else contact.lastOutboundAt = message.at;
}

// The chat list for the admin panel: newest first, without the messages.
export function contactSummaries(now = Date.now()) {
  return waContacts()
    .map((contact) => {
      const last = contact.messages.at(-1);
      return {
        waId: contact.waId,
        name: contact.name,
        lastText: last ? `${last.dir === "out" ? (last.by === "bot" ? "Assistant: " : "You: ") : ""}${last.text}`.slice(0, 120) : "",
        lastAt: last?.at ?? contact.updatedAt,
        needsReply: contact.needsReply,
        botPaused: botPaused(contact, now),
        optedOut: contact.optedOut,
        inWindow: inWindow(contact, now),
        jobDoneAt: contact.jobDoneAt
      };
    })
    .sort((a, b) => Number(b.needsReply) - Number(a.needsReply) || Date.parse(b.lastAt) - Date.parse(a.lastAt));
}
