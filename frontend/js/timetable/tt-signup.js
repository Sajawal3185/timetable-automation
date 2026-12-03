/* ==========================================================================
   tt-signup.js  -  signup.html (teachers). Needs tt-config.js, tt-api.js, tt-auth.js.

   Teachers sign up with their NUML email (decided 3 Dec). There is no list of
   staff from the university, so the inbox is the proof (backend-php
   SignupController, signup.staff_domains):
     1. The teacher types name@numl.edu.pk. Student emails are sent to the
        Archive's signup; other domains are refused here AND on the server.
     2. Name, department, password. POST /api/auth/signup emails a 6-digit
        code. Nothing is an account yet.
     3. The code. POST /api/auth/verify-email creates a TEACHER account and
        logs them in; they land on their start page.

   The role is never sent: the backend decides it from the email, and signup
   never makes anyone more than a teacher (HOD and coordinator are set by the
   department's coordinator or an admin). The password goes to the server only
   and is cleared from the form once it has been sent.

   Every check here is only a hint; the backend rechecks all of them.
   ========================================================================== */
(function () {
  "use strict";

  const C = window.TT_CONFIG;
  const A = C.AUTH;
  const T = window.TTAuth;
  const $ = (id) => document.getElementById(id);

  const STUDENT_DOMAINS = ["numls.edu.pk", "numlit.edu.pk"];
  const steps = { email: $("suEmailStep"), details: $("suDetailsStep"), code: $("suCodeStep") };
  const deptSelect = $("suDept");

  let email = "";
  let departmentsLoaded = false;
  let stopResendWait = () => {};

  function goTo(step) {
    Object.keys(steps).forEach((k) => { steps[k].hidden = k !== step; });
    const first = steps[step].querySelector("input:not([disabled]):not([hidden]), select:not([disabled]), a");
    if (first) first.focus();
  }

  function clearPasswords() {
    $("suPassword").value = "";
    $("suPassword2").value = "";
  }

  /* All public calls: no token, and a 401 is a message here, not a trip to the login. */
  function post(path, body) {
    return window.TTApi.request("POST", path, { body, redirectOn401: false, public: true });
  }

  /* null if it is a staff email, otherwise what to tell the person. */
  function emailError(typed) {
    const at = typed.indexOf("@");
    if (at < 1 || at !== typed.lastIndexOf("@") || /\s/.test(typed)) return "Enter your NUML email address.";
    const domain = typed.slice(at + 1);
    if (domain === C.STAFF_EMAIL_DOMAIN) return null;
    if (STUDENT_DOMAINS.includes(domain)) return "That's a student email. Students sign up in the Archive (link below).";
    return "Use your NUML email, ending in @" + C.STAFF_EMAIL_DOMAIN + ".";
  }

  function passwordError(pw, pw2) {
    if (pw.length < C.MIN_PASSWORD || new TextEncoder().encode(pw).length > C.MAX_PASSWORD) {
      return "Password must be " + C.MIN_PASSWORD + " to " + C.MAX_PASSWORD + " characters.";
    }
    return pw === pw2 ? null : "The two passwords don't match.";
  }

  function option(value, text) {
    const o = document.createElement("option");
    o.value = value;
    o.textContent = text;
    return o;
  }

  if (T.mockNotice("suDemo", Object.values(steps))) return;

  /* ---- Step 1: email ---------------------------------------------------- */
  steps.email.addEventListener("submit", async (event) => {
    event.preventDefault();
    const msg = $("suEmailMsg");
    const typed = $("suEmail").value.trim().toLowerCase();
    if (!typed) { T.show(msg, "Enter your NUML email.", true); return; }
    const problem = emailError(typed);
    if (problem) { T.show(msg, problem, true); return; }

    email = typed;
    $("suUsername").value = email;   // pairs the password with the email for password managers
    $("suEmailShown").textContent = email;
    T.show(msg, "");

    if (!departmentsLoaded) {
      const btn = steps.email.querySelector("button[type=submit]");
      btn.disabled = true;
      try {
        const options = await window.TTApi.request("GET", "/api/auth/signup-options", { redirectOn401: false, public: true });
        deptSelect.replaceChildren(option("", "Choose your department"));
        options.departments.forEach((d) => deptSelect.appendChild(option(d.id, d.name)));
        departmentsLoaded = true;
      } catch (err) {
        T.show(msg, "Could not load the departments. " + err.message, true);
        return;
      } finally {
        btn.disabled = false;
      }
    }
    goTo("details");
  });

  /* ---- Step 2: details -------------------------------------------------- */
  $("suChangeEmail").addEventListener("click", () => goTo("email"));

  steps.details.addEventListener("submit", async (event) => {
    event.preventDefault();
    const msg = $("suDetailsMsg");
    const name = $("suName").value.trim();

    // Quick checks, in the order of the form, so the first problem is shown
    if (!name) { T.show(msg, "Enter your full name.", true); $("suName").focus(); return; }
    if (!deptSelect.value) { T.show(msg, "Choose your department.", true); deptSelect.focus(); return; }
    const pwProblem = passwordError($("suPassword").value, $("suPassword2").value);
    if (pwProblem) { T.show(msg, pwProblem, true); $("suPassword").focus(); return; }

    const btn = $("suDetailsBtn");
    btn.disabled = true;
    T.show(msg, "Sending the code…");
    try {
      await post("/api/auth/signup", {
        email, name, password: $("suPassword").value, department_id: Number(deptSelect.value)
      });
      clearPasswords();   // sent: no need to keep it in the page
      T.show(msg, "");
      $("suCodeEmail").textContent = email;
      $("suCode").value = "";
      lockCodeForm(false);
      T.show($("suCodeMsg"), "");
      stopResendWait();
      stopResendWait = T.resendWait($("suResend"));
      goTo("code");
    } catch (err) {
      // 409: this email already has an account (the server says so)
      T.show(msg, T.isLockout(err) ? T.LOCKED : err.message, true);
    } finally {
      btn.disabled = false;
    }
  });

  /* ---- Step 3: code ----------------------------------------------------- */

  /* Locked (5 wrong codes): close the code form and the resend button, so nobody
     keeps asking for codes that can't work. "Change details" stays open. */
  function lockCodeForm(locked) {
    if (locked) stopResendWait();
    ["suCode", "suCodeBtn", "suResend"].forEach((id) => { $(id).disabled = locked; });
  }

  $("suResend").addEventListener("click", async () => {
    const btn = $("suResend");
    const msg = $("suCodeMsg");
    btn.disabled = true;   // one request at a time
    try {
      await post("/api/auth/resend-code", { email });
      T.show(msg, "A new code is on its way.");
      stopResendWait();
      stopResendWait = T.resendWait(btn);
    } catch (err) {
      if (T.isLockout(err)) {
        lockCodeForm(true);
        T.show(msg, T.LOCKED, true);
        return;
      }
      T.show(msg, err.status === 400 ? err.message + " Use \"Change details\" to send it again." : err.message, true);
      btn.disabled = false;
    }
  });

  // Back to the form: the password was cleared after sending, so it is typed again
  $("suBack").addEventListener("click", () => goTo("details"));

  steps.code.addEventListener("submit", async (event) => {
    event.preventDefault();
    const msg = $("suCodeMsg");
    const code = $("suCode").value.trim();
    if (!new RegExp("^\\d{" + A.CODE_LENGTH + "}$").test(code)) {
      T.show(msg, "Enter the " + A.CODE_LENGTH + "-digit code from the email.", true);
      return;
    }

    const btn = $("suCodeBtn");
    btn.disabled = true;
    T.show(msg, "Checking…");
    try {
      const res = await post("/api/auth/verify-email", { email, code });
      stopResendWait();
      window.TTApi.setToken(res.token);   // the token only, never the user object
      if (res.user.role === "student") {  // can't happen from this page; just in case
        window.TTApi.studentToArchive(res.user);
        return;
      }
      T.show(msg, "Account created. Opening your timetable…");
      window.location.replace(C.START_PAGE[res.user.role] || C.PAGES.timetable);
    } catch (err) {
      if (T.isLockout(err)) {
        lockCodeForm(true);
        T.show(msg, T.LOCKED, true);
        return;
      }
      T.show(msg, err.message, true);
      $("suCode").select();
      btn.disabled = false;
    }
  });
})();
