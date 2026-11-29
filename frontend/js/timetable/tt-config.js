
/* ==========================================================================
   tt-config.js - The ONE place that decides mock data vs the real backend.

   API_BASE
     ""                      -> MOCK MODE. Requests are answered by tt-mock.js
                                from the JSON files in frontend/mock/db/.
     "http://localhost:8000" -> REAL MODE. Every request goes to the backend
                                with "Authorization: Bearer <token>".
   Signup and forgot password need the real backend (they send emails).

   ========================================================================== */

window.TT_CONFIG = Object.freeze({
    API_BASE: "https://numl-archive.onrender.com",

    // Separate from the Archive's "numlUser" key so the two sessions never mix.
    // Only the token is stored. The profile is re-read from /api/auth/me on
    // every page load, so the browser never holds a role it could edit.
    TOKEN_KEY: "ttAuthToken",

    MIN_PASSWORD: 8,
    MAX_PASSWORD: 72,   // bytes: bcrypt's limit, which the backend enforces
    POLL_MS: 15000,
    TERM: "Fall 2026",

    // Signup and forgot password. A copy of backend-php/config/timetable.php
    // "signup" (decided 28 Nov): these only pick the right form and catch typos
    // early; the backend rechecks everything and decides the role itself.
    AUTH: Object.freeze({
        // numl-f24-26789@numls.edu.pk, numl-isb-f25-23367@numlit.edu.pk
        STUDENT_EMAILS: Object.freeze([
            /^numl-[a-z]\d{2}-\d+@numls\.edu\.pk$/,
            /^numl-[a-z]{2,5}-[a-z]\d{2}-\d+@numlit\.edu\.pk$/
        ]),
        STUDENT_DOMAINS: Object.freeze(["numls.edu.pk", "numlit.edu.pk"]),
        STAFF_DOMAINS: Object.freeze(["numl.edu.pk"]),   // name@numl.edu.pk: a teacher
        ROLL_NUMBER: /^[a-z]{2,4}-\d{6,8}$/,              // Identifiers::ROLL_NUMBER_PATTERN
        CODE_LENGTH: 6,
        RESEND_SECONDS: 60
    }),

    // File names of the timetable pages.
    PAGES: Object.freeze({
        archive: "../index.html",
        login: "timetable-login.html",
        signup: "signup.html",
        forgot: "forgot-password.html",
        timetable: "timetable.html",
        swaps: "swaps.html",
        approvals: "swap-approvals.html",
        makeup: "makeup.html",
        admin: "admin.html"
    }),

    // Where each role lands after login.
    START_PAGE: Object.freeze({
        student: "timetable.html",
        teacher: "timetable.html",
        hod: "swap-approvals.html",
        admin: "admin.html"
    })
});
