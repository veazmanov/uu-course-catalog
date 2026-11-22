<?php

declare(strict_types=1);

/*
 * Parser for the cursusplanner harvest files in ../data. The .txt files are
 * the source of truth: replace them with a fresh harvest in the same format
 * and the catalogue follows.
 */

const DATA_DIR = __DIR__ . '/../data';

const HARVESTS = [
    'P3' => 'uu-courses-P3-2026-27.txt',
    'P4' => 'uu-courses-P4-2026-27.txt',
];

const LEVELS = ['1' => 'Year 1', '2' => 'Year 2', '3' => 'Year 3', 'H3' => 'Honours', 'M' => 'Master'];

const WHEN_LABELS = ['P3' => 'P3', 'P4' => 'P4', 'S2' => 'P3+P4', 'Yr' => 'Year', 'UCU' => 'UCU'];

const COURSE_URL = 'https://cursusplanner.uu.nl/course/';

function load_catalogue(): array
{
    $cat = [];
    foreach (HARVESTS as $period => $file) {
        $cat[$period] = parse_harvest(DATA_DIR . '/' . $file, $period);
    }
    return $cat;
}

function parse_harvest(string $path, string $period): array
{
    $h = [
        'period' => $period,
        'title' => '',
        'intro' => [],
        'shortlist' => ['title' => '', 'groups' => [], 'notes' => []],
        'sections' => [],
        'courses' => [],
    ];
    $part = 'intro';      // intro | shortlist | full | extra (e.g. UCU)
    $extraWhen = null;    // calendar code for rows in an extra part
    $inBanner = false;
    $shortRows = [];      // group index => rows, resolved once the full list is known
    $last = null;         // key of the previous course row, for wrapped titles

    foreach (file($path, FILE_IGNORE_NEW_LINES) as $n => $line) {
        $t = trim($line);
        if ($n === 0) {
            $h['title'] = $t;
            continue;
        }
        if (str_starts_with($t, '═')) {
            $inBanner = !$inBanner;
            continue;
        }
        if ($inBanner) {
            if (str_starts_with($t, 'SHORTLIST')) {
                $part = 'shortlist';
                $h['shortlist']['title'] = preg_replace('/^SHORTLIST\s*—\s*/u', '', $t);
            } elseif (str_starts_with($t, 'FULL LIST')) {
                $part = 'full';
            } else {
                // A separate calendar, e.g. "UCU — SPRING SEMESTER (own calendar, …)"
                $part = 'extra';
                preg_match('/^(.*?)\s*(?:\((.*)\))?$/u', $t, $m);
                $extraWhen = strtok($m[1], ' ');
                $h['sections'][] = new_section($m[1]);
                if (!empty($m[2])) {
                    add_note($h['sections'][array_key_last($h['sections'])], ucfirst($m[2]) . '.');
                }
            }
            continue;
        }
        if ($t === '') {
            $last = null;
            continue;
        }

        // (The intro's "Columns: CODE | WHEN | …" legend is not a course.)
        if ($part !== 'intro' && substr_count($line, '|') >= 4) {
            $c = parse_row($t, $period, $part === 'extra' ? $extraWhen : null);
            if ($part === 'shortlist') {
                if (!$h['shortlist']['groups']) {
                    $h['shortlist']['groups'][] = ['name' => 'Shortlist', 'core' => true, 'keys' => []];
                }
                $shortRows[array_key_last($h['shortlist']['groups'])][] = $c;
                continue;
            }
            if (!$h['sections']) {
                $h['sections'][] = new_section('Courses');
            }
            $s = array_key_last($h['sections']);
            $c['section'] = $h['sections'][$s]['name'];
            $key = $c['key'];
            for ($i = 2; isset($h['courses'][$key]); $i++) {
                $key = $c['key'] . '#' . $i;
            }
            $c['key'] = $key;
            $h['courses'][$key] = $c;
            $h['sections'][$s]['keys'][] = $key;
            $last = $key;
            continue;
        }

        if ($part === 'intro') {
            $h['intro'][] = rtrim($line);
        } elseif ($part === 'shortlist') {
            if (preg_match('/^([★·])\s*(.+)$/u', $t, $m)) {
                $h['shortlist']['groups'][] = ['name' => $m[2], 'core' => $m[1] === '★', 'keys' => []];
            } else {
                $h['shortlist']['notes'][] = rtrim($line);
            }
        } elseif (str_starts_with($t, '──')) {
            $h['sections'][] = new_section(preg_replace('/^[─\s]+|[─\s]+$/u', '', $t));
            $last = null;
        } elseif ($last !== null && $line[0] === ' ') {
            // Title wrapped onto an indented continuation line
            $h['courses'][$last]['title'] .= ' ' . $t;
        } else {
            if (!$h['sections']) {
                $h['sections'][] = new_section('Courses');
            }
            add_note($h['sections'][array_key_last($h['sections'])], $t);
            $last = null;
        }
    }

    // Mark shortlisted courses in the full list. A trailing "*" matches by
    // code prefix plus title (FI-MHPST* → the "HPS tutorials" row, not
    // FI-MHPSTQW); rows with no match become courses of their own.
    foreach ($shortRows as $g => $rows) {
        foreach ($rows as $c) {
            $key = $c['key'];
            if (str_ends_with($key, '*')) {
                $prefix = substr($key, 0, -1);
                foreach ($h['courses'] as $k => $o) {
                    if (str_starts_with((string) $k, $prefix) && str_starts_with($c['title'], $o['title'])) {
                        $key = $k;
                        break;
                    }
                }
            }
            if (!isset($h['courses'][$key])) {
                $c['section'] = 'Shortlist';
                $h['courses'][$key] = $c;
            }
            $h['courses'][$key]['star'] = $h['shortlist']['groups'][$g]['name'];
            $h['courses'][$key]['starNote'] = $c['note'];
            $h['shortlist']['groups'][$g]['keys'][] = $key;
        }
    }

    return $h;
}

function new_section(string $name): array
{
    return ['name' => $name, 'before' => [], 'after' => [], 'keys' => []];
}

// Notes above the first course go before the list, the rest after it.
// Wrapped lines are joined back into paragraphs.
function add_note(array &$section, string $text): void
{
    $where = $section['keys'] ? 'after' : 'before';
    $notes = &$section[$where];
    $prev = array_key_last($notes);
    if ($prev !== null && !preg_match('/[.:)]$/', $notes[$prev])) {
        $notes[$prev] .= ' ' . $text;
    } else {
        $notes[] = $text;
    }
}

function parse_row(string $line, string $period, ?string $when): array
{
    $f = array_map('trim', explode('|', $line));
    if (count($f) === 5) {
        array_splice($f, 1, 0, [$when ?? $period]);
    }
    [$code, $w, $level, $ec, $slot] = $f;
    $title = implode(' | ', array_slice($f, 5));
    $note = '';
    if (preg_match('/^(.*?)\s{2,}\((.*)\)$/u', $title, $m)) {
        [, $title, $note] = $m;
    }
    return [
        'key' => "$period:$code",
        'code' => $code,
        'period' => $period,
        'when' => $w,
        'level' => $level,
        'ec' => $ec,
        'slot' => $slot === '' ? '-' : $slot,
        'title' => $title,
        'note' => $note,
        'section' => '',
        'star' => null,
        'starNote' => '',
    ];
}

function course_periods(array $c): array
{
    return match ($c['when']) {
        'S2' => ['P3', 'P4'],
        'Yr' => ['P1', 'P2', 'P3', 'P4'],
        default => [$c['when']],
    };
}

// UCU's spring semester overlaps both P3 and P4.
function runs_in(array $c, string $period): bool
{
    return in_array($period, course_periods($c), true) || $c['when'] === 'UCU';
}

function slot_tokens(array $c): array
{
    if (str_starts_with($c['slot'], 'UCU')) {
        return [$c['slot']];
    }
    return array_values(array_unique(str_split(preg_replace('/[^A-E]/', '', $c['slot'])) ?: []));
}

function clash(array $a, array $b): bool
{
    return $a['key'] !== $b['key']
        && array_intersect(course_periods($a), course_periods($b))
        && array_intersect(slot_tokens($a), slot_tokens($b));
}

function ec_value(array $c): float
{
    return preg_match('/\d+(?:,\d+)?/', $c['ec'], $m) ? (float) str_replace(',', '.', $m[0]) : 0.0;
}

function format_ec(float $ec): string
{
    return str_replace('.', ',', (string) $ec);
}

function course_link(array $c): ?string
{
    return preg_match('/^[A-Z0-9-]+$/', $c['code']) ? COURSE_URL . $c['code'] : null;
}
