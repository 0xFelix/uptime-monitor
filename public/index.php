<?php

declare(strict_types=1);

use UptimeMonitor\Format;
use UptimeMonitor\Web;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = Web::page();
if (!isset($_SESSION['user'])) {
    Web::redirect('login.php');
}

$tz = $app->config->timezone;
$now = $app->clock->now();
$ranges = [30, 90, 365];
// Without an explicit choice CSS picks 30 days on phones and 90 days on larger screens.
$range = (int) ($_GET['range'] ?? 0);
$range = in_array($range, $ranges, true) ? $range : null;
$h = Web::h(...);

$hosts = [];
$problems = [];
$incidents = []; // outages of always-on hosts and missed scheduled runs
foreach ($app->config->hosts as $id => $host) {
    $s = $app->monitor->state($id);
    $missed = $host['mode'] === 'scheduled' && $s['alerted'] === 1 && $s['status'] !== 'online';
    [$class, $label] = match (true) {
        $s['status'] === 'online' => ['up', 'Online'],
        $missed => ['down', 'Did not start'],
        $s['status'] === 'unknown' => ['none', 'Never seen'],
        $host['mode'] === 'always' => ['down', 'Offline'],
        default => ['none', 'Offline (expected)'],
    };
    if ($class === 'down') {
        $problems[] = $host['name'] . ($missed ? ' did not start' : ' is offline');
    }
    $uptime = [];
    foreach ($ranges as $r) {
        $uptime[$r] = $host['mode'] === 'always' ? $app->history->uptime($id, $now - $r * 86400, $now) : null;
    }
    if ($host['mode'] === 'always') {
        foreach ($app->history->outages($id) as $o) {
            $incidents[] = ['name' => $host['name'], 'at' => $o['start'], 'span' => $app->history->span($o['start'], $o['end']), 'what' => Format::duration(($o['end'] ?? $now) - $o['start'])];
        }
    } elseif ($host['mode'] === 'scheduled') {
        foreach ($app->history->missedSlots($id) as $m) {
            $incidents[] = ['name' => $host['name'], 'at' => $m, 'span' => Format::dateTime($m, $tz), 'what' => 'Did not start'];
        }
    }
    $runs = $host['mode'] === 'manual' ? array_slice($app->history->runs($id), -3) : [];
    $hosts[] = ['host' => $host, 'state' => $s, 'class' => $class, 'label' => $label, 'uptime' => $uptime, 'runs' => array_reverse($runs), 'days' => $app->history->days($id, 365)];
}
usort($incidents, fn ($a, $b) => $b['at'] <=> $a['at']);

$lastSeen = fn (?int $ts) => $ts === null ? 'never'
    : '<span class="ago" tabindex="0" data-tip="' . $h(Format::dateTime($ts, $tz) . ' ' . Format::utcOffset($ts, $tz)) . '">'
    . $h(Format::duration($now - $ts)) . ' ago</span>';
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= Web::theme() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $problems ? '(' . count($problems) . ' down) ' : '' ?><?= $h($app->config->title) ?></title>
<link rel="icon" href="assets/<?= $problems ? 'down' : 'up' ?>.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<link rel="manifest" href="assets/manifest.json">
<link rel="stylesheet" href="assets/style.css">
<script type="module" src="assets/app.js"></script>
</head>
<body class="range-<?= $range ?? 'auto' ?>">
<header class="top">
  <h1><?= $h($app->config->title) ?></h1>
  <div class="actions">
    <button type="button" class="theme" id="theme" aria-label="Theme: <?= Web::theme() ?>" title="Theme: <?= Web::theme() ?>">
      <svg class="i-auto" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 3.5a8.5 8.5 0 0 0 0 17z" fill="currentColor"/></svg>
      <svg class="i-light" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M4.9 19.1l1.8-1.8M17.3 6.7l1.8-1.8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
      <svg class="i-dark" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>
    </button>
    <form method="post" action="logout.php">
      <input type="hidden" name="csrf" value="<?= $h(Web::csrfToken()) ?>">
      <button type="submit" class="link">Sign out</button>
    </form>
  </div>
</header>
<main>
  <p class="banner <?= $problems ? 'down' : 'up' ?>">
    <?= $problems ? implode('<br>', array_map($h, $problems)) : 'All systems operational' ?>
  </p>

  <nav class="ranges" aria-label="History range">
    <?php foreach ($ranges as $r): ?>
      <a href="?range=<?= $r ?>" class="r<?= $r ?>"><?= $r ?> days</a>
    <?php endforeach ?>
  </nav>

  <section class="card">
    <?php foreach ($hosts as $x): ?>
      <div class="host">
        <div class="host-head">
          <h2><?= $h($x['host']['name']) ?></h2>
          <span class="status <?= $x['class'] ?>"><?= $h($x['label']) ?></span>
        </div>
        <p class="meta">
          Last seen <?= $lastSeen($x['state']['last_seen']) ?>
          <?php foreach ($x['runs'] as $run): ?>
            <br>Run <?= $h($app->history->span($run['start'], $run['end'])) ?> (<?= $h(Format::duration(($run['end'] ?? $now) - $run['start'])) ?>)
          <?php endforeach ?>
        </p>
        <div class="bars" role="img" aria-label="Daily history, details in the outage list below">
          <?php foreach ($x['days'] as $d): ?><span class="bar <?= $d['state'] ?>" aria-hidden="true" data-tip="<?= $h($d['date'] . "\n" . implode("\n", $d['details'])) ?>"></span><?php endforeach ?>
        </div>
        <div class="axis">
          <span><?php foreach ($ranges as $r): ?><span class="only-<?= $r ?>"><?= $r ?> days ago</span><?php endforeach ?></span>
          <?php if ($x['host']['mode'] === 'always'): ?>
            <span><?php foreach ($ranges as $r): ?><span class="only-<?= $r ?>"><?= $x['uptime'][$r] === null ? 'no data' : $h(Format::percent($x['uptime'][$r])) . ' uptime' ?></span><?php endforeach ?></span>
          <?php else: ?>
            <span><?= $x['host']['mode'] === 'scheduled' ? 'scheduled' : 'manual' ?></span>
          <?php endif ?>
          <span>Today</span>
        </div>
      </div>
    <?php endforeach ?>
  </section>

  <ul class="legend">
    <li><span class="bar up"></span>Online</li>
    <li><span class="bar down"></span>Outage / missed run</li>
    <li><span class="bar ran"></span>Ran</li>
    <li><span class="bar none"></span>Offline (expected) / no data</li>
  </ul>

  <section>
    <h2>Outages</h2>
    <?php if ($incidents === []): ?>
      <p class="meta">No outages in the last <?= $app->config->retentionDays ?> days.</p>
    <?php else: ?>
      <ul class="card incidents">
        <?php foreach ($incidents as $i): ?>
          <li><strong><?= $h($i['name']) ?></strong> <span><?= $h($i['what']) ?></span><br><span class="meta"><?= $h($i['span']) ?></span></li>
        <?php endforeach ?>
      </ul>
    <?php endif ?>
  </section>
  <p class="meta foot">Updated <?= $h(Format::local($now, $tz)->format('H:i')) ?> - refreshes every minute</p>
</main>
<div id="tip" class="tip" hidden></div>
<div id="pull" class="pull" hidden aria-hidden="true"><span>&darr;</span></div>
</body>
</html>
