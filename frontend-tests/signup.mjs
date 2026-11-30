// Signup and forgot password pages (html/timetable/signup.html, forgot-password.html),
// against a freshly seeded local backend. See README.md.
import { API, open, check, done, choose, submit, sleep, lastCode, login } from "./lib.mjs";

const STUDENT = "numl-f24-55555@numls.edu.pk";
const STAFF = "new.teacher@numl.edu.pk";
const PW = "student-pass-1";

const $ = (d, id) => d.getElementById(id);
const text = (d, id) => $(d, id).textContent;

console.log("1. Both login pages link to signup and forgot password");
{
  const { d } = await open("login.html");
  const hrefs = [...d.querySelectorAll("a")].map((a) => a.getAttribute("href"));
  check(hrefs.includes("timetable/signup.html?from=archive"), "Archive login -> signup (from=archive)");
  check(hrefs.includes("timetable/forgot-password.html?from=archive"), "Archive login -> forgot password (from=archive)");
  check(!/created by your department admin/.test(d.body.textContent), "no more 'accounts are created by your admin'");
}
{
  const { d } = await open("timetable/timetable-login.html");
  const hrefs = [...d.querySelectorAll("a")].map((a) => a.getAttribute("href"));
  check(hrefs.includes("signup.html") && hrefs.includes("forgot-password.html"), "Timetable login -> signup and forgot password");
  check(/NUML email or ID/.test(d.body.textContent), "Timetable login asks for NUML email or ID");
}

console.log("2. Student signup from the Archive");
{
  const { w, d, errors } = await open("timetable/signup.html?from=archive");
  check([...d.querySelectorAll("[data-login-link]")].every((a) => a.getAttribute("href") === "../login.html"), "'Log in' goes back to the Archive login");

  const tryEmail = async (email) => { $(d, "suEmail").value = email; submit(w, $(d, "suEmailStep")); await sleep(800); return text(d, "suEmailMsg"); };
  check(/Use your NUML email/.test(await tryEmail("someone@gmail.com")), "a gmail address is refused");
  check(/not in a format we know/.test(await tryEmail("numl-zz@numls.edu.pk")), "an unknown student format is refused");
  check(/not in a format we know/.test(await tryEmail("ali@numlit.edu.pk")), "a non-student @numlit address is refused");

  await tryEmail(STUDENT.toUpperCase());
  check(!$(d, "suDetailsStep").hidden && text(d, "suKind") === "Student account", "student email -> student form (any case)");
  check(!$(d, "suStudentFields").hidden, "section and roll number are asked");
  choose(d, "suDept"); await sleep(50);
  choose(d, "suSection");
  $(d, "suName").value = "Test Student";
  $(d, "suRoll").value = "SE-9255555";
  $(d, "suPassword").value = PW; $(d, "suPassword2").value = PW + "x";
  submit(w, $(d, "suDetailsStep")); await sleep(300);
  check(/don't match/.test(text(d, "suDetailsMsg")), "mismatched passwords are caught in the page");
  $(d, "suPassword2").value = PW;
  submit(w, $(d, "suDetailsStep")); await sleep(2000);
  check(!$(d, "suCodeStep").hidden, "code step shown: " + text(d, "suDetailsMsg"));
  check($(d, "suPassword").value === "" && $(d, "suPassword2").value === "", "passwords cleared from the page once sent");
  check($(d, "suResend").disabled && /\(\d+s\)/.test(text(d, "suResend")), "resend waits: " + text(d, "suResend"));

  const code = lastCode(STUDENT);
  check(/^\d{6}$/.test(code || ""), "a code was emailed (console log)");
  $(d, "suCode").value = code === "000000" ? "111111" : "000000";
  submit(w, $(d, "suCodeStep")); await sleep(1000);
  check(/wrong or has expired/.test(text(d, "suCodeMsg")), "wrong code: " + text(d, "suCodeMsg"));
  $(d, "suCode").value = code;
  submit(w, $(d, "suCodeStep")); await sleep(1500);
  const user = JSON.parse(w.localStorage.getItem("numlUser") || "null");
  check(user && user.role === "student" && user.identifier === "numl-f24-55555", "logged in on the Archive as a student: " + (user && user.identifier));
  check(w.localStorage.getItem("ttAuthToken") === w.localStorage.getItem("numlToken") && !!w.localStorage.getItem("numlToken"),
    "and on the Timetable, with the same token");
  check(errors.length === 0, "no page errors " + errors.join("; "));
}

console.log("3. Same roll number, other email: refused");
{
  const { w, d } = await open("timetable/signup.html");
  $(d, "suEmail").value = "numl-f24-55556@numls.edu.pk"; submit(w, $(d, "suEmailStep")); await sleep(800);
  choose(d, "suDept"); await sleep(50); choose(d, "suSection");
  $(d, "suName").value = "Someone Else"; $(d, "suRoll").value = "se-9255555";
  $(d, "suPassword").value = PW; $(d, "suPassword2").value = PW;
  submit(w, $(d, "suDetailsStep")); await sleep(1500);
  check(/roll number already has an account/.test(text(d, "suDetailsMsg")), "409 roll number: " + text(d, "suDetailsMsg"));
  check($(d, "suPassword").value === PW, "the form keeps the password when nothing was sent");
}

console.log("3b. An email that already has an account: refused");
{
  const { w, d } = await open("timetable/signup.html");
  $(d, "suEmail").value = STUDENT; submit(w, $(d, "suEmailStep")); await sleep(800);
  choose(d, "suDept"); await sleep(50); choose(d, "suSection");
  $(d, "suName").value = "Test Student Again"; $(d, "suRoll").value = "se-9255599";
  $(d, "suPassword").value = PW; $(d, "suPassword2").value = PW;
  submit(w, $(d, "suDetailsStep")); await sleep(1500);
  check(/already has an account/.test(text(d, "suDetailsMsg")), "409 email: " + text(d, "suDetailsMsg"));
  check($(d, "suCodeStep").hidden, "no code step for a registered email");
}

console.log("3c. Resend, Change details, and 5 wrong codes");
{
  const EMAIL3 = "numl-f24-55557@numls.edu.pk";
  const { w, d, errors } = await open("timetable/signup.html");
  $(d, "suEmail").value = EMAIL3; submit(w, $(d, "suEmailStep")); await sleep(800);
  check($(d, "suUsername").value === EMAIL3 && $(d, "suUsername").getAttribute("autocomplete") === "username",
    "hidden username field carries the email (password managers)");
  choose(d, "suDept"); await sleep(50); choose(d, "suSection");
  $(d, "suName").value = "Third Student"; $(d, "suRoll").value = "se-9255557";
  $(d, "suPassword").value = PW; $(d, "suPassword2").value = PW;
  submit(w, $(d, "suDetailsStep")); await sleep(2000);
  check(!$(d, "suCodeStep").hidden, "code step shown");

  // Resend inside the minute (the button is still counting down; force it): the server's own sentence
  $(d, "suResend").disabled = false; $(d, "suResend").click(); await sleep(1000);
  check(/wait a minute/.test(text(d, "suCodeMsg")), "resend too soon: " + text(d, "suCodeMsg"));

  const code = lastCode(EMAIL3);
  const bad = code === "000000" ? "111111" : "000000";
  for (let i = 0; i < 4; i++) { $(d, "suCode").value = bad; submit(w, $(d, "suCodeStep")); await sleep(700); }
  check(/wrong or has expired/.test(text(d, "suCodeMsg")) && !$(d, "suCodeBtn").disabled, "4 wrong codes: still open");
  $(d, "suCode").value = bad; submit(w, $(d, "suCodeStep")); await sleep(700);
  check(/locked for an hour/.test(text(d, "suCodeMsg")), "5th wrong code: " + text(d, "suCodeMsg"));
  check($(d, "suCode").disabled && $(d, "suCodeBtn").disabled && $(d, "suResend").disabled,
    "locked: code, verify and resend are closed");
  check(text(d, "suResend") === "Resend code", "locked: the countdown stopped");
  await sleep(1200);
  check($(d, "suResend").disabled, "locked: the countdown does not reopen resend");

  // "Change details": back to the form, the password must be typed again
  $(d, "suBack").click(); await sleep(100);
  check(!$(d, "suDetailsStep").hidden && $(d, "suPassword").value === "", "Change details: back to the form, password empty");
  $(d, "suPassword").value = PW; $(d, "suPassword2").value = PW;
  submit(w, $(d, "suDetailsStep")); await sleep(1500);
  check(/wait a minute|locked for an hour/.test(text(d, "suDetailsMsg")), "sending again is refused: " + text(d, "suDetailsMsg"));
  check(errors.length === 0, "no page errors " + errors.join("; "));
}

console.log("4. Teacher signup");
{
  const { w, d } = await open("timetable/signup.html");
  check([...d.querySelectorAll("[data-login-link]")].every((a) => a.getAttribute("href") === "timetable-login.html"), "'Log in' goes to the Timetable login");
  $(d, "suEmail").value = STAFF; submit(w, $(d, "suEmailStep")); await sleep(800);
  check(text(d, "suKind") === "Staff account" && $(d, "suStudentFields").hidden && !$(d, "suStaffNote").hidden, "staff form, no section or roll number");
  choose(d, "suDept");
  $(d, "suName").value = "New Teacher";
  $(d, "suPassword").value = PW; $(d, "suPassword2").value = PW;
  submit(w, $(d, "suDetailsStep")); await sleep(2000);
  $(d, "suCode").value = lastCode(STAFF);
  submit(w, $(d, "suCodeStep")); await sleep(1500);
  const r = await fetch(API + "/api/auth/me", { headers: { Authorization: "Bearer " + w.localStorage.getItem("ttAuthToken") } });
  const me = await r.json();
  check(me.role === "teacher" && me.identifier === STAFF && me.teacher_id === null, "a teacher, not linked yet: " + me.role);
}

console.log("4b. Teacher signup from the Archive");
{
  const STAFF2 = "archive.side.teacher@numl.edu.pk";
  const { w, d } = await open("timetable/signup.html?from=archive");
  $(d, "suEmail").value = STAFF2; submit(w, $(d, "suEmailStep")); await sleep(800);
  choose(d, "suDept");
  $(d, "suName").value = "Archive Teacher";
  $(d, "suPassword").value = PW; $(d, "suPassword2").value = PW;
  submit(w, $(d, "suDetailsStep")); await sleep(2000);
  $(d, "suCode").value = lastCode(STAFF2);
  submit(w, $(d, "suCodeStep")); await sleep(1500);
  const user = JSON.parse(w.localStorage.getItem("numlUser") || "null");
  check(user && user.role === "teacher" && user.teacher_id === null, "logged in on the Archive as an unlinked teacher");
  check(w.localStorage.getItem("ttAuthToken") === w.localStorage.getItem("numlToken"), "and on the Timetable, same token");
}

console.log("5. Forgot password from the Archive");
{
  const { w, d, errors } = await open("timetable/forgot-password.html?from=archive");
  check(/ask your department admin/.test(text(d, "fpNoEmail")), "the no-email note is shown");
  check(d.querySelector("#fpLinks a[data-keep-from]").getAttribute("href") === "signup.html?from=archive", "'Create account' keeps from=archive");
  $(d, "fpId").value = "numl-f24-55555";
  submit(w, $(d, "fpIdStep")); await sleep(2000);
  check(!$(d, "fpResetStep").hidden, "code step: " + text(d, "fpIdMsg"));
  check($(d, "fpResend").disabled, "resend waits a minute");
  $(d, "fpCode").value = lastCode(STUDENT);
  $(d, "fpPassword").value = "brand-new-pass"; $(d, "fpPassword2").value = "brand-new-pass";
  w.localStorage.setItem("numlToken", "old"); w.localStorage.setItem("ttAuthToken", "old");
  submit(w, $(d, "fpResetStep")); await sleep(1500);
  check(!$(d, "fpDone").hidden, "password changed: " + text(d, "fpResetMsg"));
  check($(d, "fpPassword").value === "", "new password cleared from the page");
  check(!w.localStorage.getItem("numlToken") && !w.localStorage.getItem("ttAuthToken"), "old sessions forgotten on both sides");
  check(d.querySelector("#fpDone a").getAttribute("href") === "../login.html", "'Log in' goes to the Archive login");
  check((await login("numl-f24-55555", "brand-new-pass")).status === 200, "logs in with the new password");
  check((await login("numl-f24-55555", PW)).status === 401, "the old password no longer works");
  check(errors.length === 0, "no page errors " + errors.join("; "));
}
{
  // an account nobody has: same answer, no code, no hint
  const { w, d } = await open("timetable/forgot-password.html");
  $(d, "fpId").value = "nobody-here"; submit(w, $(d, "fpIdStep")); await sleep(1500);
  check(!$(d, "fpResetStep").hidden && lastCode("nobody-here") === null, "unknown account: same next step, nothing sent");
}

console.log("5b. Forgot password: 5 wrong codes close the form");
{
  const { w, d } = await open("timetable/forgot-password.html");
  $(d, "fpId").value = STAFF; submit(w, $(d, "fpIdStep")); await sleep(1500);
  check($(d, "fpUsername").value === STAFF, "hidden username field carries the account");
  const code = lastCode(STAFF);
  $(d, "fpPassword").value = "another-pass-1"; $(d, "fpPassword2").value = "another-pass-1";
  for (let i = 0; i < 5; i++) {
    $(d, "fpCode").value = code === "000000" ? "111111" : "000000";
    submit(w, $(d, "fpResetStep")); await sleep(700);
  }
  check(/locked for an hour/.test(text(d, "fpResetMsg")), "5th wrong code: " + text(d, "fpResetMsg"));
  check($(d, "fpCode").disabled && $(d, "fpResetBtn").disabled && $(d, "fpResend").disabled && $(d, "fpPassword").value === "",
    "locked: form and resend closed, password cleared");
  $(d, "fpBack").click(); await sleep(100);
  check(text(d, "fpResend") === "Resend code", "'Different email or ID' resets the resend label");
}

console.log("5c. tt-api.js: answers that aren't what we expect");
{
  const { w } = await open("timetable/signup.html");
  const A = w.TTApi;
  const fail = async (opts, path = "/api/x") => { try { await A.request("POST", path, { redirectOn401: false, ...opts }); return null; } catch (e) { return e; } };

  check(/^Too many requests from your network\. Try again in 30 seconds\.$/.test(A.describe(429, "Too Many Attempts.", 30)),
    "429 per-address: " + A.describe(429, "Too Many Attempts.", 30));
  check(/in about 2 minutes/.test(A.describe(429, "Too Many Attempts.", 120)), "429 with a long Retry-After in minutes");
  check(A.describe(429, "Please wait a minute before asking for a new code.") === "Please wait a minute before asking for a new code.",
    "429 with the server's own sentence keeps it");
  check(!/API_BASE/.test(A.describe(0, null)), "no-answer message doesn't mention API_BASE: " + A.describe(0, null));

  w.fetch = async () => new Response("<!doctype html><html><body>Netlify page</body></html>", { status: 200, headers: { "Content-Type": "text/html" } });
  let e = await fail({});
  check(e && e.status === 0 && /unexpected answer/.test(e.message), "HTML with 200 is an error, not a success: " + (e && e.message));

  w.fetch = async () => new Response("<html><body>Bad gateway</body></html>", { status: 404 });
  e = await fail({});
  check(e && e.status === 404 && !/</.test(e.message), "HTML error page: no raw HTML in the message: " + (e && e.message));

  w.fetch = async () => new Response(JSON.stringify({ message: "Laravel says no", errors: {} }), { status: 400 });
  e = await fail({});
  check(e && e.message === "Laravel says no", "Laravel {message} shape is read");
  w.fetch = async () => new Response(JSON.stringify({ errors: { email: ["The email is odd."] } }), { status: 400 });
  e = await fail({});
  check(e && e.message === "The email is odd.", "Laravel {errors} shape is read");

  w.fetch = async () => new Response(JSON.stringify({ detail: "Too Many Attempts." }), { status: 429, headers: { "Retry-After": "42" } });
  e = await fail({});
  check(e && e.retryAfter === 42 && /42 seconds/.test(e.message) && !w.TTAuth.isLockout(e), "Retry-After read; a rate limit is not a lockout");
  w.fetch = async () => new Response(JSON.stringify({ detail: "Too many attempts. Try again later." }), { status: 429 });
  check(w.TTAuth.isLockout(await fail({})), "the 5-wrong-codes 429 is a lockout");

  w.fetch = (u, o) => new Promise((resolve, reject) => o.signal.addEventListener("abort", () => reject(new Error("aborted"))));
  e = await fail({ timeoutMs: 100 });
  check(e && e.status === 0 && /took too long/.test(e.message), "no answer in time: " + (e && e.message));

  let sent = null;
  w.localStorage.setItem("ttAuthToken", "stale-token");
  w.fetch = async (u, o) => { sent = o.headers; return new Response("{}", { status: 202 }); };
  await A.request("POST", "/api/auth/forgot-password", { body: {}, public: true });
  check(sent && !("Authorization" in sent), "public auth calls send no stale token");

  let threw = false;
  try { w.TTAuth.loggedIn({ detail: "ok" }); } catch (err) { threw = /unexpected answer/.test(err.message); }
  check(threw && w.localStorage.getItem("numlToken") === null, "loggedIn() refuses an answer without token and user");
}

console.log("6. Mock mode: the pages say they need the backend");
{
  const { d } = await open("timetable/signup.html", null, { mock: true });
  check(!$(d, "suDemo").hidden && /needs the real backend/.test(text(d, "suDemo")), "signup: demo note");
  check($(d, "suEmail").disabled, "signup: form closed");
  const f = await open("timetable/forgot-password.html", null, { mock: true });
  check(f.d.getElementById("fpId").disabled, "forgot: form closed");
}

done();
