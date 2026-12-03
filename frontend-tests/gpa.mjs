// GPA page (html/gpacal.html): saving a semester to the record, the record's
// GPA per semester and CGPA on NUML's scale, a course already saved, a missing
// code, the CGPA tab starting from the record, deleting a course, and mock mode
// (calculator only). Needs a fresh database and the backend with #145 (NUML scale).
import { open, check, done, sleep, login } from "./lib.mjs";

const $ = (d, id) => d.getElementById(id);
const text = (d, id) => $(d, id).textContent;

async function until(fn, ms = 4000) {
  for (let t = 0; t < ms; t += 100) {
    if (fn()) return true;
    await sleep(100);
  }
  return fn();
}

const rows = (d) => [...$(d, "course-rows").querySelectorAll("tr")];
function fillRow(tr, name, code, grade, credits) {
  tr.querySelector(".course-name").value = name;
  tr.querySelector(".course-code").value = code;
  tr.querySelector(".grade-select").value = grade;
  tr.querySelector(".credit-input").value = String(credits);
}
async function save(d, term) {
  $(d, "save-term").value = term;
  $(d, "save-message").textContent = "";
  $(d, "save-semester").click();
  await sleep(200);
  await until(() => !$(d, "save-semester").disabled && !/Saving/.test(text(d, "save-message")));
  await sleep(300);
}
const termHeads = (d) => [...$(d, "record-terms").querySelectorAll("h3")].map((h) => h.textContent);

const student = await login("se-9244330");

console.log("1. Save a semester to the record");
const { w, d, errors } = await open("gpacal.html", student, { wait: 1500 });
{
  await until(() => !$(d, "record-panel").hidden && text(d, "record-count") === "0");
  check(!$(d, "save-panel").hidden && !$(d, "record-empty").hidden && text(d, "record-cgpa") === "—", "save and record panels, nothing saved yet");

  fillRow(rows(d)[0], "Software Design", "se-311", "A", 3);
  $(d, "add-course").click();
  fillRow(rows(d)[1], "Database Systems", "", "B+", 3);
  await save(d, "Fall 2025");
  check(/Enter the course code of Database Systems/.test(text(d, "save-error")), "a missing code: " + text(d, "save-error"));

  rows(d)[1].querySelector(".course-code").value = "SE-314";
  await save(d, "autumn");
  check(/like Fall 2026/.test(text(d, "save-error")), "a semester in another shape is refused");

  await save(d, "fall   2025");
  await until(() => termHeads(d).length === 1);
  check(/Saved 2 courses for Fall 2025/.test(text(d, "save-message")), "saved: " + text(d, "save-message"));
  // NUML scale: A 4.00 and B+ 3.50 -> 3.75 (the old backend scale gave B+ 3.33 -> 3.67)
  check(termHeads(d)[0] === "Fall 2025 · GPA 3.75 · 6 credit hours" && text(d, "record-cgpa") === "3.75", "record: " + termHeads(d).join(" | "));
  const codes = [...$(d, "record-terms").querySelectorAll("tbody tr td:first-child")].map((td) => td.textContent).sort();
  check(codes.join() === "SE-311,SE-314", "codes saved in capitals: " + codes.join());

  await save(d, "Fall 2025");
  check(/^Already in your record for Fall 2025: SE-311, SE-314/.test(text(d, "save-message")), "saving again: " + text(d, "save-message"));
}

console.log("2. A second semester, the CGPA tab, deleting a course");
{
  rows(d)[1].querySelector(".remove-course").click();
  fillRow(rows(d)[0], "Final Year Project", "SE-401", "C", 3);
  await save(d, "Spring 2026");
  await until(() => termHeads(d).length === 2);
  // (12 + 10.5 + 6) / 9 = 3.1666... -> 3.17, oldest semester first
  check(termHeads(d).join(" | ") === "Fall 2025 · GPA 3.75 · 6 credit hours | Spring 2026 · GPA 2.00 · 3 credit hours"
    && text(d, "record-cgpa") === "3.17" && text(d, "record-credits") === "9", "two semesters: CGPA " + text(d, "record-cgpa"));

  [...d.querySelectorAll(".tab")].find((t) => t.dataset.tab === "cgpa").click();
  check($(d, "save-panel").classList.contains("hidden"), "the save panel belongs to the semester tab");
  $(d, "use-record").click();
  check($(d, "previous-cgpa").value === "3.17" && $(d, "previous-credits").value === "9", "Use My Saved Record fills 3.17 and 9");

  const fyp = [...$(d, "record-terms").querySelectorAll("tbody tr")].find((tr) => tr.textContent.startsWith("SE-401"));
  fyp.querySelector("button").click();   // confirm() says yes in the tests
  await until(() => termHeads(d).length === 1);
  check(text(d, "record-cgpa") === "3.75" && text(d, "record-count") === "1", "deleted: back to one semester, 3.75");
  check(errors.length === 0, "no page errors " + errors.join("; "));
}

console.log("3. Mock mode: the calculator only");
{
  const m = await open("gpacal.html", "se-9244330", { mock: true, wait: 1000 });
  fillRow(m.d.querySelectorAll("#course-rows tr")[0], "Anything", "", "B+", 3);
  m.d.getElementById("calculate-gpa").click();
  check($(m.d, "save-panel").hidden && $(m.d, "record-panel").hidden && text(m.d, "gpa-result") === "3.50", "no record panels; the calculator still works");
}

done();
