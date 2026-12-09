import { bootPage } from "./common.js";

// A car's own page (/tuning/…) and the list of cars (/tuning). The page arrives complete from the
// server; this adds the shared menu, bag, settings and WhatsApp button.
await bootPage();
