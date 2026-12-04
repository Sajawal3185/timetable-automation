// The Timetable's login, teacher signup and forgot password (html/timetable/): staff only.
// A student is handed to the Archive's My Timetable with the same token (no
// second login). Needs the demo seed and one admin with a personal email
// (test.admin@gmail.com, README.md), against a fresh database.
import fs from "node:fs";
import { open, check, done, submit, sleep, lastCode, login, choose, API, FE } from "./lib.mjs";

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
  check(hrefs.includes("signup.html") && !hrefs.includes("../signup.html"), "a teacher signup link (the Timetable's own)");
  check(/Staff login/.test(d.body.textContent) && /Email or staff ID/.test(d.body.textContent), "says it is the staff login");
  check(!/department admin/.test(d.body.textContent), "no more 'contact your department admin'");

  for (const who of ["tr-100201", "hod-100301", "crd-100302", "adm-100001"]) {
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

console.log("5. Teacher signup with a NUML email");
{
  const EMAIL = "new.teacher@numl.edu.pk";
  const { w, d, errors } = await open("timetable/signup.html");
  const hrefs = [...d.querySelectorAll("a")].map((a) => a.getAttribute("href"));
  check(hrefs.includes("timetable-login.html") && hrefs.includes("../signup.html"), "links: log in, and the Archive's signup for students");

  const tryEmail = async (email) => {
    $(d, "suEmail").value = email;
    submit(w, $(d, "suEmailStep")); await sleep(800);
    return text(d, "suEmailMsg");
  };
  check(/student email/.test(await tryEmail("numl-f24-26789@numls.edu.pk")) && $(d, "suDetailsStep").hidden, "a student email is sent to the Archive");
  check(/ending in @numl\.edu\.pk/.test(await tryEmail("someone@gmail.com")), "another domain is refused in the page");
  await tryEmail(" New.Teacher@NUML.edu.pk ");
  check(!$(d, "suDetailsStep").hidden && text(d, "suEmailShown") === EMAIL, "a NUML email goes on to the details, trimmed and lowercased");

  $(d, "suName").value = "Mr. New Teacher";
  $(d, "suPassword").value = "teacher-pass-1"; $(d, "suPassword2").value = "teacher-pass-1";
  submit(w, $(d, "suDetailsStep")); await sleep(300);
  check(text(d, "suDetailsMsg") === "Choose your department." && $(d, "suCodeStep").hidden, "a department is needed");
  choose(d, "suDept", "Software");
  $(d, "suPassword").value = "short"; $(d, "suPassword2").value = "short";
  submit(w, $(d, "suDetailsStep")); await sleep(300);
  check(text(d, "suDetailsMsg") === "Password must be at least 8 characters.", "a short password: " + text(d, "suDetailsMsg"));
  const urdu = "پاکستان".repeat(6);   // 42 letters, 84 bytes: over bcrypt's 72
  $(d, "suPassword").value = urdu; $(d, "suPassword2").value = urdu;
  submit(w, $(d, "suDetailsStep")); await sleep(300);
  check(/too long\. It can be up to 72 bytes/.test(text(d, "suDetailsMsg")), "a long Urdu password counts bytes: " + text(d, "suDetailsMsg"));
  $(d, "suPassword").value = "teacher-pass-1"; $(d, "suPassword2").value = "teacher-pass-2";
  submit(w, $(d, "suDetailsStep")); await sleep(300);
  check(/don't match/.test(text(d, "suDetailsMsg")), "passwords must match");
  $(d, "suPassword2").value = "teacher-pass-1";
  submit(w, $(d, "suDetailsStep")); await sleep(1500);
  check(!$(d, "suCodeStep").hidden && $(d, "suPassword").value === "", "code step; the password left the page: " + text(d, "suDetailsMsg"));
  check($(d, "suResend").disabled && /\(\d+s\)/.test(text(d, "suResend")), "resend waits: " + text(d, "suResend"));

  $(d, "suCode").value = lastCode(EMAIL);
  submit(w, $(d, "suCodeStep")); await sleep(1500);
  const token = w.localStorage.getItem("ttAuthToken");
  const me = token ? await (await fetch(API + "/api/auth/me", { headers: { Authorization: "Bearer " + token } })).json() : {};
  check(me.role === "teacher" && me.identifier === EMAIL && me.teacher_id === null, "a teacher account, logged in on the Timetable, not linked yet");
  check(!w.localStorage.getItem("numlToken"), "no Archive session for a teacher");
  check(errors.length === 0, "no page errors " + errors.join("; "));
  check((await login(EMAIL, "teacher-pass-1")).status === 200, "the teacher logs in with the email");

  // signing up again with the same email
  const again = await open("timetable/signup.html");
  $(again.d, "suEmail").value = EMAIL; submit(again.w, $(again.d, "suEmailStep")); await sleep(800);
  $(again.d, "suName").value = "Someone"; choose(again.d, "suDept", "Software");
  $(again.d, "suPassword").value = "teacher-pass-9"; $(again.d, "suPassword2").value = "teacher-pass-9";
  submit(again.w, $(again.d, "suDetailsStep")); await sleep(1200);
  check(/already has an account/.test(text(again.d, "suDetailsMsg")), "an email with an account: " + text(again.d, "suDetailsMsg"));

  // Resend: the backend sends at most one code a minute per email, so wait that out.
  const RESEND = "resend.teacher@numl.edu.pk";
  const r = await open("timetable/signup.html");
  $(r.d, "suEmail").value = RESEND; submit(r.w, $(r.d, "suEmailStep")); await sleep(800);
  $(r.d, "suName").value = "Mr. Resend"; choose(r.d, "suDept", "Software");
  $(r.d, "suPassword").value = "teacher-pass-3"; $(r.d, "suPassword2").value = "teacher-pass-3";
  const sentAt = Date.now();
  submit(r.w, $(r.d, "suDetailsStep")); await sleep(1500);
  const first = lastCode(RESEND);
  await sleep(Math.max(0, 61500 - (Date.now() - sentAt)));   // the page's own wait ran out too
  check(!$(r.d, "suResend").disabled, "resend opens again after a minute");
  $(r.d, "suResend").click(); await sleep(1500);
  const second = lastCode(RESEND);
  check(text(r.d, "suCodeMsg") === "A new code is on its way." && second && second !== first, "resend sends a new code");
  $(r.d, "suCode").value = second;
  submit(r.w, $(r.d, "suCodeStep")); await sleep(1500);
  check(!!r.w.localStorage.getItem("ttAuthToken"), "the new code creates the account");
}

console.log("5b. Five wrong codes lock the signup");
{
  const LOCK = "locked.teacher@numl.edu.pk";
  const { w, d } = await open("timetable/signup.html");
  $(d, "suEmail").value = LOCK; submit(w, $(d, "suEmailStep")); await sleep(800);
  $(d, "suName").value = "Mr. Locked"; choose(d, "suDept", "Software");
  $(d, "suPassword").value = "teacher-pass-4"; $(d, "suPassword2").value = "teacher-pass-4";
  submit(w, $(d, "suDetailsStep")); await sleep(1500);
  const wrong = lastCode(LOCK) === "000000" ? "111111" : "000000";
  for (let i = 0; i < 5 && !$(d, "suCode").disabled; i++) {
    $(d, "suCode").value = wrong;
    submit(w, $(d, "suCodeStep")); await sleep(700);
  }
  check(/locked for an hour/.test(text(d, "suCodeMsg")), "the lock message: " + text(d, "suCodeMsg"));
  check($(d, "suCode").disabled && $(d, "suCodeBtn").disabled && $(d, "suResend").disabled, "code field, button and resend closed");
}

console.log("5c. Teacher signup closed on the server");
{
  // The test server has it open; closing it needs SIGNUP_STAFF_DOMAINS= and a
  // restart, so the server's two answers are stubbed here, exactly as the contract has them.
  const options = (staff) => (w) => {
    const real = w.fetch;
    w.fetch = (u, o) => String(u).endsWith("/api/auth/signup-options")
      ? Promise.resolve(new Response(JSON.stringify({ departments: [{ id: 1, name: "Software Engineering", code: "SE" }], sections: [], ...staff }),
        { status: 200, headers: { "Content-Type": "application/json" } }))
      : real(u, o);
  };
  const closed = await open("timetable/signup.html", null, { setup: options({ staff_signup: false, staff_domains: [] }) });
  check(["suEmailStep", "suDetailsStep", "suCodeStep"].every((id) => $(closed.d, id).hidden) &&
    !$(closed.d, "suClosed").hidden && $(closed.d, "suAfter").hidden, "no forms, the closed message: " + text(closed.d, "suClosed"));
  const lp = await open("timetable/timetable-login.html", null, { setup: options({ staff_signup: false, staff_domains: [] }) });
  check($(lp.d, "ttSignupLink").hidden, "the login page hides its signup link");

  const other = await open("timetable/signup.html", null, { setup: options({ staff_signup: true, staff_domains: ["numl.edu.pk", "staff.numl.edu.pk"] }) });
  check(/@numl\.edu\.pk or @staff\.numl\.edu\.pk/.test(text(other.d, "suDomainHint")), "the domains come from the server: " + text(other.d, "suDomainHint"));
  $(other.d, "suEmail").value = "ali@staff.numl.edu.pk"; submit(other.w, $(other.d, "suEmailStep")); await sleep(500);
  check(!$(other.d, "suDetailsStep").hidden, "a second staff domain is taken");

  // An older backend (no staff_signup field) that is closed: the 400 turns into the same message.
  const old = await open("timetable/signup.html", null, { setup: (w) => {
    options({})(w);
    const real = w.fetch;
    w.fetch = (u, o) => String(u).endsWith("/api/auth/signup")
      ? Promise.resolve(new Response(JSON.stringify({ detail: "Signup is for students. Use your NUML student email (ending in @numls.edu.pk or @numlit.edu.pk)." }),
        { status: 400, headers: { "Content-Type": "application/json" } }))
      : real(u, o);
  } });
  $(old.d, "suEmail").value = "ali@numl.edu.pk"; submit(old.w, $(old.d, "suEmailStep")); await sleep(500);
  $(old.d, "suName").value = "Ali"; choose(old.d, "suDept", "Software");
  $(old.d, "suPassword").value = "teacher-pass-5"; $(old.d, "suPassword2").value = "teacher-pass-5";
  submit(old.w, $(old.d, "suDetailsStep")); await sleep(500);
  check(!$(old.d, "suClosed").hidden && $(old.d, "suDetailsStep").hidden, "the server's closed answer shows the closed message");
}

console.log("6. A coordinator gets the department pages");
{
  const c = await open("timetable/swap-approvals.html", "crd-100302", { side: "timetable", wait: 2500 });
  const labels = [...c.d.querySelectorAll("nav a")].map((a) => a.textContent);
  check(c.d.getElementById("ttGate").hidden, "the coordinator may open Swap Approvals");
  check(["My Timetable", "Swap Approvals", "Makeup Classes"].every((l) => labels.includes(l)) && !labels.includes("Swap Requests"),
    "nav: " + labels.join(", "));
  check(/Coordinator/.test(c.d.body.textContent) && /in your department/.test(text(c.d, "apprSummary")), "labelled Coordinator, department summary");
  // The Archive answers 403 to staff (#140): only an admin's logo leads there.
  const logo = c.d.querySelector(".tt-logo");
  check(logo.textContent === "NUML Timetable" && !/index\.html/.test(logo.getAttribute("href")) &&
    [...c.d.querySelectorAll("a")].every((a) => a.hidden || !/index\.html$/.test(a.getAttribute("href") || "")),
    "no link to the Archive for a coordinator: " + logo.textContent + " -> " + logo.getAttribute("href"));
  const adm = await open("timetable/admin.html", "adm-100001", { side: "timetable", wait: 2500 });
  check(/NUML Archive/.test(adm.d.querySelector(".tt-logo").textContent), "an admin's logo still leads to the Archive");
  check(c.errors.length === 0, "no page errors " + c.errors.join("; "));
}

console.log("7. Lock vs per-address limit, and the 429 wording");
{
  const { w } = await open("timetable/forgot-password.html");
  const T = w.TTAuth;
  check(T.isLockout({ status: 429, detail: "Too many attempts. Try again later.", retryAfter: null }), "the lock's detail is a lockout");
  check(!T.isLockout({ status: 429, detail: "Too Many Attempts.", retryAfter: null }), "the per-address limit is not");
  const m = w.TTApi.describe(429, "Too Many Attempts.", 30);
  check(/Too many requests from your network\. Try again in 30 seconds\./.test(m), "per-address 429 wording: " + m);
}

console.log("8. Mock mode: signup and forgot password say they need the backend");
{
  const { d } = await open("timetable/forgot-password.html", null, { mock: true });
  check(!$(d, "fpDemo").hidden && $(d, "fpId").disabled, "forgot password closed in mock mode");
  const s = await open("timetable/signup.html", null, { mock: true });
  check(!$(s.d, "suDemo").hidden && $(s.d, "suEmail").disabled, "signup closed in mock mode");
}

console.log("9. Mock mode has a coordinator, with no teacher record");
{
  const { w } = await open("timetable/timetable-login.html", null, { mock: true, wait: 500 });
  // jsdom can't fetch the mock's JSON files or hash: give it the disk and Node's crypto.
  w.fetch = async (u) => new Response(fs.readFileSync(FE + new URL(String(u)).pathname, "utf8"));
  Object.defineProperty(w.crypto, "subtle", { value: globalThis.crypto.subtle });
  const res = await w.TTMock.handle({ method: "POST", path: "/api/auth/login", body: { identifier: "crd-100302", password: "coordpass1" } });
  check(res.status === 200 && res.data.user.role === "coordinator", "the mock coordinator logs in: " + res.status);
  const me = await w.TTMock.handle({ method: "GET", path: "/api/auth/me", query: {}, token: res.data && res.data.token });
  check(me.status === 200 && me.data.teacher_id === null && me.data.department_id === 1, "  SE department, not linked");
  const t = await open("timetable/timetable.html", null, { mock: true, wait: 500 });   // loads tt-layout.js
  check(/Link it to your record yourself/.test(t.w.TT.unlinkedHelp(me.data)), "  told to link it themselves");
  check(/coordinator \(or an admin\) links it/.test(t.w.TT.unlinkedHelp({ role: "teacher" })), "  a teacher is told who links it");
}

done();
