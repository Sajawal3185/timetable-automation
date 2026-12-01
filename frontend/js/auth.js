/* ==========================================================================
   auth.js  -  the two LOGIN pages: login.html (students) and admin-login.html.
   The form says which one it is: <form id="loginForm" data-side="student|admin">.
   Requires common.js, then api.js, to be loaded before this file.

   Decided 30 Nov: the Archive is for students; the admins (personal emails)
   have their own login. Both pages call the same POST /api/auth/login and
   then check the role the server sends back. The role comes from the
   database, so nobody can pick it; the second page is for clarity, not
   security. A wrong-side login gets a pointer to the right page, and its
   token is thrown away.
   ========================================================================== */
(function () {
  "use strict";

  const loginForm = document.getElementById("loginForm");
  if (!loginForm) return;

  const side = loginForm.dataset.side === "admin" ? "admin" : "student";
  const msg = document.getElementById("msg");

  /* Who may use this page; null = yes, otherwise {text, link?, label?}. */
  function refusal(role) {
    if (side === "admin") {
      return role === "admin" ? null
        : { text: "This login is for admins. ", link: NUML.PAGES.login, label: "Students log in here →" };
    }
    if (role === "student") return null;
    if (role === "admin") {
      return { text: "Admin accounts log in on the admin page. ", link: NUML.PAGES.adminLogin, label: "Admins log in here →" };
    }
    // teacher / hod: they have Timetable accounts, not Archive ones
    return { text: "The Archive is for students. Teachers and HODs use the Timetable.", link: "timetable/timetable-login.html", label: " Open the Timetable →" };
  }

  function showError(text, link, label) {
    msg.className = "msg error";
    msg.textContent = text;
    if (link) {
      const a = document.createElement("a");
      a.href = link;
      a.textContent = label;
      msg.appendChild(a);
    }
  }

  // Already logged in on THIS side? Skip the form. (A session from the other
  // side stays as it is: logging in here replaces it.)
  const saved = NUML.getUser();
  if (saved && NUML.getToken() && !refusal(saved.role)) {
    window.location.replace(NUML.homeFor(saved));
    return;
  }

  loginForm.addEventListener("submit", async (event) => {
    event.preventDefault();

    const identifier = document.getElementById("identifier").value.trim();
    const password = document.getElementById("password").value;
    msg.textContent = "";
    msg.className = "msg";

    if (!identifier || !password) {
      showError(side === "admin" ? "Enter your email and your password" : "Enter your NUML email or ID and your password");
      return;
    }

    const btn = loginForm.querySelector("button[type=submit]");
    btn.disabled = true;
    try {
      const data = await NUML.api("/api/auth/login", {
        method: "POST",
        body: { identifier, password }
      });
      NUML.setToken(data.token);
      const me = await NUML.api("/api/auth/me");

      const no = refusal(me.role);
      if (no) {
        NUML.clearSession();   // the token is thrown away, nothing is kept
        document.getElementById("password").value = "";
        showError(no.text, no.link, no.label);
        return;
      }
      NUML.setUser(me);
      window.location.href = NUML.homeFor(me);
    } catch (err) {
      NUML.clearSession();
      showError(err.status === 401
        ? (side === "admin" ? "Wrong email or password" : "Wrong email/ID or password")
        : err.status === 429 ? "Too many attempts. Try again in a minute." : "Something went wrong. Try again.");
    } finally {
      btn.disabled = false;
    }
  });
})();
