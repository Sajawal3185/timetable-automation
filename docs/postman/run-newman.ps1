# Runs the portal collection with Newman. Run it from the repository root.
#   powershell docs/postman/run-newman.ps1 -BaseUrl http://127.0.0.1:8000 -Password <SEED_PASSWORD>
#   LOCAL OR STAGING ONLY, NEVER PRODUCTION: folder 11 needs the demo seed's coordinator and tries to
#   make an admin (pm-admin-try), and the seed it needs (demo:seed --reset) wipes the database.
#   add -WithImport to also run folder 10 (it writes the sample timetable into the database)
#   add -WithSignup to also run folder 13 (it signs a made-up teacher up, which SENDS A CODE EMAIL;
#   only against a local backend with EMAIL_PROVIDER=console; refused unless -BaseUrl is localhost or 127.0.0.1)
param(
    [Parameter(Mandatory = $true)][string]$BaseUrl,
    [Parameter(Mandatory = $true)][string]$Password,
    [switch]$WithImport,
    [switch]$WithSignup
)

if ($WithSignup) {
    # Folder 13 sends a real code email unless the backend logs it (EMAIL_PROVIDER=console), so only a local backend.
    $signupHost = try { ([System.Uri]$BaseUrl).Host } catch { "" }
    if ($signupHost -notin @("localhost", "127.0.0.1")) {
        Write-Error "-WithSignup runs only against a local backend (localhost or 127.0.0.1), not $BaseUrl."
        exit 1
    }
}

$folders = @(
    "0. Setup (logins)", "1. Rooms and reference data", "2. Timetable view and import preview",
    "3. Swaps: reject and cancel", "4. Exam repository", "5. Lecture materials", "6. GPA / CGPA",
    "7. Software directory", "8. Event calendar", "9. Accounts: create and activate",
    "11. Coordinator, HOD and the users screen", "12. Department lists and rooms"
)
if ($WithImport) { $folders += "10. Real import (CHANGES THE DATA)" }
if ($WithSignup) { $folders += "13. Teacher signup (SENDS AN EMAIL)" }

$newmanArgs = @("run", "docs/postman/portal.postman_collection.json",
          "--working-dir", ".",
          "--env-var", "base_url=$BaseUrl", "--env-var", "password=$Password")
foreach ($f in $folders) { $newmanArgs += @("--folder", $f) }

newman @newmanArgs
