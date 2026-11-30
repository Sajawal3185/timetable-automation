/* ==========================================================================
   tt-auth.js  -  shared by signup.html and forgot-password.html.
   Load order: tt-config.js, tt-mock.js, tt-api.js, tt-auth.js, then the page.

   Both pages serve the Archive AND the Timetable: the Archive's login page
   links here with ?from=archive, so "Back to login" and the page you land on
   after signup belong to the side you came from.
   ========================================================================== */
(function () {
  "use strict";

  const C = window.TT_CONFIG;
  const A = C.AUTH;
  const fromArchive = new URLSearchParams(window.location.search).get("from") === "archive";

  // The Archive keeps its own session (common.js: "numlToken" + "numlUser").
  const ARCHIVE = { login: "../login.html", dashboard: "../dashboard.html", TOKEN: "numlToken", USER: "numlUser" };

  function show(node, text, isError) {
    node.textContent = text || "";
    node.className = isError ? "msg error" : "msg";
  }

  /* Links on the page that go "back to login" follow where the person came from;
     links between signup and forgot keep ?from=archive. */
  function fixLinks() {
    document.querySelectorAll("[data-login-link]").forEach((a) => {
      a.href = fromArchive ? ARCHIVE.login : C.PAGES.login;
    });
    if (fromArchive) {
      document.querySelectorAll("[data-keep-from]").forEach((a) => {
        a.href = a.getAttribute("href") + "?from=archive";
      });
    }
  }

  /* "student", "staff", or an error sentence (the same rules as the backend). */
  function emailKind(email) {
    const at = email.indexOf("@");
    if (at < 1 || at !== email.lastIndexOf("@") || /\s/.test(email)) {
      return { error: "Enter your NUML email address." };
    }
    const domain = email.slice(at + 1);
    if (A.STUDENT_EMAILS.some((re) => re.test(email))) return { kind: "student" };
    if (A.STUDENT_DOMAINS.includes(domain)) {
      return { error: "This student email is not in a format we know. It should look like " +
        "numl-f24-26789@numls.edu.pk or numl-isb-f25-23367@numlit.edu.pk." };
    }
    if (A.STAFF_DOMAINS.includes(domain)) return { kind: "staff" };
    const all = A.STUDENT_DOMAINS.concat(A.STAFF_DOMAINS).map((d) => "@" + d).join(", ");
    return { error: "Use your NUML email (ending in " + all + ")." };
  }

  /* Disables the button and counts down; returns a function that stops it and
     puts the label back (it leaves disabled as it is). Counted from a deadline,
     not by ticks: browsers slow timers down in a background tab, which is
     exactly where people are while they fetch the code from their mail. */
  function resendWait(btn) {
    const deadline = Date.now() + A.RESEND_SECONDS * 1000;
    btn.disabled = true;
    function tick() {
      const left = Math.ceil((deadline - Date.now()) / 1000);
      if (left <= 0) {
        clearInterval(timer);
        btn.disabled = false;
        btn.textContent = "Resend code";
      } else {
        btn.textContent = "Resend code (" + left + "s)";
      }
    }
    const timer = setInterval(tick, 500);
    tick();
    return () => { clearInterval(timer); btn.textContent = "Resend code"; };
  }

  /* 5 wrong codes lock the email for an hour (backend EmailCodes). Then neither
     the code nor a new one can work, so the pages close the code form instead of
     inviting more tries. The per-address limit is a 429 too, but it carries
     Retry-After and lasts a minute: that one is just a message. */
  const LOCKED = "Too many wrong codes for this email, so it is locked for an hour. " +
    "Please try again later: a new code won't work before then.";
  function isLockout(err) {
    return Boolean(err) && err.status === 429 && err.retryAfter == null &&
      typeof err.detail === "string" && /too many attempts/i.test(err.detail);
  }

  /* After signup: logged in on both sides (one account, one token), then off to
     the side the person came from. The Timetable keeps only the token and asks
     /api/auth/me on every page; the Archive also keeps the user. */
  function loggedIn(res) {
    // Only a real {token, user} logs anyone in; anything else is an error the page shows.
    if (!res || typeof res.token !== "string" || !res.token || !res.user || typeof res.user.role !== "string") {
      throw new Error("The server sent an unexpected answer. Please try again later.");
    }
    window.TTApi.setToken(res.token);
    try {
      localStorage.setItem(ARCHIVE.TOKEN, res.token);
      localStorage.setItem(ARCHIVE.USER, JSON.stringify(res.user));
    } catch (e) { /* storage blocked: the person can still log in normally */ }
    window.location.replace(fromArchive ? ARCHIVE.dashboard : (C.START_PAGE[res.user.role] || C.PAGES.login));
  }

  /* After a password reset: old sessions ended on the server, so forget them here too. */
  function loggedOut() {
    window.TTApi.clearToken();
    try {
      localStorage.removeItem(ARCHIVE.TOKEN);
      localStorage.removeItem(ARCHIVE.USER);
    } catch (e) { /* nothing stored then */ }
  }

  /* Mock mode has no email: the pages say so and keep their forms closed. */
  function mockNotice(noteId, forms) {
    if (!window.TTApi.isMock) return false;
    const note = document.getElementById(noteId);
    note.hidden = false;
    note.textContent = "Demo mode: this page needs the real backend, because it sends a code by email. " +
      "Set API_BASE in js/timetable/tt-config.js.";
    forms.forEach((f) => f.querySelectorAll("input, select, button").forEach((el) => { el.disabled = true; }));
    return true;
  }

  fixLinks();
  window.TTAuth = { show, emailKind, resendWait, loggedIn, loggedOut, mockNotice, fromArchive, isLockout, LOCKED };
})();
