// Shared helpers: run the real frontend pages in jsdom against a running PHP
// backend. See README.md for how to start that backend.
import { JSDOM, ResourceLoader, VirtualConsole } from "jsdom";
import fs from "node:fs";
import { fileURLToPath } from "node:url";

export const API = process.env.API || "http://127.0.0.1:8124";
export const FE = fileURLToPath(new URL("../frontend", import.meta.url));
// The backend runs with EMAIL_PROVIDER=console LOG_CHANNEL=single: emails land here.
export const LOG = process.env.LARAVEL_LOG || fileURLToPath(new URL("../backend-php/storage/logs/laravel.log", import.meta.url));
export const PASSWORD = process.env.SEED_PASSWORD || "frontend-test-1";

export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let failures = 0;
export const check = (ok, what) => { console.log((ok ? "  ok   " : "  FAIL ") + what); if (!ok) failures++; };
export const done = () => { console.log(failures ? `${failures} FAILED` : "ALL PASSED"); process.exit(failures ? 1 : 0); };

export async function login(identifier, password = PASSWORD) {
  const r = await fetch(API + "/api/auth/login", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ identifier, password }) });
  if (!r.ok) return { status: r.status };
  const { token } = await r.json();
  const me = await (await fetch(API + "/api/auth/me", { headers: { Authorization: "Bearer " + token } })).json();
  return { status: r.status, token, me };
}

/* Serves frontend/ from disk; both API_BASE settings point at the test backend
   (or at "" with mock: true). No CSS or fonts: only scripts are needed. */
class Loader extends ResourceLoader {
  constructor(base) { super(); this.base = base; }
  async fetch(url) {
    const path = FE + decodeURIComponent(new URL(url).pathname);
    if (!url.startsWith("http://localhost/") || !path.endsWith(".js")) return Buffer.from("");
    let src = fs.readFileSync(path, "utf8");
    if (url.endsWith("/js/api.js")) src = src.replace(/const API_BASE = "[^"]*"/, `const API_BASE = "${this.base}"`);
    if (url.endsWith("/js/timetable/tt-config.js")) src = src.replace(/API_BASE: "[^"]*"/, `API_BASE: "${this.base}"`);
    return Buffer.from(src);
  }
}

/* A brand-new staff account made through signup (email code read from the log):
   a teacher with no teacher record yet. Returns {token, me}, which open() takes. */
export async function staffSignup(email, name = "New Staff") {
  const post = (path, body) => fetch(API + path, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
  const opts = await (await fetch(API + "/api/auth/signup-options")).json();
  const r = await post("/api/auth/signup", { email, name, department_id: opts.departments[0].id, password: PASSWORD });
  if (r.status !== 202) throw new Error("staff signup failed: " + r.status + " " + (await r.text()));
  const v = await post("/api/auth/verify-email", { email, code: lastCode(email) });
  const { token, user } = await v.json();
  return { token, me: user };
}

/* Opens frontend/html/<page> (may carry ?query). who: an identifier to log in as,
   a {token, me} session (staffSignup), or null. Logged in on both sides. */
export async function open(page, who = null, { mock = false, wait = 1500 } = {}) {
  const session = who ? (typeof who === "string" ? await login(who) : who) : null;
  const errors = [];
  const file = page.split("?")[0];
  const dom = new JSDOM(fs.readFileSync(`${FE}/html/${file}`, "utf8"), {
    url: `http://localhost/html/${page}`,
    runScripts: "dangerously", resources: new Loader(mock ? "" : API), pretendToBeVisual: true,
    beforeParse(w) {
      if (session) {
        w.localStorage.setItem("numlToken", session.token);
        w.localStorage.setItem("numlUser", JSON.stringify(session.me));
        w.localStorage.setItem("ttAuthToken", session.token);
      }
      w.fetch = (u, o) => fetch(u, o);   // Node's fetch, FormData, File, Blob work together
      w.FormData = FormData; w.File = File; w.Blob = Blob; w.TextEncoder = TextEncoder;   // browsers have it, jsdom does not
      w.AbortController = AbortController; w.AbortSignal = AbortSignal;   // Node's fetch only takes Node's signals
      w.URL.createObjectURL = () => "blob:test"; w.URL.revokeObjectURL = () => {};
      w.alert = (m) => errors.push("alert: " + m);
      w.confirm = () => true;
      w.open = () => ({ location: {}, close() {} });
      w.addEventListener("error", (e) => errors.push("js error: " + e.message));
    },
    virtualConsole: quietConsole()
  });
  await sleep(wait);   // scripts load, first requests answer
  return { w: dom.window, d: dom.window.document, errors, me: session && session.me };
}

/* jsdom can't follow links or location.replace(); the pages do that on purpose. */
function quietConsole() {
  const vc = new VirtualConsole();
  vc.on("jsdomError", (e) => { if (!/Not implemented: navigation/.test(e.message)) console.error(e.message); });
  return vc;
}

export function choose(d, id, matchText) {
  const sel = d.getElementById(id);
  const opt = [...sel.options].find((o) => o.value && (matchText === undefined || o.textContent.includes(matchText)));
  if (!opt) throw new Error(`no option "${matchText}" in #${id}: ${[...sel.options].map((o) => o.textContent).join(" | ")}`);
  sel.value = opt.value;
  sel.dispatchEvent(new sel.ownerDocument.defaultView.Event("change"));
  return opt.value;
}

export function submit(w, form) {
  form.dispatchEvent(new w.Event("submit", { cancelable: true }));
}

/* The newest 6-digit code emailed to this address, read from the backend log. */
export function lastCode(email) {
  const text = fs.existsSync(LOG) ? fs.readFileSync(LOG, "utf8") : "";
  const parts = text.split("EMAIL (console, not sent) to=" + email).slice(1);
  if (!parts.length) return null;
  const m = /\b(\d{6})\b/.exec(parts[parts.length - 1]);
  return m ? m[1] : null;
}
