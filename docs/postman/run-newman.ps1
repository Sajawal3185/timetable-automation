# Runs the portal collection with Newman. Run it from the repository root.
#   powershell docs/postman/run-newman.ps1 -BaseUrl https://fastapi-url -Password <SEED_PASSWORD>
#   add -WithImport to also run folder 10 (it writes the sample timetable into the database)
param(
    [Parameter(Mandatory = $true)][string]$BaseUrl,
    [Parameter(Mandatory = $true)][string]$Password,
    [switch]$WithImport
)

$folders = @(
    "0. Setup (logins)", "1. Rooms and reference data", "2. Timetable view and import preview",
    "3. Swaps: reject and cancel", "4. Exam repository", "5. Lecture materials", "6. GPA / CGPA",
    "7. Software directory", "8. Event calendar", "9. Accounts: create and activate"
)
if ($WithImport) { $folders += "10. Real import (CHANGES THE DATA)" }

$newmanArgs = @("run", "docs/postman/portal.postman_collection.json",
          "--working-dir", ".",
          "--env-var", "base_url=$BaseUrl", "--env-var", "password=$Password")
foreach ($f in $folders) { $newmanArgs += @("--folder", $f) }

newman @newmanArgs
