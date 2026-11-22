<?php

declare(strict_types=1);

require __DIR__ . '/lib/catalogue.php';

$cat = load_catalogue();
$courses = array_merge(...array_values(array_column($cat, 'courses')));

// --- Request state (everything lives in the query string, so any view or
//     plan can be bookmarked and shared) -------------------------------------

$str = fn(string $k): string => is_string($_GET[$k] ?? null) ? trim($_GET[$k]) : '';
$list = fn(string $k): array => array_values(array_filter((array) ($_GET[$k] ?? []), 'is_string'));

$q = $str('q');
$p = in_array($str('p'), array_keys(HARVESTS), true) ? $str('p') : '';
$levels = array_values(array_intersect($list('level'), array_map('strval', array_keys(LEVELS))));
$star = $str('star') === '1';
$fit = $str('fit') === '1';
$plan = array_values(array_unique(array_filter($list('plan'), fn($k) => isset($courses[$k]))));

$state = ['q' => $q, 'p' => $p, 'level' => $levels, 'star' => $star ? '1' : '', 'fit' => $fit ? '1' : '', 'plan' => $plan];

function url(array $over = [], string $frag = ''): string
{
    global $state;
    $params = array_filter(array_merge($state, $over), fn($v) => $v !== '' && $v !== []);
    return ($params ? '?' . http_build_query($params) : './') . ($frag !== '' ? "#$frag" : '');
}

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES);
}

function row_id(array $c): string
{
    return 'c-' . substr(md5($c['key']), 0, 8);
}

function slot_chips(array $c): string
{
    if ($c['slot'] === '-') {
        return '<span class="slot none" title="No timeslot listed">–</span>';
    }
    if (!preg_match('/^[A-E]+$/', $c['slot'])) {
        return '<span class="slot raw">' . h($c['slot']) . '</span>';
    }
    return implode('', array_map(fn($l) => "<span class=\"slot s$l\">$l</span>", str_split($c['slot'])));
}

// --- Plan analysis ----------------------------------------------------------

$planned = array_map(fn($k) => $courses[$k], $plan);
$clashWith = fn(array $c): array => array_values(array_column(array_filter($planned, fn($o) => clash($c, $o)), 'code'));

$clashes = [];
foreach ($planned as $i => $a) {
    foreach (array_slice($planned, $i + 1) as $b) {
        if (clash($a, $b)) {
            $shared = array_intersect(slot_tokens($a), slot_tokens($b));
            $when = array_intersect(course_periods($a), course_periods($b));
            $clashes[] = [$a, $b, implode('', $shared), implode('/', array_intersect($when, ['P3', 'P4', 'UCU']))];
        }
    }
}

$gridSlots = ['A', 'B', 'C', 'D'];
foreach ($planned as $c) {
    if (in_array('E', slot_tokens($c), true)) {
        $gridSlots[] = 'E';
        break;
    }
}
$grid = [];
foreach (['P3', 'P4'] as $period) {
    foreach ($gridSlots as $s) {
        $grid[$period][$s] = array_values(array_filter($planned, fn($c) => in_array($period, course_periods($c), true) && in_array($s, slot_tokens($c), true)));
    }
}
$unslotted = array_filter($planned, fn($c) => !slot_tokens($c) || $c['when'] === 'UCU');
$planEc = array_sum(array_map('ec_value', $planned));

// --- Filtering --------------------------------------------------------------

$matches = function (array $c) use ($q, $p, $levels, $star, $fit, $clashWith, $plan): bool {
    if ($p !== '' && !runs_in($c, $p)) {
        return false;
    }
    if ($levels && !in_array($c['level'], $levels, true)) {
        return false;
    }
    if ($star && $c['star'] === null) {
        return false;
    }
    if ($fit && !in_array($c['key'], $plan, true) && $clashWith($c)) {
        return false;
    }
    if ($q !== '') {
        $hay = implode(' ', [$c['code'], $c['title'], $c['note'], $c['starNote'], $c['section'], $c['star'] ?? '']);
        foreach (preg_split('/\s+/', $q) as $word) {
            if (mb_stripos($hay, $word) === false) {
                return false;
            }
        }
    }
    return true;
};

// Each harvest file becomes a block of groups: its shortlist groups in
// shortlist mode, its sections otherwise. The P4 view also pulls in the
// semester/year-long courses that are only listed in the P3 file.
$blocks = [];
$order = $p === 'P4' ? array_reverse($cat, true) : $cat;
foreach ($order as $period => $hv) {
    if ($p !== '' && $p !== $period && !($p === 'P4' && $period === 'P3')) {
        continue;
    }
    $groups = [];
    $source = $star ? $hv['shortlist']['groups'] : $hv['sections'];
    foreach ($source as $g) {
        $keys = array_values(array_filter($g['keys'], fn($k) => $matches($courses[$k])));
        $isFiltered = $q !== '' || $levels || $fit || $p !== '';
        if (!$keys && ($isFiltered || !($g['before'] ?? null))) {
            continue;
        }
        $groups[] = $g + ['shown' => $keys, 'before' => [], 'after' => []];
    }
    if (!$groups) {
        continue;
    }
    $blocks[] = [
        'period' => $period,
        'title' => $p === 'P4' && $period === 'P3'
            ? 'Also running in Period 4 — semester, year-long and UCU courses from the P3 list'
            : $hv['title'],
        'intro' => $hv['intro'],
        'shortlist' => $hv['shortlist'],
        'groups' => $groups,
        'anchor' => strtolower($period),
    ];
}
$shownCount = array_sum(array_map(fn($b) => array_sum(array_map(fn($g) => count($g['shown']), $b['groups'])), $blocks));

?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>UU Courses 2026/27</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><circle cx='16' cy='16' r='14' fill='%23b8862b'/><text x='16' y='22' font-size='16' text-anchor='middle' fill='white' font-family='Georgia'>C</text></svg>">
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
</head>
<body>

<header class="masthead">
  <div class="wrap">
    <p class="eyebrow">Universiteit Utrecht · 2026/27 · Periods 3 &amp; 4</p>
    <h1>Course catalogue</h1>
    <p class="lede">Every course running in P3 and P4 across 62 exam programmes, with a shortlist for a thesis on the mathematics of Huygens’s treatises. Build a plan to spot timeslot clashes.</p>
    <nav class="tabs" aria-label="Period">
      <?php foreach (['' => 'All', 'P3' => 'Period 3 · Feb–Apr', 'P4' => 'Period 4 · Apr–Jul'] as $val => $label): ?>
        <a href="<?= h(url(['p' => $val])) ?>" class="<?= $p === $val ? 'active' : '' ?>"><?= h($label) ?></a>
      <?php endforeach ?>
    </nav>
  </div>
</header>

<div class="wrap layout">

<main>
  <form class="filters" method="get" action="./">
    <?php if ($p !== ''): ?><input type="hidden" name="p" value="<?= h($p) ?>"><?php endif ?>
    <?php foreach ($plan as $k): ?><input type="hidden" name="plan[]" value="<?= h($k) ?>"><?php endforeach ?>

    <div class="search">
      <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search code, title, notes… (e.g. Latin, WISB, Huygens)" aria-label="Search courses">
      <button type="submit">Search</button>
    </div>

    <div class="toggles">
      <fieldset class="levels">
        <legend>Level</legend>
        <?php foreach (LEVELS as $val => $label): ?>
          <label class="chip"><input type="checkbox" name="level[]" value="<?= h((string) $val) ?>" <?= in_array((string) $val, $levels, true) ? 'checked' : '' ?>><span><?= h($label) ?></span></label>
        <?php endforeach ?>
      </fieldset>
      <fieldset>
        <legend>Show</legend>
        <label class="chip star-chip"><input type="checkbox" name="star" value="1" <?= $star ? 'checked' : '' ?>><span>★ Huygens shortlist</span></label>
        <label class="chip"><input type="checkbox" name="fit" value="1" <?= $fit ? 'checked' : '' ?> <?= $plan ? '' : 'disabled' ?>><span>Fits my plan</span></label>
      </fieldset>
    </div>
  </form>

  <p class="count">
    <?= $shownCount ?> course<?= $shownCount === 1 ? '' : 's' ?> shown
    <?php if ($q !== '' || $levels || $star || $fit || $p !== ''): ?>
      · <a href="<?= h(url(['q' => '', 'p' => '', 'level' => [], 'star' => '', 'fit' => ''])) ?>">clear filters</a>
    <?php endif ?>
  </p>

  <?php if (!$blocks): ?>
    <p class="empty">Nothing matches. Try fewer filters.</p>
  <?php endif ?>

  <?php foreach ($blocks as $b): ?>
    <section class="block" id="<?= h($b['anchor']) ?>">
      <h2><?= h($b['title']) ?></h2>
      <?php if ($star && $b['shortlist']['title']): ?>
        <p class="block-sub">Shortlist — <?= h($b['shortlist']['title']) ?></p>
      <?php endif ?>

      <?php if (count($b['groups']) > 3): ?>
        <nav class="jump" aria-label="Sections">
          <?php foreach ($b['groups'] as $i => $g): ?>
            <a href="#<?= h($b['anchor'] . '-' . $i) ?>"><?= h($g['name']) ?></a>
          <?php endforeach ?>
        </nav>
      <?php endif ?>

      <?php foreach ($b['groups'] as $i => $g): ?>
        <div class="group" id="<?= h($b['anchor'] . '-' . $i) ?>">
          <h3 class="<?= $star && !$g['core'] ? 'side' : '' ?>"><?= $star ? ($g['core'] ? '★ ' : '· ') : '' ?><?= h($g['name']) ?></h3>
          <?php foreach ($g['before'] as $note): ?><p class="group-note"><?= h($note) ?></p><?php endforeach ?>

          <?php if ($g['shown']): ?>
          <ul class="courses">
            <li class="course head" aria-hidden="true"><span></span><span>Code</span><span>Title</span><span>When · Level · EC</span><span>Slot</span></li>
            <?php foreach ($g['shown'] as $k):
                $c = $courses[$k];
                $inPlan = in_array($k, $plan, true);
                $hits = $inPlan ? [] : $clashWith($c);
                $link = course_link($c);
                $note = $star ? $c['starNote'] : $c['note'];
                $id = row_id($c);
            ?>
            <li class="course<?= $inPlan ? ' planned' : '' ?><?= $hits ? ' clashing' : '' ?>" id="<?= $id ?>">
              <?php if ($inPlan): ?>
                <a class="pick on" href="<?= h(url(['plan' => array_values(array_diff($plan, [$k]))], $id)) ?>" title="Remove from plan" aria-label="Remove <?= h($c['code']) ?> from plan">✓</a>
              <?php else: ?>
                <a class="pick" href="<?= h(url(['plan' => [...$plan, $k]], $id)) ?>" title="Add to plan" aria-label="Add <?= h($c['code']) ?> to plan">+</a>
              <?php endif ?>
              <span class="code"><?php if ($link): ?><a href="<?= h($link) ?>" target="_blank" rel="noopener"><?= h($c['code']) ?></a><?php else: ?><?= h($c['code']) ?><?php endif ?></span>
              <span class="title">
                <?= h($c['title']) ?>
                <?php if ($note !== ''): ?><span class="note"><?= h($note) ?></span><?php endif ?>
                <?php if (!$star && $c['star'] !== null): ?><span class="badge star" title="<?= h($c['star'] . ($c['starNote'] ? ' — ' . $c['starNote'] : '')) ?>">★ shortlist</span><?php endif ?>
                <?php if ($hits): ?><span class="badge clash">clashes with <?= h(implode(', ', $hits)) ?></span><?php endif ?>
              </span>
              <span class="meta"><?= h(WHEN_LABELS[$c['when']] ?? $c['when']) ?> · <?= h($c['level']) ?> · <?= h($c['ec']) ?> EC</span>
              <span class="slots"><?= slot_chips($c) ?></span>
            </li>
            <?php endforeach ?>
          </ul>
          <?php endif ?>

          <?php foreach ($g['after'] as $note): ?><p class="group-note"><?= h($note) ?></p><?php endforeach ?>
        </div>
      <?php endforeach ?>

      <?php if ($star && $b['shortlist']['notes']): ?>
        <details class="notes" open>
          <summary>Clashes &amp; combinations within the shortlist</summary>
          <pre><?= h(implode("\n", $b['shortlist']['notes'])) ?></pre>
        </details>
      <?php endif ?>
    </section>
  <?php endforeach ?>

  <details class="notes about">
    <summary>About this data</summary>
    <?php foreach ($cat as $hv): ?>
      <h4><?= h($hv['title']) ?></h4>
      <pre><?= h(trim(implode("\n", $hv['intro']))) ?></pre>
    <?php endforeach ?>
  </details>
</main>

<aside class="plan" aria-label="My plan">
  <div class="plan-inner">
    <h2>My plan <?php if ($planned): ?><span class="plan-sum"><?= count($planned) ?> · <?= h(format_ec($planEc)) ?> EC</span><?php endif ?></h2>

    <?php if (!$planned): ?>
      <p class="hint">Add courses with <span class="pick demo">+</span> to see them on the timetable and catch timeslot clashes. The plan lives in the URL, so bookmark it to keep it.</p>
    <?php else: ?>
      <table class="grid">
        <thead><tr><th></th><?php foreach ($gridSlots as $s): ?><th><span class="slot s<?= $s ?>"><?= $s ?></span></th><?php endforeach ?></tr></thead>
        <tbody>
          <?php foreach ($grid as $period => $cells): ?>
            <tr>
              <th scope="row"><?= $period ?></th>
              <?php foreach ($cells as $s => $cs): ?>
                <td class="<?= count($cs) > 1 ? 'over' : (count($cs) === 1 ? 'busy' : '') ?>">
                  <?php foreach ($cs as $c): ?><a href="#<?= row_id($c) ?>"><?= h($c['code']) ?></a><?php endforeach ?>
                </td>
              <?php endforeach ?>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
      <?php if ($unslotted): ?>
        <p class="grid-extra">Outside the A–D grid: <?php foreach (array_values($unslotted) as $i => $c): ?><?= $i ? ', ' : '' ?><a href="#<?= row_id($c) ?>"><?= h($c['code']) ?></a> <span class="dim">(<?= h($c['slot'] === '-' ? 'own schedule' : $c['slot']) ?>)</span><?php endforeach ?></p>
      <?php endif ?>

      <?php if ($clashes): ?>
        <ul class="clash-list">
          <?php foreach ($clashes as [$a, $b2, $slots, $when]): ?>
            <li><strong><?= h($a['code']) ?></strong> × <strong><?= h($b2['code']) ?></strong> <span class="dim"><?= h($when) ?>, slot <?= h($slots) ?></span></li>
          <?php endforeach ?>
        </ul>
      <?php else: ?>
        <p class="ok">No timeslot clashes.</p>
      <?php endif ?>

      <ul class="plan-list">
        <?php foreach ($planned as $c): ?>
          <li>
            <a class="x" href="<?= h(url(['plan' => array_values(array_diff($plan, [$c['key']]))])) ?>" title="Remove" aria-label="Remove <?= h($c['code']) ?>">×</a>
            <span><a href="#<?= row_id($c) ?>" class="code"><?= h($c['code']) ?></a> <?= h($c['title']) ?>
              <span class="dim"><?= h(WHEN_LABELS[$c['when']] ?? $c['when']) ?> · <?= h($c['ec']) ?> EC</span></span>
            <span class="slots"><?= slot_chips($c) ?></span>
          </li>
        <?php endforeach ?>
      </ul>
      <p class="plan-actions"><a href="<?= h(url(['plan' => []])) ?>">Clear plan</a></p>
    <?php endif ?>

    <p class="legend">Two courses clash when they share a timeslot letter in the same period. Mastermath courses have no slot and run on their own weekday.</p>
  </div>
</aside>

</div>

<footer class="wrap foot">
  Harvested from <a href="https://cursusplanner.uu.nl" rel="noopener">cursusplanner.uu.nl</a> on 2 Nov 2026. Always check the course page before enrolling.
</footer>

<script>
  // Apply checkbox filters immediately; the Search button covers no-JS.
  document.querySelectorAll('.filters input[type=checkbox]').forEach(el =>
    el.addEventListener('change', () => el.form.submit()));
</script>
</body>
</html>
