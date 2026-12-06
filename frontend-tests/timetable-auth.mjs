// The Timetable's login and forgot password (html/timetable/): staff only.
// A student is handed to the Archive's My Timetable with the same token (no
// second login). Needs the demo seed and one admin with a personal email
// (test.admin@gmail.com, README.md), against a fresh database.
import { open, check, done, submit, sleep, lastCode, login } from "./lib.mjs";

const ADMIN = process.env.ADMIN_EMAIL || "test.admin@gmail.com";
const $ = (d, id) => d.getElementById(id);
const text = (d, id) => $(d, id).textContent;

async function ttLogin(identifier, password = "frontend-test-1") {
  const { w, d, errors } = await open("timetable/timetable-login.html");
  $(d, "identifier").value = identifier;
  $(d, "password").value = password;
  submit(w, $(d, "ttLoginForm"));
  // until the page answers: a token is saved, or a message other than "Logging in…"
  const pending = () => /^(\s*|Logging in…)$/.test(text(d, "ttLoginMsg"));
  for (let i = 0; i < 60 && pending() && !w.localStorage.getItem("ttAuthToken") &&
    !w.localStorage.getItem("numlToken"); i++) await sleep(100);
  await sleep(200);
  return { w, d, errors, msg: text(d, "ttLoginMsg") };
}

console.log("1. The Timetable login is for staff");
{
  const { d } = await open("timetable/timetable-login.html");
  const hrefs = [...d.querySelectorAll("a")].map((a) => a.getAttribute("href"));
  check(hrefs.includes("forgot-password.html"), "a Forgot password link");
  check(hrefs.includes("../my-timetable.html"), "students are pointed to My Timetable in the Archive");
  check(!hrefs.some((h) => /signup/.test(h)), "no signup link");
  check(/Staff login/.test(d.body.textContent) && /Email or staff ID/.test(d.body.textContent), "says it is the staff login");
  check(!/department admin/.test(d.body.textContent), "no more 'contact your department admin'");

  for (const who of ["tr-100201", "hod-100301", "adm-100001"]) {
    const r = await ttLogin(who);
    check(!!r.w.localStorage.getItem("ttAuthToken") && !r.w.localStorage.getItem("numlToken"), `${who} logs in on the Timetable only`);
  }
  const bad = await ttLogin("tr-100201", "wrong-password");
  check(bad.msg === "Wrong email/ID or password.", "wrong password: " + bad.msg);
}

console.log("2. A student is handed to the Archive, not asked to log in again");
{
  const r = await ttLogin("se-9244330");
  const user = JSON.parse(r.w.localStorage.getItem("numlUser") || "null");
  check(!r.w.localStorage.getItem("ttAuthToken"), "no Timetable session is kept");
  check(!!r.w.localStorage.getItem("numlToken") && user && user.role === "student" && user.section_id === 1,
    "the Archive session has the token and the student's profile (section 1)");
  const me = await fetch((process.env.API || "http://127.0.0.1:8124") + "/api/auth/me",
    { headers: { Authorization: "Bearer " + r.w.localStorage.getItem("numlToken") } });
  check(me.status === 200, "that token works on the Archive's side");

  // An old Timetable-only session opening any Timetable page: handed over the same
  // way, with the very same token (Amna's review of #135).
  const s = await login("se-9244330");
  for (const page of ["timetable.html", "makeup.html", "swaps.html", "swap-approvals.html", "admin.html"]) {
    const old = await open("timetable/" + page, s, { side: "timetable", wait: 2000 });
    const u2 = JSON.parse(old.w.localStorage.getItem("numlUser") || "null");
    check(u2 && u2.role === "student" && !old.w.localStorage.getItem("ttAuthToken") &&
      old.w.localStorage.getItem("numlToken") === s.token, `${page}: an old student session is handed over, same token`);
    check(!old.d.querySelector(".tt-class"), "  nothing of the staff page is rendered");
  }
}

console.log("2b. The login hands over the exact token it was given (Amna's review of #135)");
{
  let issued = null;
  const { w, d } = await open("timetable/timetable-login.html", null, { wait: 800, setup(w) {
    const real = w.fetch;
    w.fetch = async (u, o) => {
      const res = await real(u, o);
      if (/\/api\/auth\/login$/.test(String(u)) && res.ok) issued = (await res.clone().json()).token;
      return res;
    };
  } });
  $(d, "identifier").value = "se-9244330";
  $(d, "password").value = "frontend-test-1";
  submit(w, $(d, "ttLoginForm"));
  for (let i = 0; i < 60 && !w.localStorage.getItem("numlToken"); i++) await sleep(100);
  check(!!issued && w.localStorage.getItem("numlToken") === issued, "numlToken is the token the login answered with");
}

console.log("2c. tt-api.js: what counts as an answer (Amna's review of #135)");
{
  let reply = null;   // (url, options) -> Promise<Response>; null = the real server
  const sent = [];
  const { w } = await open("timetable/timetable-login.html", null, { wait: 800, setup(w) {
    const real = w.fetch;
    w.fetch = (u, o) => { if (!reply) return real(u, o); sent.push({ url: String(u), headers: (o && o.headers) || {} }); return reply(u, o); };
  } });
  const json = (status, body) => () => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } }));
  const raw = (status, body) => () => Promise.resolve(new Response(body, { status }));
  const outcome = (p) => p.then((data) => ({ ok: true, data }), (e) => ({ ok: false, status: e.status, message: e.message }));
  const ask = (opts) => outcome(w.TTApi.request("GET", "/api/rooms", opts));

  reply = raw(200, "");
  let r = await ask();
  check(!r.ok && r.status === 0 && /unexpected answer/.test(r.message), "an empty 200 is not a success: " + r.message);
  reply = () => Promise.resolve(new Response(null, { status: 204 }));
  r = await outcome(w.TTApi.request("DELETE", "/api/events/1"));
  check(r.ok && r.data === null, "a 204 No Content is (the deletes)");
  reply = raw(200, "<!doctype html><title>Netlify</title>");
  r = await ask();
  check(!r.ok && /unexpected answer/.test(r.message) && !/</.test(r.message), "an HTML 200 is not a success, and no HTML is shown");
  reply = raw(200, "OK");
  r = await ask();
  check(!r.ok && /unexpected answer/.test(r.message), "plain text 200 is not a success either");

  reply = json(422, { message: "The name field is required.", errors: { name: ["The name field is required."] } });
  r = await ask();
  check(!r.ok && r.status === 422 && r.message === "Please check the form: The name field is required.", "Laravel's own 422 shape: " + r.message);
  reply = json(422, { detail: [{ loc: ["body", "end"], msg: "must be after start" }] });
  r = await ask();
  check(r.message === "Please check the form: end: must be after start", "a list of {loc, msg}: " + r.message);
  reply = json(409, { detail: { message: "Clash with BSSE-5A", conflicts: [] } });
  r = await ask();
  check(r.status === 409 && r.message === "Clash with BSSE-5A", "an object detail (the swap 409): " + r.message);
  reply = json(403, { detail: "Students can only see their own section's classes" });
  r = await ask();
  check(r.message === "Not allowed: Students can only see their own section's classes", "a string detail: " + r.message);
  reply = raw(500, "<html>Server Error</html>");
  r = await ask();
  check(r.status === 500 && /^Server error \(500\)/.test(r.message), "a 500 HTML page: " + r.message);

  reply = (u, o) => new Promise((resolve, reject) => o.signal.addEventListener("abort", () => reject(new Error("aborted"))));
  r = await ask({ timeoutMs: 50 });
  check(!r.ok && r.status === 0 && /took too long/.test(r.message), "no answer in time: " + r.message);
  reply = () => Promise.reject(new TypeError("fetch failed"));
  r = await ask();
  check(!r.ok && r.status === 0 && /Cannot reach the server/.test(r.message), "no network: " + r.message);

  w.localStorage.setItem("ttAuthToken", "stale-token");
  reply = json(202, { detail: "sent" });
  sent.length = 0;
  await outcome(w.TTApi.request("POST", "/api/auth/forgot-password", { public: true, body: { identifier: "x@numl.edu.pk" } }));
  await outcome(w.TTApi.request("GET", "/api/rooms"));
  check(!("Authorization" in sent[0].headers), "a public call (forgot password) sends no Authorization");
  check(sent[1].headers.Authorization === "Bearer stale-token", "a normal call sends the token");
  reply = null;
}

console.log("3. Staff pages still work for staff");
{
  const t = await open("timetable/timetable.html", "tr-100201", { side: "timetable", wait: 2500 });
  check(t.d.getElementById("ttGate").hidden && !t.d.getElementById("ttMain").hidden, "a teacher sees their week");
  const labels = [...t.d.querySelectorAll("nav a")].map((a) => a.textContent);
  check(labels.includes("My Timetable"), "the teacher's nav has My Timetable");
  check(t.errors.length === 0, "no page errors " + t.errors.join("; "));
}

console.log("4. Forgot password for staff");
{
  const NEW = "admin-pass-tt-2";
  const { w, d, errors } = await open("timetable/forgot-password.html");
  const hrefs = [...d.querySelectorAll("a")].map((a) => a.getAttribute("href"));
  check(hrefs.includes("timetable-login.html") && !hrefs.some((h) => /signup|from=archive/.test(h)), "back to the Timetable login, no signup");
  check(hrefs.includes("../forgot-password.html"), "students are pointed to the Archive's forgot page");

  $(d, "fpId").value = ADMIN;
  submit(w, $(d, "fpIdStep")); await sleep(1500);
  check(!$(d, "fpResetStep").hidden, "code + new password step: " + text(d, "fpIdMsg"));
  $(d, "fpCode").value = lastCode(ADMIN);
  // An admin needs 12 characters (#132): the page doesn't know the role, the server's 422 says it.
  $(d, "fpPassword").value = "eleven-char"; $(d, "fpPassword2").value = "eleven-char";
  submit(w, $(d, "fpResetStep")); await sleep(1500);
  check(/at least 12 characters/.test(text(d, "fpResetMsg")) && $(d, "fpDone").hidden,
    "an admin's 11-character password is refused with the server's reason: " + text(d, "fpResetMsg"));
  $(d, "fpPassword").value = NEW; $(d, "fpPassword2").value = NEW;   // the same code still works
  submit(w, $(d, "fpResetStep")); await sleep(1500);
  check(!$(d, "fpDone").hidden, "password changed: " + text(d, "fpResetMsg"));
  check(errors.length === 0, "no page errors " + errors.join("; "));
  const r = await ttLogin(ADMIN, NEW);
  check(!!r.w.localStorage.getItem("ttAuthToken"), "the admin logs in on the Timetable with the new password");
  check((await login(ADMIN)).status === 401, "the old one doesn't work");

  // A staff ID with no email: the same answer (no account probing), and no code is sent.
  const n = await open("timetable/forgot-password.html");
  $(n.d, "fpId").value = "tr-100201";
  submit(n.w, $(n.d, "fpIdStep")); await sleep(1500);
  check(!$(n.d, "fpResetStep").hidden && lastCode("tr-100201") === null, "no-email account: same next step, nothing sent");
}

console.log("5. Lock vs per-address limit, and the 429 wording");
{
  const { w } = await open("timetable/forgot-password.html");
  const T = w.TTAuth;
  check(T.isLockout({ status: 429, detail: "Too many attempts. Try again later.", retryAfter: null }), "the lock's detail is a lockout");
  check(!T.isLockout({ status: 429, detail: "Too Many Attempts.", retryAfter: null }), "the per-address limit is not");
  const m = w.TTApi.describe(429, "Too Many Attempts.", 30);
  check(/Too many requests from your network\. Try again in 30 seconds\./.test(m), "per-address 429 wording: " + m);
  check(/Try again in 1 second\./.test(w.TTApi.describe(429, "Too Many Attempts.", 1)), "  and '1 second', not '1 seconds'");
}

console.log("5b. Logging out after a reset ends the Archive session only if it is the same one (review of #135)");
{
  const { w } = await open("timetable/forgot-password.html");
  const ls = w.localStorage;
  ls.setItem("ttAuthToken", "token-of-a"); ls.setItem("numlToken", "token-of-b"); ls.setItem("numlUser", '{"role":"student"}');
  w.TTAuth.loggedOut();
  check(!ls.getItem("ttAuthToken") && ls.getItem("numlToken") === "token-of-b" && !!ls.getItem("numlUser"),
    "someone else's Archive login on a shared computer stays");
  ls.setItem("ttAuthToken", "token-of-a"); ls.setItem("numlToken", "token-of-a");
  w.TTAuth.loggedOut();
  check(!ls.getItem("ttAuthToken") && !ls.getItem("numlToken") && !ls.getItem("numlUser"), "the same session is ended on both sides");
}

console.log("6. Mock mode: forgot password says it needs the backend");
{
  const { d } = await open("timetable/forgot-password.html", null, { mock: true });
  check(!$(d, "fpDemo").hidden && $(d, "fpId").disabled, "closed in mock mode");
}

done();
