import test from "node:test";
import assert from "node:assert/strict";
import { createServer } from "node:http";
import { existsSync } from "node:fs";

process.env.ADMIN_PASSWORD = "correct-horse-battery";
process.env.META_SOCIAL_TOKEN = "social-token";
process.env.META_PAGE_ID = "111222333";
process.env.META_IG_USER_ID = "17840000000000000";

const { createApp } = await import("../src/web/app.js");
const { FILL_ORDER, createSocial, createSocialClient, nextOccurrence, checkPost } = await import("../src/social.js");
const { SOCIAL_LIBRARY } = await import("../src/social-library.js");
const { db, transact } = await import("../src/db.js");

// A stand-in for Meta's Graph API: records each call and answers like Meta does.
function fakeGraph({ statuses = ["FINISHED"], fail = {} } = {}) {
  const calls = [];
  let polls = 0;
  const fetchImpl = async (url, options) => {
    const path = new URL(url).pathname.replace(/^\/v[\d.]+\//, "");
    const params = Object.fromEntries(options.method === "GET" ? new URL(url).searchParams : new URLSearchParams(options.body));
    calls.push({ method: options.method, host: new URL(url).host, path, params, auth: options.headers.Authorization });
    const reply = (body, ok = true) => ({ ok, status: ok ? 200 : 400, json: async () => body });
    for (const [pattern, message] of Object.entries(fail)) if (path.includes(pattern)) return reply({ error: { message } }, false);
    if (path.endsWith("/media")) return reply({ id: "container-1" });
    if (path === "container-1") return reply({ status_code: statuses[Math.min(polls++, statuses.length - 1)] });
    if (path.endsWith("/media_publish")) return reply({ id: "ig-media-9" });
    if (path === "ig-media-9") return reply({ permalink: "https://www.instagram.com/p/abc/" });
    if (path === "111222333" && params.fields === "access_token") return reply({ access_token: "page-token" });
    if (path === "111222333" && params.fields === "name") return reply({ name: "Unity Performance" });
    if (path === "17840000000000000") return reply({ username: "unitytuners" });
    if (path.endsWith("/photos")) return reply({ id: "photo-1", post_id: "111222333_555" });
    if (path.endsWith("/videos")) return reply({ id: "video-7" });
    return reply({ error: { message: `unexpected ${path}` } }, false);
  };
  return { calls, fetchImpl };
}

const clientWith = (graph) => createSocialClient({ fetchImpl: graph.fetchImpl, pause: async () => {} });

test.before(() => {
  transact((data) => Object.assign(data.settings, { siteUrl: "https://unityperformance.co", socialAutoPost: false, socialEveryDays: 2, socialTime: "18:30" }));
});

test("every ready-made post has its file, a caption within Instagram's limits, and a place in the fill order", () => {
  assert.equal(SOCIAL_LIBRARY.length, FILL_ORDER.length);
  assert.deepEqual([...FILL_ORDER].sort(), SOCIAL_LIBRARY.map((entry) => entry.id).sort());
  for (const entry of SOCIAL_LIBRARY) {
    assert.ok(existsSync(new URL(`../outputs/ads/${entry.file}`, import.meta.url)), entry.file);
    assert.doesNotThrow(() => checkPost({ ...entry, file: entry.file, targets: { instagram: true, facebook: true } }), entry.id);
    assert.ok(entry.caption.includes("unityperformance.co") || entry.caption.includes("87096 47229"), `${entry.id} says how to reach us`);
    assert.match(entry.file, entry.kind === "image" ? /\.jpg$/ : /\.mp4$/);
  }
});

test("an Instagram photo: container, status check, publish, permalink", async () => {
  const graph = fakeGraph();
  const result = await clientWith(graph).instagram({ kind: "image", url: "https://unityperformance.co/social/a.jpg", caption: "Hello" });
  assert.deepEqual(result, { id: "ig-media-9", url: "https://www.instagram.com/p/abc/" });
  assert.deepEqual(graph.calls.map((call) => `${call.method} ${call.path}`), ["POST 17840000000000000/media", "GET container-1", "POST 17840000000000000/media_publish", "GET ig-media-9"]);
  assert.deepEqual(graph.calls[0].params, { image_url: "https://unityperformance.co/social/a.jpg", caption: "Hello" });
  assert.equal(graph.calls[0].auth, "Bearer social-token");
  assert.equal(graph.calls[2].params.creation_id, "container-1");
});

test("an Instagram Reel waits for processing, and a processing error is reported", async () => {
  const graph = fakeGraph({ statuses: ["IN_PROGRESS", "IN_PROGRESS", "FINISHED"] });
  await clientWith(graph).instagram({ kind: "video", url: "https://unityperformance.co/social/r.mp4", caption: "Reel" });
  assert.deepEqual(graph.calls[0].params, { media_type: "REELS", video_url: "https://unityperformance.co/social/r.mp4", caption: "Reel", share_to_feed: "true" });
  assert.equal(graph.calls.filter((call) => call.path === "container-1").length, 3);
  const broken = fakeGraph({ statuses: ["ERROR"] });
  await assert.rejects(clientWith(broken).instagram({ kind: "video", url: "x", caption: "" }), /couldn't process the video/);
});

test("Facebook posts as the Page: photos to /photos, videos to graph-video /videos, with the Page token", async () => {
  const graph = fakeGraph();
  const client = clientWith(graph);
  assert.deepEqual(await client.facebook({ kind: "image", url: "https://u.co/a.jpg", caption: "Hi" }), { id: "111222333_555", url: "https://www.facebook.com/111222333_555" });
  const photo = graph.calls.find((call) => call.path.endsWith("/photos"));
  assert.equal(photo.auth, "Bearer page-token");
  assert.deepEqual(photo.params, { url: "https://u.co/a.jpg", caption: "Hi", published: "true" });
  await client.facebook({ kind: "video", url: "https://u.co/r.mp4", caption: "Reel" });
  const video = graph.calls.find((call) => call.path.endsWith("/videos"));
  assert.equal(video.host, "graph-video.facebook.com");
  assert.deepEqual(video.params, { file_url: "https://u.co/r.mp4", description: "Reel" });
});

test("Meta's own error message reaches the admin", async () => {
  const graph = fakeGraph({ fail: { "/media": "The aspect ratio is not supported." } });
  await assert.rejects(clientWith(graph).instagram({ kind: "image", url: "x", caption: "" }), /aspect ratio is not supported/);
});

test("posts Instagram would refuse are stopped before they're queued", () => {
  const ok = { kind: "image", file: "/uploads/x.jpg", caption: "Hi", targets: { instagram: true, facebook: true } };
  assert.doesNotThrow(() => checkPost(ok));
  assert.throws(() => checkPost({ ...ok, file: "/uploads/x.png" }), /only takes JPEG/);
  assert.doesNotThrow(() => checkPost({ ...ok, file: "/uploads/x.png", targets: { instagram: false, facebook: true } }));
  assert.throws(() => checkPost({ ...ok, caption: "x".repeat(2201) }), /2200/);
  assert.throws(() => checkPost({ ...ok, caption: Array.from({ length: 31 }, (_, i) => `#tag${i}`).join(" ") }), /31 hashtags/);
  assert.throws(() => checkPost({ ...ok, targets: { instagram: false, facebook: false } }), /Choose Instagram/);
});

test("filling the queue adds each ready-made post once, in the planned order", () => {
  transact((data) => (data.socialPosts = []));
  const social = createSocial({ client: clientWith(fakeGraph()) });
  assert.equal(social.fill(), FILL_ORDER.length);
  assert.deepEqual(db().socialPosts.map((post) => post.libraryId), FILL_ORDER);
  assert.equal(social.fill(), 0);
  assert.ok(db().socialPosts.every((post) => post.file.startsWith("/social/") && post.status === "queued"));
});

test("publishing posts to both accounts once, and a retry only goes where it failed", async () => {
  transact((data) => (data.socialPosts = []));
  const failing = fakeGraph({ fail: { "/photos": "Page is restricted" } });
  const social = createSocial({ client: clientWith(failing) });
  const post = social.addFromLibrary("stage1-en");
  const first = await social.publish(post.id);
  assert.equal(first.status, "partly posted");
  assert.equal(first.results.instagram.id, "ig-media-9");
  assert.match(first.results.facebook.error, /Page is restricted/);
  assert.equal(failing.calls.find((call) => call.path.endsWith("/media")).params.image_url, "https://unityperformance.co/social/01-stage1-post-1080x1350.jpg");
  const working = fakeGraph();
  const retry = createSocial({ client: clientWith(working) });
  const second = await retry.publish(post.id);
  assert.equal(second.status, "posted");
  assert.equal(working.calls.filter((call) => call.path.endsWith("/media")).length, 0, "Instagram isn't posted twice");
  assert.equal(second.results.facebook.id, "111222333_555");
});

test("without an https website address, nothing is sent and the post says why", async () => {
  transact((data) => (data.socialPosts = []));
  transact((data) => (data.settings.siteUrl = ""));
  try {
    const graph = fakeGraph();
    const social = createSocial({ client: clientWith(graph) });
    const post = await social.publish(social.addFromLibrary("coating-en").id);
    assert.equal(post.status, "failed");
    assert.match(post.results.instagram.error, /Website address/);
    assert.equal(graph.calls.length, 0);
  } finally {
    transact((data) => (data.settings.siteUrl = "https://unityperformance.co"));
  }
});

test("the rhythm: nothing while switched off, then one post at each slot, every N days at the set time", async () => {
  transact((data) => {
    data.socialPosts = [];
    data.socialState = { nextAt: null, signature: "" };
  });
  const clock = { now: Date.parse("2026-12-09T05:30:00Z") }; // 11:00 in India
  const graph = fakeGraph();
  const social = createSocial({ client: clientWith(graph), now: () => clock.now });
  social.addFromLibrary("stage1-en");
  social.addFromLibrary("work-en");
  assert.equal(await social.tick(), null, "switched off");
  transact((data) => (data.settings.socialAutoPost = true));
  try {
    assert.equal(await social.tick(), null, "before 18:30");
    assert.equal(db().socialState.nextAt, "2026-12-09T13:00:00.000Z");
    clock.now = Date.parse("2026-12-09T13:01:00Z");
    assert.equal((await social.tick()).libraryId, "stage1-en");
    assert.equal(db().socialState.nextAt, "2026-12-11T13:00:00.000Z");
    clock.now = Date.parse("2026-12-10T13:01:00Z");
    assert.equal(await social.tick(), null, "the next day is too soon");
    clock.now = Date.parse("2026-12-11T13:05:00Z");
    assert.equal((await social.tick()).libraryId, "work-en");
    // A post with its own time goes out then, whatever the rhythm.
    const timed = social.addFromLibrary("offers-en");
    transact((data) => (data.socialPosts.find((post) => post.id === timed.id).scheduledAt = "2026-12-12T04:30:00.000Z"));
    clock.now = Date.parse("2026-12-12T04:31:00Z");
    assert.equal((await social.tick()).libraryId, "offers-en");
  } finally {
    transact((data) => (data.settings.socialAutoPost = false));
  }
});

test("posting times are worked out in Indian time", () => {
  assert.equal(new Date(nextOccurrence(Date.parse("2026-12-09T05:30:00Z"), "18:30")).toISOString(), "2026-12-09T13:00:00.000Z");
  assert.equal(new Date(nextOccurrence(Date.parse("2026-12-09T13:30:00Z"), "18:30")).toISOString(), "2026-12-10T13:00:00.000Z");
  // 00:30 in India is still the previous day in UTC.
  assert.equal(new Date(nextOccurrence(Date.parse("2026-12-09T17:00:00Z"), "09:00")).toISOString(), "2026-12-10T03:30:00.000Z");
});

// ---------- Through the website ----------

async function startApp(social) {
  const server = createServer(createApp({ social }));
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  const base = `http://127.0.0.1:${server.address().port}`;
  let cookie = "";
  const request = async (path, { method = "GET", body, admin = false } = {}) => {
    const response = await fetch(base + path, {
      method,
      headers: { "x-forwarded-for": "10.6.0.1", ...(body !== undefined && { "content-type": "application/json" }), ...(admin && { "x-requested-with": "unity-admin" }), ...(cookie && { cookie }) },
      body: body !== undefined ? JSON.stringify(body) : undefined
    });
    const setCookie = response.headers.get("set-cookie");
    if (setCookie) cookie = setCookie.split(";")[0];
    const type = response.headers.get("content-type") ?? "";
    return { status: response.status, type, data: type.includes("json") ? await response.json() : Buffer.from(await response.arrayBuffer()) };
  };
  const login = () => request("/api/admin/login", { method: "POST", admin: true, body: { username: "admin", password: "correct-horse-battery" } });
  return { request, login, close: () => server.close() };
}

test("the ready-made photos and Reels are served for Meta to fetch; nothing else in outputs is", async (t) => {
  const { request, close } = await startApp(createSocial({ client: clientWith(fakeGraph()) }));
  t.after(close);
  const photo = await request("/social/01-stage1-post-1080x1350.jpg");
  assert.equal(photo.status, 200);
  assert.equal(photo.type, "image/jpeg");
  const reel = await request("/social/fortuner-creta-reel-hindi-reel-1080x1920.mp4");
  assert.equal(reel.status, 200);
  assert.equal(reel.type, "video/mp4");
  for (const path of ["/social/CAPTIONS.md", "/social/..%2FCAPTIONS.md", "/social/stage1-reel-1080x1920.mp4"]) assert.equal((await request(path)).status, 404, path);
});

test("the admin screens fill, edit, reorder, post and remove", async (t) => {
  transact((data) => (data.socialPosts = []));
  const graph = fakeGraph();
  // A day with no festival post coming up, so Fill adds only the ready-made posts.
  const social = createSocial({ client: clientWith(graph), now: () => Date.parse("2027-06-01T05:30:00Z") });
  const { request, login, close } = await startApp(social);
  t.after(close);
  assert.equal((await request("/api/admin/social")).status, 401);
  await login();
  const view = await request("/api/admin/social");
  assert.deepEqual(view.data.targets, { instagram: true, facebook: true });
  assert.equal(view.data.library.length, SOCIAL_LIBRARY.length);
  assert.equal((await request("/api/admin/social/fill", { method: "POST", admin: true })).data.added, FILL_ORDER.length);
  const [first, second] = db().socialPosts;
  const edited = await request(`/api/admin/social/posts/${second.id}`, { method: "PUT", admin: true, body: { caption: "New caption #ranchi", instagram: true, facebook: false, scheduledAt: "" } });
  assert.equal(edited.status, 200);
  assert.equal(edited.data.post.caption, "New caption #ranchi");
  assert.deepEqual(edited.data.post.targets, { instagram: true, facebook: false });
  assert.equal((await request(`/api/admin/social/posts/${second.id}`, { method: "PUT", admin: true, body: { caption: "x", instagram: false, facebook: false } })).status, 400);
  await request(`/api/admin/social/posts/${second.id}/move`, { method: "POST", admin: true, body: { direction: "up" } });
  assert.equal(db().socialPosts[0].id, second.id);
  const posted = await request(`/api/admin/social/posts/${first.id}/publish`, { method: "POST", admin: true });
  assert.equal(posted.status, 200);
  for (let i = 0; i < 50 && db().socialPosts.find((post) => post.id === first.id).status !== "posted"; i++) await new Promise((resolve) => setTimeout(resolve, 20));
  assert.equal(db().socialPosts.find((post) => post.id === first.id).status, "posted");
  assert.equal((await request(`/api/admin/social/posts/${first.id}/publish`, { method: "POST", admin: true })).status, 409);
  const pngUpload = await request("/api/admin/social/posts", { method: "POST", admin: true, body: { image: `/uploads/${"a".repeat(32)}.png`, caption: "Hi", instagram: true, facebook: true } });
  assert.equal(pngUpload.status, 400);
  assert.match(pngUpload.data.error, /only takes JPEG/);
  assert.equal((await request(`/api/admin/social/posts/${second.id}`, { method: "DELETE", admin: true })).status, 200);
  assert.ok(!db().socialPosts.some((post) => post.id === second.id));
  const check = await request("/api/admin/social/check", { method: "POST", admin: true });
  assert.deepEqual(check.data.accounts, { instagram: { ok: true, name: "@unitytuners" }, facebook: { ok: true, name: "Unity Performance" } });
});
