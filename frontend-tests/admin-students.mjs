// Students (html/admin-students.html, admins): find a student, set a password
// for an account without an email, correct a roll number, a clash with another
// account's roll number, free it; students are kept off the page. Needs the demo
// seed against a fresh database, and the users-screen search (#143).
import { open, check, done, submit, sleep, login, API } from "./lib.mjs";

const $ = (d, id) => d.getElementById(id);
const text = (d, id) => $(d, id).textContent;

async function until(fn, ms = 4000) {
  for (let t = 0; t < ms; t += 100) {
    if (fn()) return true;
    await sleep(100);
  }
  return fn();
}

const rows = (d) => [...$(d, "stTable").querySelectorAll("tbody tr")];
const names = (d) => rows(d).map((tr) => tr.querySelector("strong").textContent);
const rowOf = (d, name) => rows(d).find((tr) => tr.querySelector("strong").textContent === name);
const buttonIn = (tr, label) => [...tr.querySelectorAll("button")].find((b) => b.textContent === label);
const userBy = async (token, search) => (await (await fetch(API + "/api/admin/users?role=student&search=" + encodeURIComponent(search),
  { headers: { Accept: "application/json", Authorization: "Bearer " + token } })).json())[0];

async function find(w, d, query) {
  $(d, "stQuery").value = query;
  submit(w, $(d, "stForm"));
  await sleep(300);
  await until(() => /found|Showing/.test(text(d, "stMsg")));
}

const admin = await login("adm-100001");

console.log("1. The admin's Students page");
{
  const { w, d, errors } = await open("admin-students.html", admin, { wait: 1500 });
  await until(() => rows(d).length >= 3);
  check(["Ali Hassan", "Fatima Noor", "Hina Malik"].every((n) => names(d).includes(n)), "every student is listed: " + names(d).join(", "));
  check(/3 students found/.test(text(d, "stMsg")), "count: " + text(d, "stMsg"));
  const nav = [...d.querySelectorAll(".numl-nav a")];
  check(nav.some((a) => a.textContent === "Students" && a.classList.contains("active")), "the nav has Students, marked active");

  // the department filter
  const cs = [...$(d, "stDept").options].find((o) => /\(CS\)/.test(o.textContent));
  $(d, "stDept").value = cs.value;
  $(d, "stDept").dispatchEvent(new w.Event("change"));
  await until(() => names(d).join() === "Hina Malik");
  check(names(d).join() === "Hina Malik", "CS only: " + names(d).join(", "));

  // a slow, older search can't overwrite a newer one (review of #148)
  const realFetch = w.fetch;
  w.fetch = (url, opts) => (/department_id=/.test(String(url)) ? sleep(700).then(() => realFetch(url, opts)) : realFetch(url, opts));
  $(d, "stDept").value = "";
  $(d, "stDept").dispatchEvent(new w.Event("change"));
  await until(() => names(d).length === 3);
  $(d, "stDept").value = cs.value;                       // slow: CS only
  $(d, "stDept").dispatchEvent(new w.Event("change"));
  await sleep(50);
  $(d, "stDept").value = "";                             // fast: everyone, the newest choice
  $(d, "stDept").dispatchEvent(new w.Event("change"));
  await sleep(1100);
  w.fetch = realFetch;
  check(names(d).length === 3 && /3 students found/.test(text(d, "stMsg")),
    "the older CS search answered last and was dropped: " + names(d).join(", "));

  // a roster account with no email: the admin sets a password, and it works
  await find(w, d, "9244331");
  check(names(d).join() === "Fatima Noor", "found by login ID: " + names(d).join(", "));
  const fatima = rowOf(d, "Fatima Noor");
  check(/No email/.test(fatima.textContent) && !!fatima.querySelector("input[type=password]"), "no email: a password box");
  fatima.querySelector("input[type=password]").value = "short";
  buttonIn(fatima, "Set password").click();
  check(/8 to 72 characters/.test(text(d, "stMsg")), "too short is refused in the page");
  fatima.querySelector("input[type=password]").value = "fatima-pass-1";
  buttonIn(fatima, "Set password").click();
  await until(() => /New password set/.test(text(d, "stMsg")));
  check(/New password set for Fatima Noor/.test(text(d, "stMsg")), "set: " + text(d, "stMsg"));
  check((await login("se-9244331", "fatima-pass-1")).status === 200, "she logs in with it");

  // a roll number: correct one, clash with it, free it
  await find(w, d, "hassan");
  const ali = rowOf(d, "Ali Hassan");
  ali.querySelector(".st-roll input").value = "SE-1111111";
  buttonIn(ali, "Save").click();
  await until(() => /is now se-1111111/.test(text(d, "stMsg")));
  check(/Roll number of Ali Hassan is now se-1111111/.test(text(d, "stMsg")), "saved, lowercased: " + text(d, "stMsg"));
  check((await userBy(admin.token, "hassan")).roll_number === "se-1111111", "the server has it");

  await find(w, d, "se-1111111");
  check(names(d).join() === "Ali Hassan", "the roll number finds whose account has it");

  await find(w, d, "malik");
  const hina = rowOf(d, "Hina Malik");
  hina.querySelector(".st-roll input").value = "abc";
  buttonIn(hina, "Save").click();
  check(/looks like se-9244330/.test(text(d, "stMsg")), "a wrong shape is refused in the page");
  hina.querySelector(".st-roll input").value = "se-1111111";
  buttonIn(hina, "Save").click();
  await until(() => /another account/.test(text(d, "stMsg")));
  check(/That roll number belongs to another account/.test(text(d, "stMsg")), "a clash: " + text(d, "stMsg"));

  await find(w, d, "hassan");
  rowOf(d, "Ali Hassan").querySelector(".st-roll input").value = "  ";
  buttonIn(rowOf(d, "Ali Hassan"), "Save").click();
  check(/Use Free it to remove a roll number/.test(text(d, "stMsg")), "an empty Save frees nothing: " + text(d, "stMsg"));
  check((await userBy(admin.token, "hassan")).roll_number === "se-1111111", "the server still has it");

  buttonIn(rowOf(d, "Ali Hassan"), "Free it").click();   // confirm() says yes in the tests
  await until(() => /freed/.test(text(d, "stMsg")));
  check((await userBy(admin.token, "hassan")).roll_number === null, "freed on the server");
  check(!buttonIn(rowOf(d, "Ali Hassan"), "Free it"), "no Free button once it has none");
  check(errors.length === 0, "no page errors " + errors.join("; "));
}

console.log("2. Linked from the admin dashboard; students kept off");
{
  const { d } = await open("admin-dashboard.html", admin, { wait: 800 });
  check([...d.querySelectorAll("a")].filter((a) => a.getAttribute("href") === "admin-students.html").length === 2,
    "the header and the side menu link to it");
  const s = await open("admin-students.html", "se-9244330", { wait: 1200 });
  check(rows(s.d).length === 0 && text(s.d, "stMsg") === "", "a student gets nothing (sent away)");
}

done();
