// Software and Tools (html/tools-resources.html): the list from the API (the 60
// starting tools), search and filters, an admin adding, editing and deleting a
// tool, and mock mode. Needs the demo seed (which adds the 60 tools) on a fresh
// database, and the backend with #144 (courses and platforms).
import { open, check, done, submit, sleep, login } from "./lib.mjs";

const $ = (d, id) => d.getElementById(id);
const text = (d, id) => $(d, id).textContent;

async function until(fn, ms = 4000) {
  for (let t = 0; t < ms; t += 100) {
    if (fn()) return true;
    await sleep(100);
  }
  return fn();
}

const cards = (d) => [...$(d, "list").querySelectorAll(".card")];
const titles = (d) => cards(d).map((c) => c.querySelector("h3").textContent);
const cardOf = (d, name) => cards(d).find((c) => c.querySelector("h3").textContent === name);
function filter(w, d, id, value) {
  $(d, id).value = value;
  $(d, id).dispatchEvent(new w.Event(id === "search" ? "input" : "change"));
}

console.log("1. A student browses the list");
{
  const { w, d, errors } = await open("tools-resources.html", "se-9244330", { wait: 1500 });
  await until(() => /tools?$/.test(text(d, "count")));
  check(text(d, "count") === "60 tools" && cards(d).length === 12, "60 tools, 12 on a page: " + text(d, "count"));
  check(/Page 1 of 5/.test(text(d, "pagination")), "five pages");
  check([...$(d, "os").options].map((o) => o.value).includes("Linux") && $(d, "category").options.length > 3, "filters filled from the list");
  filter(w, d, "search", "intellij");
  check(titles(d).join() === "IntelliJ IDEA Community", "search: " + titles(d).join(", "));
  const idea = cardOf(d, "IntelliJ IDEA Community");
  check(/Courses: Object Oriented Programming/.test(idea.textContent) && idea.querySelectorAll(".os-label").length === 3
    && idea.querySelectorAll("details li").length === 3, "the card has courses, systems and steps");
  filter(w, d, "search", "");
  filter(w, d, "course", "Data Structures");
  check(cards(d).length > 0 && cards(d).every((c) => /Data Structures/.test(c.textContent)), "course filter: " + text(d, "count"));
  check($(d, "resAdmin").hidden && !d.querySelector(".res-card-admin"), "no admin form or buttons for a student");
  check(errors.length === 0, "no page errors " + errors.join("; "));
}

console.log("2. An admin adds, edits and deletes a tool");
{
  const admin = await login("adm-100001");
  const { w, d, errors } = await open("tools-resources.html", admin, { wait: 1500 });
  await until(() => text(d, "count") === "60 tools");
  check(!$(d, "resAdmin").hidden && cards(d).every((c) => !!c.querySelector(".res-card-admin")), "the form and Edit/Delete on each card");

  $(d, "rfName").value = "Test Tool";
  $(d, "rfLink").value = "ftp://example.org";
  submit(w, $(d, "rfForm"));
  check(/must start with http/.test(text(d, "rfMsg")), "a non-web link is refused in the page");

  $(d, "rfLink").value = "https://example.org/test-tool";
  $(d, "rfCategory").value = "Testing";
  $(d, "rfCourses").value = "Web Engineering ,  Software Quality Engineering";
  $(d, "rfSteps").value = "Download it.\n\n  Run the installer.  \n";
  [...d.querySelectorAll("#rfForm fieldset input")].forEach((box) => { box.checked = box.value !== "macOS"; });
  submit(w, $(d, "rfForm"));
  await until(() => text(d, "count") === "61 tools");
  check(/"Test Tool" added/.test(text(d, "rfMsg")) && text(d, "count") === "61 tools", "added: " + text(d, "rfMsg"));
  filter(w, d, "search", "test tool");
  const card = cardOf(d, "Test Tool");
  check(!!card && /Courses: Web Engineering, Software Quality Engineering/.test(card.textContent)
    && [...card.querySelectorAll(".os-label")].map((s) => s.textContent).join() === "Windows,Linux"
    && [...card.querySelectorAll("details li")].map((s) => s.textContent).join("|") === "Download it.|Run the installer.",
    "saved tidy: courses, systems and steps");

  [...card.querySelectorAll("button")].find((b) => b.textContent === "Edit").click();
  check($(d, "rfName").value === "Test Tool" && $(d, "rfSave").textContent === "Save changes", "Edit fills the form");
  $(d, "rfCategory").value = "Quality";
  submit(w, $(d, "rfForm"));
  await until(() => /saved/.test(text(d, "rfMsg")));
  await until(() => /Quality/.test((cardOf(d, "Test Tool") || {}).textContent || ""));   // the list reloads after the message
  check(/Quality/.test(cardOf(d, "Test Tool").textContent) && text(d, "count") === "1 tool", "edited, still one: " + text(d, "rfMsg"));

  [...cardOf(d, "Test Tool").querySelectorAll("button")].find((b) => b.textContent === "Delete").click();   // confirm() says yes
  await until(() => /deleted/.test(text(d, "rfMsg")));
  filter(w, d, "search", "");
  await until(() => text(d, "count") === "60 tools");
  check(text(d, "count") === "60 tools", "deleted: back to 60: " + text(d, "count"));
  check(errors.length === 0, "no page errors " + errors.join("; "));
}

console.log("3. Mock mode: the same 60 tools from mock/, no form");
{
  const { d } = await open("tools-resources.html", "se-9244330", { mock: true, wait: 1500 });
  await until(() => /tools?$/.test(text(d, "count")));
  check(text(d, "count") === "60 tools" && $(d, "resAdmin").hidden, "mock: " + text(d, "count"));
}

done();
