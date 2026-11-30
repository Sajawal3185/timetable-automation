// Past papers, lectures and the review page (html/pastpapers.html, lecture.html,
// review-uploads.html): student uploads, review, approve / reject, download.
// Against a freshly seeded local backend. See README.md.
import { open, check, done, choose, sleep, staffSignup } from "./lib.mjs";

function setFile(d, id, name, bytes) {
  const input = d.getElementById(id);
  Object.defineProperty(input, "files", { configurable: true, value: [new File([bytes], name, { type: "application/pdf" })] });
}

const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

// 1. student uploads a past paper
console.log("1. Student uploads a past paper");
{
  const { w, d, errors } = await open("pastpapers.html", "se-9244330");
  check(d.getElementById("fDept").options.length > 1, "departments come from the API: " + [...d.getElementById("fDept").options].slice(1).map(o => o.textContent).join(", "));
  check(/HOD or admin checks/.test(d.getElementById("uploadNote").textContent), "student sees the review note");
  check(!d.getElementById("uFile").accept.includes(".doc,") && d.getElementById("uFile").accept.includes(".docx"), "student file types: " + d.getElementById("uFile").accept);
  check(!d.getElementById("uInstructorLabel").hidden, "student may name the instructor");
  choose(d, "uDept", "SE");
  await sleep(50);
  const course = choose(d, "uSubject");
  choose(d, "uSemester", "Fall"); choose(d, "uYear", "2025"); choose(d, "uType", "Midterm");
  setFile(d, "uFile", "old.doc", PDF);
  d.getElementById("uploadForm").dispatchEvent(new w.Event("submit", { cancelable: true }));
  await sleep(300);
  check(/only PDF, JPG, JPEG, PNG, DOCX files/.test(d.getElementById("uMsg").textContent), "a .doc is caught in the page: " + d.getElementById("uMsg").textContent);
  setFile(d, "uFile", "midterm.pdf", PDF);
  d.getElementById("uploadForm").dispatchEvent(new w.Event("submit", { cancelable: true }));
  await sleep(2500);
  const msg = d.getElementById("uMsg").textContent;
  check(/sent for review/.test(msg), "upload answer: " + msg);
  check(!d.getElementById("mine").hidden, "My uploads is shown");
  check(/Waiting for review/.test(d.getElementById("mineList").textContent), "My uploads: " + d.getElementById("mineList").textContent.replace(/\s+/g, " ").slice(0, 120));
  check(errors.length === 0, "no page errors " + errors.join("; "));
  globalThis.course = course;
}

// 2. admin approves it on the review page
console.log("2. Admin reviews");
{
  const { w, d, errors } = await open("review-uploads.html", "adm-100001");
  const cards = d.querySelectorAll(".review-card");
  check(cards.length === 1, `review queue has ${cards.length} item(s): ` + d.getElementById("msg").textContent);
  check(/every department/.test(d.getElementById("scope").textContent), "admin scope text");
  const fix = cards[0].querySelector(".review-instructor input");
  check(fix && fix.value === "", "instructor box shown, empty (the student gave none)");
  fix.value = "Dr. Fixed Name";
  const approve = [...cards[0].querySelectorAll("button")].find(b => b.textContent === "Approve");
  approve.click();
  await sleep(1500);
  check(/Approved/.test(cards[0].textContent), "card says approved");
  check(!d.getElementById("empty").hidden, "queue now empty");
  check(errors.length === 0, "no page errors " + errors.join("; "));
}

// 3. another student finds it in the filters and downloads it
console.log("3. Another student finds the paper");
{
  const { w, d, errors } = await open("pastpapers.html", "cs-9255101");
  choose(d, "fDept", "SE"); await sleep(50);
  const fs2 = d.getElementById("fSubject"); fs2.value = globalThis.course; fs2.dispatchEvent(new w.Event("change"));
  choose(d, "fYear", "2025"); choose(d, "fType", "Midterm");
  await sleep(1500);
  const cards = d.querySelectorAll("#list .paper-card");
  check(cards[0] && /Instructor: Dr\. Fixed Name/.test(cards[0].textContent), "the reviewer's corrected instructor name is shown");
  check(cards.length === 1, "paper listed: " + (cards[0] ? cards[0].textContent.replace(/\s+/g, " ").slice(0, 100) : "none"));
  check(d.getElementById("mine").hidden, "no My uploads for someone who uploaded nothing");
  const dl = [...d.querySelectorAll("#list button")].find(b => b.textContent === "Download");
  dl.click(); await sleep(1500);
  check(errors.length === 0, "download worked, no page errors " + errors.join("; "));
}

// 4. student lecture: instructor required, admin rejects with a reason
console.log("4. Student lecture, rejected with a reason");
{
  const { w, d, errors } = await open("lecture.html", "se-9244330");
  check(!d.getElementById("uInstructorLabel").hidden, "student sees the Instructor field");
  check(d.getElementById("uFile").accept === ".pdf,.pptx,.docx", "student lecture types: " + d.getElementById("uFile").accept);
  choose(d, "uDept", "Software"); await sleep(50);
  choose(d, "uSubject"); choose(d, "uYear", "2025");
  d.getElementById("uTitle").value = "Week 3 slides";
  setFile(d, "uFile", "week3.pdf", PDF);
  d.getElementById("uploadForm").dispatchEvent(new w.Event("submit", { cancelable: true }));
  await sleep(500);
  check(/fill in all fields/.test(d.getElementById("uMsg").textContent), "missing instructor is caught: " + d.getElementById("uMsg").textContent);
  d.getElementById("uInstructor").value = "Dr. Ahmed Raza";
  d.getElementById("uploadForm").dispatchEvent(new w.Event("submit", { cancelable: true }));
  await sleep(2500);
  check(/sent for review/.test(d.getElementById("uMsg").textContent), "upload answer: " + d.getElementById("uMsg").textContent);
  check(errors.length === 0, "no page errors " + errors.join("; "));
}
{
  const { w, d, errors } = await open("review-uploads.html", "adm-100001");
  const card = d.querySelector(".review-card");
  card.querySelector(".review-reason").value = "Wrong subject, please upload under SE-311.";
  [...card.querySelectorAll("button")].find(b => b.textContent === "Reject").click();
  await sleep(1500);
  check(/Rejected/.test(card.textContent), "card says rejected");
  check(errors.length === 0, "no page errors " + errors.join("; "));
}
{
  const { d, errors } = await open("lecture.html", "se-9244330");
  const mine = d.getElementById("mineList").textContent.replace(/\s+/g, " ");
  check(/Not approved/.test(mine) && /Wrong subject/.test(mine), "student sees the reason: " + mine.slice(0, 140));
  check([...d.querySelectorAll("#mineList button")].some(b => b.textContent === "Delete"), "rejected upload can be deleted");
  check(errors.length === 0, "no page errors " + errors.join("; "));
}

// 5. a teacher: no instructor field, published at once; a student is sent away from the review page
console.log("5. Teacher and access");
{
  const { d } = await open("lecture.html", "tr-100201");
  check(d.getElementById("uInstructorLabel").hidden, "teacher has no Instructor field");
  check(/published right away/.test(d.getElementById("uploadNote").textContent), "teacher note");
  check(d.getElementById("uFile").accept.includes(".ppt,"), "teacher keeps .ppt");
}
{
  const { d } = await open("pastpapers.html", "tr-100201");
  check(d.getElementById("uInstructorLabel").hidden, "teacher: no Instructor field on past papers either");
}
{
  // A teacher who just signed up has no teacher record yet: their uploads wait for review.
  const fresh = await staffSignup("archive.newteacher@numl.edu.pk");
  check(fresh.me.role === "teacher" && fresh.me.teacher_id === null, "a new staff signup is an unlinked teacher");
  for (const page of ["lecture.html", "pastpapers.html"]) {
    const { d } = await open(page, fresh);
    const note = d.getElementById("uploadNote").textContent;
    check(/HOD or admin checks/.test(note) && !/published right away/.test(note), `unlinked teacher on ${page}: review note, not "published"`);
    check(d.getElementById("uInstructorLabel").hidden, `unlinked teacher on ${page}: still filed under their own name`);
  }
  const { d } = await open("timetable/timetable.html", fresh);
  check(/not linked to a teacher record yet/.test(d.getElementById("ttMsg").textContent),
    "unlinked teacher on the Timetable: told to ask the admin to link the account");
}
{
  // jsdom cannot navigate, so check that review.js stopped before loading anything
  const { d } = await open("review-uploads.html", "se-9244330");
  check(d.getElementById("scope").textContent === "" && d.querySelectorAll(".review-card").length === 0,
    "student: review page stops at the redirect (no queue loaded)");
}

done();
