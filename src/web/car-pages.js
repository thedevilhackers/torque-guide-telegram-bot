import { readFileSync } from "node:fs";
import { ecuById } from "../catalog.js";
import { settings } from "../db.js";
import { availableStages, brandsWithVehicles, getVehicle, stageFigures, stageGain, vehicleEntries } from "../vehicles.js";
import { siteOrigin } from "./pages.js";
import { business, faqData, jsonLd, verificationTags } from "./seo.js";

// One page per car in the database (/tuning/toyota-fortuner-28), plus a list of them all (/tuning).
// People search for their own car ("fortuner remap ranchi"), so each page answers that search with
// the car's figures, what a Stage 1 includes and how to book. Pages follow the database, so a car
// added or edited in the admin panel gets its page straight away.
//
// The wording stays factual: figures are estimates for healthy, standard cars, no price is promised
// before the ECU is checked, emissions equipment stays in place, and there are no dyno claims.

const TEMPLATE = readFileSync(new URL("./templates/car.html", import.meta.url), "utf8");

export const CARS_PATH = "/tuning";

const escapeHtml = (value) => String(value ?? "").replace(/[&<>"']/g, (char) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char]);

// Vehicle ids use letters, digits, "_" and "-"; addresses use "-" only.
export const carSlug = (id) => String(id).replace(/_/g, "-");
export const carPath = (id) => `${CARS_PATH}/${carSlug(id)}`;

export function vehicleBySlug(slug) {
  const entry = vehicleEntries().find((candidate) => carSlug(candidate.id) === slug);
  return entry ? getVehicle(entry.id) : undefined;
}

const FUEL = { petrol: "petrol", diesel: "diesel" };
const ASPIRATION = { turbo: "turbo", supercharged: "supercharged", naturally_aspirated: "naturally aspirated" };

// "Toyota Fortuner 2.8". When another car has the same make and model (two generations of a Polo,
// say), the generation and years are added so every page has its own name.
export function carLabel(vehicle) {
  const base = `${vehicle.brand} ${vehicle.model}`;
  const twins = vehicleEntries().filter((entry) => entry.brand === vehicle.brandId && entry.model === vehicle.model).length;
  if (twins < 2) return base;
  return [base, vehicle.generation, vehicle.years && `(${vehicle.years})`].filter(Boolean).join(" ");
}

const describeEngine = (vehicle) => [vehicle.engine, [ASPIRATION[vehicle.aspiration], FUEL[vehicle.fuel]].filter(Boolean).join(" ")].filter(Boolean).join(", ");
const signed = (value) => (value > 0 ? `+${value}` : String(value));

function whatsappLink(text) {
  const number = String(settings().whatsappNumber ?? "").replace(/\D/g, "");
  return number ? `https://wa.me/${number}?text=${encodeURIComponent(text)}` : "";
}

export function fill(values) {
  return TEMPLATE.replace(/\{\{(\w+)\}\}/g, (match, key) => (key in values ? values[key] : match)).replace("</head>", () => `${verificationTags()}\n</head>`);
}

function breadcrumbs(origin, trail) {
  return {
    "@context": "https://schema.org",
    "@type": "BreadcrumbList",
    itemListElement: trail.map(([name, path], index) => ({ "@type": "ListItem", position: index + 1, name, item: `${origin}${path}` }))
  };
}

// Questions for one car, answered from its own figures.
export function carFaqs(vehicle) {
  const label = carLabel(vehicle);
  const { businessName, address } = settings();
  const gain = stageGain(vehicle, 1);
  const s1 = stageFigures(vehicle, 1);
  const items = [
    [
      `How much power does a Stage 1 remap add to the ${label}?`,
      `About ${signed(gain.hp)} hp and ${signed(gain.nm)} Nm on a healthy, standard car: ${vehicle.stock.hp} → ${s1.hp} hp and ${vehicle.stock.nm} → ${s1.nm} Nm (${signed(gain.hpPercent)}% power, ${signed(gain.nmPercent)}% torque). These are estimates; the real result depends on the car's condition and fuel.`
    ],
    [
      `Where can I get my ${label} tuned in Ranchi?`,
      `At the ${businessName} workshop${address ? `: ${address}` : " in Argora, Ranchi"}. Message us on WhatsApp with your car's year and we'll book a time. Drivers from Jamshedpur, Dhanbad, Bokaro and the rest of Jharkhand come to us by appointment.`
    ],
    [
      `How much does a ${label} remap cost?`,
      "It depends on the car's ECU and software version, so we check yours first and tell you the price before any work starts. Send the year and engine on WhatsApp for a quote."
    ],
    [
      `Can my ${label} go back to standard?`,
      "Yes. We save the original file from your ECU before writing the tune, so we can put it back whenever you need, for example before you sell the car."
    ]
  ];
  const later = availableStages(vehicle).filter((stage) => stage > 1);
  if (later.length) {
    const figures = later.map((stage) => `Stage ${stage}: ${stageFigures(vehicle, stage).hp} hp and ${stageFigures(vehicle, stage).nm} Nm`).join("; ");
    items.push([`What about Stage 2 and Stage 3 for the ${label}?`, `They add hardware to the software, with a calibration to match. Estimated figures: ${figures}. We check the car and talk you through the parts before any build.`]);
  }
  items.push(
    vehicle.fuel === "diesel"
      ? ["Do you remove DPF, EGR or AdBlue systems?", "No. We keep all emissions equipment in place and working, and we don't remove immobilisers."]
      : ["Do I need to change any parts for Stage 1?", "No. Stage 1 is software only: the engine, turbo and emissions equipment stay as they are, and we keep your original file."]
  );
  return items;
}

function figuresTable(vehicle) {
  const rows = [["Standard", vehicle.stock.hp, vehicle.stock.nm, ""]];
  for (const stage of availableStages(vehicle)) {
    const figures = stageFigures(vehicle, stage);
    const gain = stageGain(vehicle, stage);
    rows.push([`Stage ${stage}`, figures.hp, figures.nm, `${signed(gain.hp)} hp · ${signed(gain.nm)} Nm`]);
  }
  const body = rows.map(([name, hp, nm, gain]) => `<tr><th scope="row">${name}</th><td>${hp} hp</td><td>${nm} Nm</td><td>${gain}</td></tr>`).join("\n            ");
  return `<table class="car-figures">
          <caption class="visually-hidden">Estimated power and torque by stage</caption>
          <thead><tr><th scope="col">Stage</th><th scope="col">Power</th><th scope="col">Torque</th><th scope="col">Gain</th></tr></thead>
          <tbody>
            ${body}
          </tbody>
        </table>`;
}

function related(vehicle) {
  const others = vehicleEntries().filter((entry) => entry.brand === vehicle.brandId && entry.id !== vehicle.id).slice(0, 12).map((entry) => getVehicle(entry.id));
  if (!others.length) return "";
  const links = others.map((other) => `<a href="${carPath(other.id)}">${escapeHtml(carLabel(other))}</a>`).join("\n          ");
  return `<nav class="area-links reveal" aria-label="More ${escapeHtml(vehicle.brand)} cars">
          <span class="area-links-label">More ${escapeHtml(vehicle.brand)}</span>
          ${links}
          <a href="${CARS_PATH}">All cars we tune</a>
      </nav>`;
}

export function renderCarPage(req, slug) {
  const vehicle = vehicleBySlug(slug);
  if (!vehicle?.tunable) return null;
  const origin = siteOrigin(req);
  const path = carPath(vehicle.id);
  const label = carLabel(vehicle);
  const s1 = stageFigures(vehicle, 1);
  const gain = stageGain(vehicle, 1);
  const engine = describeEngine(vehicle);
  const ecuNames = (vehicle.ecus ?? []).map((id) => ecuById(id)?.title).filter(Boolean);
  const faqs = carFaqs(vehicle);
  const chart = `/api/vehicles/${encodeURIComponent(vehicle.id)}/graph.png?stage=1`;
  const book = whatsappLink(`Hello ${settings().businessName}, I'd like to book tuning for my ${label}. Year: `);

  // Search results show about 60–70 characters, so the business name is left off long titles.
  const headline = `${label} ECU Tuning in Ranchi: ${vehicle.stock.hp} → ${s1.hp} hp`;
  const title = headline.length + settings().businessName.length + 3 <= 70 ? `${headline} · ${settings().businessName}` : headline.length <= 70 ? headline : `${label} Tuning Ranchi: ${vehicle.stock.hp} → ${s1.hp} hp`;
  // Search results show about 155–160 characters of a description: the longest version that fits.
  const figures = `${vehicle.stock.hp} → ${s1.hp} hp, ${vehicle.stock.nm} → ${s1.nm} Nm (est.)`;
  const description = [
    `${label} Stage 1 remap in Ranchi: ${figures}. Health check first, original file saved, emissions kept. Book on WhatsApp.`,
    `${label} Stage 1 remap in Ranchi: ${figures}. Health check first, original file saved. Book on WhatsApp.`,
    `${label} Stage 1 remap in Ranchi: ${figures}. Book on WhatsApp.`,
    `${label} Stage 1 remap in Ranchi: ${figures}.`
  ].find((text) => text.length <= 160) ?? `${label} Stage 1 remap in Ranchi: ${figures}.`;

  const facts = [
    ["Engine", engine],
    ...(vehicle.generation ? [["Generation", vehicle.generation]] : []),
    ...(vehicle.years ? [["Years", vehicle.years]] : []),
    ...(ecuNames.length ? [["ECU", ecuNames.join(", ")]] : [])
  ];

  const main = `
    <section class="container tools-hero city-hero" aria-labelledby="car-title">
      <p class="eyebrow reveal"><a href="${CARS_PATH}">Cars we tune</a> · ${escapeHtml(vehicle.brand)}</p>
      <h1 class="headline reveal" id="car-title" data-car-name="${escapeHtml(label)}">${escapeHtml(label)} tuning in Ranchi.</h1>
      <p class="lead reveal">A Stage 1 ECU remap takes the ${escapeHtml(`${vehicle.engine} ${FUEL[vehicle.fuel] ?? ""}`.trim())} from ${vehicle.stock.hp} to ${s1.hp} hp and from ${vehicle.stock.nm} to ${s1.nm} Nm, estimated for a healthy, standard car. Done at our workshop in Argora, Ranchi.</p>
      <div class="cta-row reveal" data-car-actions>
        ${book ? `<a class="btn btn-whatsapp" href="${escapeHtml(book)}" target="_blank" rel="noopener" data-track="book">Book on WhatsApp</a>` : ""}
        <a class="link-arrow" href="/#car=${encodeURIComponent(vehicle.id)}">Power graph for every stage</a>
      </div>
      <div class="stat-tiles reveal">
        <div class="stat-tile"><div class="label">Power, Stage 1</div><div class="value">${s1.hp}<small>hp</small></div><div class="delta"><strong>${signed(gain.hp)} hp</strong> · ${signed(gain.hpPercent)}% over ${vehicle.stock.hp} hp</div></div>
        <div class="stat-tile"><div class="label">Torque, Stage 1</div><div class="value">${s1.nm}<small>Nm</small></div><div class="delta"><strong>${signed(gain.nm)} Nm</strong> · ${signed(gain.nmPercent)}% over ${vehicle.stock.nm} Nm</div></div>
      </div>
    </section>

    <section class="section container" aria-labelledby="figures-title">
      <header class="section-head reveal">
        <p class="eyebrow">${escapeHtml(label)}</p>
        <h2 class="headline" id="figures-title">The figures, stage by stage.</h2>
        <p class="lead">Estimated for a healthy, standard car. The real result depends on its condition and fuel, and we log every tune on the road to check it.</p>
      </header>
      <div class="car-layout reveal">
        <figure class="car-chart">
          <img src="${chart}" width="1200" height="800" loading="lazy" alt="Power and torque graph for the ${escapeHtml(label)}, standard and Stage 1">
        </figure>
        <div>
        ${figuresTable(vehicle)}
          <dl class="car-facts">
            ${facts.map(([term, value]) => `<div><dt>${term}</dt><dd>${escapeHtml(value)}</dd></div>`).join("\n            ")}
          </dl>
          <a class="link-arrow" href="/tools#car=${encodeURIComponent(vehicle.id)}">Can we read its ECU? Tool support</a>
        </div>
      </div>
    </section>

    <section class="section container" aria-labelledby="included-title">
      <header class="section-head reveal">
        <p class="eyebrow">Every Stage 1</p>
        <h2 class="headline" id="included-title">What's included.</h2>
      </header>
      <ul class="tool-grid">
          <li class="tool-card reveal"><h3>Health check</h3><p>We scan for faults and check the car's condition before we tune it.</p></li>
          <li class="tool-card reveal"><h3>Original file saved</h3><p>Your standard software is kept, so the car can go back to stock at any time.</p></li>
          <li class="tool-card reveal"><h3>Emissions kept</h3><p>DPF, EGR, AdBlue and catalysts stay in place and working.</p></li>
          <li class="tool-card reveal"><h3>Road-tested</h3><p>We log the tune on the road and check boost, fuelling and temperatures.</p></li>
      </ul>
    </section>

    <section class="section container faq" id="faq" aria-labelledby="faq-title">
      <header class="section-head reveal">
        <p class="eyebrow">Questions</p>
        <h2 class="headline" id="faq-title">${escapeHtml(label)} tuning: your questions.</h2>
      </header>
      <div class="faq-list">
          ${faqs.map(([question, answer]) => `<details class="faq-item reveal"><summary>${escapeHtml(question)}</summary><p>${escapeHtml(answer)}</p></details>`).join("\n          ")}
      </div>
      ${related(vehicle)}
    </section>`;

  const service = {
    "@context": "https://schema.org",
    "@type": "Service",
    name: `${label} ECU tuning in Ranchi`,
    serviceType: "ECU remapping",
    description,
    provider: { "@id": `${origin}/#business` },
    areaServed: [{ "@type": "City", name: "Ranchi" }, { "@type": "State", name: "Jharkhand" }],
    url: `${origin}${path}`
  };
  const data = [business(origin), service, breadcrumbs(origin, [["Home", "/"], ["Cars we tune", CARS_PATH], [label, path]]), faqData(faqs)];

  return fill({
    title: escapeHtml(title),
    description: escapeHtml(description),
    url: escapeHtml(`${origin}${path}`),
    image: escapeHtml(`${origin}${chart}`),
    imageWidth: "1200",
    imageHeight: "800",
    imageAlt: escapeHtml(`${label}: standard vs Stage 1 power and torque`),
    structuredData: data.map(jsonLd).join("\n  "),
    main
  });
}

export function renderCarIndex(req) {
  const origin = siteOrigin(req);
  const cars = vehicleEntries().map((entry) => getVehicle(entry.id)).filter((vehicle) => vehicle?.tunable);
  const groups = brandsWithVehicles()
    .map((brand) => ({ brand, cars: cars.filter((vehicle) => vehicle.brandId === brand.id) }))
    .filter((group) => group.cars.length);
  const title = `Cars We Tune in Ranchi: ${cars.length} Models · ${settings().businessName}`;
  const description = `Stage 1–3 ECU tuning in Ranchi for ${cars.length} petrol and diesel cars, SUVs and pickups, from Maruti to Mercedes, with each car's estimated gains.`;
  const sections = groups
    .map(
      ({ brand, cars: list }) => `
      <section class="car-brand reveal" aria-labelledby="brand-${escapeHtml(brand.id)}">
        <h2 id="brand-${escapeHtml(brand.id)}">${escapeHtml(brand.title)}</h2>
        <ul>
          ${list
            .map((vehicle) => `<li><a href="${carPath(vehicle.id)}"><span>${escapeHtml(carLabel(vehicle).replace(`${vehicle.brand} `, ""))}</span><small>${escapeHtml(vehicle.engine)} · ${vehicle.stock.hp} → ${stageFigures(vehicle, 1).hp} hp</small></a></li>`)
            .join("\n          ")}
        </ul>
      </section>`
    )
    .join("\n");
  const main = `
    <section class="container tools-hero city-hero" aria-labelledby="cars-title">
      <p class="eyebrow reveal">Ranchi, Jharkhand</p>
      <h1 class="headline reveal" id="cars-title">Cars we tune in Ranchi.</h1>
      <p class="lead reveal">${cars.length} petrol and diesel cars, SUVs and pickups, with each one's estimated Stage 1 gain. Pick yours to see its figures, or search for it on the <a href="/#find">car finder</a>.</p>
    </section>
    <section class="section container car-index" aria-label="Cars by make">
      ${sections}
    </section>`;
  const data = [business(origin), breadcrumbs(origin, [["Home", "/"], ["Cars we tune", CARS_PATH]])];
  return fill({
    title: escapeHtml(title),
    description: escapeHtml(description),
    url: escapeHtml(`${origin}${CARS_PATH}`),
    image: escapeHtml(`${origin}/brand/share.jpg`),
    imageWidth: "1200",
    imageHeight: "630",
    imageAlt: "Unity Motorsports Performance: car tuning and ECU remapping in Ranchi",
    structuredData: data.map(jsonLd).join("\n  "),
    main
  });
}

// For the sitemap.
export const carPaths = () => vehicleEntries().filter((entry) => getVehicle(entry.id)?.tunable).map((entry) => carPath(entry.id));
