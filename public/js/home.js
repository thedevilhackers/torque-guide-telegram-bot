import { dynoChart } from "./chart.js";
import { $, $$, api, bootPage, h, loadProducts, observeReveals, offerCard, productCard, reducedMotion, savedReferral, track, whatsappUrl } from "./common.js";
import { icon } from "./icons.js";

const STORY_VEHICLE = "vw_golf7_gti";
const clamp = (value, min = 0, max = 1) => Math.min(max, Math.max(min, value));
const ease = (t) => (t < 0.5 ? 4 * t * t * t : 1 - (-2 * t + 2) ** 3 / 2);
const FUEL_LABEL = { petrol: "Petrol", diesel: "Diesel", hybrid: "Hybrid", electric: "Electric" };
const ASPIRATION_LABEL = { turbo: "turbo", supercharged: "supercharged", naturally_aspirated: "naturally aspirated" };

const { site } = await bootPage();
const { settings } = site;

// ---------- Scroll-linked hero and story ----------

const hero = $("[data-hero]");
const story = $("[data-story]");
const scrollHandlers = [];
let ticking = false;
addEventListener(
  "scroll",
  () => {
    if (ticking) return;
    ticking = true;
    requestAnimationFrame(() => {
      ticking = false;
      for (const handler of scrollHandlers) handler();
    });
  },
  { passive: true }
);

if (settings.heroImage) {
  const media = $("[data-hero-media]");
  media.style.backgroundImage = `url("${settings.heroImage}")`;
  media.classList.add("has-image");
}
if (!reducedMotion()) {
  scrollHandlers.push(() => hero.style.setProperty("--hero-progress", clamp(scrollY / hero.offsetHeight).toFixed(3)));
}

function curvePath(rpm, values, scaleMax, minRpm, maxRpm) {
  return `M${rpm.map((r, i) => `${(((r - minRpm) / (maxRpm - minRpm)) * 600).toFixed(1)},${(250 - (values[i] / scaleMax) * 230).toFixed(1)}`).join("L")}`;
}

async function setupStory() {
  let data;
  try {
    data = await api(`/api/vehicles/${STORY_VEHICLE}`);
  } catch {
    const { vehicles } = await api("/api/vehicles");
    if (!vehicles.length) return;
    data = await api(`/api/vehicles/${vehicles[0].id}`);
  }
  const { vehicle, curves } = data;
  const stage1 = curves.stages[1];
  const minRpm = curves.stock.rpm[0];
  const maxRpm = Math.max(curves.stock.rpm.at(-1), stage1.rpm.at(-1));
  const scaleMax = vehicle.stage1.hp * 1.05;
  const stockPath = $("[data-story-stock]", story);
  const stagePath = $("[data-story-stage1]", story);
  stockPath.setAttribute("d", curvePath(curves.stock.rpm, curves.stock.power, scaleMax, minRpm, maxRpm));
  stagePath.setAttribute("d", curvePath(stage1.rpm, stage1.power, scaleMax, minRpm, maxRpm));
  $("[data-story-vehicle]", story).textContent = `${vehicle.brand} ${vehicle.model} ${vehicle.generation}`;
  const length = stagePath.getTotalLength();
  stagePath.style.strokeDasharray = `${length}`;
  const steps = $$("[data-step]", story);
  const hp = $("[data-story-hp]", story);
  const delta = $("[data-story-delta]", story);

  const update = () => {
    const total = story.offsetHeight - innerHeight;
    const progress = reducedMotion() ? 1 : clamp(-story.getBoundingClientRect().top / total);
    story.style.setProperty("--story-progress", progress.toFixed(3));
    const active = progress < 0.34 ? 0 : progress < 0.67 ? 1 : 2;
    steps.forEach((step, i) => step.classList.toggle("is-active", i === active));
    const gain = ease(clamp((progress - 0.3) / 0.5));
    const current = Math.round(vehicle.stock.hp + (vehicle.stage1.hp - vehicle.stock.hp) * gain);
    hp.textContent = String(current);
    delta.textContent = gain === 0 ? "Stock" : `+${current - vehicle.stock.hp} hp with Stage 1`;
    delta.classList.toggle("is-gain", gain > 0);
    stagePath.style.strokeDashoffset = `${length * (1 - gain)}`;
  };
  scrollHandlers.push(update);
  update();
}

// ---------- Finder ----------

const finder = {
  input: $("[data-search-input]"),
  results: $("[data-search-results]"),
  panel: $("[data-vehicle-panel]"),
  chips: $("[data-brand-chips]"),
  current: null
};

function resultCard(vehicle, index) {
  return h(
    "button",
    { class: "result-card", type: "button", style: { "--delay": `${index * 0.04}s` }, "aria-pressed": String(finder.current?.id === vehicle.id), onclick: () => openVehicle(vehicle.id) },
    h("strong", { text: `${vehicle.brand} ${vehicle.model}` }),
    h("span", { text: [vehicle.generation, vehicle.engine, vehicle.years].filter(Boolean).join(" · ") }),
    h("span", { class: "result-gain", text: `${vehicle.stock.hp} → ${vehicle.stage1.hp} hp  ·  +${vehicle.gain.hpPercent}%` }),
    vehicle.stages?.length > 1 ? h("span", { text: `Up to ${vehicle.stages.at(-1).hp} hp with Stage ${vehicle.stages.at(-1).stage}` }) : null
  );
}

function showResults(vehicles, query) {
  if (vehicles.length) {
    finder.results.replaceChildren(...vehicles.map(resultCard));
    return;
  }
  const empty = h("div", { class: "empty-state" }, h("p", { text: query ? `We don't have “${query}” in our database yet.` : "No vehicles found." }));
  if (query && site.aiEnabled) {
    empty.append(h("button", { class: "btn btn-primary", type: "button", text: "Ask AI to identify it", onclick: () => identifyWithAi(query, empty) }));
  } else if (settings.whatsappNumber) {
    empty.append(h("a", { class: "btn", href: whatsappUrl(settings.whatsappNumber, `Hello ${settings.businessName}, do you tune a ${query}?`), target: "_blank", rel: "noopener", text: "Ask us on WhatsApp" }));
  }
  finder.results.replaceChildren(empty);
}

async function identifyWithAi(query, container) {
  const button = $("button", container);
  button.disabled = true;
  button.textContent = "Identifying…";
  try {
    const data = await api(`/api/vehicles/identify?q=${encodeURIComponent(query)}`);
    renderPanel(data, { query });
  } catch (error) {
    button.disabled = false;
    button.textContent = "Ask AI to identify it";
    $(".form-error", container)?.remove();
    container.append(h("p", { class: "form-error", role: "alert", text: error.message }));
  }
}

let searchTimer;
let searchToken = 0;
// One search event per pause in typing, not one per letter.
let searchTrackTimer;
function trackSearch(query) {
  clearTimeout(searchTrackTimer);
  searchTrackTimer = setTimeout(() => track("search", { query }), 1500);
}
async function search(query) {
  const token = ++searchToken;
  for (const chip of $$(".chip", finder.chips)) chip.setAttribute("aria-pressed", "false");
  const trimmed = query.trim();
  const { vehicles } = await api(trimmed ? `/api/vehicles?q=${encodeURIComponent(trimmed)}` : "/api/vehicles?limit=6");
  if (token !== searchToken) return;
  showResults(trimmed ? vehicles : vehicles.slice(0, 6), trimmed);
  if (trimmed.length >= 3) trackSearch(trimmed);
}

finder.input.addEventListener("input", () => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => search(finder.input.value).catch(() => {}), 180);
});
finder.input.addEventListener("keydown", (event) => {
  if (event.key === "Enter") {
    event.preventDefault();
    $(".result-card", finder.results)?.click();
  }
});

function setupBrandChips() {
  finder.chips.replaceChildren(
    ...site.brands.map((brand) => {
      const chip = h("button", { class: "chip", type: "button", "aria-pressed": "false", text: brand.title });
      chip.addEventListener("click", async () => {
        finder.input.value = "";
        clearTimeout(searchTimer);
        const token = ++searchToken;
        const { vehicles } = await api(`/api/vehicles?brand=${encodeURIComponent(brand.id)}`);
        if (token !== searchToken) return;
        for (const other of $$(".chip", finder.chips)) other.setAttribute("aria-pressed", String(other === chip));
        showResults(vehicles);
      });
      return chip;
    })
  );
}

async function openVehicle(id, { scroll = true } = {}) {
  const data = await api(`/api/vehicles/${encodeURIComponent(id)}`);
  renderPanel(data, { scroll });
  history.replaceState(null, "", `#car=${encodeURIComponent(id)}`);
  for (const card of $$(".result-card", finder.results)) card.setAttribute("aria-pressed", "false");
}

const STAGE_NOTES = { 1: "Software only, on standard hardware." };
const stageNote = (stage) => (stage === 2 ? settings.stage2Note : stage === 3 ? settings.stage3Note : STAGE_NOTES[1]);

function statTile(label, stockValue, stageValue, unit, percent, stage = 1) {
  return h(
    "div",
    { class: "stat-tile" },
    h("p", { class: "label", text: `${label}, Stage ${stage}` }),
    h("p", { class: "value" }, String(stageValue), h("small", { text: unit })),
    h("p", { class: "delta" }, h("strong", { text: `+${stageValue - stockValue} ${unit}` }), ` (+${percent}%) vs ${stockValue} ${unit} stock`)
  );
}

function renderPanel({ vehicle, curves }, { scroll = true, query } = {}) {
  finder.current = vehicle;
  const panel = finder.panel;
  panel.hidden = false;
  const name = `${vehicle.brand} ${vehicle.model} ${vehicle.generation}`.trim();
  track("view_car", { name });
  const meta = [vehicle.engine, [FUEL_LABEL[vehicle.fuel], ASPIRATION_LABEL[vehicle.aspiration]].filter(Boolean).join(" "), vehicle.years].filter(Boolean).join(" · ");
  const eyebrow = h("p", { class: "eyebrow", text: "Stage 1 estimate" });
  const head = h("header", { class: "vehicle-head" }, eyebrow, h("h3", { text: name }), h("p", { class: "meta", text: meta }));
  if (vehicle.source === "ai") head.append(h("p", { class: "badge", text: `AI estimate · ${vehicle.confidence} confidence${vehicle.notes ? ` · ${vehicle.notes}` : ""}` }));

  if (!vehicle.tunable) {
    panel.replaceChildren(head, h("p", { class: "lead", text: "We don't offer Stage 1 software for hybrid or electric drivetrains, but we're happy to advise on other options." }));
  } else {
    const stages = vehicle.stages?.length ? vehicle.stages : [{ stage: 1, ...vehicle.stage1, gain: vehicle.gain }];
    const body = h("div");
    const show = (stage) => {
      const current = stages.find((item) => item.stage === stage);
      eyebrow.textContent = `Stage ${stage} estimate`;
      const actions = h("div", { class: "vehicle-actions" }, h("button", { class: "btn btn-primary", type: "button", text: `Book Stage ${stage}`, onclick: () => openEnquiry(vehicle, query, current) }));
      if (vehicle.source === "catalog") {
        actions.append(h("a", { class: "link-arrow", href: `/api/vehicles/${encodeURIComponent(vehicle.id)}/graph.png?stage=${stage}`, download: `${vehicle.id}-stage${stage}.png`, text: "Download power graph" }));
      }
      if (vehicle.source === "catalog") actions.append(h("a", { class: "link-arrow", href: `/tools#car=${encodeURIComponent(vehicle.id)}`, text: "Can we read it? Tool support" }));
      if (vehicle.source === "catalog") actions.append(h("a", { class: "link-arrow", href: `/tuning/${vehicle.id.replace(/_/g, "-")}`, text: "This car's page" }));
      body.replaceChildren(
        h("div", { class: "stat-tiles" }, statTile("Power", vehicle.stock.hp, current.hp, "hp", current.gain.hpPercent, stage), statTile("Torque", vehicle.stock.nm, current.nm, "Nm", current.gain.nmPercent, stage)),
        h("p", { class: "stage-note", text: stageNote(stage) }),
        dynoChart({ stock: curves.stock, tuned: curves.stages[stage], label: `Stage ${stage}` }),
        actions
      );
    };
    // Stage 1 / 2 / 3 switch, shown when the vehicle has figures for more than one stage.
    const switcher = stages.length > 1
      ? h("div", { class: "segmented stage-switch", role: "radiogroup", "aria-label": "Tuning stage", style: { "--count": stages.length } },
          ...stages.map(({ stage }) =>
            h("label", {}, h("input", { type: "radio", name: `stage-${vehicle.id}`, value: stage, checked: stage === 1, onchange: () => show(stage) }), h("span", { text: `Stage ${stage}` }))
          ))
      : null;
    show(1);
    panel.replaceChildren(head, switcher, body, h("p", { class: "fineprint", text: "Estimates for a healthy vehicle on good fuel. Stage 2 and 3 figures depend on the parts fitted. Real results vary from car to car." }));
  }
  panel.style.animation = "none";
  void panel.offsetWidth;
  panel.style.animation = "";
  if (scroll) panel.scrollIntoView({ behavior: reducedMotion() ? "auto" : "smooth", block: "start" });
}

// ---------- Enquiry sheet ----------

const dialog = $("[data-enquiry-dialog]");

function closeButton() {
  const button = h("button", { class: "icon-button sheet-close", type: "button", "aria-label": "Close", onclick: () => dialog.close() });
  button.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>';
  return button;
}

function ecuSelect(vehicle) {
  const common = site.ecus.filter((ecu) => vehicle.ecus.includes(ecu.id));
  const others = site.ecus.filter((ecu) => !vehicle.ecus.includes(ecu.id) && ecu.fuels.includes(vehicle.fuel));
  const option = (ecu) => h("option", { value: ecu.id, text: ecu.title });
  return h(
    "select",
    { name: "ecu" },
    h("option", { value: "unknown", text: "Not sure: please check for me" }),
    common.length ? h("optgroup", { label: "Commonly fitted to this car" }, ...common.map(option)) : null,
    h("optgroup", { label: "Other ECUs" }, ...others.map(option))
  );
}

function openEnquiry(vehicle, query, current = { stage: 1, ...vehicle.stage1 }) {
  const error = h("p", { class: "form-error", role: "alert", hidden: true });
  const location = h("input", { name: "location", autocomplete: "address-level2", placeholder: "City or area" });
  const useLocation = h("button", { class: "inline-button", type: "button", text: "Use my current location" });
  useLocation.addEventListener("click", () => {
    if (!navigator.geolocation) return;
    useLocation.textContent = "Finding you…";
    navigator.geolocation.getCurrentPosition(
      ({ coords }) => {
        location.value = `https://maps.google.com/?q=${coords.latitude.toFixed(5)},${coords.longitude.toFixed(5)}`;
        useLocation.textContent = "Location added ✓";
      },
      () => (useLocation.textContent = "Couldn't get your location. Type your city instead."),
      { timeout: 10000 }
    );
  });
  const submit = h("button", { class: "btn btn-primary btn-block", type: "submit", text: "Send enquiry" });
  const form = h(
    "form",
    { class: "form", novalidate: true },
    h("div", { class: "field-row" },
      h("label", { class: "field" }, h("span", { text: "Name" }), h("input", { name: "name", required: true, autocomplete: "name" })),
      h("label", { class: "field" }, h("span", { text: "Phone (WhatsApp)" }), h("input", { name: "phone", type: "tel", required: true, autocomplete: "tel" }))
    ),
    h("label", { class: "field" }, h("span", { text: "ECU" }), ecuSelect(vehicle)),
    h("label", { class: "field" }, h("span", { text: "Where is the car?" }), location),
    useLocation,
    h("label", { class: "field" }, h("span", { text: "Message (optional)" }), h("textarea", { name: "message", rows: 3, placeholder: "Preferred day, modifications, questions…" })),
    h("label", { class: "field" }, h("span", { text: "Referral code (optional)" }), h("input", { name: "referralCode", value: savedReferral(), autocomplete: "off", autocapitalize: "characters", maxlength: 12, placeholder: "e.g. RAVI482" })),
    error,
    submit
  );
  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    error.hidden = true;
    submit.disabled = true;
    submit.textContent = "Sending…";
    const fields = form.elements;
    try {
      const result = await api("/api/enquiries", {
        method: "POST",
        body: {
          name: fields.name.value,
          phone: fields.phone.value,
          ecu: fields.ecu.value,
          location: fields.location.value,
          message: fields.message.value,
          referralCode: fields.referralCode.value,
          stage: current.stage,
          ...(vehicle.source === "catalog" ? { vehicleId: vehicle.id } : { vehicleText: `${vehicle.brand} ${vehicle.model} ${vehicle.generation} ${vehicle.engine}`.trim() || query })
        }
      });
      track("lead", { form: "enquiry" });
      inner.replaceChildren(
        h("div", { class: "success" },
          h("div", { class: "success-icon", text: "✓", "aria-hidden": "true" }),
          h("h3", { text: "Enquiry received" }),
          h("p", { text: "Send it to us on WhatsApp and we'll confirm a time with you." }),
          h("a", { class: "btn btn-whatsapp btn-block", href: result.whatsappUrl, target: "_blank", rel: "noopener", text: "Send on WhatsApp" })
        )
      );
    } catch (failure) {
      error.textContent = failure.message;
      error.hidden = false;
      submit.disabled = false;
      submit.textContent = "Send enquiry";
    }
  });
  const inner = h(
    "div",
    { class: "sheet-inner" },
    h("h2", { id: "enquiry-title", text: `Book Stage ${current.stage}` }),
    h("p", { class: "sheet-sub", text: `${vehicle.brand} ${vehicle.model} ${vehicle.generation} · ${vehicle.stock.hp} → ${current.hp} hp` }),
    form
  );
  dialog.replaceChildren(closeButton(), inner);
  dialog.showModal();
  $("input", form).focus();
}

dialog.addEventListener("click", (event) => {
  if (event.target === dialog) dialog.close();
});

// ---------- Numbers, services, ECUs, shop, visit ----------

function countUp(element, target, { prefix = "", suffix = "" } = {}) {
  const show = (value) => (element.textContent = `${prefix}${Math.round(value)}${suffix}`);
  if (reducedMotion()) return show(target);
  const observer = new IntersectionObserver((entries) => {
    if (!entries.some((entry) => entry.isIntersecting)) return;
    observer.disconnect();
    const start = performance.now();
    const frame = (now) => {
      const t = clamp((now - start) / 1400);
      show(target * ease(t));
      if (t < 1) requestAnimationFrame(frame);
    };
    requestAnimationFrame(frame);
  });
  observer.observe(element);
}

function setupNumbers() {
  const { stats } = site;
  countUp($('[data-stat="vehicles"]'), stats.vehicles);
  countUp($('[data-stat="ecus"]'), stats.ecus);
  countUp($('[data-stat="stage1"]'), stats.stage1Best, { prefix: "+", suffix: "%" });
  countUp($('[data-stat="stage3"]'), stats.stage3Best, { prefix: "+", suffix: "%" });
}

function setupServices() {
  const gallery = $("[data-services]");
  gallery.replaceChildren(
    ...site.services.map((service) =>
      h(
        "article",
        { class: "service-card" },
        h("div", { class: "service-icon" }, icon(service.icon)),
        h("h3", { text: service.title }),
        h("p", { text: service.summary }),
        h("p", { class: "price", text: service.priceLabel || "Ask for a quote" })
      )
    )
  );
  carousel(gallery, gallery.closest("section"));
}

// Previous and next buttons for a sideways-scrolling row of cards; each press moves one card.
function carousel(track, section) {
  const previous = $("[data-gallery-prev]", section);
  const next = $("[data-gallery-next]", section);
  const step = () => (track.firstElementChild?.offsetWidth ?? 320) + 20;
  const sync = () => {
    previous.disabled = track.scrollLeft <= 4;
    next.disabled = track.scrollLeft + track.clientWidth >= track.scrollWidth - 4;
  };
  const move = (direction) => track.scrollBy({ left: direction * step(), behavior: reducedMotion() ? "auto" : "smooth" });
  previous.addEventListener("click", () => move(-1));
  next.addEventListener("click", () => move(1));
  track.addEventListener("scroll", sync, { passive: true });
  addEventListener("resize", sync, { passive: true });
  sync();
}

const isInstagram = (url) => {
  try {
    return /(^|\.)instagram\.com$/.test(new URL(url).hostname);
  } catch {
    return false;
  }
};

// "Our work": the owner's photos from the admin panel, newest first. A photo opens its own link
// (usually the Instagram post), or else the Instagram profile.
// Current offers from Admin → Offers; the section stays hidden without any.
function setupOffers() {
  const section = $("[data-offers-section]");
  if (!section || !site.offers?.length) return;
  $("[data-offers]", section).replaceChildren(...site.offers.map((offer, index) => offerCard(offer, site.settings, index * 0.06)));
  section.hidden = false;
  observeReveals(section);
}

function setupWork() {
  const section = $("[data-work]");
  if (!site.photos?.length) return;
  const handle = instagramHandle(settings.instagram);
  if (handle) {
    $("[data-work-actions]", section).append(h("a", { class: "btn btn-instagram", href: settings.instagram, target: "_blank", rel: "noopener" }, icon("instagram"), `Follow @${handle}`));
  }
  const track = $("[data-work-photos]", section);
  track.replaceChildren(
    ...site.photos.map((photo) => {
      const href = photo.link || settings.instagram || "";
      // The caption already describes the picture, so the image itself isn't announced twice.
      const frame = h("span", { class: "photo-frame" }, h("img", { src: photo.image, alt: photo.caption ? "" : "A car from our workshop", width: 750, height: 1000, loading: "lazy", decoding: "async" }));
      if (!href) return h("figure", { class: "photo-card" }, frame, photo.caption ? h("figcaption", { class: "photo-caption", text: photo.caption }) : null);
      const onInstagram = isInstagram(href);
      const caption = h("span", { class: "photo-caption" }, h("span", { text: photo.caption || (onInstagram ? "See it on Instagram" : "See more") }), onInstagram ? icon("instagram") : null);
      return h("a", { class: "photo-card", href, target: "_blank", rel: "noopener" }, frame, caption);
    })
  );
  section.hidden = false;
  carousel(track, section);
}

function setupEcus() {
  const order = { supported: 0, on_request: 1, not_supported: 2 };
  const labels = { supported: "Supported", on_request: "On request", not_supported: "Not supported" };
  $("[data-ecus]").replaceChildren(
    ...[...site.ecus]
      .sort((a, b) => order[a.status] - order[b.status])
      .map((ecu, i) =>
        h(
          "li",
          { class: "ecu-item reveal", style: { "--delay": `${(i % 4) * 0.06}s` } },
          h("strong", { text: ecu.title }),
          h("p", { text: [ecu.fuels.map((fuel) => FUEL_LABEL[fuel]).join(" & "), ecu.method].filter(Boolean).join(" · ") }),
          h("span", { class: `status status-${ecu.status}`, text: labels[ecu.status] })
        )
      )
  );
}

async function setupFeaturedProducts() {
  const products = await loadProducts();
  const featured = (products.some((product) => product.featured) ? products.filter((product) => product.featured) : products).slice(0, 4);
  $("[data-featured-products]").replaceChildren(
    ...featured.map((product, i) => productCard(product, settings.currency, () => (location.href = `/shop#${encodeURIComponent(product.id)}`), i * 0.08))
  );
}

// "https://www.instagram.com/unitytuners/" → "unitytuners".
function instagramHandle(url) {
  try {
    return isInstagram(url) ? new URL(url).pathname.split("/").filter(Boolean)[0] ?? "" : "";
  } catch {
    return "";
  }
}

function setupVisit() {
  const details = $("[data-visit-details]");
  const actions = $("[data-visit-actions]");
  const rows = [
    ["Address", settings.address],
    ["Opening hours", settings.hours],
    ["Phone", settings.phone && h("a", { href: `tel:${settings.phone.replace(/[^\d+]/g, "")}`, text: settings.phone })],
    ["Email", settings.email && h("a", { href: `mailto:${settings.email}`, text: settings.email })]
  ].filter(([, value]) => value);
  details.replaceChildren(...rows.flatMap(([label, value]) => [h("dt", { text: label }), h("dd", {}, value)]));
  const hasCoordinates = Number.isFinite(settings.latitude) && Number.isFinite(settings.longitude);
  if (hasCoordinates || settings.address) {
    const destination = hasCoordinates ? `${settings.latitude},${settings.longitude}` : settings.address;
    actions.append(h("a", { class: "btn btn-primary", href: `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(destination)}`, target: "_blank", rel: "noopener", text: "Get directions" }));
  }
  if (settings.whatsappNumber) actions.append(h("a", { class: "btn btn-whatsapp", href: whatsappUrl(settings.whatsappNumber, `Hello ${settings.businessName}, I have a question about tuning.`), target: "_blank", rel: "noopener", text: "WhatsApp us" }));
  if (settings.telegramBot) actions.append(h("a", { class: "link-arrow", href: `https://t.me/${settings.telegramBot}`, target: "_blank", rel: "noopener", text: "Chat with our Telegram bot" }));
  const instagram = instagramHandle(settings.instagram);
  if (instagram) actions.append(h("a", { class: "link-arrow", href: settings.instagram, target: "_blank", rel: "noopener", text: `@${instagram} on Instagram` }));
  if (!rows.length && !actions.children.length) details.replaceChildren(h("dd", { class: "lead", text: "Message us to arrange a visit." }));
}

setupServices();
setupOffers();
setupWork();
setupEcus();
setupVisit();
setupBrandChips();
observeReveals();
// Each section starts on its own, so one failing doesn't stop the rest; failures are still reported
// so they show up in the browser console instead of silently leaving a section still.
const sections = await Promise.allSettled([
  setupStory(),
  setupNumbers(),
  setupFeaturedProducts(),
  search("").then(() => {
    const car = new URLSearchParams(location.hash.slice(1)).get("car");
    if (car) return openVehicle(car, { scroll: true });
  })
]);
for (const section of sections) if (section.status === "rejected") console.error("A section of the page couldn't start:", section.reason);
