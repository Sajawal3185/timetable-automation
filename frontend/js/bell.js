/* ==========================================================================
   bell.js  -  the Archive's notification bell (students and admins).
   Load order: common.js, api.js, then this file.

   What people are told (the backend writes the notifications):
     students  their section's classes changed (a swap requested, approved or
               rejected, a makeup class added), and their upload was approved
               or not
     admins    an upload is waiting for review
   The same endpoints as the Timetable's bell (timetable/tt-bell.js):
     GET   /api/notifications/unread-count   every 15 s, only while the tab is
                                             visible (cheap: just {count})
     GET   /api/notifications?limit=20       only when the list is opened
     PATCH /api/notifications/{id}/read      "Mark as read"
     POST  /api/notifications/read-all       "Mark all read"

   Where it goes: the two dashboards have their own header with an empty
   <div id="numlBellSlot">; every other page gets a slot in common.js's nav
   bar, just before the name. Mock mode (no API_BASE) has no notifications,
   so there is no bell. Messages go in with textContent, never innerHTML.
   ========================================================================== */
(function () {
  "use strict";

  const POLL_MS = 15000;
  const LIST_LIMIT = 20;

  /* A short label for each kind of notification, and where it leads. */
  const KINDS = {
    swap_requested: { label: "Class swap requested" },
    swap_approved: { label: "Class moved", page: "timetable" },
    swap_rejected: { label: "Class swap rejected" },
    makeup_added: { label: "Makeup class", page: "timetable" },
    upload_approved: { label: "Your upload is public", page: null },
    upload_rejected: { label: "Your upload was not approved" },
    upload_pending: { label: "Upload to review", page: "review" }
  };

  let timer = null;
  let slot = null;
  let button = null;
  let badge = null;
  let panel = null;

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  }

  /* "2026-12-03T10:15:00" -> "2026-12-03 10:15" (no timezone guessing). */
  const when = (iso) => (iso ? String(iso).replace("T", " ").slice(0, 16) : "");

  function injectStyles() {
    if (document.getElementById("numl-bell-style")) return;
    const style = document.createElement("style");
    style.id = "numl-bell-style";
    style.textContent = `
      .numl-bell-slot{position:relative;display:inline-flex;align-items:center}
      .numl-bell{position:relative;display:inline-flex;align-items:center;justify-content:center;
        width:40px;height:40px;padding:0;border:0;border-radius:10px;background:none;color:inherit;cursor:pointer}
      .numl-nav .numl-bell{color:#222;padding:0}
      .dash-bar .numl-bell{color:#fff}
      .numl-bell:hover{background:rgba(127,127,127,.18)}
      .numl-bell:focus-visible{outline:3px solid #7cc4ff;outline-offset:2px}
      .numl-bell svg{width:22px;height:22px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
      .numl-bell-badge{position:absolute;top:2px;right:0;min-width:18px;height:18px;padding:0 5px;border-radius:9px;
        background:#dc2626;color:#fff;font:700 11px/18px system-ui,sans-serif;text-align:center}
      .numl-bell-panel{position:absolute;top:calc(100% + 8px);right:0;z-index:1000;width:min(360px,92vw);max-height:440px;
        overflow:auto;padding:12px;text-align:left;color:#222;background:#fff;border:1px solid #ddd;border-radius:12px;
        box-shadow:0 6px 20px rgba(0,0,0,.15);font:400 14px system-ui,sans-serif}
      .numl-bell-head{display:flex;align-items:center;justify-content:space-between;gap:8px;margin:0 0 8px}
      .numl-bell-head strong{font-size:15px;color:#0b1f4d}
      .numl-bell-panel button.numl-link,.numl-bell-panel a.numl-link{padding:2px 0;border:0;background:none;
        color:#2563eb;font:600 13px system-ui,sans-serif;text-decoration:none;cursor:pointer}
      .numl-bell-panel button.numl-link:disabled{color:#94a3b8;cursor:default}
      .numl-note .numl-link + .numl-link{margin-left:14px}
      .numl-note{padding:10px 8px;border-bottom:1px solid #eee}
      .numl-note:last-child{border-bottom:0}
      .numl-note.unread{background:#f5f8fe;border-radius:8px}
      .numl-note .numl-kind{display:block;margin:0 0 2px;font-size:12px;font-weight:700;color:#0b1f4d}
      .numl-note p{margin:0 0 4px;color:#222}
      .numl-note small{color:#64748b;margin-right:10px}
      .numl-bell-panel .numl-empty,.numl-bell-panel .numl-error{margin:12px 0;color:#64748b}
      .numl-bell-panel .numl-error{color:#dc2626}
    `;
    document.head.appendChild(style);
  }

  function bellIcon() {
    const ns = "http://www.w3.org/2000/svg";
    const svg = document.createElementNS(ns, "svg");
    svg.setAttribute("viewBox", "0 0 24 24");
    svg.setAttribute("aria-hidden", "true");
    ["M18 8a6 6 0 10-12 0c0 7-3 9-3 9h18s-3-2-3-9", "M13.7 21a2 2 0 01-3.4 0"].forEach((d) => {
      const path = document.createElementNS(ns, "path");
      path.setAttribute("d", d);
      svg.appendChild(path);
    });
    return svg;
  }

  function setCount(count) {
    badge.hidden = !count;
    badge.textContent = count > 99 ? "99+" : String(count);
    button.setAttribute("aria-label", count ? "Notifications, " + count + " unread" : "Notifications");
  }

  async function refreshCount() {
    if (!button || document.hidden) return;
    try {
      const data = await window.NUML.api("/api/notifications/unread-count");
      setCount(data.count);
      button.removeAttribute("title");
    } catch (err) {
      // A 401 is already on its way to the login page. Anything else: keep the
      // old badge and say why on hover, instead of an error every 15 seconds.
      button.title = "Could not check notifications: " + err.message;
    }
  }

  function showError(err) {
    panel.appendChild(el("p", "numl-error", err.message || "Something went wrong."));
  }

  async function markRead(id) {
    try {
      await window.NUML.api("/api/notifications/" + encodeURIComponent(id) + "/read", { method: "PATCH" });
    } catch (err) {
      showError(err);
      return;
    }
    await Promise.all([loadList(), refreshCount()]);
  }

  async function markAllRead() {
    try {
      await window.NUML.api("/api/notifications/read-all", { method: "POST" });
    } catch (err) {
      showError(err);
      return;
    }
    await Promise.all([loadList(), refreshCount()]);
  }

  function linkFor(kind) {
    const page = kind && kind.page && window.NUML.PAGES[kind.page];
    if (!page) return null;
    if (kind.page === "review" && !window.NUML.isAdmin(window.NUML.getUser())) return null;
    if (kind.page === "timetable" && window.NUML.isAdmin(window.NUML.getUser())) return null;
    const a = el("a", "numl-link", kind.page === "review" ? "Open the review page" : "Open My Timetable");
    a.href = page;
    return a;
  }

  function renderList(items) {
    panel.replaceChildren();
    const all = el("button", "numl-link", "Mark all read");
    all.type = "button";
    all.disabled = !items.some((n) => !n.is_read);
    all.addEventListener("click", markAllRead);
    const head = el("div", "numl-bell-head");
    head.append(el("strong", null, "Notifications"), all);
    panel.appendChild(head);

    if (!items.length) {
      panel.appendChild(el("p", "numl-empty", "No notifications yet."));
      return;
    }
    items.forEach((n) => {
      const kind = KINDS[n.type] || null;
      const row = el("div", "numl-note" + (n.is_read ? "" : " unread"));
      if (kind) row.appendChild(el("span", "numl-kind", kind.label));
      row.appendChild(el("p", null, n.message));
      row.appendChild(el("small", null, when(n.created_at)));
      if (!n.is_read) {
        const read = el("button", "numl-link", "Mark as read");
        read.type = "button";
        read.addEventListener("click", () => markRead(n.id));
        row.appendChild(read);
      }
      const link = linkFor(kind);
      if (link) {
        row.appendChild(document.createTextNode(" "));
        row.appendChild(link);
      }
      panel.appendChild(row);
    });
  }

  async function loadList() {
    try {
      renderList(await window.NUML.api("/api/notifications?limit=" + LIST_LIMIT));
    } catch (err) {
      panel.replaceChildren();
      showError(err);
    }
  }

  function toggle(open) {
    panel.hidden = !open;
    button.setAttribute("aria-expanded", String(open));
    if (open) loadList();
  }

  /* The dashboards bring their own slot; the other pages get one in the nav bar. */
  function findSlot() {
    const own = document.getElementById("numlBellSlot");
    if (own) return own;
    const nav = document.querySelector(".numl-nav");
    if (!nav) return null;
    const made = el("span");
    made.id = "numlBellSlot";
    nav.insertBefore(made, nav.querySelector(".who") || nav.querySelector("button"));
    return made;
  }

  function start() {
    if (timer) return;
    slot = findSlot();
    if (!slot) return;
    injectStyles();
    slot.classList.add("numl-bell-slot");

    button = el("button", "numl-bell");
    button.type = "button";
    button.setAttribute("aria-haspopup", "true");
    button.setAttribute("aria-expanded", "false");
    button.setAttribute("aria-label", "Notifications");
    button.appendChild(bellIcon());
    badge = el("span", "numl-bell-badge");
    badge.setAttribute("aria-hidden", "true");
    badge.hidden = true;
    button.appendChild(badge);
    panel = el("div", "numl-bell-panel");
    panel.setAttribute("role", "region");
    panel.setAttribute("aria-label", "Notifications");
    panel.hidden = true;
    slot.append(button, panel);

    button.addEventListener("click", () => toggle(panel.hidden));
    document.addEventListener("click", (e) => { if (!panel.hidden && !slot.contains(e.target)) toggle(false); });
    document.addEventListener("keydown", (e) => { if (e.key === "Escape" && !panel.hidden) toggle(false); });
    document.addEventListener("visibilitychange", () => { if (!document.hidden) refreshCount(); });

    refreshCount();
    timer = window.setInterval(refreshCount, POLL_MS);
  }

  function stop() {
    if (timer) window.clearInterval(timer);
    timer = null;
  }

  function init() {
    const N = window.NUML;
    if (!N || !N.api || !N.API_BASE) return;     // no api.js, or mock mode: no notifications
    if (!N.getUser() || !N.getToken()) return;   // logged out: common.js is sending them to the login
    start();
  }

  // After common.js's own DOMContentLoaded work, which builds the nav bar.
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }

  window.NUMLBell = { refreshCount, stop };
})();
