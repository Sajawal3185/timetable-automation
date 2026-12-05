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
    // teacher / hod / coordinator: Timetable accounts, with no Archive access (the API refuses them too)
    return { text: "The Archive is for students. Teachers, HODs and coordinators use the Timetable.", link: NUML.PAGES.timetableLogin, label: " Open the Timetable →" };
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
      showError(side === "admin" ? "Enter your email and your password" : "Enter your NUML email and your password");
      return;
    }
    // Students log in with their NUML email only, never a roll number or ID
    // (team decision; Amna's review of #133). Any email goes to the server, so
    // a teacher or admin who types theirs still gets the pointer to their page.
    if (side === "student" && !identifier.includes("@")) {
      showError("Log in with your NUML email (like numl-f24-26789@numls.edu.pk), not a roll number or ID.");
      return;
    }

    // A failed or refused login leaves the session that was there (another tab
    // may be using it); only the token THIS attempt got is thrown away.
    const before = { token: NUML.getToken(), user: NUML.getUser() };
    function putBack() {
      NUML.clearSession();
      if (before.token) NUML.setToken(before.token);
      if (before.user) NUML.setUser(before.user);
    }

    const btn = loginForm.querySelector("button[type=submit]");
    btn.disabled = true;
    let tokenSet = false;
    try {
      const data = await NUML.api("/api/auth/login", {
        method: "POST",
        body: { identifier, password }
      });
      NUML.setToken(data.token);
      tokenSet = true;
      const me = await NUML.api("/api/auth/me");

      const no = refusal(me.role);
      if (no) {
        putBack();   // the refused token is thrown away
        document.getElementById("password").value = "";
        showError(no.text, no.link, no.label);
        return;
      }
      NUML.setUser(me);
      window.location.href = NUML.homeFor(me);
    } catch (err) {
      if (tokenSet) putBack();
      showError(err.status === 401
        ? "Wrong email or password"
        : err.status === 429 ? "Too many attempts. Try again in a minute." : "Something went wrong. Try again.");
    } finally {
      btn.disabled = false;
    }
  });
})();
