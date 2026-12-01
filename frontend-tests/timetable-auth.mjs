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

  // An old Timetable-only session opening a Timetable page: handed over the same way.
  const old = await open("timetable/timetable.html", "se-9244330", { side: "timetable", wait: 2000 });
  const u2 = JSON.parse(old.w.localStorage.getItem("numlUser") || "null");
  check(u2 && u2.role === "student" && !old.w.localStorage.getItem("ttAuthToken"), "an old student session is handed over too");
  check(!old.d.querySelector(".tt-class"), "no timetable rendered on the staff page");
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
  $(d, "fpPassword").value = NEW; $(d, "fpPassword2").value = NEW;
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
}

console.log("6. Mock mode: forgot password says it needs the backend");
{
  const { d } = await open("timetable/forgot-password.html", null, { mock: true });
  check(!$(d, "fpDemo").hidden && $(d, "fpId").disabled, "closed in mock mode");
}

done();
