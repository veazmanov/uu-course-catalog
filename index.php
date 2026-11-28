<?php

declare(strict_types=1);

require __DIR__ . '/lib/catalogue.php';

$cat = load_catalogue();
$offerings = $cat['offerings'];
$programmes = $cat['programmes'];

const PAGE_SIZE = 200;

// --- Request state (all in the query string, so any view, plan or set of
//     starred courses can be bookmarked and shared) --------------------------

$str = fn(string $k): string => is_string($_GET[$k] ?? null) ? trim($_GET[$k]) : '';
$list = fn(string $k): array => array_values(array_unique(array_filter((array) ($_GET[$k] ?? []), 'is_string')));

$q = mb_substr($str('q'), 0, 200);
$p = in_array($str('p'), PERIODS, true) ? $str('p') : '';
$fac = isset($cat['faculties'][$str('fac')]) ? $str('fac') : '';
$prog = isset($programmes[$str('prog')]) ? $str('prog') : '';
$levelOrder = array_map('strval', array_keys(LEVEL_LABELS)); // PHP turns '1' keys into ints
$allLevels = array_values(array_filter(array_unique(array_column($offerings, 'level')), fn($l) => $l !== '' && $l !== '-'));
$levelRank = fn(string $l): int => ($i = array_search($l, $levelOrder, true)) === false ? 99 : $i;
usort($allLevels, fn($a, $b) => [$levelRank($a), $a] <=> [$levelRank($b), $b]);
$levels = array_values(array_intersect($list('level'), $allLevels));
$starOnly = $str('starred') === '1';
$fit = $str('fit') === '1';
$stars = array_values(array_filter($list('star'), fn($c) => preg_match('/^[A-Za-z0-9-]{2,20}$/', $c)));
$page = max(1, (int) $str('page'));

$planItems = [];
foreach ($list('plan') as $k) {
    if (($item = plan_item($cat, $k)) && !isset($planItems[$item['o']['id']])) {
        $planItems[$item['o']['id']] = $item; // one group per offering
    }
}
$plan = array_column($planItems, 'key');

$state = ['q' => $q, 'p' => $p, 'fac' => $fac, 'prog' => $prog, 'level' => $levels, 'starred' => $starOnly ? '1' : '', 'fit' => $fit ? '1' : '', 'star' => $stars, 'plan' => $plan, 'page' => ''];

function url(array $over = [], string $frag = ''): string
{
    global $state;
    $params = array_filter(array_merge($state, $over), fn($v) => $v !== '' && $v !== [] && $v !== null);
    return ($params ? '?' . http_build_query($params) : './') . ($frag !== '' ? "#$frag" : '');
}

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES);
}

function row_id(array $o): string
{
    return 'o' . $o['id'];
}

function slot_chips(string $option): string
{
    if ($option === '-') {
        return '<span class="slot none" title="No timeslot listed">–</span>';
    }
    if (!preg_match('/^[A-E]+$/', $option)) {
        return '<span class="slot raw" title="' . h(option_times($option)) . '">' . h($option) . '</span>';
    }
    return implode('', array_map(
        fn($l) => '<span class="slot s' . $l . '" title="' . h("$l: " . SLOT_TIMES[$l]) . '">' . $l . '</span>',
        str_split($option)
    ));
}

/** A tiny Mon–Fri × morning/afternoon(/evening) map of when an option meets. */
function week_map(string $option): string
{
    $cells = array_flip(option_cells($option));
    if (!$cells) {
        return '';
    }
    $parts = ['am', 'pm'];
    if (preg_grep('/:eve$/', array_keys($cells))) {
        $parts[] = 'eve';
    }
    $label = 'Meets ' . implode(', ', array_map('cell_label', array_keys($cells)));
    $html = '<span class="week" role="img" aria-label="' . h($label) . '" title="' . h(option_times($option)) . '">';
    foreach ($parts as $part) {
        foreach (DAYS as $d => $day) {
            $html .= isset($cells["$day:$part"]) ? '<i class="on s' . WEEK[$part][$d] . '"></i>' : '<i></i>';
        }
    }
    return $html . '</span>';
}

function prog_label(array $pr): string
{
    return $pr['name'] . ' (' . $pr['faculty'] . ')';
}

// --- Plan analysis ----------------------------------------------------------

$clashes = [];
$items = array_values($planItems);
foreach ($items as $i => $a) {
    foreach (array_slice($items, $i + 1) as $b) {
        if ($shared = clash_cells($a, $b)) {
            $when = array_intersect($a['o']['periods'], $b['o']['periods']);
            $clashes[] = [$a, $b, implode(', ', array_map('cell_label', $shared)), implode('/', $when)];
        }
    }
}

/** Planned codes that would clash with offering $o (in any of its groups). */
$clashWith = function (array $o) use ($items): array {
    $best = null;
    foreach (array_keys($o['options']) as $i) {
        $me = ['o' => $o, 'option' => $o['options'][$i], 'opt' => $i, 'key' => ''];
        $hits = [];
        foreach ($items as $it) {
            if (clash_cells($me, $it)) {
                $hits[] = $it['o']['code'];
            }
        }
        if ($best === null || count($hits) < count($best)) {
            $best = $hits; // a course fits if any of its groups fits
        }
    }
    return array_values(array_unique($best ?? []));
};

$planPeriods = array_values(array_filter(PERIODS, fn($per) => (bool) array_filter($items, fn($it) => in_array($per, $it['o']['periods'], true))));
$gridParts = ['am', 'pm'];
foreach ($items as $it) {
    if (preg_grep('/:eve$/', item_cells($it))) {
        $gridParts[] = 'eve';
        break;
    }
}
$grid = [];
foreach ($planPeriods as $per) {
    foreach ($gridParts as $part) {
        foreach (DAYS as $day) {
            $grid[$per][$part][$day] = array_values(array_filter($items,
                fn($it) => in_array($per, $it['o']['periods'], true) && in_array("$day:$part", item_cells($it), true)));
        }
    }
}
$unslotted = array_filter($items, fn($it) => !item_cells($it));
$planEc = array_sum(array_map(fn($it) => ec_value($it['o']['ec']), $items));

// --- Filtering --------------------------------------------------------------

$browsing = $q === '' && $p === '' && $fac === '' && $prog === '' && !$levels && !$starOnly && !$fit;

$scope = null; // offering ids allowed by faculty/programme
if ($prog !== '') {
    $scope = array_flip($programmes[$prog]['offerings']);
} elseif ($fac !== '') {
    $scope = [];
    foreach ($cat['faculties'][$fac] as $codes) {
        foreach ($codes as $code) {
            $scope += array_flip($programmes[$code]['offerings']);
        }
    }
}
$words = $q === '' ? [] : preg_split('/\s+/u', mb_strtolower($q));
$starSet = array_flip($stars);

$results = [];
if (!$browsing) {
    foreach ($offerings as $id => $o) {
        if ($scope !== null && !isset($scope[$id])) continue;
        if ($p !== '' && !in_array($p, $o['periods'], true)) continue;
        if ($levels && !in_array($o['level'], $levels, true)) continue;
        if ($starOnly && !isset($starSet[$o['code']])) continue;
        if ($words) {
            $hay = mb_strtolower($o['code'] . ' ' . $o['title']);
            foreach ($words as $w) {
                if (!str_contains($hay, $w)) continue 2;
            }
        }
        if ($fit && !isset($planItems[$id]) && $clashWith($o)) continue;
        $results[] = $o;
    }
}
$total = count($results);
$pages = max(1, (int) ceil($total / PAGE_SIZE));
$page = min($page, $pages);
$shown = array_slice($results, ($page - 1) * PAGE_SIZE, PAGE_SIZE);

// Group the page by section, in calendar order
$groups = [];
foreach ($shown as $o) {
    $groups[$o['section']][] = $o;
}

$progComp = function (array $o) use ($prog): array {
    return array_values(array_filter($o['progs'], fn($x) => $x[0] === $prog));
};

$m = $cat['meta'];

?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $prog !== '' ? h($programmes[$prog]['name']) . ' · ' : '' ?>UU Courses <?= h(str_replace(' ', '', $m['year'])) ?></title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><circle cx='16' cy='16' r='14' fill='%23b8862b'/><text x='16' y='22' font-size='16' text-anchor='middle' fill='white' font-family='Georgia'>C</text></svg>">
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
</head>
<body>

<header class="masthead">
  <div class="wrap">
    <p class="eyebrow">Universiteit Utrecht · <?= h($m['year']) ?></p>
    <h1><a href="<?= h(url(['q' => '', 'p' => '', 'fac' => '', 'prog' => '', 'level' => [], 'starred' => '', 'fit' => ''])) ?>">Course catalogue</a></h1>
    <p class="lede"><?= number_format($m['courses']) ?> courses from <?= number_format($m['programmes']) ?> exam programmes, with the real days behind every timeslot. Build a plan to see your week and catch clashes.</p>
    <nav class="tabs" aria-label="Period">
      <?php foreach (['' => 'All periods'] + PERIOD_LABELS as $val => $label): ?>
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
    <?php foreach ($stars as $k): ?><input type="hidden" name="star[]" value="<?= h($k) ?>"><?php endforeach ?>

    <div class="search">
      <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search code or title (e.g. Latin, WISB, philosophy)" aria-label="Search courses" <?= $browsing ? 'autofocus' : '' ?>>
      <button type="submit">Search</button>
    </div>

    <div class="selects">
      <label>
        <span>Faculty</span>
        <select name="fac">
          <option value="">All faculties</option>
          <?php foreach (array_keys($cat['faculties']) as $f): ?>
            <option value="<?= h($f) ?>" <?= $fac === $f ? 'selected' : '' ?>><?= h($f) ?></option>
          <?php endforeach ?>
        </select>
      </label>
      <label>
        <span>Programme</span>
        <select name="prog">
          <option value="">All programmes</option>
          <?php foreach ($cat['faculties'] as $f => $types): if ($fac !== '' && $fac !== $f) continue; ?>
            <optgroup label="<?= h($f) ?>">
              <?php foreach ($types as $type => $codes): foreach ($codes as $code): $pr = $programmes[$code]; ?>
                <option value="<?= h($code) ?>" <?= $prog === $code ? 'selected' : '' ?>><?= h(($type !== '' ? "$type · " : '') . $pr['name']) ?></option>
              <?php endforeach; endforeach ?>
            </optgroup>
          <?php endforeach ?>
        </select>
      </label>
    </div>

    <div class="toggles">
      <fieldset class="levels">
        <legend>Level</legend>
        <?php foreach ($allLevels as $val): ?>
          <label class="chip"><input type="checkbox" name="level[]" value="<?= h($val) ?>" <?= in_array($val, $levels, true) ? 'checked' : '' ?>><span><?= h(LEVEL_LABELS[$val] ?? $val) ?></span></label>
        <?php endforeach ?>
      </fieldset>
      <fieldset>
        <legend>Show</legend>
        <label class="chip star-chip"><input type="checkbox" name="starred" value="1" <?= $starOnly ? 'checked' : '' ?> <?= $stars ? '' : 'disabled' ?>><span>★ Starred<?= $stars ? ' (' . count($stars) . ')' : '' ?></span></label>
        <label class="chip"><input type="checkbox" name="fit" value="1" <?= $fit ? 'checked' : '' ?> <?= $plan ? '' : 'disabled' ?>><span>Fits my plan</span></label>
      </fieldset>
    </div>
  </form>

  <?php if ($browsing): ?>

    <section class="browse">
      <p class="count">Search, pick a period, or start from a programme:</p>
      <?php foreach ($cat['faculties'] as $f => $types): ?>
        <details class="faculty">
          <summary><?= h($f) ?> <span class="dim"><?= array_sum(array_map('count', $types)) ?> programmes</span></summary>
          <?php foreach ($types as $type => $codes): ?>
            <?php if ($type !== ''): ?><h3><?= h($type) ?></h3><?php endif ?>
            <ul class="prog-list">
              <?php foreach ($codes as $code): $pr = $programmes[$code]; ?>
                <li><a href="<?= h(url(['prog' => $code])) ?>"><?= h($pr['name']) ?></a> <span class="dim"><?= $pr['group'] !== '' ? h($pr['group']) . ' · ' : '' ?><?= count($pr['offerings']) ?></span></li>
              <?php endforeach ?>
            </ul>
          <?php endforeach ?>
        </details>
      <?php endforeach ?>
    </section>

  <?php else: ?>

    <?php if ($prog !== ''): $pr = $programmes[$prog]; ?>
      <div class="prog-head">
        <h2><?= h($pr['name']) ?></h2>
        <p class="dim"><?= h(implode(' · ', array_filter([$pr['faculty'], $pr['type'], $pr['group']]))) ?> · <a href="<?= h(STUDY_URL . rawurlencode($prog)) ?>" rel="noopener" target="_blank">on cursusplanner</a> · <code><?= h($prog) ?></code></p>
      </div>
    <?php endif ?>

    <p class="count">
      <?= number_format($total) ?> course offering<?= $total === 1 ? '' : 's' ?>
      <?php if ($pages > 1): ?>· showing <?= ($page - 1) * PAGE_SIZE + 1 ?>–<?= min($total, $page * PAGE_SIZE) ?><?php endif ?>
      · <a href="<?= h(url(['q' => '', 'p' => '', 'fac' => '', 'prog' => '', 'level' => [], 'starred' => '', 'fit' => ''])) ?>">clear filters</a>
      <?php if ($items): ?><span class="plan-jump">· <a href="#plan">My plan (<?= count($items) ?>) ↓</a></span><?php endif ?>
    </p>

    <?php if (!$results): ?>
      <p class="empty">Nothing matches. Try fewer filters.</p>
    <?php endif ?>

    <?php foreach ($groups as $section => $os): ?>
      <section class="group" id="<?= h('s-' . md5($section)) ?>">
        <h3><?= h(SECTION_LABELS[$section] ?? $section) ?> <span class="dim"><?= h($section) ?></span></h3>
        <ul class="courses">
          <li class="course head" aria-hidden="true"><span></span><span>Code</span><span>Title</span><span>When · Level · EC</span><span>Timeslot</span></li>
          <?php foreach ($os as $o):
              $id = $o['id'];
              $inPlan = isset($planItems[$id]);
              $hits = $inPlan ? [] : ($plan ? $clashWith($o) : []);
              $link = course_link($o['code']);
              $starred = isset($starSet[$o['code']]);
              $comps = $prog !== '' ? $progComp($o) : [];
              $progNames = array_map(fn($x) => $programmes[$x[0]]['name'] ?? $x[0], $o['progs']);
              $progNames = array_values(array_unique($progNames));
          ?>
          <li class="course<?= $inPlan ? ' planned' : '' ?><?= $hits ? ' clashing' : '' ?>" id="<?= row_id($o) ?>">
            <?php if ($inPlan): ?>
              <a class="pick on" href="<?= h(url(['plan' => array_values(array_diff($plan, [$planItems[$id]['key']]))], row_id($o))) ?>" title="Remove from plan" aria-label="Remove <?= h($o['code']) ?> from plan">✓</a>
            <?php else: ?>
              <a class="pick" href="<?= h(url(['plan' => [...$plan, (string) $id]], row_id($o))) ?>" title="Add to plan" aria-label="Add <?= h($o['code']) ?> to plan">+</a>
            <?php endif ?>
            <span class="code">
              <a class="star<?= $starred ? ' on' : '' ?>" href="<?= h(url(['star' => $starred ? array_values(array_diff($stars, [$o['code']])) : [...$stars, $o['code']]], row_id($o))) ?>" title="<?= $starred ? 'Unstar' : 'Star' ?>" aria-label="<?= $starred ? 'Unstar' : 'Star' ?> <?= h($o['code']) ?>"><?= $starred ? '★' : '☆' ?></a>
              <?php if ($link): ?><a href="<?= h($link) ?>" target="_blank" rel="noopener"><?= h($o['code']) ?></a><?php else: ?><?= h($o['code']) ?><?php endif ?>
            </span>
            <span class="title">
              <?= h($o['title']) ?>
              <?php foreach ($comps as [, $comp, $short]): ?><span class="badge comp" title="<?= h($comp) ?>"><?= h($comp) ?></span><?php endforeach ?>
              <?php if ($prog === ''): ?><span class="progs" title="<?= h(implode("\n", array_slice($progNames, 0, 25)) . (count($progNames) > 25 ? "\n…" : '')) ?>"><?= count($progNames) ?> programme<?= count($progNames) === 1 ? '' : 's' ?></span><?php endif ?>
              <?php if ($hits): ?><span class="badge clash">clashes with <?= h(implode(', ', $hits)) ?></span><?php endif ?>
            </span>
            <span class="meta"><?= h(when_label($o)) ?> · <?= h($o['level'] !== '' && $o['level'] !== '-' ? $o['level'] : '–') ?> · <?= h($o['ec']) ?> EC</span>
            <span class="slots">
              <?php foreach ($o['options'] as $i => $opt): ?>
                <span class="option"><?php if ($i): ?><span class="or">or</span><?php endif ?><?= week_map($opt) ?><span class="chips"><?= slot_chips($opt) ?></span></span>
              <?php endforeach ?>
            </span>
          </li>
          <?php endforeach ?>
        </ul>
      </section>
    <?php endforeach ?>

    <?php if ($pages > 1): ?>
      <nav class="pager" aria-label="Pages">
        <?php if ($page > 1): ?><a href="<?= h(url(['page' => (string) ($page - 1)])) ?>">← Previous</a><?php endif ?>
        <span>Page <?= $page ?> of <?= $pages ?></span>
        <?php if ($page < $pages): ?><a href="<?= h(url(['page' => (string) ($page + 1)])) ?>">Next →</a><?php endif ?>
      </nav>
    <?php endif ?>

  <?php endif ?>
</main>

<aside class="plan" id="plan" aria-label="My plan">
  <div class="plan-inner">
    <h2>My plan <?php if ($items): ?><span class="plan-sum"><?= count($items) ?> · <?= h(format_ec($planEc)) ?> EC</span><?php endif ?></h2>

    <?php if (!$items): ?>
      <p class="hint">Add courses with <span class="pick demo">+</span> to see them on your week and catch timeslot clashes. Star courses with ☆ to keep a shortlist. Both live in the URL, so bookmark the page to keep them.</p>
    <?php else: ?>
      <?php foreach ($grid as $per => $rows): ?>
        <table class="grid">
          <caption><?= h(PERIOD_LABELS[$per]) ?></caption>
          <thead><tr><th></th><?php foreach (DAYS as $day): ?><th scope="col"><?= $day ?></th><?php endforeach ?></tr></thead>
          <tbody>
            <?php foreach ($rows as $part => $days): ?>
              <tr>
                <th scope="row" title="<?= h(DAY_PARTS[$part][1]) ?>"><?= h(DAY_PARTS[$part][2]) ?></th>
                <?php foreach ($days as $day => $its): $letter = WEEK[$part][array_search($day, DAYS, true)]; ?>
                  <td class="<?= count($its) > 1 ? 'over' : (count($its) === 1 ? 'busy' : '') ?>" title="<?= h("$day " . strtolower(DAY_PARTS[$part][0]) . ($letter ? " · slot $letter" : '')) ?>">
                    <?php if ($letter): ?><span class="cell-slot"><?= $letter ?></span><?php endif ?>
                    <?php foreach ($its as $it): ?><a href="#<?= row_id($it['o']) ?>"><?= h($it['o']['code']) ?></a><?php endforeach ?>
                  </td>
                <?php endforeach ?>
              </tr>
            <?php endforeach ?>
          </tbody>
        </table>
      <?php endforeach ?>
      <?php if ($unslotted): ?>
        <p class="grid-extra">No fixed timeslot: <?php foreach (array_values($unslotted) as $i => $it): ?><?= $i ? ', ' : '' ?><a href="#<?= row_id($it['o']) ?>"><?= h($it['o']['code']) ?></a><?php endforeach ?> <span class="dim">(Mastermath, tutorials, theses and internships keep their own schedule)</span></p>
      <?php endif ?>

      <?php if ($clashes): ?>
        <ul class="clash-list">
          <?php foreach ($clashes as [$a, $b, $cells, $when]): ?>
            <li><strong><?= h($a['o']['code']) ?></strong> × <strong><?= h($b['o']['code']) ?></strong> <span class="dim"><?= h($when) ?>, <?= h($cells) ?></span></li>
          <?php endforeach ?>
        </ul>
      <?php else: ?>
        <p class="ok">No timeslot clashes.</p>
      <?php endif ?>

      <ul class="plan-list">
        <?php foreach ($items as $it): $o = $it['o']; ?>
          <li>
            <a class="x" href="<?= h(url(['plan' => array_values(array_diff($plan, [$it['key']]))])) ?>" title="Remove" aria-label="Remove <?= h($o['code']) ?>">×</a>
            <span><a href="<?= h(url(['q' => $o['code'], 'p' => '', 'fac' => '', 'prog' => '', 'level' => [], 'starred' => '', 'fit' => ''], row_id($o))) ?>" class="code"><?= h($o['code']) ?></a> <?= h($o['title']) ?>
              <span class="dim"><?= h(when_label($o)) ?> · <?= h($o['ec']) ?> EC</span>
              <?php if (count($o['options']) > 1): ?>
                <span class="groups">Group:
                  <?php foreach ($o['options'] as $i => $opt):
                      $key = $i ? "$o[id].$i" : (string) $o['id'];
                      $swapped = array_map(fn($k) => $k === $it['key'] ? $key : $k, $plan);
                  ?>
                    <a href="<?= h(url(['plan' => $swapped])) ?>" class="<?= $i === $it['opt'] ? 'on' : '' ?>"><?= h($opt) ?></a>
                  <?php endforeach ?>
                </span>
              <?php endif ?>
            </span>
            <span class="slots"><?= slot_chips($it['option']) ?></span>
          </li>
        <?php endforeach ?>
      </ul>
      <p class="plan-actions"><a href="<?= h(url(['plan' => []])) ?>">Clear plan</a></p>
    <?php endif ?>

    <p class="legend">
      Timeslots, per <a href="https://students.uu.nl/en/science/computing-science/my-studies/course-registration/timeslots" rel="noopener">UU’s timeslot model</a>:
      <?php foreach (SLOT_TIMES as $l => $t): ?><br><span class="slot s<?= $l ?>"><?= $l ?></span> <?= h($t) ?><?php endforeach ?>
      <br>Not every hour of a slot is used for teaching. “AD or BC” means two parallel groups; pick yours in the plan. Two courses clash when they meet in the same half-day in the same period.
    </p>
  </div>
</aside>

</div>

<footer class="wrap foot">
  Harvested from <a href="<?= h($m['source']) ?>" rel="noopener">cursusplanner.uu.nl</a> on <?= h($m['harvested']) ?>. Not an official UU service; always check the course page before enrolling.<br>
  <a href="https://github.com/veazmanov/uu-course-catalog" rel="noopener">GitHub</a> · <a href="https://creativecommons.org/publicdomain/zero/1.0/" rel="noopener license" title="CC0: no rights reserved">No rights reserved</a>
</footer>

<script>
  // Apply filters immediately; the Search button covers no-JS.
  document.querySelectorAll('.filters input[type=checkbox], .filters select').forEach(el =>
    el.addEventListener('change', () => {
      if (el.name === 'fac') { const p = el.form.querySelector('[name=prog]'); if (p) p.value = ''; }
      el.form.submit();
    }));
</script>
</body>
</html>
