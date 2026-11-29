<?php
// Hero status: a live 0-100% score that rises and falls with consistency.
//
// Every day in the last 90 gets an adherence score: the share of that day's
// goals you were on track for (weighted by how much each goal is worth).
// Weekly/monthly/yearly goals count for every day of their period. Status is
// the 90-day average divided by 90%, capped at 100%, so hitting about 90% of
// your goals for 3 months is full hero status, and 3 months of nothing takes
// you back to zero.

const GT_STATUS_DAYS = 90;
const GT_STATUS_FULL = 0.9;
const GT_MAX_LEVEL = 10;

function gt_period_bounds($cadence, DateTimeImmutable $d) {
    switch ($cadence) {
        case 'weekly':
            $start = $d->setISODate((int)$d->format('o'), (int)$d->format('W'), 1);
            return [$start, 7];
        case 'monthly':
            return [$d->modify('first day of this month'), (int)$d->format('t')];
        case 'annual':
            return [$d->setDate((int)$d->format('Y'), 1, 1), (int)$d->format('L') ? 366 : 365];
    }
    return [$d, 1];
}

// Adherence for each category for each of the last $span days (oldest first).
function gt_adherence($uid, DateTimeImmutable $now, $span) {
    $today = $now->setTime(0, 0);
    $goals = gt_all('SELECT * FROM goals WHERE user_id = ? AND archived = 0', [$uid]);
    $parents = gt_parents($uid);
    $counts = [];
    foreach (gt_all('SELECT goal_id, period, COUNT(*) n FROM completions WHERE user_id = ? GROUP BY goal_id, period', [$uid]) as $r) {
        $counts[(int)$r['goal_id']][$r['period']] = (int)$r['n'];
    }
    $cats = array_map('intval', array_column(gt_all('SELECT id FROM categories WHERE user_id = ?', [$uid]), 'id'));
    $num = []; $den = []; $grow = [];
    foreach ($cats as $c) { $num[$c] = array_fill(0, $span, 0.0); $den[$c] = array_fill(0, $span, 0.0); }
    $todayKey = $today->format('Y-m-d');
    foreach ($goals as $g) {
        $gid = (int)$g['id'];
        $cid = (int)$g['category_id'];
        $targets = array_values(array_unique(array_filter([$cid, $parents[$cid] ?? null])));
        $w = max(1, gt_expected_week_xp($g));
        $target = max(1, (int)$g['target']);
        $born = substr((string)$g['created_at'], 0, 10);
        $curPeriod = gt_period($g['cadence'], $now);
        $cache = [];
        $grow[$gid] = array_fill(0, $span, null);
        $prev = null;
        for ($i = 0; $i < $span; $i++) {
            $d = $today->modify('-' . ($span - 1 - $i) . ' days');
            $key = $d->format('Y-m-d');
            if ($key < $born) continue;
            if (!gt_scheduled_on($g, $d)) { $grow[$gid][$i] = $prev; continue; } // off days keep the last result
            $p = gt_period($g['cadence'], $d);
            if (!isset($cache[$p])) {
                $n = $counts[$gid][$p] ?? 0;
                if ($p === $curPeriod && in_array($g['cadence'], ['weekly', 'monthly', 'annual'], true)) {
                    // Period still running: judge it against where you should be by now.
                    [$start, $len] = gt_period_bounds($g['cadence'], $now);
                    $elapsed = (int)$start->setTime(0, 0)->diff($today)->days; // whole days before today
                    $due = $target * $elapsed / $len;
                    $cache[$p] = $n >= $target || $due < 1 ? 1.0 : min(1.0, $n / $due);
                } elseif ($key === $todayKey) {
                    $cache[$p] = $n >= $target ? 1.0 : ($n > 0 ? $n / $target : null); // today isn't over yet
                } else {
                    $cache[$p] = min(1.0, $n / $target);
                }
            }
            $s = $cache[$p];
            if ($s === null) { $grow[$gid][$i] = $prev; continue; } // not judged yet
            $grow[$gid][$i] = $prev = $s;
            foreach ($targets as $t) {
                if (!isset($num[$t])) continue;
                $num[$t][$i] += $w * $s;
                $den[$t][$i] += $w;
            }
        }
    }
    $out = [];
    foreach ($cats as $c) {
        $row = [];
        for ($i = 0; $i < $span; $i++) $row[] = $den[$c][$i] > 0 ? $num[$c][$i] / $den[$c][$i] : null;
        // Today counts at least as well as yesterday until the day is over.
        $last = $span - 1;
        if ($span > 1) $row[$last] = max($row[$last] ?? 0, $row[$last - 1] ?? 0);
        $out[$c] = $row;
    }
    // Single goals too (keyed "g<id>"), so a hero can be tuned to specific goals.
    foreach ($grow as $gid => $row) {
        $last = $span - 1;
        if ($span > 1) $row[$last] = max($row[$last] ?? 0, $row[$last - 1] ?? 0);
        $out['g' . $gid] = $row;
    }
    return $out;
}

function gt_status_from($row, $endOffset = 0) {
    $n = count($row);
    $sum = 0;
    for ($i = $n - $endOffset - GT_STATUS_DAYS; $i < $n - $endOffset; $i++) $sum += $i >= 0 ? (float)($row[$i] ?? 0) : 0;
    return min(1.0, ($sum / GT_STATUS_DAYS) / GT_STATUS_FULL);
}

// [category id => ['status' => 0..1, 'week_ago' => 0..1, 'recent' => 7-day adherence]]
function gt_category_status($uid, DateTimeImmutable $now) {
    $adh = gt_adherence($uid, $now, GT_STATUS_DAYS + 7);
    $out = [];
    foreach ($adh as $cid => $row) {
        $recent = array_slice($row, -7);
        $judged = array_filter($recent, function ($v) { return $v !== null; });
        $out[$cid] = [
            'status' => round(gt_status_from($row), 4),
            'week_ago' => round(gt_status_from($row, 7), 4),
            'recent' => $judged ? round(array_sum($judged) / count($judged), 3) : null,
        ];
    }
    return $out;
}

function gt_status_level($status) {
    return min(GT_MAX_LEVEL, 1 + (int)floor($status * (GT_MAX_LEVEL - 1) + 1e-9));
}
// Status needed to reach a level.
function gt_level_status($level) {
    return ($level - 1) / (GT_MAX_LEVEL - 1);
}
// Ranks are spread evenly across status, with the last one only at full hero status.
function gt_status_rank($ranks, $status) {
    $n = count($ranks);
    if (!$n) return ['now' => 'Hero', 'next' => null];
    $i = $n > 1 ? min($n - 1, (int)floor($status * ($n - 1) + 1e-9)) : 0;
    if ($i >= $n - 1) return ['now' => $ranks[$n - 1], 'next' => null];
    return ['now' => $ranks[$i], 'next' => $ranks[$i + 1], 'next_status' => round(($i + 1) / ($n - 1), 4)];
}

// A hero's status: its mix of categories and single goals, weighted by share.
function gt_hero_status($mix, $catStatus, $key = 'status') {
    $s = 0; $tot = 0;
    foreach ($mix as $m) {
        $k = !empty($m['goal_id']) ? 'g' . (int)$m['goal_id'] : (int)$m['category_id'];
        $s += ($catStatus[$k][$key] ?? 0) * $m['pct'];
        $tot += $m['pct'];
    }
    return $tot > 0 ? min(1.0, $s / $tot) : 0.0;
}

// Every hero's mix for a person: [hero id => [['category_id', 'pct'] or ['goal_id', 'category_id', 'title', 'pct']]].
function gt_hero_mixes($uid) {
    $out = [];
    foreach (gt_all('SELECT m.* FROM hero_mix m JOIN heroes h ON h.id = m.hero_id WHERE h.user_id = ?', [$uid]) as $m) {
        $out[(int)$m['hero_id']][] = ['category_id' => (int)$m['category_id'], 'pct' => (int)$m['pct']];
    }
    foreach (gt_all('SELECT m.hero_id, m.goal_id, m.pct, g.category_id, g.title FROM hero_mix_goals m JOIN heroes h ON h.id = m.hero_id JOIN goals g ON g.id = m.goal_id AND g.archived = 0 WHERE h.user_id = ?', [$uid]) as $m) {
        $out[(int)$m['hero_id']][] = ['goal_id' => (int)$m['goal_id'], 'category_id' => (int)$m['category_id'], 'title' => $m['title'], 'pct' => (int)$m['pct']];
    }
    return $out;
}

// v12: heroes can be tuned to single goals as well as categories.
function gt_migrate_12(PDO $pdo) {
    $pdo->exec('CREATE TABLE IF NOT EXISTS hero_mix_goals (
        hero_id INTEGER NOT NULL REFERENCES heroes(id) ON DELETE CASCADE,
        goal_id INTEGER NOT NULL REFERENCES goals(id) ON DELETE CASCADE,
        pct INTEGER NOT NULL,
        PRIMARY KEY (hero_id, goal_id)
    )');
    $pdo->exec('PRAGMA user_version = 12');
}
