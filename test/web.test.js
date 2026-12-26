import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createServer } from "node:http";

process.env.ADMIN_PASSWORD = "correct-horse-battery";
process.env.WHATSAPP_NUMBER = "94770000000";

const { createApp } = await import("../src/web/app.js");
const { validateBrand, validateCreditPack, validateEcu, validatePhoto, validateProduct, validateService, validateTuneOption, validateVehicle, vehicleFormValues } = await import("../src/validation.js");
const { vehicleEntries } = await import("../src/vehicles.js");
const { db } = await import("../src/db.js");

let ipCounter = 0;

// Each call gets its own app (fresh rate limiters) and a unique client IP.
async function startApp(options = {}) {
  const server = createServer(createApp(options));
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  const base = `http://127.0.0.1:${server.address().port}`;
  const ip = `10.0.0.${++ipCounter}`;
  let cookie = "";
  const request = async (path, { method = "GET", body, headers = {}, admin = false } = {}) => {
    const response = await fetch(base + path, {
      method,
      headers: {
        "x-forwarded-for": ip,
        ...(body !== undefined && { "content-type": "application/json" }),
        ...(admin && { "x-requested-with": "unity-admin" }),
        ...(cookie && { cookie }),
        ...headers
      },
      body: body !== undefined ? JSON.stringify(body) : undefined
    });
    const setCookie = response.headers.get("set-cookie");
    if (setCookie) cookie = setCookie.split(";")[0];
    const type = response.headers.get("content-type") ?? "";
    return { status: response.status, headers: response.headers, data: type.includes("json") ? await response.json() : Buffer.from(await response.arrayBuffer()) };
  };
  const login = () => request("/api/admin/login", { method: "POST", admin: true, body: { username: "admin", password: "correct-horse-battery" } });
  return { request, login, close: () => server.close() };
}

const order = (items, extra = {}) => ({ customer: { name: "Sam Perera", phone: "+94 77 123 4567" }, fulfilment: "pickup", items, ...extra });

test("every seed vehicle passes the admin validation", () => {
  const context = { brandIds: db().brands.map((brand) => brand.id), ecuIds: db().ecus.map((ecu) => ecu.id) };
  for (const entry of vehicleEntries()) assert.doesNotThrow(() => validateVehicle(vehicleFormValues(entry), context), entry.id);
});

test("every seed brand, ECU, service, product and photo passes the admin validation", () => {
  for (const [name, validate] of [["brands", validateBrand], ["ecus", validateEcu], ["services", validateService], ["products", validateProduct], ["photos", validatePhoto], ["tuneOptions", validateTuneOption], ["creditPacks", validateCreditPack]]) {
    for (const item of db()[name]) assert.doesNotThrow(() => validate(item), `${name}: ${item.id}`);
  }
});

test("orders can't get past the per-item limit by repeating a product", async (t) => {
  const { request, close } = await startApp();
  t.after(close);
  const repeated = await request("/api/orders", { method: "POST", body: order(Array.from({ length: 3 }, () => ({ id: "stage1-voucher", qty: 20 }))) });
  assert.equal(repeated.status, 400);
  assert.match(repeated.data.error, /up to 20 of each item/);
  const tooManyLines = await request("/api/orders", { method: "POST", body: order(Array.from({ length: 31 }, () => ({ id: "cap", qty: 1 }))) });
  assert.equal(tooManyLines.status, 400);
  assert.equal((await request("/api/orders", { method: "POST", body: order([{ id: "stage1-voucher", qty: 15 }, { id: "stage1-voucher", qty: 5 }]) })).status, 200);
});

test("one address can place five orders an hour; rejected orders don't count", async (t) => {
  const { request, close } = await startApp();
  t.after(close);
  for (let i = 0; i < 3; i++) assert.equal((await request("/api/orders", { method: "POST", body: order([{ id: "missing", qty: 1 }]) })).status, 400);
  for (let i = 0; i < 5; i++) assert.equal((await request("/api/orders", { method: "POST", body: order([{ id: "cap", qty: 1 }]) })).status, 200, `order ${i + 1}`);
  const sixth = await request("/api/orders", { method: "POST", body: order([{ id: "cap", qty: 1 }]) });
  assert.equal(sixth.status, 429);
});

test("orders sent at the same moment can't get past the limit", async (t) => {
  const { request, close } = await startApp();
  t.after(close);
  const results = await Promise.all(Array.from({ length: 12 }, () => request("/api/orders", { method: "POST", body: order([{ id: "cap", qty: 1 }]) })));
  assert.equal(results.filter((result) => result.status === 200).length, 5);
  assert.equal(results.filter((result) => result.status === 429).length, 7);
});

test("graphs are drawn once and requests are limited per address", async (t) => {
  const { request, close } = await startApp();
  t.after(close);
  let started = performance.now();
  assert.equal((await request("/api/vehicles/ford_ranger_32/graph.png?stage=2")).status, 200);
  const first = performance.now() - started;
  started = performance.now();
  const again = await request("/api/vehicles/ford_ranger_32/graph.png?stage=2");
  assert.equal(again.status, 200);
  assert.ok(performance.now() - started < Math.max(40, first / 3), "the second request is served from the cache");
  let limited = 0;
  for (let i = 0; i < 60; i++) if ((await request("/api/vehicles/ford_ranger_32/graph.png?stage=1")).status === 429) limited++;
  assert.ok(limited > 0, "a burst of graph requests is limited");
});

test("the home page's figures come from the database, and it fetches only the cards it shows", async (t) => {
  const { request, close } = await startApp();
  t.after(close);
  const { stats } = (await request("/api/site")).data;
  assert.equal(stats.vehicles, vehicleEntries().length);
  assert.equal(stats.ecus, db().ecus.filter((ecu) => ecu.status !== "not_supported").length);
  assert.ok(stats.stage1Best >= 25 && stats.stage1Best <= 45, `best Stage 1 gain ${stats.stage1Best}%`);
  assert.ok(stats.stage3Best > stats.stage1Best);
  assert.equal((await request("/api/vehicles?limit=6")).data.vehicles.length, 6);
});

test("pages carry link previews, structured data and the site's own address", async (t) => {
  const { request, close } = await startApp();
  t.after(close);
  const home = await request("/");
  const html = home.data.toString();
  const origin = html.match(/<link rel="canonical" href="(http:\/\/127\.0\.0\.1:\d+)\/">/)?.[1];
  assert.ok(origin, "canonical link with the request's address");
  assert.ok(html.includes(`<meta property="og:image" content="${origin}/brand/share.jpg">`));
  assert.ok(!html.includes("%ORIGIN%"));
  const data = JSON.parse(html.match(/<script type="application\/ld\+json">(.*?)<\/script>/)[1]);
  assert.equal(data["@type"], "AutoRepair");
  assert.ok(data.sameAs.includes("https://www.instagram.com/unitytuners/"));
  assert.equal((await request("/", { headers: { "if-none-match": home.headers.get("etag") } })).status, 304);
  assert.match((await request("/shop")).data.toString(), /<meta property="og:url" content="http:\/\/127\.0\.0\.1:\d+\/shop">/);

  const robots = (await request("/robots.txt")).data.toString();
  assert.match(robots, /Disallow: \/admin/);
  assert.match(robots, new RegExp(`Sitemap: ${origin}/sitemap.xml`));
  assert.match((await request("/sitemap.xml")).data.toString(), new RegExp(`<loc>${origin}/shop</loc>`));
  assert.equal((await request("/brand/share.jpg")).headers.get("cache-control"), "public, max-age=86400");
});

test("local search: city pages, questions, areas served and the founder", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  const jsonLd = (html) => [...html.matchAll(/<script type="application\/ld\+json">(.*?)<\/script>/g)].map((match) => JSON.parse(match[1]));

  const home = (await request("/")).data.toString();
  assert.match(home, /<title>Unity Performance: Car Tuning &amp; ECU Remapping, Ranchi<\/title>/);
  assert.match(home, /<meta name="description" content="[^"]*Ranchi, Jharkhand[^"]*ethanol/);
  for (const path of ["/car-tuning-ranchi", "/car-tuning-kolkata", "/car-tuning-shillong"]) assert.match(home, new RegExp(`href="${path}"`), `home links to ${path}`);
  const [business, faq] = jsonLd(home);
  assert.equal(business["@type"], "AutoRepair");
  assert.deepEqual(business.areaServed.filter((area) => area["@type"] === "City").map((area) => area.name), ["Ranchi", "Kolkata", "Shillong"]);
  assert.deepEqual(business.address, { "@type": "PostalAddress", streetAddress: "L-12, Argora Housing Colony", addressLocality: "Ranchi", addressRegion: "Jharkhand", postalCode: "834002", addressCountry: "IN" });
  assert.equal(business.founder, undefined, "no founder until the owner's name is set");
  assert.equal(faq["@type"], "FAQPage");
  // Every question sent to search engines is on the page too.
  for (const { name } of faq.mainEntity) assert.ok(home.includes(`<summary>${name.replace(/&/g, "&amp;").replace(/'/g, "&#39;")}</summary>`), name);
  assert.doesNotMatch(home, /<!--(faq|founder)-->/);

  for (const [path, city] of [["/car-tuning-ranchi", "Ranchi"], ["/car-tuning-kolkata", "Kolkata"], ["/car-tuning-shillong", "Shillong"]]) {
    const page = await request(path);
    assert.equal(page.status, 200, path);
    const html = page.data.toString();
    assert.match(html, new RegExp(`<link rel="canonical" href="http://127\\.0\\.0\\.1:\\d+${path}">`), path);
    assert.match(html, new RegExp(`<h1[^>]*>Car tuning &amp; ECU remapping (in|for) ${city}\\.</h1>`), path);
    const types = jsonLd(html).map((block) => block["@type"]);
    assert.deepEqual(types, ["AutoRepair", "Service", "BreadcrumbList", "FAQPage"], path);
    assert.match(html, /<details class="faq-item/, path);
    assert.match((await request("/sitemap.xml")).data.toString(), new RegExp(`${path}</loc>`), path);
  }
  // The workshop is in Ranchi; the other city pages say so rather than suggest a branch there.
  for (const path of ["/car-tuning-kolkata", "/car-tuning-shillong"]) assert.match((await request(path)).data.toString(), /Our workshop is in Ranchi, Jharkhand\./, path);
  // Claims the site can't back up stay out of every page.
  for (const path of ["/", "/franchise", "/api/franchise", "/offers", "/refer", "/mechanics", "/car-tuning-ranchi", "/car-tuning-kolkata", "/car-tuning-shillong"]) {
    const text = (await request(path)).data.toString();
    assert.doesNotMatch(text, /best (car )?tun(ing|er)s? in India|India's best|No\. ?1|number one|cheapest|guaranteed/i, path);
    assert.doesNotMatch(text, /(DPF|EGR|AdBlue|cat(alyst)?) (delete|removal|off)\b/i, path);
  }

  // The owner's name, once set in the admin panel, appears in the About section and as the founder.
  await login();
  const { data } = await request("/api/admin/settings");
  assert.equal(data.settings.ownerName, "");
  const saved = await request("/api/admin/settings", { method: "PUT", admin: true, body: { ...data.settings, ownerName: "A <Test> Owner", ownerTitle: "Founder & lead tuner" } });
  assert.equal(saved.status, 200);
  const named = (await request("/")).data.toString();
  assert.match(named, /<span class="founder-name">A &lt;Test&gt; Owner<\/span> <span class="founder-title">Founder &amp; lead tuner<\/span>/);
  assert.deepEqual(jsonLd(named)[0].founder, { "@type": "Person", name: "A <Test> Owner", jobTitle: "Founder & lead tuner" });
  assert.doesNotMatch(named, /<script type="application\/ld\+json">[^<]*<Test>/, "the name can't break out of the structured data");
  await request("/api/admin/settings", { method: "PUT", admin: true, body: { ...data.settings } });
});

test("franchise: packages, applications, the admin list and the closed switch", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  const page = await request("/franchise");
  assert.equal(page.status, 200);
  const html = page.data.toString();
  assert.match(html, /<link rel="canonical" href="http:\/\/127\.0\.0\.1:\d+\/franchise">/);
  assert.match(html, /<title>Car Tuning Franchise in India/);
  assert.match((await request("/sitemap.xml")).data.toString(), /\/franchise<\/loc>/);
  for (const path of ["/", "/tools", "/shop", "/files", "/car-tuning-ranchi"]) assert.match((await request(path)).data.toString(), /href="\/franchise"/, `${path} links to the franchise page`);

  const { data: offer } = await request("/api/franchise");
  assert.equal(offer.open, true);
  assert.deepEqual(offer.packages.map((entry) => [entry.name, entry.price]), [["Standard", 999000], ["Premium", 1599000]]);
  assert.ok(offer.packages[1].items.includes("2 tuning tools"));
  assert.ok(offer.terms.some((term) => /₹50,000/.test(term)));

  const bad = await request("/api/franchise", { method: "POST", body: { name: "A", phone: "x", city: "" } });
  assert.equal(bad.status, 400);
  assert.equal((await request("/api/franchise", { method: "POST", body: { name: "Ravi", phone: "+91 90000 00000", city: "Jamshedpur", packageId: "gold" } })).status, 400, "unknown package");
  const sent = await request("/api/franchise", { method: "POST", body: { name: "Ravi Kumar", phone: "+91 90000 00000", city: "Jamshedpur, Jharkhand", packageId: "premium", background: "workshop", message: "Two-bay workshop." } });
  assert.equal(sent.status, 200);
  const text = decodeURIComponent(new URL(sent.data.whatsappUrl).searchParams.get("text"));
  assert.match(text, /Package: Premium \(₹15\.99 lakh\)/);
  assert.match(text, /City: Jamshedpur, Jharkhand/);
  assert.match(text, /Today: I run a car workshop or garage/);
  const lead = db().franchiseLeads.find((entry) => entry.id === sent.data.id);
  assert.deepEqual(lead.package, { id: "premium", name: "Premium", price: 1599000 });
  assert.equal(lead.status, "new");

  assert.equal((await request("/api/admin/franchise")).status, 401);
  await login();
  const listed = await request("/api/admin/franchise");
  assert.ok(listed.data.items.some((entry) => entry.id === lead.id));
  assert.ok((await request("/api/admin/dashboard")).data.newFranchiseLeads >= 1);
  const moved = await request(`/api/admin/franchise/${lead.id}`, { method: "PATCH", admin: true, body: { status: "meeting", notes: "Visit on Monday" } });
  assert.equal(moved.data.item.status, "meeting");
  assert.equal((await request(`/api/admin/franchise/${lead.id}`, { method: "PATCH", admin: true, body: { status: "maybe" } })).status, 400);

  // Packages are edited like any other list; a price change doesn't rewrite past applications.
  const premium = (await request("/api/admin/franchisePackages")).data.items.find((entry) => entry.id === "premium");
  const edited = await request("/api/admin/franchisePackages/premium", { method: "PUT", admin: true, body: { ...premium, price: 1699000, items: "2 tuning tools\n4 shop banners" } });
  assert.equal(edited.status, 200);
  assert.deepEqual(db().franchisePackages.find((entry) => entry.id === "premium").items, ["2 tuning tools", "4 shop banners"]);
  assert.equal(db().franchiseLeads.find((entry) => entry.id === lead.id).package.price, 1599000);
  await request("/api/admin/franchisePackages/premium", { method: "PUT", admin: true, body: premium });

  // A backup keeps the applications and packages.
  const backup = (await request("/api/admin/export")).data;
  assert.ok(backup.franchiseLeads.some((entry) => entry.id === lead.id));
  assert.equal((await request("/api/admin/import", { method: "POST", admin: true, body: backup })).status, 200);
  assert.equal((await request("/api/admin/import", { method: "POST", admin: true, body: { ...backup, franchiseLeads: [{ id: "x1", status: "nope" }] } })).status, 400);
  await request(`/api/admin/franchise/${lead.id}`, { method: "DELETE", admin: true });
  assert.ok(!db().franchiseLeads.some((entry) => entry.id === lead.id));

  // Closed: the page says so and applications are refused.
  const { data } = await request("/api/admin/settings");
  await request("/api/admin/settings", { method: "PUT", admin: true, body: { ...data.settings, franchiseOpen: false } });
  assert.equal((await request("/api/franchise")).data.open, false);
  assert.equal((await request("/api/franchise", { method: "POST", body: { name: "Ravi Kumar", phone: "+91 90000 00000", city: "Ranchi" } })).status, 400);
  await request("/api/admin/settings", { method: "PUT", admin: true, body: { ...data.settings, franchiseOpen: true } });
});

test("refer & earn: codes, bookings with a code, earnings and payouts", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  assert.equal((await request("/refer")).status, 200);
  const program = (await request("/api/refer")).data;
  assert.deepEqual([program.open, program.reward, program.discount], [true, 500, 500]);

  assert.equal((await request("/api/refer", { method: "POST", body: { name: "Ravi", phone: "12", city: "Ranchi" } })).status, 400);
  assert.equal((await request("/api/refer", { method: "POST", body: { name: "Ravi", phone: "+91 98765 43210", city: "Ranchi", upiId: "not a upi" } })).status, 400);
  const signed = await request("/api/refer", { method: "POST", body: { name: "Ravi Kumar", phone: "+91 98765 43210", city: "Ranchi", upiId: "ravi@okaxis" } });
  assert.equal(signed.status, 200);
  const { code } = signed.data;
  assert.match(code, /^RAVIKU\d{3}$/);
  // Signing up again with the same number (written differently) gives the same code.
  const again = await request("/api/refer", { method: "POST", body: { name: "Ravi K", phone: "9876543210", city: "Ranchi" } });
  assert.deepEqual(again.data, { code, existing: true });
  assert.deepEqual((await request(`/api/refer/check?code=${code.toLowerCase()}`)).data, { valid: true, code, discount: 500 });
  assert.deepEqual((await request("/api/refer/check?code=NOPE123")).data, { valid: false });

  // A booking with the code records a referral; a wrong code or the owner's own code is refused.
  const enquiry = (body) => request("/api/enquiries", { method: "POST", body: { name: "Asha Singh", phone: "+91 90000 11111", message: "Polo GT", ...body } });
  assert.equal((await enquiry({ referralCode: "NOPE123" })).status, 400);
  assert.match((await enquiry({ referralCode: code, phone: "098765 43210" })).data.error, /own referral code/);
  const booked = await enquiry({ referralCode: ` ${code.toLowerCase()} ` });
  assert.equal(booked.status, 200);
  assert.match(decodeURIComponent(new URL(booked.data.whatsappUrl).searchParams.get("text")), new RegExp(`Referral code: ${code}`));
  const referral = db().referrals.find((entry) => entry.enquiryId === booked.data.id);
  assert.deepEqual([referral.code, referral.status, referral.reward, referral.discount, referral.customer.name], [code, "pending", 500, 500, "Asha Singh"]);
  assert.equal((await enquiry({})).status, 200, "the code is optional");

  // Earnings need the code and the number it was made with.
  assert.equal((await request("/api/refer/status", { method: "POST", body: { code, phone: "9999999999" } })).status, 400);
  const status = (await request("/api/refer/status", { method: "POST", body: { code, phone: "98765-43210" } })).data;
  assert.deepEqual([status.referred, status.pending, status.owed, status.paid], [1, 1, 0, 0]);

  // The owner confirms the tune (reward owed), then pays.
  await login();
  assert.ok((await request("/api/admin/dashboard")).data.newReferrals >= 1);
  const confirmed = await request(`/api/admin/referrals/${referral.id}`, { method: "PATCH", admin: true, body: { status: "confirmed", reward: "750" } });
  assert.equal(confirmed.data.item.reward, 750);
  const referrer = (await request("/api/admin/referrers")).data.items.find((entry) => entry.code === code);
  assert.deepEqual([referrer.owed, referrer.paid, referrer.upiId], [750, 0, "ravi@okaxis"]);
  const paid = await request(`/api/admin/referrers/${referrer.id}/paid`, { method: "POST", admin: true, body: {} });
  assert.deepEqual([paid.data.paid, paid.data.item.owed, paid.data.item.paid], [1, 0, 750]);
  const after = (await request("/api/refer/status", { method: "POST", body: { code, phone: "+919876543210" } })).data;
  assert.deepEqual([after.owed, after.paid], [0, 750]);

  // A paused code can't be used for new bookings.
  await request(`/api/admin/referrers/${referrer.id}`, { method: "PATCH", admin: true, body: { status: "paused" } });
  assert.equal((await enquiry({ referralCode: code })).status, 400);
  assert.equal((await request(`/api/admin/referrers/${referrer.id}`, { method: "PATCH", admin: true, body: { status: "gone" } })).status, 400);
});

test("mechanic network: sign-up, approval, and a public list without phone numbers", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  assert.equal((await request("/mechanics")).status, 200);
  const empty = (await request("/api/mechanics")).data;
  assert.ok(empty.skills.electrical && empty.availability.part);
  const sign = (body) => request("/api/mechanics", { method: "POST", body: { name: "Sunil Kumar Mahto", phone: "+91 91234 56789", city: "Ranchi", area: "Harmu", skills: ["service", "electrical"], rate: "600", experience: "8", availability: "part", ...body } });
  assert.equal((await sign({ skills: [] })).status, 400, "needs a kind of work");
  assert.equal((await sign({ skills: ["rocket", "constructor"] })).status, 400);
  assert.equal((await sign({ rate: "" })).status, 400, "needs a price");
  const joined = await sign({});
  assert.equal(joined.status, 200);
  assert.equal((await sign({ name: "Someone Else" })).status, 400, "one sign-up per number");
  assert.equal((await request("/api/mechanics")).data.mechanics.length, 0, "not listed until approved");

  await login();
  assert.ok((await request("/api/admin/dashboard")).data.newMechanics >= 1);
  const listed = await request(`/api/admin/mechanics/${joined.data.id}`, { method: "PATCH", admin: true, body: { status: "approved", rate: "650" } });
  assert.equal(listed.status, 200);
  const shown = (await request("/api/mechanics")).data.mechanics;
  assert.equal(shown.length, 1);
  assert.deepEqual(shown[0], { id: joined.data.id, name: "Sunil M.", city: "Ranchi", area: "Harmu", skills: ["service", "electrical"], rate: 650, experience: 8, availability: "part" });
  assert.doesNotMatch(JSON.stringify(shown), /91234|56789/);
  await request(`/api/admin/mechanics/${joined.data.id}`, { method: "DELETE", admin: true });
  assert.equal((await request("/api/mechanics")).data.mechanics.length, 0);
});

test("offers and the new shop parts", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  const page = await request("/offers");
  assert.equal(page.status, 200);
  assert.match(page.data.toString(), /<link rel="canonical" href="http:\/\/127\.0\.0\.1:\d+\/offers">/);
  const { offers } = (await request("/api/site")).data;
  assert.deepEqual(offers.map((offer) => offer.id), ["service-bogo", "road-trip-check", "coffee-with-wash", "oil-change"]);
  const home = (await request("/")).data.toString();
  for (const path of ["/offers", "/refer", "/mechanics", "/franchise"]) assert.match(home, new RegExp(`href="${path}`), `home links to ${path}`);
  const sitemap = (await request("/sitemap.xml")).data.toString();
  for (const path of ["/offers", "/refer", "/mechanics"]) assert.match(sitemap, new RegExp(`${path}</loc>`));

  await login();
  const added = await request("/api/admin/offers", { method: "POST", admin: true, body: { title: "Free AC check", badge: "", price: "0", description: "With any service.", terms: "", active: true } });
  assert.equal(added.status, 200);
  assert.equal((await request("/api/admin/offers", { method: "POST", admin: true, body: { title: "Odd", price: "500", compareAtPrice: "400", active: true } })).status, 400, "the usual price must be higher");
  assert.ok((await request("/api/site")).data.offers.some((offer) => offer.title === "Free AC check" && offer.price === 0));

  const products = (await request("/api/products")).data.products;
  for (const id of ["oil-10w30-mineral", "oil-5w40-premium", "obd2-scanner", "battery-charger", "floor-mats"]) assert.ok(products.some((product) => product.id === id), id);
  const oils = products.filter((product) => product.category === "Engine oil").map((product) => product.price);
  assert.deepEqual(oils, [...oils].sort((a, b) => a - b), "oils run from budget to premium");
});

test("staff logins: roles decide what each person can do, and everything is logged", async (t) => {
  const owner = await startApp();
  t.after(owner.close);
  await owner.login();
  const weak = await owner.request("/api/admin/staff", { method: "POST", admin: true, body: { name: "Rahul", username: "rahul", role: "staff", password: "short" } });
  assert.equal(weak.status, 400);
  assert.equal((await owner.request("/api/admin/staff", { method: "POST", admin: true, body: { name: "Fake", username: "admin", role: "manager", password: "long-enough-pass" } })).status, 400, "the owner's username is reserved");
  const staff = (await owner.request("/api/admin/staff", { method: "POST", admin: true, body: { name: "Rahul", username: "Rahul", role: "staff", password: "staff-password-1" } })).data.item;
  const manager = (await owner.request("/api/admin/staff", { method: "POST", admin: true, body: { name: "Prakash", username: "prakash", role: "manager", password: "manager-password-1" } })).data.item;
  assert.equal(staff.username, "rahul");
  assert.equal(staff.password, undefined, "password hashes never leave the server");
  assert.equal((await owner.request("/api/admin/staff", { method: "POST", admin: true, body: { name: "Rahul 2", username: "rahul", role: "staff", password: "staff-password-1" } })).status, 400, "usernames are unique");

  const signIn = async (username, password) => {
    const app = await startApp();
    t.after(app.close);
    const result = await app.request("/api/admin/login", { method: "POST", admin: true, body: { username, password } });
    return { ...app, status: result.status };
  };
  assert.equal((await signIn("rahul", "wrong-password-x")).status, 401);
  const asStaff = await signIn("rahul", "staff-password-1");
  assert.equal(asStaff.status, 200);
  const me = (await asStaff.request("/api/admin/me")).data.user;
  assert.deepEqual([me.name, me.role], ["Rahul", "staff"]);

  // Staff: read, and update orders and enquiries; no deleting, settings, staff or backups.
  const enquiry = (await asStaff.request("/api/enquiries", { method: "POST", body: { name: "Kiran", phone: "+91 90000 22222" } })).data;
  assert.equal((await asStaff.request("/api/admin/enquiries")).status, 200);
  assert.equal((await asStaff.request(`/api/admin/enquiries/${enquiry.id}`, { method: "PATCH", admin: true, body: { status: "contacted" } })).status, 200);
  assert.equal((await asStaff.request(`/api/admin/enquiries/${enquiry.id}`, { method: "DELETE", admin: true })).status, 403);
  assert.equal((await asStaff.request("/api/admin/products/cap", { method: "PUT", admin: true, body: {} })).status, 403);
  const { data: current } = await owner.request("/api/admin/settings");
  assert.equal((await asStaff.request("/api/admin/settings", { method: "PUT", admin: true, body: current.settings })).status, 403);
  for (const path of ["/api/admin/staff", "/api/admin/export", "/api/admin/backups"]) assert.equal((await asStaff.request(path)).status, 403, path);
  assert.equal((await asStaff.request("/api/admin/activity")).status, 403);

  // Manager: deletes and the catalogue, but not settings, staff or backups.
  const asManager = await signIn("prakash", "manager-password-1");
  const removed = await asManager.request(`/api/admin/enquiries/${enquiry.id}`, { method: "DELETE", admin: true });
  assert.equal(removed.status, 200);
  assert.ok(removed.data.trashId);
  assert.equal((await asManager.request("/api/admin/settings", { method: "PUT", admin: true, body: current.settings })).status, 403);
  assert.equal((await asManager.request("/api/admin/staff")).status, 403);

  // The activity log shows who did what.
  const log = (await asManager.request("/api/admin/activity")).data.items;
  assert.ok(log.some((entry) => entry.user === "Rahul" && /enquiry Kiran: status “contacted”/.test(entry.action)), "staff change logged");
  assert.ok(log.some((entry) => entry.user === "Prakash" && /Deleted enquiry Kiran/.test(entry.action)));
  assert.ok(log.some((entry) => entry.user === "Rahul" && entry.action === "Signed in"));
  assert.ok(log.some((entry) => /Failed sign-in as “rahul”/.test(entry.action)));

  // Staff change their own password; turning an account off signs it out at once.
  assert.equal((await asStaff.request("/api/admin/me/password", { method: "POST", admin: true, body: { current: "nope-nope-nope", next: "another-password-2" } })).status, 400);
  assert.equal((await asStaff.request("/api/admin/me/password", { method: "POST", admin: true, body: { current: "staff-password-1", next: "another-password-2" } })).status, 200);
  assert.equal((await signIn("rahul", "another-password-2")).status, 200);
  await owner.request(`/api/admin/staff/${staff.id}`, { method: "PATCH", admin: true, body: { active: false } });
  assert.equal((await asStaff.request("/api/admin/enquiries")).status, 401);
  assert.equal((await signIn("rahul", "another-password-2")).status, 401);
  // A new password from the owner also signs a manager out everywhere.
  await owner.request(`/api/admin/staff/${manager.id}`, { method: "PATCH", admin: true, body: { password: "reset-by-owner-9" } });
  assert.equal((await asManager.request("/api/admin/enquiries")).status, 401);
  await owner.request(`/api/admin/staff/${staff.id}`, { method: "DELETE", admin: true });
  await owner.request(`/api/admin/staff/${manager.id}`, { method: "DELETE", admin: true });
  assert.equal(db().staff.length, 0);
});

test("recycle bin: deletes can be undone, with linked records, for 30 days", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  await login();
  const ordersBefore = db().orders.map((order) => order.id);
  const placed = (await request("/api/orders", { method: "POST", body: order([{ id: "cap", qty: 1 }]) })).data.order;
  const orderId = db().orders.find((order) => order.number === placed.number).id;
  const deleted = await request(`/api/admin/orders/${orderId}`, { method: "DELETE", admin: true });
  assert.ok(!db().orders.some((order) => order.id === orderId));
  const bin = (await request("/api/admin/trash")).data.items;
  assert.equal(bin[0].id, deleted.data.trashId);
  assert.equal(bin[0].label, placed.number);
  assert.equal((await request(`/api/admin/trash/${deleted.data.trashId}/restore`, { method: "POST", admin: true })).status, 200);
  assert.deepEqual(db().orders.map((order) => order.id), [orderId, ...ordersBefore], "back in the same place");

  // A customer goes with their credit history and payments, and comes back with them.
  const files = await import("../src/file-service.js");
  const customer = await files.createCustomer({ name: "Bin Tester", email: "bin@example.com", phone: "+91 90000 33333", password: "customer-pass-1" });
  files.adjustCredits(customer.id, 2, "Paid cash");
  files.createPurchase(customer.id, "single", "upi");
  const gone = await request(`/api/admin/customers/${customer.id}`, { method: "DELETE", admin: true });
  assert.equal(gone.status, 200);
  assert.ok(!db().customers.some((entry) => entry.id === customer.id));
  assert.ok(!db().creditLedger.some((entry) => entry.customerId === customer.id));
  assert.ok(!db().creditPurchases.some((entry) => entry.customerId === customer.id));
  assert.equal((await request("/api/admin/trash")).data.items.find((entry) => entry.id === gone.data.trashId).count, 3);
  // A backup made meanwhile still restores (no records point at the missing customer).
  const backup = (await request("/api/admin/export")).data;
  assert.equal((await request("/api/admin/import", { method: "POST", admin: true, body: backup })).status, 200);
  // The bin isn't part of a restored backup, so delete again and restore from the bin.
  const again = await request(`/api/admin/customers/${customer.id}`, { method: "DELETE", admin: true });
  assert.equal(again.status, 404, "the restored backup doesn't have the customer either");

  // An ECU comes off its vehicles when deleted, and goes back on when restored.
  const ecu = db().ecus.find((entry) => db().vehicles.some((vehicle) => vehicle.ecus.includes(entry.id)));
  const users = db().vehicles.filter((vehicle) => vehicle.ecus.includes(ecu.id)).map((vehicle) => vehicle.id);
  const ecuGone = await request(`/api/admin/ecus/${ecu.id}`, { method: "DELETE", admin: true });
  assert.ok(!db().vehicles.some((vehicle) => vehicle.ecus.includes(ecu.id)));
  await request(`/api/admin/trash/${ecuGone.data.trashId}/restore`, { method: "POST", admin: true });
  assert.deepEqual(db().vehicles.filter((vehicle) => vehicle.ecus.includes(ecu.id)).map((vehicle) => vehicle.id), users);

  // A brand still in use can't be deleted.
  const brand = db().vehicles[0].brand;
  assert.match((await request(`/api/admin/brands/${brand}`, { method: "DELETE", admin: true })).data.error, /used by/);

  // Deleting for good, and emptying.
  const offer = await request("/api/admin/offers/coffee-with-wash", { method: "DELETE", admin: true });
  assert.equal((await request(`/api/admin/trash/${offer.data.trashId}`, { method: "DELETE", admin: true })).status, 200);
  assert.equal((await request(`/api/admin/trash/${offer.data.trashId}/restore`, { method: "POST", admin: true })).status, 400);
  await request("/api/admin/offers/road-trip-check", { method: "DELETE", admin: true });
  assert.ok((await request("/api/admin/trash", { method: "DELETE", admin: true })).data.count >= 1);
  assert.equal((await request("/api/admin/trash")).data.items.length, 0);

  // Entries older than 30 days are dropped.
  const { expireTrash } = await import("../src/trash.js");
  const old = { trash: [{ id: "a", deletedAt: new Date(Date.now() - 31 * 86_400_000).toISOString(), records: {} }, { id: "b", deletedAt: new Date().toISOString(), records: {} }] };
  assert.equal(expireTrash(old), 1);
  assert.deepEqual(old.trash.map((entry) => entry.id), ["b"]);
});

test("bulk actions: all or nothing, within each role", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  await login();
  const ids = [];
  for (const name of ["Bulk One", "Bulk Two", "Bulk Three"]) ids.push((await request("/api/enquiries", { method: "POST", body: { name, phone: "+91 90000 44444" } })).data.id);
  const bulk = (body) => request("/api/admin/bulk", { method: "POST", admin: true, body });
  assert.equal((await bulk({ section: "enquiries", ids, action: "status", status: "booked" })).data.count, 3);
  assert.ok(ids.every((id) => db().enquiries.find((entry) => entry.id === id).status === "booked"));
  assert.equal((await bulk({ section: "enquiries", ids: [...ids, "missing"], action: "status", status: "closed" })).status, 400);
  assert.ok(ids.every((id) => db().enquiries.find((entry) => entry.id === id).status === "booked"), "nothing changed when one row was missing");
  assert.equal((await bulk({ section: "enquiries", ids, action: "status", status: "nonsense" })).status, 400);
  assert.equal((await bulk({ section: "enquiries", ids: ids.slice(0, 2), action: "delete" })).data.count, 2);
  assert.equal(db().enquiries.filter((entry) => ids.includes(entry.id)).length, 1);

  assert.equal((await bulk({ section: "products", ids: ["cap", "hoodie"], action: "show" })).status, 200);
  assert.ok(["cap", "hoodie"].every((id) => db().products.find((entry) => entry.id === id).active));
  await bulk({ section: "products", ids: ["cap"], action: "hide" });
  assert.equal(db().products.find((entry) => entry.id === "cap").active, false);
  assert.equal((await bulk({ section: "ecus", ids: [db().ecus[0].id], action: "show" })).status, 400, "ECUs have no show / hide");
  assert.equal((await bulk({ section: "settings", ids: ["x"], action: "delete" })).status, 400);

  // Cancelling orders in bulk returns their items to stock.
  const stock = () => db().products.find((entry) => entry.id === "panel-air-filter").stock;
  await bulk({ section: "products", ids: ["panel-air-filter"], action: "show" });
  const before = stock();
  const placed = (await request("/api/orders", { method: "POST", body: order([{ id: "panel-air-filter", qty: 2 }]) })).data.order;
  assert.equal(stock(), before - 2);
  const orderId = db().orders.find((entry) => entry.number === placed.number).id;
  await bulk({ section: "orders", ids: [orderId], action: "status", status: "cancelled" });
  assert.equal(stock(), before);
  await bulk({ section: "products", ids: ["cap"], action: "show" });
});

test("server backups, search, the dashboard to-do list and maintenance mode", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  assert.equal((await request("/")).status, 200);
  await login();

  const made = await request("/api/admin/backups", { method: "POST", admin: true });
  assert.match(made.data.name, /^unity-backup-\d{4}-\d{2}-\d{2}-\d{4}-manual\.json$/);
  assert.ok((await request("/api/admin/backups")).data.items.some((backup) => backup.name === made.data.name));
  const download = await request(`/api/admin/backups/${made.data.name}`);
  assert.equal(download.status, 200);
  assert.ok(download.data.settings, "the backup file itself");
  assert.equal((await request("/api/admin/backups/..%2F..%2Fdb.json")).status, 404);
  const restored = await request(`/api/admin/backups/${made.data.name}/restore`, { method: "POST", admin: true });
  assert.equal(restored.status, 200);
  assert.match(restored.data.saved, /-restore\.json$/, "the data before a restore is saved first");

  const orderNumber = db().orders[0]?.number ?? (await request("/api/orders", { method: "POST", body: order([{ id: "oil-filter", qty: 1 }]) })).data.order.number;
  const found = (await request(`/api/admin/search?q=${encodeURIComponent(orderNumber)}`)).data.results;
  assert.ok(found.some((result) => result.section === "orders" && result.title === `Order ${orderNumber}`));
  assert.ok((await request("/api/admin/search?q=battery%20charger")).data.results.some((result) => result.section === "products" && result.id === "battery-charger"));
  assert.deepEqual((await request("/api/admin/search?q=a")).data.results, [], "two letters at least");

  const { todo } = (await request("/api/admin/dashboard")).data;
  assert.ok(Array.isArray(todo) && todo.every((entry) => entry.count > 0 && entry.section && entry.label));

  // Maintenance mode: visitors get a notice; signed-in admins and the admin panel still work.
  const { data } = await request("/api/admin/settings");
  await request("/api/admin/settings", { method: "PUT", admin: true, body: { ...data.settings, maintenanceMode: true, maintenanceMessage: "Back at <5pm>." } });
  const visitor = await startApp();
  t.after(visitor.close);
  const notice = await visitor.request("/");
  assert.equal(notice.status, 503);
  assert.match(notice.data.toString(), /Back at &lt;5pm&gt;\./);
  assert.equal((await visitor.request("/shop")).status, 503);
  assert.equal((await visitor.request("/admin")).status, 200);
  assert.equal((await request("/")).status, 200, "the signed-in admin still sees the site");
  await request("/api/admin/settings", { method: "PUT", admin: true, body: { ...data.settings, maintenanceMode: false } });
  assert.equal((await visitor.request("/")).status, 200);
});

test("nothing tells customers the workshop has a dyno", async (t) => {
  const { request, close } = await startApp();
  t.after(close);
  const claim = /on (our|the) dyno|dyno (run|sheet|power run)|confirmed on the dyno|verified on our dyno/i;
  for (const path of ["/", "/files", "/shop", "/franchise", "/offers", "/refer", "/mechanics", "/car-tuning-ranchi", "/car-tuning-kolkata", "/car-tuning-shillong", "/api/site", "/api/products", "/api/franchise"]) assert.doesNotMatch((await request(path)).data.toString(), claim, path);
  for (const file of ["public/index.html", "public/files.html", "src/web/seo.js", "public/js/home.js", "public/js/files.js", "public/js/common.js", "public/admin/admin.js", "src/conversation.js", "src/dyno-chart.js"]) {
    assert.doesNotMatch(readFileSync(new URL(`../${file}`, import.meta.url), "utf8").replace(/dyno-chart|dynoChart|dyno-\w+/g, ""), claim, file);
  }
});

test("public pages and APIs", async (t) => {
  const { request, close } = await startApp();
  t.after(close);

  const home = await request("/");
  assert.equal(home.status, 200);
  assert.match(home.headers.get("content-security-policy"), /script-src 'self'/);
  assert.match(home.data.toString(), /<title>Unity Performance[^<]*<\/title>/);
  assert.equal((await request("/shop")).status, 200);
  assert.equal((await request("/admin")).status, 200);
  assert.equal((await request("/..%2Fpackage.json")).status, 404);
  assert.equal((await request("/uploads/../../package.json")).status, 404);

  const site = await request("/api/site");
  assert.equal(site.data.settings.businessName, "Unity Performance");
  assert.equal(site.data.settings.whatsappNumber, "94770000000");
  assert.ok(site.data.brands.some((brand) => brand.id === "toyota"));
  assert.equal(site.data.vehicleCount, vehicleEntries().length);

  const search = await request("/api/vehicles?q=golf%20gti%202022");
  assert.equal(search.data.vehicles[0].id, "vw_golf8_gti");
  const vehicle = await request("/api/vehicles/vw_golf7_gti");
  assert.deepEqual(vehicle.data.vehicle.gain, { hp: 70, nm: 70, hpPercent: 32, nmPercent: 20 });
  assert.equal(Math.max(...vehicle.data.curves.stages[1].power), 290);
  assert.equal(Math.max(...vehicle.data.curves.stages[3].power), 375);
  assert.deepEqual(vehicle.data.vehicle.stages.map(({ stage, hp }) => [stage, hp]), [[1, 290], [2, 320], [3, 375]]);
  assert.ok(vehicle.data.curves.stock.rpm.every((rpm) => rpm % 100 === 0));
  const graph = await request("/api/vehicles/vw_golf7_gti/graph.png");
  assert.equal(graph.headers.get("content-type"), "image/png");
  assert.equal((await request("/api/vehicles/vw_golf7_gti/graph.png?stage=3")).status, 200);
  assert.equal((await request("/api/vehicles/honda_city_15/graph.png?stage=2")).status, 404, "naturally aspirated cars are Stage 1 only");
  assert.equal((await request("/api/vehicles/nope")).status, 404);
  assert.equal((await request("/api/vehicles/identify?q=nissan+patrol")).status, 404, "AI search is off without an API key");
});

test("orders use server prices, reduce stock and reject bad input", async (t) => {
  const { request, close } = await startApp();
  t.after(close);
  const before = db().products.find((product) => product.id === "uprated-intercooler").stock;

  const placed = await request("/api/orders", { method: "POST", body: order([{ id: "uprated-intercooler", qty: 1, price: 1 }, { id: "stage1-voucher", qty: 2 }]) });
  assert.equal(placed.status, 200);
  assert.equal(placed.data.order.total, 890 + 700);
  assert.match(placed.data.order.number, /^UP-\d+$/);
  assert.ok(placed.data.whatsappUrl.startsWith("https://wa.me/94770000000?text="));
  assert.match(decodeURIComponent(placed.data.whatsappUrl), /1 × Uprated Intercooler/);
  assert.equal(db().products.find((product) => product.id === "uprated-intercooler").stock, before - 1);

  const tooMany = await request("/api/orders", { method: "POST", body: order([{ id: "uprated-intercooler", qty: 5 }]) });
  assert.equal(tooMany.status, 400);
  assert.match(tooMany.data.error, /Only 1 left/);
  assert.equal((await request("/api/orders", { method: "POST", body: order([{ id: "cap", qty: 1 }], { customer: { name: "Sam", phone: "abc" } }) })).status, 400);
  assert.equal((await request("/api/orders", { method: "POST", body: order([{ id: "cap", qty: 1 }], { fulfilment: "delivery" }) })).data.error, "A delivery address is required.");
  assert.equal((await request("/api/orders", { method: "POST", body: order([{ id: "missing", qty: 1 }]) })).status, 400);
  assert.equal((await request("/api/orders", { method: "POST", body: order([]) })).status, 400);

  const crossSite = await request("/api/orders", { method: "POST", body: order([{ id: "cap", qty: 1 }]), headers: { origin: "https://evil.example" } });
  assert.equal(crossSite.status, 403);
  const form = await request("/api/orders", { method: "POST", headers: { "content-type": "application/x-www-form-urlencoded" }, body: "x" });
  assert.equal(form.status, 415);
});

test("website enquiries are stored with a vehicle snapshot", async (t) => {
  const { request, close } = await startApp();
  t.after(close);
  const result = await request("/api/enquiries", { method: "POST", body: { name: "Kasun", phone: "0771234567", vehicleId: "toyota_hilux_28b", ecu: "denso", location: "Galle" } });
  assert.equal(result.status, 200);
  assert.match(decodeURIComponent(result.data.whatsappUrl), /Stage 1 estimate: 235 hp \/ 580 Nm/);
  const stored = db().enquiries.find((enquiry) => enquiry.id === result.data.id);
  assert.equal(stored.source, "website");
  assert.deepEqual(stored.vehicle.stage1, { hp: 235, nm: 580 });
  assert.equal((await request("/api/enquiries", { method: "POST", body: { name: "K", phone: "0771234567" } })).status, 400);

  const stage2 = await request("/api/enquiries", { method: "POST", body: { name: "Kasun", phone: "0771234567", vehicleId: "vw_golf7_gti", stage: 2 } });
  assert.match(decodeURIComponent(stage2.data.whatsappUrl), /Stage 2 estimate: 320 hp \/ 450 Nm/);
  const saved = db().enquiries.find((enquiry) => enquiry.id === stage2.data.id).vehicle;
  assert.deepEqual([saved.stage, saved.target], [2, { hp: 320, nm: 450 }]);
  const unavailable = await request("/api/enquiries", { method: "POST", body: { name: "Kasun", phone: "0771234567", vehicleId: "honda_city_15", stage: 3 } });
  assert.match(unavailable.data.error, /Stage 3 isn't available/);
});

test("admin can add Stage 2 and 3 figures, which are validated", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  await login();
  const base = { brand: "toyota", model: "Test", generation: "X1", engine: "2.0T", fuel: "petrol", aspiration: "turbo", yearFrom: 2020, stockHp: 200, stockNm: 300, stage1Hp: 240, stage1Nm: 360 };
  const error = async (extra) => (await request("/api/admin/vehicles", { method: "POST", admin: true, body: { ...base, ...extra } })).data.error;
  assert.match(await error({ stage2Hp: 230, stage2Nm: 400 }), /at least 2% above Stage 1/);
  assert.match(await error({ stage2Hp: 270 }), /Enter both Stage 2 power and torque/);
  assert.match(await error({ stage3Hp: 300, stage3Nm: 420 }), /Add Stage 2 figures before Stage 3/);
  const added = await request("/api/admin/vehicles", { method: "POST", admin: true, body: { ...base, stage2Hp: 270, stage2Nm: 390, stage3Hp: 320, stage3Nm: 430 } });
  assert.equal(added.status, 200);
  assert.equal(added.data.item.stage3Hp, 320);
  assert.equal((await request(`/api/vehicles/${added.data.item.id}/graph.png?stage=3`)).status, 200);
  assert.deepEqual((await request(`/api/vehicles/${added.data.item.id}`)).data.vehicle.stages.map(({ stage }) => stage), [1, 2, 3]);
});

test("admin connects and tests Telegram alert chats", async (t) => {
  const offline = await startApp();
  t.after(offline.close);
  await offline.login();
  assert.equal((await offline.request("/api/admin/alerts")).data.botRunning, false);
  assert.match((await offline.request("/api/admin/alerts/link", { method: "POST", admin: true, body: {} })).data.error, /TELEGRAM_BOT_TOKEN/);

  const delivered = [];
  const { request, login, close } = await startApp({ botUsername: () => "UnityPerformanceBot", sendAlert: async (chatId, text) => delivered.push({ chatId, text }) });
  t.after(close);
  await login();
  const link = await request("/api/admin/alerts/link", { method: "POST", admin: true, body: {} });
  assert.match(link.data.url, /^https:\/\/t\.me\/UnityPerformanceBot\?start=alerts_[A-Z2-9]{8}$/);
  assert.match((await request("/api/admin/alerts/test", { method: "POST", admin: true })).data.error, /Link a Telegram chat first/, "a POST with no body works");
  const { linkChat } = await import("../src/alerts.js");
  assert.equal(linkChat("555", { first_name: "Owner" }, link.data.code), true);
  assert.equal((await request("/api/admin/alerts")).data.chats[0].chatId, "555");
  assert.equal((await request("/api/admin/alerts/test", { method: "POST", admin: true, body: {} })).data.sent, 1);
  assert.match(delivered[0].text, /Test alert/);
  assert.equal((await request("/api/admin/alerts/555", { method: "DELETE", admin: true })).status, 200);
  assert.equal((await request("/api/admin/alerts")).data.chats.length, 0);
});

test("admin sign-in, protection and brute-force limit", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  assert.equal((await request("/api/admin/dashboard")).status, 401);
  assert.equal((await request("/api/admin/login", { method: "POST", body: { username: "admin", password: "correct-horse-battery" } })).status, 403, "login needs the admin header");
  for (let i = 0; i < 5; i++) assert.equal((await request("/api/admin/login", { method: "POST", admin: true, body: { username: "admin", password: "wrong" } })).status, 401);
  const blocked = await login();
  assert.equal(blocked.status, 429, "a blocked address can't sign in even with the right password");

  const other = await startApp();
  t.after(other.close);
  const ok = await other.login();
  assert.equal(ok.status, 200);
  assert.match(ok.headers.get("set-cookie"), /HttpOnly; SameSite=Strict/);
  assert.equal((await other.request("/api/admin/dashboard")).status, 200);
  assert.equal((await other.request("/api/admin/products", { method: "POST", body: { name: "x" } })).status, 403, "changes need the admin header");
  await other.request("/api/admin/logout", { method: "POST", admin: true });
  assert.equal((await other.request("/api/admin/dashboard")).status, 401);
});

test("admin manages products, vehicles, brands and ECUs", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  await login();

  const created = await request("/api/admin/products", { method: "POST", admin: true, body: { name: "Carbon Intake", category: "Performance parts", price: "249.5", stock: "", features: "Carbon fibre\nHeat shield", active: true } });
  assert.equal(created.status, 200);
  assert.equal(created.data.item.id, "carbon-intake");
  assert.equal(created.data.item.stock, null);
  assert.deepEqual(created.data.item.features, ["Carbon fibre", "Heat shield"]);
  assert.ok((await request("/api/products")).data.products.some((product) => product.id === "carbon-intake"));
  const hidden = await request("/api/admin/products/carbon-intake", { method: "PUT", admin: true, body: { ...created.data.item, active: false } });
  assert.equal(hidden.data.item.active, false);
  assert.ok(!(await request("/api/products")).data.products.some((product) => product.id === "carbon-intake"));
  assert.equal((await request("/api/admin/products", { method: "POST", admin: true, body: { name: "Bad", category: "X", price: 10, compareAtPrice: 5 } })).status, 400);
  assert.equal((await request("/api/admin/products/carbon-intake", { method: "DELETE", admin: true })).status, 200);

  const vehicle = { brand: "nissan", model: "Patrol", generation: "Y62", engine: "5.6 V8", fuel: "petrol", aspiration: "naturally_aspirated", yearFrom: 2010, stockHp: 405, stockNm: 560, stage1Hp: 425, stage1Nm: 585, ecus: [] };
  const added = await request("/api/admin/vehicles", { method: "POST", admin: true, body: vehicle });
  assert.equal(added.status, 200);
  assert.equal(added.data.item.id, "nissan_patrol_y62");
  assert.equal((await request("/api/vehicles?q=patrol")).data.vehicles[0].id, "nissan_patrol_y62");
  assert.equal((await request("/api/vehicles/nissan_patrol_y62/graph.png")).status, 200);
  const unrealistic = await request("/api/admin/vehicles", { method: "POST", admin: true, body: { ...vehicle, stockNm: 2000, stage1Nm: 2100 } });
  assert.match(unrealistic.data.error, /0\.8× and 3\.5×/);
  assert.match((await request("/api/admin/vehicles", { method: "POST", admin: true, body: { ...vehicle, stage1Hp: 406 } })).data.error, /at least 3%/);

  const brandInUse = await request("/api/admin/brands/nissan", { method: "DELETE", admin: true });
  assert.equal(brandInUse.status, 400);
  const nissanCount = vehicleEntries().filter((entry) => entry.brand === "nissan").length;
  assert.match(brandInUse.data.error, new RegExp(`used by ${nissanCount} vehicles`));

  assert.ok(vehicleEntries().some((entry) => entry.ecus.includes("denso")));
  assert.equal((await request("/api/admin/ecus/denso", { method: "DELETE", admin: true })).status, 200);
  assert.ok(!vehicleEntries().some((entry) => entry.ecus.includes("denso")), "deleting an ECU removes it from vehicles");
});

test("cancelling an order returns stock and reopening takes it again", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  const stock = () => db().products.find((product) => product.id === "cap").stock;
  const start = stock();
  const placed = await request("/api/orders", { method: "POST", body: order([{ id: "cap", qty: 3 }]) });
  assert.equal(stock(), start - 3);
  await login();
  const id = db().orders.find((item) => item.number === placed.data.order.number).id;
  await request(`/api/admin/orders/${id}`, { method: "PATCH", admin: true, body: { status: "cancelled", adminNotes: "Customer changed mind" } });
  assert.equal(stock(), start);
  await request(`/api/admin/orders/${id}`, { method: "PATCH", admin: true, body: { status: "confirmed" } });
  assert.equal(stock(), start - 3);
  assert.equal((await request(`/api/admin/orders/${id}`, { method: "PATCH", admin: true, body: { status: "lost" } })).status, 400);
  const dashboard = await request("/api/admin/dashboard");
  assert.ok(dashboard.data.revenue30 >= 75);
  assert.equal(dashboard.data.daily.length, 14);
});

test("the Tool support page, its data and the admin's Autotuner and KESS3 fields", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  const page = await request("/tools");
  assert.equal(page.status, 200);
  assert.match(page.data.toString(), /Can we read<br>your car\?/);
  assert.match(page.data.toString(), /href="https:\/\/www\.alientech-tools\.com\/en\/vehicles"/);
  assert.match((await request("/sitemap.xml")).data.toString(), /\/tools<\/loc>/);
  for (const path of ["/", "/shop", "/tools"]) assert.match((await request(path)).data.toString(), /href="\/tools"/, `${path} links to Tool support`);
  const { ecus } = (await request("/api/site")).data;
  assert.ok(ecus.every((ecu) => Array.isArray(ecu.tools.autotuner) && Array.isArray(ecu.tools.kess3)));
  const list = (await request("/api/tool-list?q=EDC17C57")).data;
  assert.equal(list.source.exported, "2026-10-02");
  assert.ok(list.total > 0 && list.results.length <= 60);
  assert.ok(list.results.every((entry) => entry.ecu.startsWith("EDC17C57")));
  assert.equal((await request("/api/tool-list")).data.total, 0);

  await login();
  const keihin = db().ecus.find((ecu) => ecu.id === "keihin");
  const saved = await request("/api/admin/ecus/keihin", { method: "PUT", admin: true, body: { ...keihin, autotuner: ["boot", "obd", "laser"], kess3: [] } });
  assert.equal(saved.status, 200);
  assert.deepEqual(saved.data.item.tools, { autotuner: ["obd", "boot"], kess3: [] }, "methods are kept in order and unknown ones dropped");
  await request("/api/admin/ecus/keihin", { method: "PUT", admin: true, body: { ...keihin, ...keihin.tools } });
  assert.deepEqual(db().ecus.find((ecu) => ecu.id === "keihin").tools, keihin.tools);

  // A backup made before tool support existed gets it when restored.
  const exported = (await request("/api/admin/export")).data;
  const older = structuredClone(exported);
  older.catalogVersion = 6;
  for (const ecu of older.ecus) delete ecu.tools;
  assert.equal((await request("/api/admin/import", { method: "POST", admin: true, body: older })).status, 200);
  assert.deepEqual(db().ecus.find((ecu) => ecu.id === "bosch_md1").tools, { autotuner: ["obd", "bench"], kess3: ["obd", "bench"] });
  assert.equal((await request("/api/admin/import", { method: "POST", admin: true, body: exported })).status, 200);
});

test("an ECU label photo sent from the website is read and matched to the lists and cars", async (t) => {
  const { labelFromAi } = await import("../src/ecu-label.js");
  const off = await startApp();
  t.after(off.close);
  assert.equal((await off.request("/api/ecu-label", { method: "POST", body: { image: "" } })).status, 404, "off without an OpenAI key");

  const seen = [];
  const ai = {
    aiEnabled: () => true,
    readEcuLabel: async (user, image, car) => {
      seen.push({ user, image, car });
      return labelFromAi({ readable: true, ecu_maker: "Bosch", ecu_type: "EDC17C57", hardware_number: "0 281 031 234", software_number: "", oem_part_number: "", family: "bosch_edc17", vehicle_brand: "Hyundai", vehicle_model: "Creta", engine: "1.5 CRDi", years: "", fuel: "diesel", confidence: "high", question: "", notes: "" }, db().ecus.map((ecu) => ecu.id));
    }
  };
  const { request, close } = await startApp({ ai });
  t.after(close);
  const jpeg = `data:image/jpeg;base64,${Buffer.from([0xff, 0xd8, 0xff, 0xe0, 0, 16]).toString("base64")}`;
  const read = await request("/api/ecu-label", { method: "POST", body: { image: jpeg, car: "my Creta" } });
  assert.equal(read.status, 200);
  assert.equal(read.data.label.type, "EDC17C57");
  assert.equal(read.data.family.id, "bosch_edc17");
  assert.ok(read.data.autotuner.total > 0);
  assert.ok(read.data.vehicles.some((vehicle) => vehicle.id === "hyundai_creta_crdi"));
  assert.equal(seen[0].car, "my Creta");
  assert.match(seen[0].user, /^web:/);

  // When the AI fails, the customer sees what to do instead of a generic error.
  const { request: failing, close: closeFailing } = await startApp({ ai: { aiEnabled: () => true, readEcuLabel: async () => { throw new Error("OpenAI API 400: model can't read images"); } } });
  t.after(closeFailing);
  const failed = await failing("/api/ecu-label", { method: "POST", body: { image: jpeg } });
  assert.equal(failed.status, 502);
  assert.match(failed.data.error, /couldn't read that photo right now.*WhatsApp/);

  const fake = await request("/api/ecu-label", { method: "POST", body: { image: `data:image/png;base64,${Buffer.from("<svg onload=alert(1)>").toString("base64")}` } });
  assert.equal(fake.status, 400, "only real photos reach the AI");
  for (let i = 0; i < 7; i++) await request("/api/ecu-label", { method: "POST", body: { image: jpeg } });
  assert.equal((await request("/api/ecu-label", { method: "POST", body: { image: jpeg } })).status, 429, "each address gets a few photo checks an hour");
  assert.equal(seen.length, 8);
});

test("admin adds photos to the Our work gallery, newest first", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  const starters = db().photos.map((photo) => photo.id);
  assert.ok(starters.length >= 4, "the gallery starts with the workshop's own photos");
  const first = (await request("/api/site")).data.photos[0];
  assert.match(first.image, /^\/gallery\/[a-z0-9-]+\.webp$/);
  assert.equal((await request(first.image)).status, 200, "the starting photos are served");
  await login();
  const png = Buffer.from("89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d4944415478da63f8ffff3f0005fe02fea7d6a4530000000049454e44ae426082", "hex");
  const upload = async () => (await request("/api/admin/uploads", { method: "POST", admin: true, body: { data: `data:image/png;base64,${png.toString("base64")}` } })).data.url;

  const polo = await request("/api/admin/photos", { method: "POST", admin: true, body: { image: await upload(), caption: "Polo GT TSI · Stage 1", link: "https://www.instagram.com/p/abc123/", active: true } });
  assert.equal(polo.status, 200);
  assert.equal(polo.data.item.id, "polo-gt-tsi-stage-1");
  const plain = await request("/api/admin/photos", { method: "POST", admin: true, body: { image: await upload(), caption: "", active: true } });
  assert.equal(plain.data.item.id, "photo");
  let photos = (await request("/api/site")).data.photos;
  assert.deepEqual(photos.map((photo) => photo.id), ["photo", "polo-gt-tsi-stage-1", ...starters]);
  assert.deepEqual(Object.keys(photos[1]).sort(), ["caption", "id", "image", "link"]);

  await request("/api/admin/photos/photo", { method: "PUT", admin: true, body: { ...plain.data.item, active: false } });
  photos = (await request("/api/site")).data.photos;
  assert.deepEqual(photos.map((photo) => photo.id), ["polo-gt-tsi-stage-1", ...starters], "hidden photos stay off the website");
  const starter = db().photos.find((photo) => photo.id === starters[0]);
  assert.equal((await request(`/api/admin/photos/${starter.id}`, { method: "PUT", admin: true, body: { ...starter, caption: "Edited caption" } })).status, 200, "a starting photo can be edited");

  for (const [body, error] of [
    [{ caption: "No picture", active: true }, /Upload a photo/],
    [{ image: "/brand/logo.webp", active: true }, /upload the image with the Upload button/],
    [{ image: "/gallery/../brand/logo.webp", active: true }, /upload the image with the Upload button/],
    [{ image: ["/gallery/polo-1-0-tsi-ethanol.webp", "x"], active: true }, /upload the image with the Upload button/],
    [{ image: polo.data.item.image, link: "javascript:alert(1)", active: true }, /Link must be a link starting with https/]
  ]) {
    const response = await request("/api/admin/photos", { method: "POST", admin: true, body });
    assert.equal(response.status, 400);
    assert.match(response.data.error, error);
  }

  // A backup made before the gallery existed still restores, and gets the starting photos.
  const exported = (await request("/api/admin/export")).data;
  assert.equal(exported.photos.length, starters.length + 2);
  const older = { ...exported, catalogVersion: 5 };
  delete older.photos;
  assert.equal((await request("/api/admin/import", { method: "POST", admin: true, body: older })).status, 200);
  assert.deepEqual(db().photos.map((photo) => photo.id), starters);
  assert.equal((await request("/api/admin/import", { method: "POST", admin: true, body: exported })).status, 200);
  assert.deepEqual(db().photos.map((photo) => photo.id), ["photo", "polo-gt-tsi-stage-1", ...starters]);
  assert.equal(db().photos.find((photo) => photo.id === starters[0]).caption, "Edited caption");

  for (const id of ["photo", "polo-gt-tsi-stage-1"]) assert.equal((await request(`/api/admin/photos/${id}`, { method: "DELETE", admin: true })).status, 200);
  assert.deepEqual(db().photos.map((photo) => photo.id), starters);
});

test("settings, uploads and backups", async (t) => {
  const { request, login, close } = await startApp();
  t.after(close);
  await login();
  const { data } = await request("/api/admin/settings");
  const saved = await request("/api/admin/settings", { method: "PUT", admin: true, body: { ...data.settings, businessName: "Unity Performance Colombo", currency: "lkr", whatsappNumber: "+94 77 999 8888", latitude: "6.9", longitude: "79.86" } });
  assert.equal(saved.status, 200);
  assert.equal(saved.data.settings.currency, "LKR");
  const site = await request("/api/site");
  assert.equal(site.data.settings.businessName, "Unity Performance Colombo");
  assert.equal(site.data.settings.whatsappNumber, "94779998888");
  assert.equal((await request("/api/admin/settings", { method: "PUT", admin: true, body: { ...data.settings, latitude: "6.9" } })).status, 400);

  const png = Buffer.from("89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d4944415478da63f8ffff3f0005fe02fea7d6a4530000000049454e44ae426082", "hex");
  const upload = await request("/api/admin/uploads", { method: "POST", admin: true, body: { data: `data:image/png;base64,${png.toString("base64")}` } });
  assert.match(upload.data.url, /^\/uploads\/[a-f0-9]{32}\.png$/);
  const served = await request(upload.data.url);
  assert.equal(served.headers.get("content-type"), "image/png");
  const fake = await request("/api/admin/uploads", { method: "POST", admin: true, body: { data: `data:image/png;base64,${Buffer.from("<svg onload=alert(1)>").toString("base64")}` } });
  assert.equal(fake.status, 400);

  const backup = await request("/api/admin/export");
  assert.match(backup.headers.get("content-disposition"), /attachment; filename="unity-performance-backup-/);
  const exported = backup.data;
  await request("/api/admin/settings", { method: "PUT", admin: true, body: { ...exported.settings, businessName: "Changed" } });
  assert.equal((await request("/api/admin/import", { method: "POST", admin: true, body: { ...exported, vehicles: [{ id: "x" }] } })).status, 400);
  assert.equal((await request("/api/admin/import", { method: "POST", admin: true, body: exported })).status, 200);
  assert.equal((await request("/api/site")).data.settings.businessName, "Unity Performance Colombo");

  // A damaged or hand-edited backup is refused with the reason, and the site keeps working.
  const damaged = structuredClone(exported);
  damaged.brands[0].title = "";
  const brandError = await request("/api/admin/import", { method: "POST", admin: true, body: damaged });
  assert.equal(brandError.status, 400);
  assert.equal(brandError.data.error, 'Brand "audi" in the backup: Name is required.');
  const badLink = await request("/api/admin/import", { method: "POST", admin: true, body: { ...exported, settings: { ...exported.settings, instagram: "javascript:alert(1)" } } });
  assert.match(badLink.data.error, /Settings in the backup: Instagram must be a link starting with https/);
  const badOrder = structuredClone(exported);
  badOrder.orders = [{ ...badOrder.orders[0], createdAt: 7 }];
  assert.equal((await request("/api/admin/import", { method: "POST", admin: true, body: badOrder })).status, 400);
  assert.equal((await request("/api/admin/dashboard")).status, 200);

  // The order counter is moved past the highest order number so numbers are never reused.
  const behind = await request("/api/admin/import", { method: "POST", admin: true, body: { ...exported, nextOrderNumber: 1 } });
  assert.equal(behind.status, 200);
  const highest = Math.max(1000, ...exported.orders.map((item) => Number(item.number.slice(3))));
  assert.equal(db().nextOrderNumber, highest + 1);
});

test("the home page is the car finder, served within the site's security policy, with the file service a click away", async (t) => {
  const { request, close } = await startApp();
  t.after(close);
  const home = (await request("/")).data.toString();
  assert.match(home, /<link rel="canonical" href="http:\/\/127\.0\.0\.1:\d+\/">/);
  for (const id of ["stage1", "find", "services", "work", "visit", "file-service"]) assert.match(home, new RegExp(`id="${id}"`), `#${id} section`);
  for (const path of ["/files", "/tools", "/shop"]) assert.match(home, new RegExp(`href="${path}"`), `links to ${path}`);
  // script-src 'self': every script is a file on this site; the only inline one is the structured data.
  const scripts = [...home.matchAll(/<script([^>]*)>/g)].map((match) => match[1]);
  assert.ok(scripts.every((attrs) => /src="\/[^/]/.test(attrs) || /application\/ld\+json/.test(attrs)), scripts.join(" | "));
  assert.doesNotMatch(home, /https:\/\/(cdn|fonts)\./, "no outside scripts or fonts");
  for (const gone of ["/js/landing.js", "/js/home-lux.js", "/vendor/three.module.min.js", "/models/unity-car.glb", "/fonts/cormorant-garamond-500.woff2"]) assert.equal((await request(gone)).status, 404, gone);

  // The car finder was at /finder for a while; old links land on the home page.
  const moved = await request("/finder");
  assert.equal(moved.status, 200);
  assert.match(moved.data.toString(), /<link rel="canonical" href="http:\/\/127\.0\.0\.1:\d+\/">/, "redirected to the home page");
  for (const path of ["/", "/files", "/shop", "/tools"]) assert.doesNotMatch((await request(path)).data.toString(), /href="\/finder/, `${path} has no links to /finder`);
  assert.doesNotMatch((await request("/sitemap.xml")).data.toString(), /\/finder</);

  const files = await request("/files");
  assert.equal(files.status, 200);
  assert.match(files.data.toString(), /<link rel="canonical" href="http:\/\/127\.0\.0\.1:\d+\/files">/);
  assert.match((await request("/sitemap.xml")).data.toString(), /\/files<\/loc>/);
  for (const path of ["/", "/shop", "/tools"]) assert.match((await request(path)).data.toString(), /href="\/files">File service</, `${path} links to the file service`);
  for (const [path, type] of [["/js/lux.js", "javascript"], ["/js/files.js", "javascript"], ["/css/lux.css", "css"]]) {
    const response = await request(path);
    assert.equal(response.status, 200, path);
    assert.match(response.headers.get("content-type"), new RegExp(type), path);
  }

  // A booking from the home page is saved as an enquiry for the admin panel and the Telegram alert.
  const booking = await request("/api/enquiries", { method: "POST", body: { name: "Asha", phone: "98765 43210", message: "Visit request from the home page. Car: VW Polo 1.0 TSI. Service: Ethanol tune." } });
  assert.equal(booking.status, 200);
  const saved = db().enquiries.find((enquiry) => enquiry.id === booking.data.id);
  assert.equal(saved.customer.phone, "98765 43210");
  assert.match(saved.message, /Car: VW Polo 1\.0 TSI\. Service: Ethanol tune/);
});
