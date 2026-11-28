# uu-course-catalog

A course catalogue for Utrecht University, 2026/27: every course in every exam programme
on [cursusplanner.uu.nl](https://cursusplanner.uu.nl), all four periods, with the actual
days and times behind each timeslot.

Live at <https://hps-courses.vjbe.net>

## What this is (and isn't)

I'm Victor Azmanov, an MSc student in History and Philosophy of Science at UU. I built this
to plan my own courses: cursusplanner has the data but no permalinks, shows timeslots as
bare letters, and only lets you look at a few programmes at a time. This is a personal
tool, not an official UU service, and it has no connection to Osiris.

- The data is a snapshot harvested from cursusplanner (date in the footer). Always check the
  official course page before you enrol. Each course links to its cursusplanner page.
- It holds code, title, level, EC, period, timeslot and the programmes (and requirement
  types, e.g. *Verplicht*, *Keuze (discipline)*) each course is listed under. It does
  **not** hold course descriptions, language or teachers.

## Features

- Search all courses by code or title; filter by period, faculty, programme and level.
  Every programme has its own page (`?prog=HPHS-2024`), grouped by period like
  cursusplanner, with each course's requirement type.
- Every course shows a small Mon–Fri map of when it meets; hover a slot letter for the
  times. Timeslots follow
  [UU's timeslot model](https://students.uu.nl/en/science/computing-science/my-studies/course-registration/timeslots)
  (each weekday morning and afternoon belongs to exactly one of A–D, E is evenings); UCU
  slots use their own times. "AD or BC" means two parallel groups.
- Add courses to a plan to see a Mon–Fri timetable per period, total EC and any clashes
  (two courses clash if they meet in the same half-day in the same period). For courses
  with parallel groups, pick your group in the plan. "Fits my plan" hides courses that
  would clash.
- Star courses to keep a shortlist.
- All state is in the query string, so any view, plan or shortlist can be bookmarked or
  sent to someone.

## How it works

Plain PHP 8 with no framework, database or build tooling.

```
harvest/harvest.js       browser-console script that harvests cursusplanner
data/harvest-*.json      raw harvest (one entry per programme, rows as listed)
build.php                raw harvest → data/catalogue.php
data/catalogue.php       generated catalogue (a PHP array, so opcache keeps it in memory)
lib/catalogue.php        timeslot model, plan and clash logic
index.php                filtering and the page
style.css
hps-courses.caddy        Caddy site config (keeps lib/, data/, harvest/ private)
deploy.sh                lint + smoke-test, then deploy to my server
```

### Updating the data

cursusplanner has no API and its course lists depend on a server-side session, so the
harvest runs in a browser:

1. Open <https://cursusplanner.uu.nl/>, open the developer console and paste in
   `harvest/harvest.js`. It visits every exam programme one at a time (~700, about
   20–30 minutes) and then downloads `harvest-2026-2027.json`.
2. Move that file to `data/` and run `php build.php`.
3. `./deploy.sh`

### Run it locally

```sh
php build.php
php -S localhost:8000
```

`deploy.sh` calls a personal deploy script (`~/bin/deploy`) that isn't part of this repo.

## License

No rights reserved. The code is released under
[CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/). The course data comes from
Utrecht University's cursusplanner and isn't mine to license.
