/* ==========================================================================
   my-timetable.js  -  my-timetable.html (students). Needs common.js, api.js.

   The student's week, inside the Archive with the SAME login: the Archive's
   token works on the timetable endpoints too (one backend, one account), so
   there is no second login and no second session (decided 30 Nov).

     GET /api/auth/me                         -> their section_id (fresh, in case an admin changed it)
     GET /api/timetable?section_id=<id>       -> weekly classes
     GET /api/makeup?section_id=<id>          -> scheduled makeup classes (past dates are left out)
     GET /api/courses, /api/rooms, /api/sections, /api/teachers -> names (the
         timetable answers with ids only, as tt-layout.js loadNames does)

   Names go in with textContent, never innerHTML.
   ========================================================================== */
(async function () {
  "use strict";

  const $ = (id) => document.getElementById(id);
  const summary = $("ttSummary");
  const msg = $("ttMsg");
  const week = $("ttWeek");

  const DAYS = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];
  const dayIndex = (d) => { const i = DAYS.indexOf(d); return i === -1 ? 99 : i; };
  const hhmm = (t) => (t ? String(t).slice(0, 5) : "");

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text != null) node.textContent = text;
    return node;
  }

  function fail(text, isError) {
    summary.textContent = text;
    msg.textContent = isError || "";
    msg.className = "form-msg" + (isError ? " error" : "");
  }

  /* Local dates, not UTC: at 2 a.m. in Pakistan, UTC is still yesterday. */
  function localDate(d) {
    return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
  }
  const now = new Date();
  const todayName = DAYS[(now.getDay() + 6) % 7];   // getDay(): 0 = Sunday
  const todayDate = localDate(now);

  if (!NUML.API_BASE) {
    fail("Demo mode: your timetable needs the real backend. Set API_BASE in js/api.js.");
    return;
  }

  const user = NUML.getUser();
  if (user && user.role !== "student") {
    const a = el("a", null, "Open the Timetable →");
    a.href = "timetable/timetable-login.html";
    fail("This page shows a student's section timetable. Staff and admins use the Timetable app. ");
    summary.appendChild(a);
    return;
  }

  let me;
  try {
    me = await NUML.api("/api/auth/me");
    NUML.setUser(me);   // keeps the saved section up to date
  } catch (err) {
    fail("Your timetable could not be loaded.", err.message);
    return;
  }
  if (me.section_id == null) {
    fail("No timetable to show.", "Your account has no section yet. Ask an admin to set it.");
    return;
  }

  const section = me.section_id;
  const optional = (p) => NUML.api(p).catch(() => []);   // names only: "#id" if a list fails
  let entries, makeups, courses, rooms, sections, teachers;
  try {
    [entries, makeups, courses, rooms, sections, teachers] = await Promise.all([
      NUML.api("/api/timetable?section_id=" + encodeURIComponent(section) + "&limit=2000"),
      NUML.api("/api/makeup?section_id=" + encodeURIComponent(section)),
      optional("/api/courses?limit=500"),
      optional("/api/rooms?limit=500"),
      optional("/api/sections"),
      optional("/api/teachers")
    ]);
  } catch (err) {
    fail("Your timetable could not be loaded.", err.message);
    return;
  }

  const byId = (list) => new Map((Array.isArray(list) ? list : []).map((x) => [x.id, x]));
  const courseById = byId(courses), roomById = byId(rooms), sectionById = byId(sections), teacherById = byId(teachers);
  const course = (id) => { const c = courseById.get(id); return c ? c.code + " " + c.title : "Course #" + id; };
  const room = (id) => (id == null ? "No room" : (roomById.get(id) || {}).name || "Room #" + id);
  const teacher = (id) => (id == null ? "No teacher" : (teacherById.get(id) || {}).name || "Teacher #" + id);
  const sectionName = (sectionById.get(section) || {}).name || "Section #" + section;

  // Makeups on a date that has passed are over; one with no date is kept.
  const upcoming = makeups.filter((m) => !m.class_date || m.class_date >= todayDate);

  const all = entries.map((e) => ({ item: e, makeup: false }))
    .concat(upcoming.map((m) => ({ item: m, makeup: true })))
    .sort((a, b) => (dayIndex(a.item.day_of_week) - dayIndex(b.item.day_of_week)) ||
      String(a.item.start_time).localeCompare(String(b.item.start_time)));

  function card(x) {
    const item = x.item;
    const box = el("article", "tt-class" + (x.makeup ? " makeup" : ""));
    if (x.makeup) box.appendChild(el("span", "tt-tag", "Makeup"));
    box.appendChild(el("span", "tt-time", hhmm(item.start_time) + " – " + hhmm(item.end_time)));
    box.appendChild(el("strong", null, course(item.course_id)));
    box.appendChild(el("span", null, "Room: " + room(item.room_id)));
    box.appendChild(el("span", null, teacher(item.teacher_id)));
    if (x.makeup && item.class_date) box.appendChild(el("small", null, "On " + item.class_date));
    if (x.makeup && item.reason) box.appendChild(el("small", null, item.reason));
    return box;
  }

  // Monday to Friday always; Saturday and Sunday only when they have classes or are today.
  const shownDays = DAYS.filter((d) => d === todayName || all.some((x) => x.item.day_of_week === d) || dayIndex(d) < 5);
  week.replaceChildren();
  shownDays.forEach((day) => {
    const col = el("section", "tt-day" + (day === todayName ? " today" : ""));
    col.setAttribute("aria-label", day);
    col.appendChild(el("h2", null, day === todayName ? day + " (today)" : day));
    const list = all.filter((x) => x.item.day_of_week === day);
    if (!list.length) col.appendChild(el("p", "tt-free", "No classes"));
    list.forEach((x) => col.appendChild(card(x)));
    week.appendChild(col);
  });

  // "Today" at the top: today's classes (a makeup only on its own date).
  const todays = all.filter((x) => x.item.day_of_week === todayName &&
    (!x.makeup || !x.item.class_date || x.item.class_date === todayDate));
  const todayList = $("ttTodayList");
  todayList.replaceChildren();
  if (todays.length) todays.forEach((x) => todayList.appendChild(card(x)));
  else todayList.appendChild(el("p", "tt-free", "No classes today."));
  $("ttToday").hidden = false;

  summary.textContent = sectionName + ": " + entries.length + " weekly class" + (entries.length === 1 ? "" : "es") +
    (upcoming.length ? " and " + upcoming.length + " makeup class" + (upcoming.length === 1 ? "" : "es") : "") + ".";
  msg.textContent = "";
})();
