// Guides: plain-English answers to the questions people type into Google about tuning and car care.
// Written from The Tuning Book (outputs/booklet); every figure is an estimate or a typical range, and
// none promises a price, a dyno result or anything to do with removing emissions equipment.

const DATE = "2026-12-26";
const g = (slug, fields) => ({ path: `/guides/${slug}`, kind: "guide", published: DATE, eyebrow: "Guide", ...fields });

export const GUIDES = [
  g("what-is-ecu-remapping", {
    title: "What Is ECU Remapping? A Plain-English Guide | Unity Performance",
    description: "What an ECU is, what remapping changes, why factories leave power on the table, and what a careful tuner never touches. A guide from our Ranchi workshop.",
    h1: "What is ECU remapping?",
    lead: "Your car's engine control unit (ECU) is a small computer that decides how much power the engine makes. Remapping rewrites its settings for your engine, your fuel and the way you drive.",
    sections: [
      { h: "Inside the ECU", p: ["Hundreds of times a second the ECU reads the engine's sensors, looks up its maps and sets the boost, the fuel and the spark. Its program and maps live in flash memory. Remapping means reading that memory, changing the maps and writing it back."] },
      { h: "Why factories leave power on the table", ul: ["One engine is sold in many countries, so it's set up for the worst fuel and the hottest weather it might meet.", "Carmakers often sell one engine at two or three power levels. The software sets the difference.", "Settings favour emissions tests, noise limits and long service intervals over response."] },
      { h: "What a remap changes", p: ["On a turbo petrol: boost through the mid-range, ignition timing for your fuel's octane, the fuelling at full load, torque limits and the pedal map. On a turbo diesel: fuel quantity, rail pressure, injection timing and turbo boost, with a smoke limit so fuel never exceeds the air available. A good tune changes hundreds of values, each checked with data logs from the car."] },
      { h: "What a careful tuner never touches", ul: ["Emissions systems: catalyst, DPF, EGR and AdBlue.", "The immobiliser and anti-theft systems.", "Safety systems: ABS, airbags and stability control.", "Odometer readings."] },
      { h: "How much power?", p: ["Turbo petrol engines typically gain about 20% at Stage 1 and turbo diesels 15–20%. Non-turbo petrol engines gain much less, about 3–8%. Figures depend on the car's health and fuel."] }
    ],
    faqs: [["Is remapping the same as chip tuning?", "Yes, in everyday use. Old cars had a replaceable chip; today the ECU is reprogrammed through the diagnostic port or on the bench."], ["Can a remap be undone?", "Yes, if the tuner saved your original file. We always do."]],
    related: ["/ecu-remapping-ranchi", "/guides/stage-1-vs-stage-2-vs-stage-3", "/guides/is-ecu-remapping-safe", "/tuning"]
  }),
  g("stage-1-vs-stage-2-vs-stage-3", {
    title: "Stage 1 vs Stage 2 vs Stage 3 Tuning: What's the Difference?",
    description: "Stage 1 is software only, Stage 2 adds breathing parts, Stage 3 adds a bigger turbo. Typical gains, parts, time and who each stage suits.",
    h1: "Stage 1 vs Stage 2 vs Stage 3.",
    lead: "The stages are steps along one path: software first, then helping the engine breathe, then a bigger turbo with everything it needs.",
    sections: [
      { h: "Stage 1: software only", ul: ["Typical gain: about +20% on turbo petrol, +15–20% on diesel.", "Parts: none, after a health check.", "Time: usually one day.", "Suits: almost everyone who wants a stronger mid-range and quicker overtakes."] },
      { h: "Stage 2: software and breathing", ul: ["Typical gain: about +30% on turbo petrol, +25% on diesel.", "Parts: intercooler, intake and boost pipes, downpipe with a high-flow catalyst, colder plugs.", "Time: one to two days.", "Suits: drivers who want consistent power on hot days and long climbs."] },
      { h: "Stage 3: the full build", ul: ["Typical gain: about +50% on turbo petrol, +35–40% on diesel.", "Parts: a hybrid or bigger turbo, fuel system, clutch and cooling.", "Time: days to weeks.", "Suits: enthusiasts happy with a project, a firmer clutch and shorter service intervals."] },
      { h: "Do you have to go in order?", p: ["No. Each stage has its own calibration, so you can start with Stage 2. Most people start with Stage 1 and add parts later, which is also the cheapest way to find out what you enjoy."] }
    ],
    related: ["/stage-1-tuning", "/stage-2-tuning", "/stage-3-tuning", "/guides/what-is-ecu-remapping"]
  }),
  g("is-ecu-remapping-safe", {
    title: "Is ECU Remapping Safe for Your Engine? An Honest Answer",
    description: "When remapping is safe, when it isn't, and the checks and limits that make the difference: health checks, road logs, knock control and turbo speed limits.",
    h1: "Is ECU remapping safe?",
    lead: "A careful tune within the hardware's limits, on a healthy, well-maintained engine, is reliable. Problems come from aggressive generic files, poor maintenance and ignoring warning signs.",
    sections: [
      { h: "What makes a tune safe", ul: ["A health check first: fault scan of every module, live data, a boost leak test, plugs and coils or injector corrections.", "A file built for the car, its fuel and its parts, not a one-click generic file.", "Road logs at full load, checked against limits set before tuning.", "An honest refusal when a car isn't healthy."] },
      { h: "The limits built into every file", ul: ["Turbo speed kept within the maker's design range.", "Knock control fully active on every cylinder.", "A richer mixture at full load to protect pistons and the catalyst.", "Exhaust temperature and overboost protection kept, with a safe fallback.", "Torque limited in low gears to protect the driveline.", "Power reduction on overheating kept active."] },
      { h: "Warning signs after any tune", p: ["A warning light, smoke, a misfire or a sudden loss of power means stop using full power and get the car checked. A good tuner will want to know."] }
    ],
    faqs: [["Will remapping shorten my engine's life?", "A careful tune on a healthy, well-maintained engine is reliable. Use the right oil, warm the engine up before full power, and service it on time."], ["Is remapping legal in India?", "Modifications must comply with the Motor Vehicles Act and your RTO's rules, and exhaust parts must meet noise and emission norms. Keeping emissions equipment working is part of that."]],
    related: ["/guides/how-we-check-every-tune", "/guides/tuning-warranty-insurance-and-the-law", "/guides/looking-after-a-tuned-car", "/ecu-remapping-ranchi"]
  }),
  g("how-to-choose-a-car-tuner", {
    title: "How to Choose the Best Car Tuner in Ranchi & Jharkhand: 8 Checks",
    description: "Eight questions to ask any tuner in Ranchi or Jharkhand before you hand over your car: health checks, original file, road logs, emissions, honesty about figures.",
    h1: "How to choose the best car tuner in Ranchi and Jharkhand.",
    lead: "The best tuner for your car is the one who checks before they touch it, can show you what they did, and tells you the truth about figures. Ask these eight questions, of us or anyone else.",
    sections: [
      { h: "The eight checks", steps: ["Do they health-check the car first? A tune makes weak coils, leaks and slipping clutches worse.", "Do they save your original file, and will they give you a copy? You should always be able to go back to stock.", "Is the file built for your car, or a generic download? Ask what they change for your engine and fuel.", "Do they log the tune on the road and show you the logs? Boost, timing corrections, fuel and temperatures.", "Are their power figures honest? Without a dyno, figures are estimates; a tuner who says so is telling you the truth.", "Do they keep emissions equipment? A tuner who removes a catalyst, DPF, EGR or AdBlue is breaking the law and polluting.", "Will they tell you when a stage isn't worth it? Non-turbo engines gain little; an honest tuner says so.", "What do their real customers say? Read recent Google reviews and look at real cars they've tuned."] },
      { h: "Red flags", ul: ["“Same file for every car of this model” with no health check.", "Promises of huge gains with no parts.", "Offers to remove emissions equipment or immobilisers.", "No way to put the car back to stock."] },
      { h: "How we answer them", p: ["At Unity Performance in Argora, Ranchi, every tune starts with a health check, your original file is saved under your car's record, the file is built by hand and road-logged, figures are stated as estimates, and emissions equipment stays fitted. Ask us to show you any step."] }
    ],
    related: ["/ecu-remapping-ranchi", "/car-tuning-jharkhand", "/guides/is-ecu-remapping-safe", "/guides/how-we-check-every-tune"]
  }),
  g("e20-petrol-and-tuning", {
    title: "E20 Petrol and Ethanol Tuning: What It Means for Your Car",
    description: "E20 petrol explained: octane, cooling and energy content, what older cars need checking, and how an ethanol tune (E20 to E85) uses the blend.",
    h1: "E20 petrol and ethanol tuning.",
    lead: "India's petrol now contains up to 20% ethanol. For a turbo engine that can be good news, because ethanol resists knock and cools the charge, as long as the tune is built for it.",
    sections: [
      { h: "What changes with ethanol", ul: ["Octane goes up: pure ethanol rates around 108 RON.", "The charge gets cooler: ethanol absorbs heat as it evaporates.", "Energy per litre goes down: ethanol carries about a third less than petrol, so the engine needs more fuel for the same power."] },
      { h: "What it means for your car", p: ["Most new cars are built for E20 and adjust their fuelling by themselves. Older cars may have seals and hoses that weren't designed for it, so they're worth checking. A tune built for E20 uses its extra octane for timing and boost and keeps the mixture right."] },
      { h: "Higher blends: E27, E30 and E85", p: ["Higher blends give more power but need a fuel system that keeps up and a steady supply of the same blend. E85 is a full flex-fuel build. Our builds include a Polo 1.0 TSI on a Stage 1+ ethanol tune (about 140 hp), a Skoda Kodiaq on E27, a Maruti on E30 and a Ciaz on E20."] }
    ],
    faqs: [["Does E20 reduce mileage?", "Slightly, because ethanol has less energy per litre. A tune built for the blend can make the most of its octane."], ["Can I switch between blends?", "Tell your tuner. A calibration built for a high blend should be changed before you go back to plain petrol."]],
    related: ["/ethanol-tuning", "/files", "/stage-1-tuning"]
  }),
  g("diesel-tuning-dpf-egr-adblue", {
    title: "Diesel Tuning with DPF, EGR & AdBlue Kept: How It Works",
    description: "How modern BS6 diesels are tuned with the DPF, EGR and AdBlue working: VGT turbos, rail pressure, smoke limits and what to log.",
    h1: "Diesel tuning with the DPF, EGR and AdBlue kept.",
    lead: "Modern diesels are clean because of their DPF, EGR and AdBlue systems. They're legal requirements on BS6 cars, and a healthy diesel makes strong Stage 1 and Stage 2 power with all of them working.",
    sections: [
      { h: "How a diesel makes power", p: ["A diesel has no throttle and no spark. Its power comes from how much fuel is injected, and the turbo must supply enough air to burn that fuel cleanly. Most modern diesels, from the Fortuner to the Scorpio-N, use a variable-geometry turbo whose vanes the ECU controls, so the tune controls them too."] },
      { h: "No black smoke", p: ["Black smoke is unburnt fuel: wasted power and a sign of a careless tune. A proper diesel calibration adds fuel only where there's air to burn it and sets a smoke limit."] },
      { h: "What to log on a tuned diesel", ul: ["Boost and vane position.", "Rail pressure, target against actual.", "Lambda (smoke) under full load.", "Exhaust gas temperature.", "DPF soot load and pressure."] },
      { h: "A blocked DPF", p: ["A DPF that's overloaded is cleaned or regenerated so it works as designed, never removed. A healthy DPF doesn't hold back Stage 1 or Stage 2 power."] }
    ],
    related: ["/diesel-tuning", "/stage-2-tuning", "/guides/is-ecu-remapping-safe"]
  }),
  g("intercooler-intake-downpipe-explained", {
    title: "Intercooler, Intake & Downpipe Upgrades Explained (Stage 2)",
    description: "Why Stage 2 parts matter: intercooler heat-soak, intake restriction, boost pipes, downpipes with high-flow catalysts and colder spark plugs.",
    h1: "Intercooler, intake and downpipe, explained.",
    lead: "At Stage 1 power the factory breathing parts become the limit. These are the upgrades that make Stage 2 power strong and consistent.",
    sections: [
      { h: "The intercooler", p: ["Squeezing air heats it. The intercooler is a radiator for the air the turbo sends to the engine. Factory ones heat-soak after a few hard runs or on a 40 °C day, and the ECU pulls timing to protect the engine, so power fades. A larger core keeps intake temperature low and steady, run after run."] },
      { h: "Intake and boost pipes", p: ["Any restriction before the turbo makes it spin harder for the same boost. A high-flow filter in the factory airbox keeps cool air flowing; open cone filters often suck in hot air, and in the monsoon they can suck in water. Reinforced silicone boost pipes stop factory hoses ballooning at higher boost."] },
      { h: "Downpipe and high-flow catalyst", p: ["The first section of exhaust after the turbo is often the biggest restriction. A stainless downpipe with a high-flow sports catalyst lets the turbo spool sooner and run cooler, while the catalyst still cleans the exhaust and both oxygen sensors stay. Decat pipes pollute and fail emissions checks."] },
      { h: "Spark plugs", p: ["More boost means more heat in the cylinder. A plug one step colder sheds heat faster and prevents pre-ignition; a slightly smaller gap stops high boost blowing the spark out."] }
    ],
    related: ["/stage-2-tuning", "/guides/stage-1-vs-stage-2-vs-stage-3"]
  }),
  g("hybrid-vs-bigger-turbo", {
    title: "Hybrid Turbo vs Bigger Turbo: Choosing a Stage 3 Upgrade",
    description: "How a turbo works, why turbos fail, and the trade-off between a hybrid turbo and a larger-frame turbo for a Stage 3 build.",
    h1: "Hybrid turbo or bigger turbo?",
    lead: "Stage 3 starts with the turbo, and the choice decides how the car feels: how early boost arrives, against how much power it makes at the top.",
    sections: [
      { h: "How a turbo works", p: ["A turbo is two fans on one shaft. Exhaust spins the turbine, the turbine spins the compressor, and the compressor packs air into the engine at well over 150,000 rpm. The wastegate lets exhaust bypass the turbine, which is how the ECU controls boost."] },
      { h: "Hybrid turbo", p: ["The factory housings with a larger compressor wheel and upgraded turbine and bearings. It bolts on, boost arrives a little later, and there's much more top end: the best balance for road cars."] },
      { h: "Bigger turbo", p: ["A larger-frame turbo makes the most power but builds boost later and needs more supporting parts. Best for dedicated project cars."] },
      { h: "Why turbos fail, and how to prevent it", ul: ["Oil starvation or dirty oil: the right oil, changed on time.", "Overspeeding: turbo speed is limited in every calibration.", "Heat soak: let it idle briefly after hard driving.", "Debris: a good filter and a clean, sealed intake."] }
    ],
    related: ["/stage-3-tuning", "/guides/looking-after-a-tuned-car"]
  }),
  g("looking-after-a-tuned-car", {
    title: "How to Look After a Tuned Car: 8 Habits That Matter",
    description: "Warm-up and cool-down, the right fuel, oil intervals, plugs and filters, dealer visits, tyres and brakes: how to keep a tuned car healthy.",
    h1: "Looking after a tuned car.",
    lead: "A tuned car isn't fragile, but it rewards good habits. These are the ones that matter most.",
    sections: [
      { h: "Eight habits", steps: ["Warm up, cool down: no full power until the oil is warm, about 10 minutes of gentle driving; after hard driving, idle for 30–60 seconds before switching off.", "Use the fuel the tune was built for; if you must use a lower grade, drive gently until the next fill-up.", "Change fully synthetic oil to your engine's specification, sooner than the handbook says.", "Check plugs and coils at every service, and clean or replace the air filter often in dusty months.", "Listen to the car: a warning light, smoke, a misfire or a sudden loss of power means stop using full power.", "Before a dealer visit, tell your tuner: a software update can overwrite the tune.", "Keep tyres at the right pressure and replace worn brake pads early.", "Keep a record of each service; it helps any mechanic and the next owner."] },
      { h: "Once a year", p: ["A quick log check once a year, or whenever you change fuel, parts or how you use the car, catches anything early."] }
    ],
    related: ["/car-detailing-ranchi", "/guides/is-ecu-remapping-safe", "/guides/car-tuning-myths"]
  }),
  g("car-tuning-myths", {
    title: "Car Tuning Myths, Busted: 8 Things People Get Wrong",
    description: "Does tuning always use more fuel? Will it blow the engine? Is decat free power? Eight common car tuning myths and the facts.",
    h1: "Car tuning myths, busted.",
    lead: "Every chai stall has a tuning expert. Here's what they get wrong, and what's actually true.",
    sections: [
      { h: "The myths", ul: ["“Tuning is just turning a knob.” A tune changes hundreds of values across many maps, built for one car and checked with logs.", "“A tuned car always drinks more fuel.” Driven the same way, most cars use about the same. Your right foot decides the rest.", "“More boost always means more power.” Past a turbo's sweet spot, extra boost mostly makes hot air.", "“Premium petrol adds power to any car.” Only if the engine and tune can use the extra octane.", "“Tuning will blow up my engine.” Reckless tuning can. A careful tune within the hardware's limits, on a healthy engine, is reliable.", "“Removing the catalyst is free power.” A high-flow catalyst gets most of the gain, legally and cleanly. A decat just pollutes.", "“Turbo engines don't last.” Modern turbos are built to last the life of the car, given clean oil and a little warm-up and cool-down.", "“Idle for 10 minutes to warm up.” Gentle driving warms the engine faster and better than idling."] }
    ],
    related: ["/guides/what-is-ecu-remapping", "/guides/is-ecu-remapping-safe"]
  }),
  g("tuning-warranty-insurance-and-the-law", {
    title: "Car Tuning, Warranty, Insurance & the Law in India",
    description: "What to know before tuning in India: manufacturer warranty, telling your insurer, the Motor Vehicles Act, RTO rules and going back to stock.",
    h1: "Tuning, warranty, insurance and the law.",
    lead: "Decide with all the facts. Here's what to think about before you tune a car in India.",
    sections: [
      { h: "Warranty", p: ["A modified ECU can affect the manufacturer's warranty on the engine and drivetrain, and dealers can often detect reprogramming. If your car is under warranty, talk it through with your tuner first."] },
      { h: "Insurance", p: ["Tell your insurer about any modification. An undisclosed modification can affect a claim."] },
      { h: "The law", p: ["Modifications must comply with the Motor Vehicles Act and your RTO's rules. Exhaust parts must meet noise and emission norms, and emissions equipment (catalyst, DPF, EGR, AdBlue) must stay fitted and working."] },
      { h: "Back to stock", p: ["If your tuner saved the original file, it can be written back whenever you want, for example before you sell the car or visit a dealer."] }
    ],
    related: ["/guides/is-ecu-remapping-safe", "/about"]
  }),
  g("how-we-check-every-tune", {
    title: "How a Tune Should Be Checked: Health Checks & Road Logs",
    description: "The health check before a tune, the data a road log records on petrol and diesel cars, and what to do when a check finds a problem.",
    h1: "How every tune should be checked.",
    lead: "Don't guess. A tune should be checked with data logs from your own car, recorded on the road, against limits set before tuning starts.",
    sections: [
      { h: "The health check", ul: ["Fault scan of every module, not just the engine.", "Live data: fuel trims, misfires, sensor readings.", "Battery and charging voltage.", "Plugs and coils (petrol) or injector corrections (diesel).", "Boost leak test with smoke, intake and exhaust leaks.", "Oil, coolant, belts, and a clutch slip test on the road.", "DPF condition on diesels; compression or leak-down for Stage 3."] },
      { h: "What a petrol log records", p: ["Boost target against actual, wastegate duty, ignition timing and knock correction per cylinder, lambda target against actual, fuel trims, rail pressure, intake, coolant and oil temperature, torque requested against delivered, and misfire counters."] },
      { h: "What a diesel log records", p: ["Boost and vane position, rail pressure target against actual, injection quantity, lambda (smoke), exhaust gas temperature, DPF soot load and pressure, and intake and coolant temperature."] },
      { h: "When a check finds a problem", ul: ["Misfires or a weak coil: replace plugs or coils before tuning.", "A boost leak: fix the pipe, clamp or seal, then smoke-test again.", "A slipping clutch: replace it first, or tune with torque limits it can hold.", "Stored fault codes: diagnose and repair the cause; never just clear and tune."] }
    ],
    related: ["/car-diagnostics-ranchi", "/guides/is-ecu-remapping-safe", "/guides/how-to-choose-a-car-tuner"]
  }),
  g("ceramic-coating-explained", {
    title: "Ceramic Coating vs Wax: Is Ceramic Coating Worth It?",
    description: "What ceramic coating does and doesn't do, how it compares with wax, why paint correction comes first, and how to wash a coated car.",
    h1: "Ceramic coating, explained.",
    lead: "A ceramic coating bonds a hard, glossy layer to your paint. It makes washing easier and keeps the shine far longer than wax, but it isn't a force field.",
    sections: [
      { h: "What it does", ul: ["Water beads and rolls off, taking dirt with it.", "Gloss lasts much longer than wax.", "Bird droppings and tree sap have less chance to etch the paint.", "Helps protect against fading in strong sun."] },
      { h: "What it doesn't do", ul: ["Stop stone chips or deep scratches.", "Replace washing: a coated car still needs gentle, regular washes.", "Hide swirls: a coating locks in whatever is underneath, so the paint is corrected first."] },
      { h: "Coating or wax?", p: ["Wax looks good for weeks and is cheap to redo. A coating costs more once but lasts much longer and makes every wash quicker. How long a coating lasts depends on the product and how the car is washed."] },
      { h: "Washing a coated car", ul: ["Rinse first, then wash with a pH-neutral shampoo and a clean mitt.", "Dry with a soft microfibre towel.", "Avoid harsh automatic brushes and strong degreasers."] }
    ],
    related: ["/ceramic-coating-ranchi", "/car-detailing-ranchi"]
  })
];
