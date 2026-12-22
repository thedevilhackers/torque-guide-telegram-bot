import { randomUUID } from "node:crypto";
import { basename } from "node:path";
import { config } from "./config.js";
import { db, settings, transact } from "./db.js";
import { SOCIAL_LIBRARY } from "./social-library.js";

// Instagram and Facebook auto-posting through Meta's Graph API. Posts wait in a queue (Admin →
// Instagram & Facebook); one goes out every few days at a set time, or at the time set on a post.
// Instagram and Facebook fetch each photo or video from the website, so the website address in
// Settings must be its public https address.
//
// Meta's rules applied here: Instagram takes JPEG photos only, captions up to 2,200 characters and
// 30 hashtags; a Reel is processed by Instagram before it can be published.

const IST_OFFSET_MS = 5.5 * 60 * 60_000;
const DAY_MS = 86_400_000;
export const CAPTION_MAX = 2200;
export const HASHTAG_MAX = 30;

export class SocialError extends Error {}

export const socialTargets = () => ({
  instagram: Boolean(config.metaSocialToken && config.instagramUserId),
  facebook: Boolean(config.metaSocialToken && config.metaPageId)
});

// The order the ready-made posts go out in when the queue is filled: English and Hindi, photos and
// Reels mixed, the strongest tuning posts first.
export const FILL_ORDER = [
  "stage1-en", "fortuner-creta-hinglish", "work-en", "stage1-hi", "what-is-tuning-en", "comment-car-hinglish", "offers-en", "fortuner-creta-hi", "coating-en",
  "refer-en", "work-hi", "fortuner-creta-en", "tuners-en", "comment-car-en", "franchise-en", "what-is-tuning-hi", "coating-hi", "offers-hi",
  "mechanics-en", "refer-hi", "hiring-en", "franchise-hi", "tuners-hi", "mechanics-hi", "hiring-hi"
];

// The library files, by the name they're served under (/social/<name>).
// Festival posts that join the queue by themselves, three weeks before their date, while auto-posting
// and Settings → "Festival posts" are on. Each goes out on its day at its time (India). The images are
// rendered by scripts/seasonal-posts/render.cjs. They greet and remind; none promises an offer or price.
const SEASON_TAGS = "#ranchi #jharkhand #unityperformance #ranchicars #cartuning #carcare";
export const SEASONAL_POSTS = [
  { id: "roadtrip-2026", date: "2026-12-26", time: "10:30", file: "social/season-roadtrip.jpg", title: "Year-end drives (festival post)", caption: ["Netarhat, Patratu ya Betla ki planning hai? 🚗🌄", "", "Trip se pehle car check karwa lijiye: fault scan, tyres, brakes, coolant aur battery.", "", "📲 WhatsApp: +91 87096 47229", "📍 Argora, Ranchi · Mon–Sat 9–6", "", `#roadtrip #netarhat #patratu #betla ${SEASON_TAGS}`].join("\n") },
  { id: "newyear-2027", date: "2027-01-01", time: "10:30", file: "social/season-newyear.jpg", title: "Happy New Year 2027 (festival post)", caption: ["Happy New Year 2027! 🎉", "", "Ranchi, thank you for trusting us with your cars. Here's to a year of smooth, strong drives.", "", "Team Unity Performance, Argora", "", `#happynewyear #newyear2027 ${SEASON_TAGS}`].join("\n") },
  { id: "wedding-2027-01", date: "2027-01-10", time: "18:30", file: "social/season-wedding.jpg", title: "Wedding season shine (festival post)", caption: ["Shaadi ka season, gaadi bhi chamakni chahiye! ✨", "", "Wedding aur family cars ke liye ceramic coating aur detailing, hamari Argora workshop par.", "", "📲 Book on WhatsApp: +91 87096 47229", "", `#weddingseason #ceramiccoating #cardetailing ${SEASON_TAGS}`].join("\n") },
  { id: "sankranti-2027", date: "2027-01-14", time: "09:30", file: "social/season-sankranti.jpg", title: "Makar Sankranti (festival post)", caption: ["Makar Sankranti aur Tusu Parab ki dher saari shubhkamnayein! 🪁", "", "Aapko aur aapke parivaar ko khushiyon bhara saal mubarak.", "", "Team Unity Performance, Ranchi", "", `#makarsankranti #tusuparab ${SEASON_TAGS}`].join("\n") },
  { id: "republic-2027", date: "2027-01-26", time: "09:30", file: "social/season-republic.jpg", title: "Republic Day (festival post)", caption: ["Happy Republic Day! 🇮🇳", "", "Proud to serve the drivers of Jharkhand, from our workshop in Argora, Ranchi.", "", `#republicday #26january ${SEASON_TAGS}`].join("\n") },
  { id: "wedding-2027-02", date: "2027-02-07", time: "18:30", file: "social/season-wedding.jpg", title: "Wedding season shine, February (festival post)", caption: ["Shaadi ki taiyaari mein gaadi ko mat bhooliye! ✨", "", "Ceramic coating aur detailing: wedding cars ke liye shine jo tikti hai.", "", "📲 Book on WhatsApp: +91 87096 47229 · 📍 Argora, Ranchi", "", `#weddingseason #ceramiccoating #cardetailing ${SEASON_TAGS}`].join("\n") },
  { id: "holi-2027", date: "2027-03-24", time: "18:30", file: "social/season-holi.jpg", title: "After Holi (festival post)", caption: ["Holi ke baad, chamak wapas! 🎨", "", "Paint par rang ke daag? Pehle proper wash, phir ceramic coating se protection.", "", "📲 WhatsApp: +91 87096 47229 · 📍 Argora, Ranchi", "", `#holi #carwash #ceramiccoating ${SEASON_TAGS}`].join("\n") }
];
const seasonalAt = (entry) => Date.parse(`${entry.date}T${entry.time}:00+05:30`);

export const LIBRARY_FILES = new Map([...SOCIAL_LIBRARY, ...SEASONAL_POSTS].map((entry) => [basename(entry.file), entry.file]));
export const libraryPath = (entry) => `/social/${basename(entry.file)}`;

export function publicOrigin() {
  const configured = (settings().siteUrl || process.env.PUBLIC_URL || process.env.RENDER_EXTERNAL_URL || "").replace(/\/+$/, "");
  return /^https:\/\/[^\s/]+$/.test(configured) ? configured : "";
}

// Problems with a post that Meta would refuse anyway, in words the owner can act on.
export function checkPost({ kind, file, caption, targets }) {
  const text = String(caption ?? "");
  if (text.length > CAPTION_MAX) throw new SocialError(`The caption is ${text.length} characters; Instagram allows ${CAPTION_MAX}.`);
  const tags = text.match(/#[^\s#]+/g) ?? [];
  if (tags.length > HASHTAG_MAX) throw new SocialError(`The caption has ${tags.length} hashtags; Instagram allows ${HASHTAG_MAX}.`);
  if (!targets?.instagram && !targets?.facebook) throw new SocialError("Choose Instagram, Facebook or both.");
  if (targets.instagram && kind === "image" && !/\.jpe?g$/i.test(file)) throw new SocialError("Instagram only takes JPEG photos. Save the image as .jpg and upload it again.");
}

// ---------- Meta's Graph API ----------

export function createSocialClient({ fetchImpl = (...args) => fetch(...args), pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms)) } = {}) {
  async function call(method, url, params = {}, token = config.metaSocialToken) {
    const body = new URLSearchParams(Object.entries(params).filter(([, value]) => value !== undefined).map(([key, value]) => [key, String(value)]));
    const target = method === "GET" ? `${url}?${body}` : url;
    let response;
    try {
      response = await fetchImpl(target, {
        method,
        headers: { Authorization: `Bearer ${token}`, ...(method !== "GET" && { "Content-Type": "application/x-www-form-urlencoded" }) },
        ...(method !== "GET" && { body: body.toString() }),
        signal: AbortSignal.timeout(120_000)
      });
    } catch (error) {
      throw new SocialError(`Meta couldn't be reached: ${error.message}`);
    }
    const data = await response.json().catch(() => ({}));
    if (!response.ok || data.error) throw new SocialError(data.error?.error_user_msg || data.error?.message || `Meta returned HTTP ${response.status}`);
    return data;
  }
  const graph = (path) => `https://graph.facebook.com/${config.graphApiVersion}/${path}`;

  // Instagram: make a container, wait until Instagram has fetched and processed the media, publish it.
  async function instagram({ kind, url, caption }) {
    const user = encodeURIComponent(config.instagramUserId);
    const params = kind === "video" ? { media_type: "REELS", video_url: url, caption, share_to_feed: "true" } : { image_url: url, caption };
    const { id: container } = await call("POST", graph(`${user}/media`), params);
    const wait = kind === "video" ? 10_000 : 3_000;
    for (let attempt = 0; ; attempt++) {
      const { status_code: status, status: detail } = await call("GET", graph(encodeURIComponent(container)), { fields: "status_code,status" });
      if (status === "FINISHED") break;
      if (status === "ERROR" || status === "EXPIRED") throw new SocialError(`Instagram couldn't process the ${kind === "video" ? "video" : "photo"}${detail ? `: ${detail}` : ""}.`);
      if (attempt >= (kind === "video" ? 60 : 20)) throw new SocialError("Instagram is taking too long to process it. Try again later.");
      await pause(wait);
    }
    const { id } = await call("POST", graph(`${user}/media_publish`), { creation_id: container });
    const { permalink } = await call("GET", graph(encodeURIComponent(id)), { fields: "permalink" }).catch(() => ({}));
    return { id, url: permalink ?? "" };
  }

  // Facebook posts as the Page, with the Page's own token.
  async function pageToken() {
    const { access_token: token } = await call("GET", graph(encodeURIComponent(config.metaPageId)), { fields: "access_token" });
    if (!token) throw new SocialError("The token can't post to the Facebook Page. Assign the Page to the System User with full control.");
    return token;
  }

  async function facebook({ kind, url, caption }) {
    const page = encodeURIComponent(config.metaPageId);
    const token = await pageToken();
    if (kind === "video") {
      const { id } = await call("POST", `https://graph-video.facebook.com/${config.graphApiVersion}/${page}/videos`, { file_url: url, description: caption }, token);
      return { id, url: `https://www.facebook.com/${id}` };
    }
    const { id, post_id: postId } = await call("POST", graph(`${page}/photos`), { url, caption, published: "true" }, token);
    return { id: postId ?? id, url: `https://www.facebook.com/${postId ?? id}` };
  }

  // Which accounts the token reaches, for the admin panel's "Check connection".
  async function check() {
    const targets = socialTargets();
    const result = {};
    if (targets.instagram) result.instagram = await call("GET", graph(encodeURIComponent(config.instagramUserId)), { fields: "username" }).then(({ username }) => ({ ok: true, name: `@${username}` }), (error) => ({ ok: false, error: error.message }));
    if (targets.facebook) result.facebook = await pageToken().then(() => call("GET", graph(encodeURIComponent(config.metaPageId)), { fields: "name" })).then(({ name }) => ({ ok: true, name }), (error) => ({ ok: false, error: error.message }));
    return result;
  }

  return { instagram, facebook, check };
}

// ---------- The queue ----------

// The time of day in India (e.g. "18:30") on the day that contains `at`, plus `days`.
function slotOn(at, time, days = 0) {
  const local = new Date(at + IST_OFFSET_MS);
  const [hours, minutes] = time.split(":").map(Number);
  return Date.UTC(local.getUTCFullYear(), local.getUTCMonth(), local.getUTCDate() + days, hours, minutes) - IST_OFFSET_MS;
}

// The first posting time after `now`.
export function nextOccurrence(now, time) {
  const today = slotOn(now, time);
  return today > now ? today : slotOn(now, time, 1);
}

export function createSocial({ client = createSocialClient(), now = () => Date.now() } = {}) {
  const busy = new Set();
  const iso = (at = now()) => new Date(at).toISOString();
  const posts = () => db().socialPosts ?? [];

  function save(id, change) {
    return transact((data) => {
      const post = (data.socialPosts ?? []).find((entry) => entry.id === id);
      if (post) change(post, data);
      return post;
    });
  }

  function newPost(fields) {
    return { id: randomUUID(), createdAt: iso(), scheduledAt: null, status: "queued", postedAt: null, results: {}, targets: { instagram: true, facebook: true }, ...fields };
  }

  function addFromLibrary(libraryId, { targets } = {}) {
    const entry = SOCIAL_LIBRARY.find((item) => item.id === libraryId);
    if (!entry) throw new SocialError("That post isn't in the library.");
    const post = newPost({ source: "library", libraryId, kind: entry.kind, file: libraryPath(entry), title: entry.title, caption: entry.caption, ...(targets && { targets }) });
    checkPost(post);
    transact((data) => (data.socialPosts ??= []).push(post));
    return post;
  }

  function addUpload({ file, caption, targets, scheduledAt = null, title = "" }) {
    if (!/^\/uploads\/[a-f0-9]{32}\.(png|jpg|webp)$/.test(String(file))) throw new SocialError("Upload a photo first.");
    const post = newPost({ source: "upload", kind: "image", file, title: String(title || "Your photo").slice(0, 80), caption: String(caption ?? "").trim(), targets, scheduledAt });
    checkPost(post);
    transact((data) => (data.socialPosts ??= []).push(post));
    return post;
  }

  // Adds every ready-made post not already in the queue (or posted), in FILL_ORDER.
  function fill() {
    const used = new Set(posts().map((post) => post.libraryId).filter(Boolean));
    const added = FILL_ORDER.filter((id) => !used.has(id)).map((id) => addFromLibrary(id));
    return added.length;
  }

  // Queues each festival post three weeks ahead of its date, once (a removed one stays removed).
  function addSeasonal() {
    if (!settings().socialSeasonal) return 0;
    const known = new Set(posts().map((post) => post.seasonalId).filter(Boolean));
    const removed = new Set(db().socialState?.seasonalSeen ?? []);
    const due = SEASONAL_POSTS.filter((entry) => !known.has(entry.id) && !removed.has(entry.id) && seasonalAt(entry) > now() && seasonalAt(entry) - now() <= 21 * DAY_MS);
    if (!due.length) return 0;
    transact((data) => {
      data.socialPosts ??= [];
      for (const entry of due) {
        data.socialPosts.push(newPost({ source: "seasonal", seasonalId: entry.id, kind: "image", file: libraryPath(entry), title: entry.title, caption: entry.caption, scheduledAt: iso(seasonalAt(entry)) }));
      }
      data.socialState = { ...(data.socialState ?? {}), seasonalSeen: [...new Set([...(data.socialState?.seasonalSeen ?? []), ...due.map((entry) => entry.id)])] };
    });
    return due.length;
  }

  // Posts to every chosen account that hasn't already got it, so "Try again" never posts twice.
  async function publish(id) {
    const post = posts().find((entry) => entry.id === id);
    if (!post) throw new SocialError("That post no longer exists.");
    if (busy.has(id)) return post;
    busy.add(id);
    try {
      save(id, (entry) => (entry.status = "posting"));
      const origin = publicOrigin();
      const results = { ...post.results };
      for (const target of ["instagram", "facebook"]) {
        if (!post.targets[target] || results[target]?.id) continue;
        if (!origin) results[target] = { error: "Set Settings → Website address to the site's https address first.", at: iso() };
        else if (!socialTargets()[target]) results[target] = { error: `${target === "instagram" ? "Instagram" : "Facebook"} isn't connected on the server.`, at: iso() };
        else {
          try {
            results[target] = { ...(await client[target]({ kind: post.kind, url: `${origin}${post.file}`, caption: post.caption })), at: iso() };
          } catch (error) {
            results[target] = { error: String(error.message).slice(0, 300), at: iso() };
          }
        }
      }
      const wanted = ["instagram", "facebook"].filter((target) => post.targets[target]);
      const done = wanted.filter((target) => results[target]?.id).length;
      return save(id, (entry) => {
        entry.results = results;
        entry.status = done === wanted.length ? "posted" : done ? "partly posted" : "failed";
        if (done) entry.postedAt ??= iso();
      });
    } finally {
      busy.delete(id);
    }
  }

  // When the next post in line is due, keeping to the settings' rhythm.
  function nextAt() {
    const { socialEveryDays: every, socialTime: time } = settings();
    const signature = `${time}|${every}`;
    const state = db().socialState ?? {};
    if (state.nextAt && state.signature === signature) return Date.parse(state.nextAt);
    const at = nextOccurrence(now(), time);
    transact((data) => (data.socialState = { ...(data.socialState ?? {}), nextAt: iso(at), signature }));
    return at;
  }

  // Checks every few minutes: a post with its own time when that time comes, otherwise the next in line
  // when the rhythm says so. One post per check.
  async function tick() {
    if (!settings().socialAutoPost) return null;
    addSeasonal();
    const queued = posts().filter((post) => post.status === "queued");
    const timed = queued.find((post) => post.scheduledAt && Date.parse(post.scheduledAt) <= now());
    if (timed) return publish(timed.id);
    const due = nextAt();
    if (now() < due) return null;
    const next = queued.find((post) => !post.scheduledAt);
    const { socialEveryDays: every, socialTime: time } = settings();
    let following = slotOn(due, time, Number(every) || 2);
    if (following <= now()) following = nextOccurrence(now(), time);
    transact((data) => (data.socialState = { ...(data.socialState ?? {}), nextAt: iso(following), signature: `${time}|${every}` }));
    return next ? publish(next.id) : null;
  }

  function start() {
    // A post that was going out when the server stopped may or may not have reached Meta.
    transact((data) => {
      for (const post of data.socialPosts ?? []) {
        if (post.status !== "posting") continue;
        post.status = "failed";
        post.results = { ...post.results, interrupted: { error: "The server restarted while posting. Check Instagram and Facebook before trying again.", at: iso() } };
      }
    });
    const run = () => tick().catch((error) => console.error("Auto-posting failed:", error.message));
    const timer = setInterval(run, 5 * 60_000);
    timer.unref?.();
    return () => clearInterval(timer);
  }

  return { addFromLibrary, addUpload, addSeasonal, fill, publish, tick, start, nextAt, posts, check: () => client.check() };
}
