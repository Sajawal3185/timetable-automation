# Screenshots for the pull requests

Not code. This branch only holds the screenshots linked from the UI pull
requests (#139, #141, #142, #148, #149, #150, #151). Never merge it.

Taken on 3 Dec 2026 with headless Chrome (1280 px wide) against a local
backend with the demo seed (`php artisan migrate:fresh --seed`) plus a few
sample rows: one teacher account, one approved exam paper, one makeup class,
two department events and five GPA records.

Phone widths, added 5 Dec 2026 for the reviews of #142 and #150: headless
Chrome emulating a phone at 360, 375 and 390 px wide (2x pixels), same seed
plus three sample notifications for the student. `142-bell-*` show the
bell's list fixed 8 px from both screen edges; `150-*` show the admins'
form and the tool cards with nothing wider than the screen.
