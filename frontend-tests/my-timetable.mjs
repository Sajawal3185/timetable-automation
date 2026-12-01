// My Timetable (html/my-timetable.html): a student's week inside the Archive,
// with the Archive login (no second login). Needs the demo seed. The makeup
// checks run with WITH_MAKEUPS=1, after adding the two makeups of README.md
// (one today, one last week, both for section 1).
import { open, check, done } from "./lib.mjs";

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
  check(!$(d, "ttToday").hidden && $(d, "ttTodayList").children.length > 0, "the Today box is shown");

  if (withMakeups) {
    const makeups = cards.filter((c) => c.classList.contains("makeup"));
    check(makeups.length === 1 && /Makeup for the cancelled class/.test(makeups[0].textContent), "today's makeup shown, last week's left out");
    check(/and 1 makeup class\.$/.test(summary), "summary counts the makeup: " + summary);
    check([...d.querySelectorAll("#ttTodayList .tt-class.makeup")].length === 1, "the makeup is in the Today box too");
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

console.log("3. Staff and admins are pointed to the Timetable app");
{
  const { d } = await open("my-timetable.html", "tr-100201", { wait: 1500 });
  const link = d.querySelector("#ttSummary a");
  check(/Staff and admins use the Timetable app/.test($(d, "ttSummary").textContent) && link &&
    link.getAttribute("href") === "timetable/timetable-login.html", "a teacher gets the Timetable link");
  check(!d.querySelector(".tt-class"), "no classes shown to them");

  const a = await open("pastpapers.html", "adm-100001", { wait: 800 });
  const labels = [...a.d.querySelectorAll(".numl-nav a")].map((x) => x.textContent);
  check(!labels.includes("My Timetable") && labels.includes("Review Uploads"), "an admin's nav has no My Timetable: " + labels.join(", "));
}

console.log("4. The student dashboard links here, not to the Timetable login");
{
  const { d } = await open("dashboard.html", "se-9244330", { wait: 800 });
  const hrefs = [...d.querySelectorAll("a")].map((x) => x.getAttribute("href"));
  check(hrefs.filter((h) => h === "my-timetable.html").length === 2, "top menu and side menu -> my-timetable.html");
  check(!hrefs.includes("timetable/timetable-login.html"), "no Timetable login link for students");
}

console.log("5. Mock mode says it needs the backend");
{
  const { d } = await open("my-timetable.html", "se-9244330", { mock: true, wait: 800 });
  check(/Demo mode/.test($(d, "ttSummary").textContent) && !d.querySelector(".tt-class"), "demo-mode notice, no classes");
}

done();
