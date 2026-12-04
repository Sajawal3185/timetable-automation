// My Timetable (html/my-timetable.html): a student's week inside the Archive,
// with the Archive login (no second login). Needs the demo seed. The makeup
// checks run with WITH_MAKEUPS=1, after adding the three makeups of README.md
// (today, last week and in three weeks, all for section 1).
import { API, open, check, done, login } from "./lib.mjs";

// Depends on the demo seed (DemoSeed): BSSE-5A has 7 weekly classes, and the
// roster student se-9244330 is in it. A change to the seed changes the counts checked here.
const $ = (d, id) => d.getElementById(id);
const withMakeups = Boolean(process.env.WITH_MAKEUPS);
const DAYS = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];
const todayName = DAYS[(new Date().getDay() + 6) % 7];

console.log("1. A student sees their section's week, with the Archive login only");
{
  const { d, errors } = await open("my-timetable.html", "se-9244330", { wait: 2500 });
  const summary = $(d, "ttSummary").textContent;
  check(/^BSSE-5A: 7 weekly classes/.test(summary), "summary names the section and counts the classes: " + summary);
  if (!withMakeups) console.log("  (makeup checks skipped: set WITH_MAKEUPS=1, see README.md)");

  const cards = [...d.querySelectorAll("#ttWeek .tt-class")];
  const weekly = cards.filter((c) => !c.classList.contains("makeup"));
  check(weekly.length === 7, "7 weekly class cards: " + weekly.length);
  check(!cards.some((c) => /Course #|Room #|Teacher #/.test(c.textContent)), "course, room and teacher names resolved");
  check(cards.every((c) => /\d\d:\d\d – \d\d:\d\d/.test(c.querySelector(".tt-time").textContent)), "times shown as HH:MM – HH:MM");

  const days = [...d.querySelectorAll("#ttWeek .tt-day h2")].map((h) => h.textContent.replace(" (today)", ""));
  check(days.slice(0, 5).join() === DAYS.slice(0, 5).join(), "Monday to Friday, in order: " + days.join(", "));
  const todayCol = d.querySelector("#ttWeek .tt-day.today");
  check(todayCol && todayCol.getAttribute("aria-label") === todayName, "today's column is marked: " + todayName);

  // The Today box holds exactly today's weekly classes (as cards), or says there are none.
  const todaysWeekly = todayCol ? todayCol.querySelectorAll(".tt-class:not(.makeup)").length : -1;
  const boxWeekly = d.querySelectorAll("#ttTodayList .tt-class:not(.makeup)").length;
  check(!$(d, "ttToday").hidden && boxWeekly === todaysWeekly &&
    (todaysWeekly > 0 || /No classes today/.test($(d, "ttTodayList").textContent)),
    "the Today box has today's " + todaysWeekly + " class card(s)");

  const week = $(d, "ttWeek");
  check(week.getAttribute("tabindex") === "0" && week.getAttribute("role") === "region" && !!week.getAttribute("aria-label"),
    "the sideways-scrolling week is focusable, with a label");

  if (withMakeups) {
    const makeups = cards.filter((c) => c.classList.contains("makeup"));
    check(makeups.length === 1 && /Makeup for the cancelled class/.test(makeups[0].textContent),
      "this week's makeup in the grid; last week's and the one in three weeks are not");
    check(/and 1 makeup class this week; 1 later\.$/.test(summary), "summary counts them: " + summary);
    check(d.querySelectorAll("#ttTodayList .tt-class.makeup").length === 1, "today's makeup is in the Today box");
    const upcoming = [...d.querySelectorAll("#ttUpcomingList .tt-class")];
    check(!$(d, "ttUpcoming").hidden && upcoming.length === 1 && /Makeup in three weeks/.test(upcoming[0].textContent),
      "the one in three weeks is under Upcoming makeups");
  } else {
    check($(d, "ttUpcoming").hidden, "no Upcoming makeups box without makeups");
  }

  const nav = [...d.querySelectorAll(".numl-nav a")];
  const active = nav.find((a) => a.classList.contains("active"));
  check(active && active.textContent === "My Timetable", "nav has My Timetable, marked active");
  check(errors.length === 0, "no page errors " + errors.join("; "));
}

console.log("2. Another section's student sees only their own classes");
{
  const { d } = await open("my-timetable.html", "cs-9255101", { wait: 2500 });
  const summary = $(d, "ttSummary").textContent;
  check(/^BSCS-3A: /.test(summary), "BSCS-3A's week: " + summary);
  check(![...d.querySelectorAll(".tt-class.makeup")].length, "no makeups from section 1");
}

console.log("3. Staff and admins are pointed to the Timetable app, and don't get the link");
{
  const { d } = await open("my-timetable.html", "tr-100201", { wait: 1500 });
  const link = d.querySelector("#ttSummary a");
  check(/Staff and admins use the Timetable app/.test($(d, "ttSummary").textContent) && link &&
    link.getAttribute("href") === "timetable/timetable-login.html", "a teacher gets the Timetable link");
  check(!d.querySelector(".tt-class"), "no classes shown to them");

  for (const [who, role] of [["adm-100001", "admin"], ["tr-100201", "teacher"], ["hod-100301", "HOD"]]) {
    const p = await open("pastpapers.html", who, { wait: 800 });
    const labels = [...p.d.querySelectorAll(".numl-nav a")].map((x) => x.textContent);
    check(!labels.includes("My Timetable"), `no My Timetable in the ${role}'s nav: ${labels.join(", ")}`);
  }
}

console.log("4. The student dashboard links here, not to the Timetable login");
{
  const { d } = await open("dashboard.html", "se-9244330", { wait: 800 });
  const links = [...d.querySelectorAll('a[href="my-timetable.html"]')];
  check(links.length === 2 && links.every((a) => /My Timetable/.test(a.textContent)), "top menu and side menu -> My Timetable, same label");
  check(![...d.querySelectorAll("a")].some((a) => a.getAttribute("href") === "timetable/timetable-login.html"), "no Timetable login link for students");
}

console.log("5. A student can read the timetable, not change it");
{
  const student = await login("se-9244330");
  const post = (path, body = {}) => fetch(API + path, {
    method: "POST",
    headers: { Authorization: "Bearer " + student.token, "Content-Type": "application/json", Accept: "application/json" },
    body: JSON.stringify(body)
  }).then((r) => r.status);
  check(await post("/api/makeup") === 403, "POST /api/makeup -> 403");
  check(await post("/api/makeup/find-slots") === 403, "POST /api/makeup/find-slots -> 403");
  check(await post("/api/timetable/import") === 403, "POST /api/timetable/import -> 403");
  check(await post("/api/swap-requests") === 403, "POST /api/swap-requests -> 403");
  const teachers = await (await fetch(API + "/api/teachers", { headers: { Authorization: "Bearer " + student.token } })).json();
  check(teachers.length > 0 && teachers.every((t) => Object.keys(t).sort().join() === "department_id,id,name"),
    "/api/teachers gives a student only id, name, department_id: " + Object.keys(teachers[0] || {}).join(","));
}

console.log("6. Mock mode says it needs the backend");
{
  const { d } = await open("my-timetable.html", "se-9244330", { mock: true, wait: 800 });
  check(/Demo mode/.test($(d, "ttSummary").textContent) && !d.querySelector(".tt-class"), "demo-mode notice, no classes");
}

done();
