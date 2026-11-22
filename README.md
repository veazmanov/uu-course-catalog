# hps-courses

A small, personal course catalogue for Utrecht University, periods 3 and 4 of 2026/27.

Live at <https://hps-courses.vjbe.net>

## What this is (and isn't)

I'm Victor Azmanov, an MSc student in History and Philosophy of Science at UU. I built this
to plan my own courses for the rest of the year, with an eye on a master's thesis about the
mathematics in Huygens's treatises. It is built for that use case, not as a general-purpose
tool. It is not an official UU service and it has no connection to Osiris.

- The **shortlist** (the starred courses) is my own selection for that thesis.
- The **full list** covers courses from 62 exam programmes across all faculties, grouped
  under headings that reflect my interests (HPS, mathematics, physics, philosophy, history,
  languages, …). It is not a complete UU catalogue.
- The data is a snapshot harvested from [cursusplanner.uu.nl](https://cursusplanner.uu.nl)
  on 2 November 2026. Always check the official course page before you enrol. Each course
  links to its cursusplanner page.
- It holds course codes, titles, level, EC and timeslots, **not** full course descriptions.

## Features

- Search by code, title or notes. Filter by period (P3/P4), level and shortlist.
- Add courses to a plan to see them on a P3/P4 timeslot grid (A–D), with the total EC
  and any clashes. Two courses clash if they share a timeslot letter in the same period.
- "Fits my plan" hides courses that would clash with what you've already picked.
- All state is kept in the query string, so you can bookmark any view or plan, or send it to
  someone.

## How it works

Plain PHP 8 with no framework, database or build step.

```
data/uu-courses-P3-2026-27.txt   harvested course lists — the source of truth
data/uu-courses-P4-2026-27.txt
lib/catalogue.php                parses the text files (shortlist, sections, courses)
index.php                        filtering, plan/clash analysis, and the page
style.css
hps-courses.caddy                Caddy site config (keeps lib/ and data/ private)
deploy.sh                        lint + smoke-test, then deploy to my server
```

The `.txt` files are readable on their own. Columns are
`CODE | WHEN | LEVEL | EC | TIMESLOT | TITLE` (see the header of each file). To update the
catalogue, replace the files with a fresh harvest in the same format.

Run it locally:

```sh
php -S localhost:8000
```

`deploy.sh` calls a personal deploy script (`~/bin/deploy`) that isn't part of this repo.
# uu-course-catalog
