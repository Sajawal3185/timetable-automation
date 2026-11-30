/* ==========================================================================
   tt-signup.js  -  signup.html. Needs tt-config.js, tt-api.js, tt-auth.js.

   There is no list of students or teachers from the university, so the
   official NUML email is the proof of identity (backend-php SignupController):
     1. The person types their email. Its format picks the form:
          numl-f24-26789@numls.edu.pk, numl-isb-f25-23367@numlit.edu.pk -> student
          name@numl.edu.pk                                               -> staff
          other @numls / @numlit addresses, other domains                -> refused
     2. They fill in the form. POST /api/auth/signup emails a 6-digit code.
        Nothing is an account yet.
     3. They type the code. POST /api/auth/verify-email creates the account and
        logs them in: a student as `student`, staff as `teacher` (no approval;
        an admin links a teacher account to its teacher record later).

   The role is never sent: the backend decides it from the email. Every check
   here is only a hint; the backend rechecks all of them. The password goes to
   the server only and is cleared from the form as soon as it has been sent.
   ========================================================================== */
(function () {
  "use strict";

  const C = window.TT_CONFIG;
  const A = C.AUTH;
  const T = window.TTAuth;
  const $ = (id) => document.getElementById(id);

  const steps = { email: $("suEmailStep"), details: $("suDetailsStep"), code: $("suCodeStep") };
  const deptSelect = $("suDept");
  const sectionSelect = $("suSection");

  let email = "";
  let isStudent = false;
  let options = null;          // {departments, sections} from the server
  let stopResendWait = () => {};

  function goTo(step) {
    Object.keys(steps).forEach((k) => { steps[k].hidden = k !== step; });
    const first = steps[step].querySelector("input:not([disabled]), select:not([disabled]), a");
    if (first) first.focus();
  }

  function clearPasswords() {
    $("suPassword").value = "";
    $("suPassword2").value = "";
  }

  if (T.mockNotice("suDemo", Object.values(steps))) return;

  /* ---- Step 1: email ---------------------------------------------------- */
  steps.email.addEventListener("submit", async (event) => {
    event.preventDefault();
    const msg = $("suEmailMsg");
    const typed = $("suEmail").value.trim().toLowerCase();
    if (!typed) { T.show(msg, "Enter your NUML email.", true); return; }

    const check = T.emailKind(typed);
    if (check.error) { T.show(msg, check.error, true); return; }

    email = typed;
    $("suUsername").value = email;   // pairs the password with the email for password managers
    isStudent = check.kind === "student";
    $("suEmailShown").textContent = email;
    $("suKind").textContent = isStudent ? "Student account" : "Staff account";
    $("suStudentFields").hidden = !isStudent;
    $("suStaffNote").hidden = isStudent;
    T.show(msg, "");

    if (!options) {
      const btn = steps.email.querySelector("button[type=submit]");
      btn.disabled = true;
      try {
        options = await window.TTApi.request("GET", "/api/auth/signup-options", { redirectOn401: false, public: true });
        fillDepartments();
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
  function option(value, text) {
    const o = document.createElement("option");
    o.value = value;
    o.textContent = text;
    return o;
  }

  function fillDepartments() {
    deptSelect.replaceChildren(option("", "Choose your department"));
    options.departments.forEach((d) => deptSelect.appendChild(option(d.id, d.name)));
  }

  deptSelect.addEventListener("change", () => {
    const deptId = Number(deptSelect.value);
    const list = deptId ? options.sections.filter((s) => s.department_id === deptId) : [];
    sectionSelect.replaceChildren(option("", deptId
      ? (list.length ? "Choose your section" : "No sections yet: ask your admin to add yours")
      : "Choose your department first"));
    list.forEach((s) => sectionSelect.appendChild(option(s.id, s.name)));
    sectionSelect.disabled = list.length === 0;
  });

  $("suChangeEmail").addEventListener("click", () => goTo("email"));

  steps.details.addEventListener("submit", async (event) => {
    event.preventDefault();
    const msg = $("suDetailsMsg");
    const name = $("suName").value.trim();
    const pw = $("suPassword").value;
    const pw2 = $("suPassword2").value;
    const roll = $("suRoll").value.trim().toLowerCase();

    // Quick checks, in the order of the form, so the first problem is shown
    if (!name) { T.show(msg, "Enter your full name.", true); $("suName").focus(); return; }
    if (!deptSelect.value) { T.show(msg, "Choose your department.", true); deptSelect.focus(); return; }
    if (isStudent) {
      if (!sectionSelect.value) { T.show(msg, "Choose your section.", true); sectionSelect.focus(); return; }
      if (!A.ROLL_NUMBER.test(roll)) { T.show(msg, "Roll number should look like se-9244330.", true); $("suRoll").focus(); return; }
    }
    if (pw.length < C.MIN_PASSWORD || new TextEncoder().encode(pw).length > C.MAX_PASSWORD) {
      T.show(msg, "Password must be " + C.MIN_PASSWORD + " to " + C.MAX_PASSWORD + " characters.", true);
      $("suPassword").focus();
      return;
    }
    if (pw !== pw2) { T.show(msg, "The two passwords don't match.", true); $("suPassword2").focus(); return; }

    const body = { email, name, department_id: Number(deptSelect.value), password: pw };
    if (isStudent) Object.assign(body, { section_id: Number(sectionSelect.value), roll_number: roll });

    const btn = $("suDetailsBtn");
    btn.disabled = true;
    T.show(msg, "Sending the code…");
    try {
      await window.TTApi.request("POST", "/api/auth/signup", { body, redirectOn401: false, public: true });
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
      // 409: the email or the roll number has an account; the server says which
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
      await window.TTApi.request("POST", "/api/auth/resend-code", { body: { email }, redirectOn401: false, public: true });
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
      const res = await window.TTApi.request("POST", "/api/auth/verify-email", { body: { email, code }, redirectOn401: false, public: true });
      T.loggedIn(res);
      stopResendWait();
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
