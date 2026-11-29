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

console.log("6. Mock mode: the pages say they need the backend");
{
  const { d } = await open("timetable/signup.html", null, { mock: true });
  check(!$(d, "suDemo").hidden && /needs the real backend/.test(text(d, "suDemo")), "signup: demo note");
  check($(d, "suEmail").disabled, "signup: form closed");
  const f = await open("timetable/forgot-password.html", null, { mock: true });
  check(f.d.getElementById("fpId").disabled, "forgot: form closed");
}

done();
