// Service pages: one per thing people search for ("ecu remapping ranchi", "ceramic coating ranchi",
// "diesel tuning"). Facts come from The Tuning Book (outputs/booklet): gains are typical estimates for
// healthy, standard cars, there's no dyno, prices follow an ECU check, and emissions equipment, the
// immobiliser and safety systems are never touched.

const DATE = "2026-12-26";

export const SERVICE_PAGES = [
  {
    path: "/ecu-remapping-ranchi",
    title: "ECU Remapping in Ranchi: Stage 1, 2 & 3 | Unity Performance",
    description: "ECU remapping in Ranchi for petrol and diesel cars: health check first, original file saved, emissions kept, every tune road-logged. Book on WhatsApp.",
    eyebrow: "Service",
    h1: "ECU remapping in Ranchi.",
    lead: "Your car's ECU decides its power. From the factory it's set for the worst fuel and hottest weather it might ever meet. We recalibrate it for your engine, your fuel and the way you drive, at our workshop in Argora, Ranchi.",
    serviceType: "ECU remapping",
    sections: [
      { h: "What a remap changes", p: ["The ECU is a small computer that reads the sensors hundreds of times a second and sets boost, fuel and spark from its maps. A remap rewrites those maps: hundreds of values, built for one car and checked with data logs, not a generic file."], ul: ["Turbo petrol: boost through the mid-range, ignition timing for your fuel's octane, torque limits and a smoother pedal map.", "Turbo diesel: fuel quantity only where there's air to burn it, rail pressure, timing and turbo vane control, with a smoke limit so there's no black smoke.", "Automatics and DCTs: an optional gearbox (TCU) tune to match."] },
      { h: "What you'll feel", ul: ["A much stronger mid-range, roughly 1,800–4,500 rpm.", "Quicker overtakes on NH-33 and Ring Road, often without a downshift.", "Easier climbs with a full car and the AC on, from Patratu to Netarhat.", "The same easy car at walking pace in Main Road traffic."] },
      { h: "Typical gains", p: ["Turbo petrol engines usually gain about 20% at Stage 1 and turbo diesels 15–20%. Non-turbo petrol engines gain much less, about 3–8%, and we'll tell you honestly if it isn't worth it. Search your car on the website to see its estimated figures for every stage."] },
      { h: "How every tune is done", steps: ["Consultation on WhatsApp: car, engine, year, kilometres, fuel and how you drive.", "Health check: a fault scan of every module, live data and visual checks.", "A baseline road log before we touch anything.", "Read the ECU and save your original file under your car's record.", "Calibrate by hand for your engine, fuel and gearbox, then write it with a battery supply connected.", "Road logs at full load against our limits, refined until every run is clean.", "Handover: we explain what changed and show you the logs."] }
    ],
    faqs: [
      ["How much does ECU remapping cost in Ranchi?", "It depends on the car and its ECU, so we check yours first and tell you the price before any work starts. Send your car's model, year and fuel on WhatsApp for a free estimate."],
      ["How long does a remap take?", "Most Stage 1 remaps are finished the same day. If your car needs a repair first, we tell you, with the cost, before we begin."],
      ["Can my car go back to stock?", "Yes. We save your original file and can write it back whenever you want, for example before you sell the car."],
      ["Do you use a dyno?", "No. We tune and verify with road logs from your own car. Our power figures are estimates for healthy, standard cars, and we say so."]
    ],
    cars: ["toyota_fortuner_28", "hyundai_creta_15t", "mahindra_thar_22d", "mahindra_xuv700_22d", "vw_polo_10tsi", "tata_nexon_12t"],
    related: ["/stage-1-tuning", "/stage-2-tuning", "/diesel-tuning", "/guides/what-is-ecu-remapping", "/guides/is-ecu-remapping-safe"],
    cta: "Hello, I'd like an ECU remap estimate. My car is: ",
    published: DATE
  },
  {
    path: "/stage-1-tuning",
    title: "Stage 1 Tuning: Software-Only Power Gains | Unity Performance",
    description: "Stage 1 tuning is software only: about +20% on turbo petrol and +15–20% on diesel, original file saved, done in a day at our Ranchi workshop.",
    eyebrow: "Service",
    h1: "Stage 1 tuning: the same car, unlocked.",
    lead: "Nothing added and nothing removed. Stage 1 recalibrates the ECU on standard hardware, and it's where most customers start.",
    serviceType: "Stage 1 ECU tuning",
    sections: [
      { h: "At a glance", ul: ["Typical gain: about +20% power on turbo petrol, +15–20% power and torque on diesel.", "Parts: none. A health check comes first.", "Time: usually one day.", "Your original file is saved, so the car can go back to stock at any time.", "Catalyst, DPF, EGR and AdBlue stay fitted and working."] },
      { h: "Petrol and diesel are tuned differently", p: ["On a turbo petrol we raise boost through the mid-range within the turbo's safe speed, optimise spark timing for your fuel's octane with knock control fully active, and run a slightly richer mixture at full load to keep pistons and the catalyst cool.", "On a turbo diesel we add fuel only where there's air to burn it, raise rail pressure slightly for a finer spray, adjust timing for lower exhaust temperatures and bring the turbo's boost in earlier."] },
      { h: "Fuel matters", p: ["We tune for the fuel you actually use. Regular petrol in India is 91 RON; premium is 95 and some pumps sell 100. If you choose premium for more power, the tune is built for it, so keep using it. E20 tunes make the most of its octane."] }
    ],
    faqs: [
      ["Will Stage 1 affect my mileage?", "Driven the same way, most cars use about the same fuel, and some diesels use slightly less at a steady cruise. Use the extra power often and you'll use more."],
      ["Is Stage 1 safe on an automatic?", "Yes, with torque limits matched to the gearbox. On some automatics and DCTs we also recommend a gearbox (TCU) tune."],
      ["Do I need Stage 1 before Stage 2?", "No. Stage 2 comes with its own calibration. Many customers start with Stage 1 and add parts later."]
    ],
    cars: ["toyota_fortuner_28", "kia_seltos_15t", "mahindra_scorpn_22d", "hyundai_verna_15t", "vw_virtus_10", "hyundai_i20_10t"],
    related: ["/stage-2-tuning", "/ecu-remapping-ranchi", "/ethanol-tuning", "/guides/stage-1-vs-stage-2-vs-stage-3"],
    cta: "Hello, I'd like to book Stage 1 tuning. My car is: ",
    published: DATE
  },
  {
    path: "/stage-2-tuning",
    title: "Stage 2 Tuning: Intercooler, Intake & Downpipe | Unity Performance",
    description: "Stage 2 adds cooler air and a freer exhaust to the software: about +30% on turbo petrol and +25% on diesel, with the catalyst always kept. Ranchi.",
    eyebrow: "Service",
    h1: "Stage 2 tuning: helping the engine breathe.",
    lead: "At Stage 1 power, the factory intercooler, intake and downpipe become the limit. Stage 2 removes those limits and adds a calibration that makes use of them.",
    serviceType: "Stage 2 ECU tuning",
    sections: [
      { h: "At a glance", ul: ["Typical gain: about +30% power on turbo petrol, +25% on diesel.", "Parts: four or five bolt-on upgrades.", "Time: one to two days with parts in stock.", "A catalytic converter, always; on diesels the DPF, EGR and AdBlue stay too."] },
      { h: "The parts, and why", ul: ["A larger intercooler: factory ones heat-soak after a few hard runs or on a 40 °C day, and the ECU pulls timing. A bigger core keeps intake temperature low and steady.", "Intake and silicone boost pipes: a high-flow filter in the factory airbox, and reinforced hoses that don't balloon at higher boost.", "Downpipe with a high-flow catalyst: lower pressure after the turbo means quicker spool and cooler running. We never fit decat pipes.", "Spark plugs one step colder, with a smaller gap, to prevent pre-ignition at higher boost."] },
      { h: "Stage 2 for diesels", p: ["Most modern diesels, from the Fortuner to the Scorpio-N, use a variable-geometry turbo controlled by the ECU. A diesel Stage 2 is mainly a larger intercooler, intake and boost pipes, a clutch check on high-torque manuals such as the Thar and Scorpio, and a calibration logged on the road for exhaust temperature, smoke and rail pressure."] }
    ],
    faqs: [
      ["Which fuel does Stage 2 need?", "Stage 2 and 3 petrol tunes usually need premium (95+ octane) or an ethanol blend. We build the tune for the fuel you'll use."],
      ["Will Stage 2 be loud?", "A little sportier, but we check the sound at idle and at cruise, and exhaust parts must meet noise and emission norms."],
      ["Can you fit parts I already bought?", "Often, yes. Tell us exactly what you have and we'll check it suits your car before fitting."]
    ],
    cars: ["vw_golf7_gti", "skoda_octavia_rs", "hyundai_creta_15t", "mahindra_thar_20t", "toyota_fortuner_28"],
    related: ["/stage-1-tuning", "/stage-3-tuning", "/guides/intercooler-intake-downpipe-explained", "/guides/stage-1-vs-stage-2-vs-stage-3"],
    cta: "Hello, I'd like to know about Stage 2 for my car: ",
    published: DATE
  },
  {
    path: "/stage-3-tuning",
    title: "Stage 3 Tuning: Turbo Upgrades & Full Builds | Unity Performance",
    description: "Stage 3: a hybrid or bigger turbo, uprated fuel system and clutch, and a calibration written from scratch. About +50% on turbo petrol. Ranchi.",
    eyebrow: "Service",
    h1: "Stage 3: the full build.",
    lead: "A bigger turbo, the fuel to feed it, a clutch to hold it, and a calibration written from scratch to tie it together. It's a project, planned and agreed in writing before we start.",
    serviceType: "Stage 3 turbo upgrade and tuning",
    sections: [
      { h: "At a glance", ul: ["Typical gain: about +50% on turbo petrol, +35–40% on diesel.", "Parts: turbo plus fuel system, clutch and cooling as needed.", "Time: days to weeks, depending on parts."] },
      { h: "Before every Stage 3", ul: ["Compression and leak-down test.", "Turbo oil feed, drain and mounts inspected.", "Driveline, mounts and brakes checked.", "Power target, parts and budget agreed in writing."] },
      { h: "Hybrid or bigger turbo?", p: ["A hybrid turbo keeps the factory housings with a larger compressor wheel and upgraded internals: it bolts on, boost arrives a little later and there's much more top end, the best balance for road cars. A larger-frame turbo makes the most power but builds boost later and needs more supporting parts, best for dedicated project cars."] },
      { h: "What comes with it", ul: ["Fuel: an uprated pump and larger injectors, so the mixture never runs lean.", "Clutch: higher clamping force; for most road cars, an uprated organic clutch.", "Cooling and brakes: radiator, oil cooler and uprated pads and fluid as needed. Stopping comes first."] }
    ],
    faqs: [
      ["Is Stage 3 right for a daily car?", "It can be, with a hybrid turbo. Expect more sound, a firmer clutch and shorter service intervals. We'll talk it through honestly first."],
      ["Does Stage 3 need engine internals?", "Very high targets can need stronger rods and pistons. We'll tell you if yours does before you commit."]
    ],
    cars: ["vw_golf7_gti", "skoda_octavia_rs", "toyota_fortuner_28", "mahindra_xuv700_22d"],
    related: ["/stage-2-tuning", "/guides/hybrid-vs-bigger-turbo", "/guides/looking-after-a-tuned-car"],
    cta: "Hello, I'm planning a Stage 3 build. My car is: ",
    published: DATE
  },
  {
    path: "/diesel-tuning",
    title: "Diesel Tuning & Remapping in Ranchi | Unity Performance",
    description: "Diesel remapping for Fortuner, Thar, Scorpio-N, XUV700, Creta and more: more torque for climbs and towing, no black smoke, DPF, EGR and AdBlue kept.",
    eyebrow: "Service",
    h1: "Diesel tuning in Ranchi.",
    lead: "A diesel's power comes from how much fuel is injected, and the turbo must supply enough air to burn it cleanly. We tune both together, for strong, clean pull on Jharkhand's ghats and highways.",
    serviceType: "Diesel ECU remapping",
    sections: [
      { h: "What changes", ul: ["Fuel quantity: more only where there's air to burn it, so no black smoke.", "Rail pressure: raised slightly for a finer spray and cleaner burn.", "Timing: adjusted for efficiency and lower exhaust temperatures.", "Boost (VGT): more boost, earlier, within the turbo's limits.", "Torque limits per gear, to protect the clutch and gearbox."] },
      { h: "DPF, EGR and AdBlue stay", p: ["They're legal requirements on BS6 cars, and removing them raises pollution. A healthy DPF doesn't hold back Stage 1 or Stage 2 power. If yours is blocked or overloaded, we regenerate or clean it so it works as designed."] },
      { h: "What we log on diesels", p: ["Boost and vane position, rail pressure target against actual, injection quantity, lambda (smoke), exhaust gas temperature, DPF soot load and pressure, and intake and coolant temperature."] }
    ],
    faqs: [
      ["Will a diesel remap help with towing and climbs?", "Yes: diesels gain most of their torque in the mid-range, which is what you use towing, overtaking and climbing ghats."],
      ["Will my diesel use more fuel?", "Driven the same way, about the same, and some diesels use slightly less at a steady cruise."],
      ["Do you remove DPF or EGR?", "No, never. We keep all emissions equipment fitted and working."]
    ],
    cars: ["toyota_fortuner_28", "mahindra_thar_22d", "mahindra_scorpn_22d", "mahindra_xuv700_22d", "hyundai_creta_crdi", "tata_harrier_20", "tata_nexon_15d", "toyota_hilux_28b", "ford_endeavour_20"],
    related: ["/ecu-remapping-ranchi", "/guides/diesel-tuning-dpf-egr-adblue", "/stage-2-tuning"],
    cta: "Hello, I'd like a diesel tuning estimate. My car is: ",
    published: DATE
  },
  {
    path: "/gearbox-tuning",
    title: "Gearbox (TCU) Tuning for Automatics & DCTs | Unity Performance",
    description: "Gearbox tuning for automatics and dual-clutch (DCT/DSG) gearboxes: torque limits, shift points and clamping pressure matched to your new power. Ranchi.",
    eyebrow: "Service",
    h1: "Gearbox (TCU) tuning.",
    lead: "Many automatics limit engine torque to protect themselves and shift early for economy. A TCU tune matches the gearbox to the engine's new power, within its real capacity.",
    serviceType: "Transmission (TCU) tuning",
    sections: [
      { h: "What a TCU tune does", ul: ["Raises the gearbox's torque limits within its real capacity.", "On dual-clutch boxes (DCT/DSG), raises clutch clamping pressure so the clutches can't slip.", "Firmer, quicker shifts when you drive hard, and smooth in traffic.", "Kick-down and shift points matched to the new power band."] },
      { h: "Know the limits", p: ["Some gearboxes, such as dry-clutch DCTs, have firm limits. We'll tell you the safe ceiling for yours before we tune the engine above it."] }
    ],
    faqs: [
      ["Do I need a gearbox tune with Stage 1?", "Not always. On some automatics and DCTs we recommend it so the gearbox doesn't cut torque or slip. We'll advise for your car."],
      ["Is it smooth in daily driving?", "Yes. Gentle driving stays close to stock; the changes show when you drive harder."]
    ],
    cars: ["vw_golf7_gti", "skoda_octavia_rs", "vw_virtus_10", "kia_seltos_15t", "hyundai_creta_15t"],
    related: ["/stage-1-tuning", "/ecu-remapping-ranchi"],
    cta: "Hello, I'd like to ask about gearbox tuning for my car: ",
    published: DATE
  },
  {
    path: "/ethanol-tuning",
    title: "Ethanol Tuning in India: E20, E27, E30 & E85 | Unity Performance",
    description: "Ethanol and flex-fuel tuning for E20 to E85: tuned at our Ranchi workshop, or as files for workshops anywhere in India. Real builds: Polo, Kodiaq, Maruti.",
    eyebrow: "Service · all India",
    h1: "Ethanol tuning, from E20 to E85.",
    lead: "India is moving to ethanol-blended petrol, and ethanol can be very good for a turbo engine, as long as the tune knows it's there. We tune for E20, E27, E30 and E85 at our workshop in Ranchi, and supply ethanol calibrations to tuners and workshops across India.",
    serviceType: "Ethanol and flex-fuel tuning",
    area: "India",
    sections: [
      { h: "Why ethanol helps", ul: ["High octane: pure ethanol rates around 108 RON, so it resists knock and allows more timing and boost.", "Cooling: it absorbs a lot of heat as it evaporates, cooling the air in the cylinder.", "A cleaner burn: ethanol carries its own oxygen."] },
      { h: "What it needs", ul: ["More fuel: ethanol carries about a third less energy than petrol. E20 needs a few percent more; E85 about a third more.", "A fuel system that keeps up at higher blends: pump, injectors and rail pressure are checked in the logs.", "Compatible seals and hoses: older cars weren't all built for E20, so we check yours."] },
      { h: "Ethanol builds from our workshop", ul: ["Polo 1.0 TSI: Stage 1+ ethanol tune, about 140 hp.", "Skoda Kodiaq: E27 fuel with Stage 1.", "Maruti Suzuki: Stage 1+ on E30.", "Maruti Ciaz: Stage 1+ on E20 fuel."] },
      { h: "Anywhere in India", p: ["Drive to Ranchi and we tune the car here, usually in a day. Or, if a local tuner or workshop reads your ECU with Autotuner, KESS3, KTAG, Flex or CMDFlash, they can order an ethanol calibration from our online file service: they name the blend, and every file is checked by hand before it goes back."] },
      { h: "Which blend?", p: ["E20 is now at most pumps, and most new cars are built for it; an E20 calibration makes the most of its octane. E27 and E30 give more power but need a fuel system and seals that cope, and a steady supply of that blend. E85 is the most powerful and the most demanding: a full flex-fuel build. We'll tell you honestly which blend suits your car and where you fill up."] }
    ],
    images: [
      { src: "/gallery/polo-1-0-tsi-ethanol.webp", alt: "Volkswagen Polo 1.0 TSI with a Stage 1+ ethanol tune, about 140 hp" },
      { src: "/gallery/kodiaq-e27-stage1.webp", alt: "Skoda Kodiaq tuned for E27 ethanol fuel with Stage 1" },
      { src: "/gallery/maruti-e30-tune.webp", alt: "Maruti Suzuki with a Stage 1+ E30 ethanol tune" },
      { src: "/gallery/ciaz-e20-tune.webp", alt: "Maruti Ciaz with a Stage 1+ tune on E20 fuel" }
    ],
    faqs: [
      ["Is my car OK on E20?", "Most new cars are built for E20. For older cars we check seals, hoses and the fuel system first."],
      ["Do I get more power from ethanol?", "With a tune built for the blend, yes: the calibration uses its octane and cooling and keeps the mixture right. Without one, the car only adjusts for the extra fuel it needs."],
      ["Can I get an ethanol tune outside Jharkhand?", "Yes. Your local tuner can order an ethanol file for your car from our online file service, or you can drive to our Ranchi workshop by appointment."],
      ["What if I switch back to regular petrol?", "Tell us. A tune built for a high blend should be changed before you go back to plain petrol; E20 calibrations run on E20 at the pump."]
    ],
    cars: ["vw_polo_10tsi", "vw_virtus_10", "skoda_octavia_14tsi", "hyundai_i20_10t", "tata_nexon_12t", "hyundai_creta_15t"],
    related: ["/files", "/stage-1-tuning", "/guides/e20-petrol-and-tuning", "/stage-2-tuning"],
    cta: "Hello, I'd like an ethanol tune. My car and the blend I use: ",
    published: DATE
  },
  {
    path: "/ceramic-coating-ranchi",
    title: "Ceramic Coating in Ranchi | Unity Performance, Argora",
    description: "Ceramic coating in Ranchi: paint cleaned, decontaminated and corrected first, then a hard, glossy, water-repelling coat that makes washing easier.",
    eyebrow: "Service",
    h1: "Ceramic coating in Ranchi.",
    lead: "A ceramic coating bonds a hard, glossy layer to your paint. Water beads and rolls off, dirt washes away more easily, and the shine lasts far longer than wax.",
    serviceType: "Ceramic coating",
    sections: [
      { h: "How we coat a car", steps: ["Wash and decontaminate: tar, iron fallout and old wax off.", "Paint correction: swirls and light scratches polished out, because a coating locks in whatever is underneath.", "Panel wipe so the coating bonds to bare, clean paint.", "Coating applied panel by panel and left to cure indoors.", "Care tips at handover: how to wash it so it lasts."] },
      { h: "What it helps with in Ranchi", ul: ["Summer sun: protection against fading.", "Monsoon dust and mud: washes off more easily.", "Bird droppings and tree sap: less time to etch the paint.", "Resale: a car that still shines."] },
      { h: "Good to know", p: ["A coating isn't a force field: it doesn't stop stone chips or deep scratches. How long it lasts depends on the product and how the car is washed; we'll tell you for the package you choose, and the price, after seeing the car."] }
    ],
    faqs: [
      ["How long does ceramic coating take?", "Usually one to two days including paint correction and curing, depending on the car's condition."],
      ["Ceramic coating or wax?", "Wax looks good for weeks; a coating lasts much longer and makes washing easier. See our guide for the full comparison."],
      ["Do you do detailing too?", "Yes: interior and exterior detailing and servicing at the same workshop."]
    ],
    related: ["/car-detailing-ranchi", "/guides/ceramic-coating-explained", "/offers"],
    cta: "Hello, I'd like a ceramic coating quote. My car is: ",
    published: DATE
  },
  {
    path: "/car-detailing-ranchi",
    title: "Car Detailing & Servicing in Ranchi | Unity Performance",
    description: "Car detailing, washing and servicing in Ranchi at our Argora workshop: interior and exterior detailing, oil changes from budget to premium, health checks.",
    eyebrow: "Service",
    h1: "Car detailing and servicing in Ranchi.",
    lead: "The same workshop that tunes your car keeps it clean and healthy: detailing, washes, oil changes and road-trip health checks, with coffee while you wait.",
    serviceType: "Car detailing and servicing",
    sections: [
      { h: "Detailing and washing", ul: ["Exterior wash and decontamination.", "Interior detailing: seats, carpets, dashboard and glass.", "Paint correction and ceramic coating on request."] },
      { h: "Servicing", ul: ["Engine oil changes, from budget to premium: you choose.", "Road-trip health check before a long drive: a fault scan, tyres, brakes, coolant and battery.", "Fully synthetic oil to your engine's specification for tuned cars."] },
      { h: "This month's offers", p: ["See the offers page for current service and wash offers, such as a free smaller service with a booked one."] }
    ],
    faqs: [
      ["Do you service cars that aren't tuned?", "Yes. Any petrol or diesel car is welcome for detailing, washing and servicing."],
      ["Can I wait while the car is done?", "For washes and quick jobs, yes, with coffee on us. Bigger jobs we'll time for you when you book."]
    ],
    related: ["/ceramic-coating-ranchi", "/car-diagnostics-ranchi", "/offers"],
    cta: "Hello, I'd like to book detailing or a service. My car is: ",
    published: DATE
  },
  {
    path: "/car-diagnostics-ranchi",
    title: "Car Diagnostics & Fault Scanning in Ranchi | Unity Performance",
    description: "Car diagnostics in Ranchi: a fault scan of every module, live data, smoke-tested boost leaks and an honest report before any repair or tune.",
    eyebrow: "Service",
    h1: "Car diagnostics and fault scanning in Ranchi.",
    lead: "A warning light, a misfire, a loss of power: we find the cause with a full scan and live data, and tell you what it is and what it costs before we fix anything.",
    serviceType: "Vehicle diagnostics",
    sections: [
      { h: "What we check", ul: ["A fault scan of every module, not just the engine.", "Live data: fuel trims, misfires and sensor readings.", "Battery and charging voltage.", "Plugs and coils (petrol) or injector corrections (diesel).", "Boost leaks, found with a smoke test.", "Intake and exhaust leaks, oil, coolant and belts.", "DPF condition on diesels."] },
      { h: "Tools", p: ["Tuning tools (Autotuner and KESS3) for ECU work, and diagnostic and factory tools for scanning and coding. You can check whether we can read your car's ECU on the Tool support page."] },
      { h: "We never just clear codes", p: ["Stored fault codes are diagnosed and repaired at the cause. Clearing them without a fix only hides the problem."] }
    ],
    faqs: [
      ["My engine light is on. Should I keep driving?", "Drive gently and book a scan soon. If the light flashes, or there's smoke or a big loss of power, stop using full power and message us."],
      ["Do you diagnose before tuning?", "Always. If a car isn't healthy, we don't tune it until it is."]
    ],
    related: ["/ecu-remapping-ranchi", "/guides/how-we-check-every-tune", "/tools"],
    cta: "Hello, I'd like a diagnostic scan. My car is: ",
    published: DATE
  }
];
