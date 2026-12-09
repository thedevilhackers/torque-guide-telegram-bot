import { bootPage, track } from "./common.js";

// Pages that arrive complete from the server: a car's own page (/tuning/…), the list of cars (/tuning)
// and the privacy page. This adds the shared menu, bag, settings, WhatsApp button and tracking.
await bootPage();
const name = document.querySelector("[data-car-name]")?.dataset.carName;
if (name) track("view_car", { name });
