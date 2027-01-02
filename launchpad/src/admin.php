<?php
declare(strict_types=1);

function require_admin(): array
{
    $u = require_login();
    if (!$u['is_admin']) {
        http_response_code(403);
        echo 'Not allowed';
        exit;
    }
    return $u;
}

function temp_password(): string
{
    return substr(strtr(base64_encode(random_bytes(12)), '+/=', 'xyz'), 0, 14);
}

function local_midnight_utc(): string
{
    $d = new DateTime('today', new DateTimeZone((string)cfg('timezone', 'Asia/Kolkata')));
    $d->setTimezone(new DateTimeZone('UTC'));
    return $d->format('Y-m-d H:i:s');
}

function plan_chip(array $a): string
{
    if (($a['status'] ?? '') === 'suspended') {
        return chip('bad', 'Suspended');
    }
    if (empty($a['paid_until'])) {
        return chip('mute', 'Not paid');
    }
    $today = local_today();
    if ($a['paid_until'] < $today) {
        return chip('bad', 'Expired ' . ymd_label($a['paid_until']));
    }
    $left = (strtotime($a['paid_until'] . ' 12:00:00 UTC') - strtotime($today . ' 12:00:00 UTC')) / 86400;
    return chip($left <= 5 ? 'warn' : 'ok', 'Paid till ' . ymd_label($a['paid_until']));
}

function admin_tabs(string $active): string
{
    $open = (int)db_val("SELECT COUNT(*) FROM abuse_reports WHERE status IN ('open','awaiting')");
    $pend = (int)db_val("SELECT COUNT(*) FROM signup_requests WHERE status='pending'");
    $tabs = ['overview' => ['Overview', '/app/admin'], 'clients' => ['Clients & billing', '/app/admin/clients'], 'requests' => ['Requests' . ($pend ? ' (' . $pend . ')' : ''), '/app/admin/requests'],
        'pages' => ['All pages', '/app/admin/pages'], 'reports' => ['Reports' . ($open ? ' (' . $open . ')' : ''), '/app/admin/reports'], 'recovery' => ['Incomplete payments', '/app/admin/recovery'], 'emails' => ['Emails', '/app/admin/emails'], 'vizible' => ['Vizible', '/app/admin/vizible'], 'manager' => ['Manager', '/app/admin/manager']];
    $h = '<div class="seg" style="margin-bottom:0;align-self:flex-start;flex-wrap:wrap">';
    foreach ($tabs as $k => [$l, $href]) {
        $h .= '<a class="segopt' . ($k === $active ? ' on' : '') . '" href="' . $href . '"><span>' . e($l) . '</span></a>';
    }
    return $h . '</div>';
}

function admin_back(): string
{
    $b = (string)($_POST['back'] ?? '');
    return in_array($b, ['/app/admin', '/app/admin/clients'], true) ? $b : '/app/admin/clients';
}

function admin_show_cred(): void
{
    if (empty($_SESSION['new_cred'])) {
        return;
    }
    $c = $_SESSION['new_cred'];
    unset($_SESSION['new_cred']);
    if (($c['for'] ?? '') === 'manager') {
        echo '<div class="flash warn" style="margin-bottom:16px"><strong>Manager login. The password is shown only once. Share it with your manager.</strong>'
            . '<div class="secret mono" style="margin-top:12px">Login: ' . e((string)cfg('app_url')) . '/login<br>Email: ' . e($c['email']) . '<br>Password: ' . e($c['password']) . '</div></div>';
        return;
    }
    echo '<div class="flash warn" style="margin-bottom:16px"><strong>' . (!empty($c['mailed']) ? 'Login details were emailed to the client. This copy is a backup and is shown only once.' : (isset($c['mailed']) ? 'Email could not be sent. Share these with the client yourself. The password is shown only once.' : 'New password. It is shown only once. Share it with the client.')) . '</strong>'
        . '<div class="secret mono" style="margin-top:12px">Login: ' . e((string)cfg('app_url')) . '/login<br>Email: ' . e($c['email']) . '<br>Password: ' . e($c['password']) . '</div></div>';
}

function admin_extend_form(int $id, string $back, string $label = 'Extend +30 days'): string
{
    return '<form method="post" action="/app/admin/account">' . csrf_field() . '<input type="hidden" name="account_id" value="' . $id . '"><input type="hidden" name="back" value="' . e($back) . '">'
        . '<button class="btn sm" name="do" value="extend" type="submit">' . e($label) . '</button></form>';
}

function client_account_ids(): array
{
    return array_map(fn($r) => (int)$r['id'], db_all('SELECT id FROM accounts WHERE id NOT IN (SELECT account_id FROM users WHERE is_admin=1 OR is_manager=1)'));
}

function admin_account_stats(string $d7): array
{
    $by = function (string $sql, array $p = []): array {
        $o = [];
        foreach (db_all($sql, $p) as $r) {
            $o[(int)$r['a']] = $r['n'];
        }
        return $o;
    };
    return [
        'pgAll' => $by('SELECT account_id a, COUNT(*) n FROM pages GROUP BY account_id'),
        'pgLive' => $by("SELECT account_id a, COUNT(*) n FROM pages WHERE status='live' GROUP BY account_id"),
        'vis' => $by('SELECT p.account_id a, COUNT(*) n FROM visitors v JOIN pages p ON p.id=v.page_id WHERE v.first_seen>=? GROUP BY p.account_id', [$d7]),
        'jn' => $by('SELECT p.account_id a, COUNT(*) n FROM joins j JOIN pages p ON p.id=j.page_id WHERE j.joined_at>=? GROUP BY p.account_id', [$d7]),
        'sn' => $by("SELECT p.account_id a, COUNT(*) n FROM joins j JOIN pages p ON p.id=j.page_id WHERE j.joined_at>=? AND j.sent_status='sent' GROUP BY p.account_id", [$d7]),
        'bad' => $by("SELECT p.account_id a, COUNT(DISTINCT p.id) n FROM health_checks h JOIN pages p ON p.id=h.page_id WHERE h.status='bad' AND p.status='live' GROUP BY p.account_id"),
        'last' => $by('SELECT p.account_id a, MAX(j.joined_at) n FROM joins j JOIN pages p ON p.id=j.page_id GROUP BY p.account_id'),
        'lastV' => $by('SELECT p.account_id a, MAX(v.first_seen) n FROM visitors v JOIN pages p ON p.id=v.page_id GROUP BY p.account_id'),
    ];
}

function admin_clients_with_plan(): array
{
    $out = [];
    foreach (db_all('SELECT * FROM accounts WHERE id NOT IN (SELECT account_id FROM users WHERE is_admin=1 OR is_manager=1) ORDER BY id DESC') as $a) {
        $a['plan'] = plan_info($a);
        $a['users'] = db_all('SELECT id,name,email,terms_accepted_at FROM users WHERE account_id=?', [$a['id']]);
        $out[] = $a;
    }
    return $out;
}

function admin_client_emails(array $a): string
{
    $ul = '';
    foreach ($a['users'] as $x) {
        $ul .= '<div style="font-size:13px;margin-top:2px" class="muted">' . e($x['email']) . ($x['terms_accepted_at'] ? '' : ' · terms pending') . '</div>';
    }
    return '<div style="font-weight:600">' . e($a['name']) . '</div>' . $ul;
}

/** Platform-wide visits and joins: this/last month totals plus a chart series for the chosen range. Uses the (page_id, time) indexes. */
function admin_traffic(): array
{
    $range = (string)($_GET['range'] ?? '30');
    if (!in_array($range, ['14', '30', 'month', '6m'], true)) {
        $range = '30';
    }
    $jf = join_filter_param();
    $jsql = join_filter_sql($jf);
    $tz = new DateTimeZone((string)cfg('timezone', 'Asia/Kolkata'));
    $utc = new DateTimeZone('UTC');
    $toUtc = fn(DateTime $d): string => (clone $d)->setTimezone($utc)->format('Y-m-d H:i:s');
    $pids = array_map('intval', array_column(db_all('SELECT id FROM pages'), 'id'));
    $in = $pids ? in_clause($pids) : '0';
    $count = function (string $table, string $col, string $from, ?string $to = null) use ($pids, $in, $jsql): int {
        if (!$pids) {
            return 0;
        }
        return (int)db_val("SELECT COUNT(*) FROM $table WHERE page_id IN ($in) AND $col>=?" . ($to !== null ? " AND $col<?" : '') . ($table === 'joins' ? $jsql : ''), array_merge($pids, [$from], $to !== null ? [$to] : []));
    };
    $series = function (string $table, string $col, string $from, string $unit) use ($pids, $in, $jsql): array {
        if (!$pids) {
            return [];
        }
        $out = [];
        foreach (db_all('SELECT ' . sql_local_bucket($col, $unit) . " b, COUNT(*) n FROM $table WHERE page_id IN ($in) AND $col>=?" . ($table === 'joins' ? $jsql : '') . ' GROUP BY b', array_merge($pids, [$from])) as $r) {
            $out[(string)$r['b']] = (int)$r['n'];
        }
        return $out;
    };

    $thisM = new DateTime('first day of this month 00:00:00', $tz);
    $lastM = new DateTime('first day of last month 00:00:00', $tz);
    $m0 = $toUtc($thisM);
    $m1 = $toUtc($lastM);
    $k = [
        'visMonth' => $count('visitors', 'first_seen', $m0),
        'joinMonth' => $count('joins', 'joined_at', $m0),
        'visLast' => $count('visitors', 'first_seen', $m1, $m0),
        'joinLast' => $count('joins', 'joined_at', $m1, $m0),
        'vis30' => $count('visitors', 'first_seen', gmdate('Y-m-d H:i:s', time() - 30 * 86400)),
        'join30' => $count('joins', 'joined_at', gmdate('Y-m-d H:i:s', time() - 30 * 86400)),
        'monthName' => $thisM->format('F'),
        'lastMonthName' => $lastM->format('F'),
    ];

    $keys = $labels = [];
    $unit = 'day';
    $from = '';
    if ($range === '6m') {
        $unit = 'month';
        $start = new DateTime('first day of this month 00:00:00', $tz);
        $start->modify('-5 months');
        $from = $toUtc($start);
        for ($i = 0; $i < 6; $i++) {
            $keys[] = $start->format('Y-m');
            $labels[] = $start->format('M y');
            $start->modify('+1 month');
        }
        $title = 'Last 6 months, month by month';
    } elseif ($range === 'month') {
        $from = $m0;
        $d = new DateTime('first day of this month 00:00:00', $tz);
        $today = new DateTime('today', $tz);
        while ($d <= $today) {
            $keys[] = $d->format('Y-m-d');
            $labels[] = $d->format('D j');
            $d->modify('+1 day');
        }
        $title = $thisM->format('F Y') . ', day by day';
    } else {
        $n = (int)$range;
        $first = new DateTime('today', $tz);
        $first->modify('-' . ($n - 1) . ' days');
        $from = $toUtc($first);
        foreach (last_days($n) as $day) {
            $keys[] = $day;
            $labels[] = day_label($day);
        }
        $title = 'Last ' . $n . ' days, day by day';
    }
    $sv = $series('visitors', 'first_seen', $from, $unit);
    $sj = $series('joins', 'joined_at', $from, $unit);
    $vis = $joins = [];
    foreach ($keys as $key) {
        $vis[] = $sv[$key] ?? 0;
        $joins[] = $sj[$key] ?? 0;
    }
    return $k + ['jf' => $jf, 'range' => $range, 'title' => $title, 'keys' => $keys, 'labels' => $labels, 'vis' => $vis, 'joins' => $joins];
}

function admin_traffic_html(array $t): void
{
    $rate = fn(int $j, int $v): string => $v > 0 ? round($j / $v * 100, 1) . '%' : '–';
    $diff = fn(int $now, int $prev): string => $prev > 0 ? (($now >= $prev ? '+' : '') . round(($now - $prev) / $prev * 100) . '% vs last month') : '';
    $jl = $t['jf'] === 'all' ? 'Joins' : LP_JOIN_FILTERS[$t['jf']];
    $jlow = $t['jf'] === 'all' ? 'Telegram joins' : LP_JOIN_FILTERS[$t['jf']];
    echo '<h2 class="sec" id="traffic">Visitors and joins by month</h2><div class="grid g4">'
        . kpi_card('Visitors in ' . $t['monthName'], number_format($t['visMonth']), $t['lastMonthName'] . ': ' . number_format($t['visLast']) . ($diff($t['visMonth'], $t['visLast']) ? ' · ' . $diff($t['visMonth'], $t['visLast']) : ''), 'eye', 'visit')
        . kpi_card($jl . ' in ' . $t['monthName'], number_format($t['joinMonth']), $t['lastMonthName'] . ': ' . number_format($t['joinLast']) . ($diff($t['joinMonth'], $t['joinLast']) ? ' · ' . $diff($t['joinMonth'], $t['joinLast']) : ''), 'users', 'join')
        . kpi_card('Join rate in ' . $t['monthName'], $rate($t['joinMonth'], $t['visMonth']), $t['lastMonthName'] . ': ' . $rate($t['joinLast'], $t['visLast']), 'scale', 'sent')
        . kpi_card('Last 30 days', number_format($t['vis30']) . ' visitors', number_format($t['join30']) . ' joins', 'send', 'click')
        . '</div>';
    $opts = '';
    foreach (['14' => 'Last 14 days', '30' => 'Last 30 days', 'month' => 'This month', '6m' => 'Last 6 months'] as $k => $l) {
        $opts .= '<option value="' . $k . '"' . ($k === $t['range'] ? ' selected' : '') . '>' . $l . '</option>';
    }
    $tv = array_sum($t['vis']);
    $tj = array_sum($t['joins']);
    echo '<div class="card"><div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:6px"><h2 style="margin:0">Traffic across all clients</h2>'
        . '<form method="get" action="/app/admin#traffic" style="display:flex;gap:10px;flex-wrap:wrap"><select name="range" aria-label="Range" style="width:auto" onchange="this.form.submit()">' . $opts . '</select>' . str_replace('<select ', '<select onchange="this.form.submit()" ', join_filter_select($t['jf'])) . '<noscript> <button class="btn ghost sm" type="submit">Apply</button></noscript></form></div>'
        . '<p class="muted" style="margin:0 0 14px">' . e($t['title']) . ': <b>' . number_format($tv) . '</b> visitors, <b>' . number_format($tj) . '</b> ' . e($t['jf'] === 'all' ? 'joins' : lcfirst($jlow)) . ' (' . $rate($tj, $tv) . ' of visitors).</p>'
        . legend_html([['Visitors', 'var(--c-visit)', false], [$jlow, 'var(--c-join)', false]])
        . svg_line_chart($t['labels'], [['values' => $t['vis'], 'color' => 'var(--c-visit)'], ['values' => $t['joins'], 'color' => 'var(--c-join)']], 'Visitors and ' . $jlow . ': ' . $t['title'], 900, 260) . '</div>';
    if ($t['range'] === '6m') {
        echo '<div class="card" style="padding-bottom:12px"><h2>Month by month</h2><div class="scroll"><table style="min-width:420px"><thead><tr><th>Month</th><th class="r">Visitors</th><th class="r">' . e($jlow) . '</th><th class="r">Rate</th></tr></thead><tbody>';
        for ($i = count($t['labels']) - 1; $i >= 0; $i--) {
            echo '<tr><td>' . e($t['labels'][$i]) . '</td><td class="r">' . number_format($t['vis'][$i]) . '</td><td class="r">' . number_format($t['joins'][$i]) . '</td><td class="r">' . $rate($t['joins'][$i], $t['vis'][$i]) . '</td></tr>';
        }
        echo '</tbody></table></div></div>';
    }
}

function page_admin(): void
{
    require_admin();
    $today = local_midnight_utc();
    $d7 = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
    $cnt = fn(string $sql, array $p = []) => (int)db_val($sql, $p);
    $accts = admin_clients_with_plan();
    $n = ['active' => 0, 'expiring' => 0, 'grace' => 0, 'paused' => 0, 'none' => 0, 'suspended' => 0];
    foreach ($accts as $a) {
        $n[$a['plan']['state']]++;
    }
    $pend = $cnt("SELECT COUNT(*) FROM signup_requests WHERE status='pending'");
    $openReports = $cnt("SELECT COUNT(*) FROM abuse_reports WHERE status IN ('open','awaiting')");
    $reportsToApprove = $cnt("SELECT COUNT(*) FROM abuse_reports WHERE status='open'");
    $failing = $cnt("SELECT COUNT(DISTINCT page_id) FROM health_checks WHERE status='bad'");
    $pagesLive = $cnt("SELECT COUNT(*) FROM pages WHERE status='live'");
    $pagesAll = $cnt('SELECT COUNT(*) FROM pages');
    $visToday = $cnt('SELECT COUNT(*) FROM visitors WHERE first_seen>=?', [$today]);
    $joinToday = $cnt('SELECT COUNT(*) FROM joins WHERE joined_at>=?', [$today]);
    $vis7 = $cnt('SELECT COUNT(*) FROM visitors WHERE first_seen>=?', [$d7]);
    $join7 = $cnt('SELECT COUNT(*) FROM joins WHERE joined_at>=?', [$d7]);
    $sent7 = $cnt("SELECT COUNT(*) FROM joins WHERE joined_at>=? AND sent_status='sent'", [$d7]);
    $mailFail = $cnt('SELECT COUNT(*) FROM mail_log WHERE ok=0 AND created_at>=?', [utc_plus(-7 * 86400)]);

    $tr = admin_traffic();

    layout_start('Admin', 'admin', admin_tabs('overview'));
    admin_show_cred();

    // 1. what needs you right now
    echo '<h2 class="sec">Needs your attention</h2><div class="card"><div class="attn">';
    $rows = 0;
    if ($pend) {
        $rows++;
        echo '<div class="row"><div class="t"><b>' . $pend . ' sign-up ' . ($pend === 1 ? 'request' : 'requests') . ' waiting</b><small>Check the payment on SuperProfile, then approve.</small></div><a class="btn sm" href="/app/admin/requests">Open requests</a></div>';
    }
    $due = array_filter($accts, fn($a) => in_array($a['plan']['state'], ['expiring', 'grace', 'paused'], true));
    usort($due, fn($x, $y) => $x['plan']['left'] <=> $y['plan']['left']);
    foreach ($due as $a) {
        $rows++;
        $i = $a['plan'];
        $sub = ['expiring' => 'Plan ends ' . ymd_label($i['end']) . ' · ' . plan_days_text($i), 'grace' => 'Plan ended ' . ymd_label($i['end']) . ' · pages go offline after ' . ymd_label($i['grace_end']),
            'paused' => 'Plan ended ' . ymd_label($i['end']) . ' · pages are offline'][$i['state']];
        echo '<div class="row"><div class="t"><b>' . e($a['name']) . ' ' . plan_state_chip($i) . '</b><small>' . e($sub) . ' · ' . e($a['users'][0]['email'] ?? '') . '</small></div>' . admin_extend_form((int)$a['id'], '/app/admin', 'Payment received: extend +30 days') . '</div>';
    }
    if ($openReports) {
        $rows++;
        echo '<div class="row"><div class="t"><b>' . $openReports . ' abuse ' . ($openReports === 1 ? 'report' : 'reports') . ' open</b><small>' . ($reportsToApprove ? $reportsToApprove . ' waiting for you to approve the details-request email.' : 'Waiting for the reporter to reply.') . '</small></div><a class="btn sm" href="/app/admin/reports">Review</a></div>';
    }
    if ($failing) {
        $rows++;
        echo '<div class="row"><div class="t"><b>' . $failing . ' ' . ($failing === 1 ? 'page is' : 'pages are') . ' failing setup checks</b><small>Usually a bot, channel or Pixel problem on the client side.</small></div><a class="btn ghost sm" href="/app/admin/pages">See pages</a></div>';
    }
    if ($mailFail) {
        $rows++;
        echo '<div class="row"><div class="t"><b>' . $mailFail . ' ' . ($mailFail === 1 ? 'email' : 'emails') . ' failed in the last 7 days</b><small>Check the mailbox settings and send a test email.</small></div><a class="btn ghost sm" href="/app/admin/emails">Open emails</a></div>';
    }
    if (!$rows) {
        echo '<div class="empty-ok">All clear. No payments due, no requests waiting and no failing pages.</div>';
    }
    echo '</div></div>';

    // 2. clients and money
    echo '<h2 class="sec">Clients and plans</h2><div class="grid g5">'
        . kpi_card('Clients', (string)count($accts), $n['none'] . ' without an end date', 'building', 'visit')
        . kpi_card('Active', (string)($n['active'] + $n['expiring'] + $n['grace']), $n['active'] . ' running well', 'check', 'join')
        . kpi_card('Ending in 5 days', (string)$n['expiring'], 'They get a reminder email', 'alert', 'click')
        . kpi_card('Past end date', (string)($n['grace'] + $n['paused']), $n['grace'] . ' in grace · ' . $n['paused'] . ' offline', 'x', 'bad')
        . kpi_card('Suspended', (string)$n['suspended'], 'Set by you', 'x', 'bad')
        . '</div>';

    // 3. usage
    echo '<h2 class="sec">Usage across all clients</h2><div class="grid g5">'
        . kpi_card('Live pages', (string)$pagesLive, $pagesAll . ' pages in total', 'pages', 'visit')
        . kpi_card('Visits today', number_format($visToday), number_format($vis7) . ' in 7 days', 'eye', 'visit')
        . kpi_card('Joins today', number_format($joinToday), number_format($join7) . ' in 7 days', 'users', 'join')
        . kpi_card('Sent to Meta (7 days)', $join7 ? round($sent7 / $join7 * 100, 1) . '%' : '–', ($join7 - $sent7) . ' not sent', 'send', 'sent')
        . kpi_card('Pages failing checks', (string)$failing, 'See All pages', 'alert', 'click')
        . '</div>';
    admin_traffic_html($tr);
    layout_end();
}

function page_admin_clients(): void
{
    require_admin();
    $d7 = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
    $st = admin_account_stats($d7);
    $accts = admin_clients_with_plan();
    $groups = [
        'due' => ['Needs renewal', 'Ending within 5 days, in grace, or offline. Extend after you have checked the payment.', []],
        'active' => ['Active', 'Plans that are running.', []],
        'none' => ['No end date', 'Accounts without a plan end date. They are never limited. Set a date to start billing.', []],
        'suspended' => ['Suspended', 'Pages are offline until you resume.', []],
    ];
    foreach ($accts as $a) {
        $s = $a['plan']['state'];
        $groups[in_array($s, ['expiring', 'grace', 'paused'], true) ? 'due' : ($s === 'active' ? 'active' : $s)][2][] = $a;
    }
    usort($groups['due'][2], fn($x, $y) => $x['plan']['left'] <=> $y['plan']['left']);
    usort($groups['active'][2], fn($x, $y) => $x['plan']['left'] <=> $y['plan']['left']);

    layout_start('Clients & billing', 'admin', admin_tabs('clients'));
    admin_show_cred();
    echo '<div class="card" style="margin-bottom:16px"><b>How billing works.</b> <span class="muted">Each payment gives 30 days. 5 days before the end date the client sees a banner and gets an email. After the end date the pages stay online for '
        . LP_GRACE_DAYS . ' more days, then go offline until you extend. Extending counts from today, or from the current end date if the plan is still running.</span></div>';
    echo '<div class="card" style="padding-bottom:12px"><div class="scroll"><table style="min-width:900px"><thead><tr><th>Client</th><th>Plan</th><th>Ends</th><th>Last 7 days</th><th>Manage</th></tr></thead><tbody>';
    if (!$accts) {
        echo '<tr><td colspan="5" class="muted">No clients yet. Add the first one below.</td></tr>';
    }
    foreach ($groups as [$title, $hint, $list]) {
        if (!$list) {
            continue;
        }
        echo '<tr class="grp"><td colspan="5">' . e($title) . ' (' . count($list) . ')<span>' . e($hint) . '</span></td></tr>';
        foreach ($list as $a) {
            $id = (int)$a['id'];
            $i = $a['plan'];
            $j = (int)($st['jn'][$id] ?? 0);
            $sent = (int)($st['sn'][$id] ?? 0);
            $b = (int)($st['bad'][$id] ?? 0);
            $la = max((string)($st['last'][$id] ?? ''), (string)($st['lastV'][$id] ?? ''));
            $renewed = $i['renewed'] !== '' ? ymd_label($i['renewed']) : ($a['created_at'] ? to_local($a['created_at'], 'j M') : '–');
            $resets = '';
            foreach ($a['users'] as $x) {
                $resets .= '<form method="post" action="/app/admin/reset">' . csrf_field() . '<input type="hidden" name="user_id" value="' . $x['id'] . '"><button class="btn ghost sm" type="submit">Reset password</button></form>';
            }
            echo '<tr><td>' . admin_client_emails($a) . ($a['plan_note'] ? '<div class="muted" style="font-size:12px;margin-top:4px">' . e($a['plan_note']) . '</div>' : '') . '</td>'
                . '<td>' . plan_state_chip($i) . '</td>'
                . '<td style="white-space:nowrap">' . ($i['end'] !== '' ? '<b>' . e(ymd_label($i['end'])) . '</b> <span class="muted" style="font-size:12px">' . e(plan_days_text($i)) . '</span>' : '–') . '<div class="muted" style="font-size:12px;margin-top:2px">renewed ' . e($renewed) . '</div></td>'
                . '<td style="font-size:13px;white-space:nowrap">' . (int)($st['pgLive'][$id] ?? 0) . ' / ' . (int)($st['pgAll'][$id] ?? 0) . ' pages live · ' . number_format((int)($st['vis'][$id] ?? 0)) . ' visits · ' . number_format($j) . ' joins<br><span class="muted">'
                . ($j ? round($sent / $j * 100) . '% sent to Meta' : 'no joins yet') . ' · ' . ($la !== '' ? 'active ' . e(ago($la)) : 'no activity') . '</span><div style="margin-top:6px">' . ($b ? chip('bad', $b . ' failing checks') : chip('ok', 'Checks OK')) . '</div></td>'
                . '<td><div class="acts-cell">'
                . '<div class="line">' . admin_extend_form($id, '/app/admin/clients', 'Extend +30 days')
                . '<form method="post" action="/app/admin/account">' . csrf_field() . '<input type="hidden" name="account_id" value="' . $id . '"><input type="hidden" name="back" value="/app/admin/clients">'
                . ($a['status'] === 'suspended'
                    ? '<button class="btn ghost sm" name="do" value="resume" type="submit">Resume</button>'
                    : '<button class="btn danger sm" name="do" value="suspend" type="submit">Suspend</button>') . '</form></div>'
                . '<form method="post" action="/app/admin/account">' . csrf_field() . '<input type="hidden" name="account_id" value="' . $id . '"><input type="hidden" name="back" value="/app/admin/clients">'
                . '<input type="date" name="paid_until" value="' . e($i['end']) . '" aria-label="Plan end date" style="width:150px;min-height:36px;padding:0 8px"><button class="btn ghost sm" name="do" value="set" type="submit">Set date</button></form>'
                . '<form method="post" action="/app/admin/account">' . csrf_field() . '<input type="hidden" name="account_id" value="' . $id . '"><input type="hidden" name="back" value="/app/admin/clients">'
                . '<span class="muted" style="font-size:12px;align-self:center">Max pages</span> <input type="number" name="page_limit" min="1" max="500" value="' . (int)($a['page_limit'] ?? 5) . '" aria-label="Page limit" style="width:80px;min-height:36px;padding:0 8px"><button class="btn ghost sm" name="do" value="limit" type="submit">Set page limit</button></form>'
                . '<div class="line">' . $resets . '</div></div></td></tr>';
        }
    }
    echo '</tbody></table></div></div><div class="card" style="max-width:520px"><h2>Add a client</h2><form method="post" action="/app/admin/create">' . csrf_field()
        . '<div class="field"><label for="an">Business name</label><input id="an" name="account" type="text" required></div>'
        . '<div class="field"><label for="un">Their name</label><input id="un" name="name" type="text"></div>'
        . '<div class="field"><label for="ue">Login email</label><input id="ue" name="email" type="email" required></div>'
        . '<div class="field"><label for="up">Plan ends on (optional)</label><input id="up" name="paid_until" type="date"><div class="help">Leave empty for no end date. For a paid month, pick the date 30 days from today.</div></div>'
        . '<button class="btn" type="submit">Create login and email it</button><p class="help" style="margin-top:12px">The login details are emailed to the client. The client accepts the Terms on their first login.</p></form></div>';
    layout_end();
}

function page_admin_emails(): void
{
    require_admin();
    $rows = db_all('SELECT * FROM mail_log ORDER BY id DESC LIMIT 100');
    layout_start('Emails', 'admin', admin_tabs('emails'));
    $host = lp_setting('smtp_host');
    echo '<div class="card"><h2 style="margin-top:0">Email settings</h2><p class="muted" style="margin:0 0 14px">JoinPath sends login details, renewals and plan reminders to clients from this mailbox. '
        . ($host !== '' ? chip('ok', 'Mailbox connected') : chip('warn', 'Not set up: mail may land in spam or not send')) . '</p>'
        . '<form method="post" action="/app/admin/mail">' . csrf_field() . '<div class="row2">'
        . '<label>Mail server<input name="smtp_host" value="' . e($host) . '" placeholder="smtp.gmail.com"></label>'
        . '<label>Port<input name="smtp_port" value="' . e(lp_setting('smtp_port') ?: '465') . '" inputmode="numeric"></label>'
        . '<label>Mailbox email<input name="smtp_user" value="' . e(lp_setting('smtp_user')) . '" placeholder="you@example.com"></label>'
        . '<label>Mailbox password<input name="smtp_pass" type="password" autocomplete="new-password" placeholder="' . (lp_setting('smtp_pass') !== '' ? 'Saved. Leave empty to keep it' : '') . '"></label>'
        . '</div><div style="display:flex;gap:8px;margin-top:14px;flex-wrap:wrap"><button class="btn" type="submit" name="do" value="save">Save</button>'
        . '<button class="btn ghost" type="submit" name="do" value="test">Save and send a test email to me</button></div></form></div>';
    echo '<div class="card" style="padding-bottom:12px"><h2 style="margin-top:0">Email log</h2><p class="muted" style="margin:0 0 12px">Sent means the mail server accepted the email. It does not prove the inbox received it. For that, use Track Delivery in cPanel.</p><div class="scroll"><table style="min-width:720px"><thead><tr><th>When</th><th>To</th><th>Subject</th><th>Result</th></tr></thead><tbody>';
    if (!$rows) {
        echo '<tr><td colspan="4" class="muted">No emails yet.</td></tr>';
    }
    foreach ($rows as $r) {
        echo '<tr><td style="white-space:nowrap">' . e(to_local($r['created_at'], 'd M, H:i')) . '</td><td class="mono" style="font-size:13px">' . e($r['to_email']) . '</td><td>' . e($r['subject']) . '</td><td>'
            . ((int)$r['ok'] ? chip('ok', 'Sent') : chip('bad', 'Failed') . '<div class="muted" style="font-size:12px;margin-top:4px;max-width:320px">' . e($r['error']) . '</div>') . '</td></tr>';
    }
    echo '</tbody></table></div></div>';
    layout_end();
}

/** Sort choices for Admin > All pages: key => [label]. */
const LP_PAGE_SORTS = [
    'flag' => 'Needs check first',
    'new' => 'Newest first',
    'old' => 'Oldest first',
    'v7' => 'Most visits, last 7 days',
    'vall' => 'Most visits, all time',
    'j7' => 'Most joins, last 7 days',
    'jall' => 'Most joins, all time',
    'name' => 'Page name A to Z',
    'client' => 'Client A to Z',
];

function page_admin_pages(): void
{
    require_admin();
    $d7 = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
    $q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 80));
    $sort = (string)($_GET['sort'] ?? 'flag');
    if (!isset(LP_PAGE_SORTS[$sort])) {
        $sort = 'flag';
    }
    $status = (string)($_GET['status'] ?? '');
    if (!in_array($status, ['live', 'draft', 'paused'], true)) {
        $status = '';
    }

    $where = [];
    $args = [];
    if ($status !== '') {
        $where[] = 'p.status=?';
        $args[] = $status;
    }
    if ($q !== '') {
        $like = '%' . str_replace(['|', '%', '_'], ['||', '|%', '|_'], $q) . '%';
        $where[] = "(p.name LIKE ? ESCAPE '|' OR p.slug LIKE ? ESCAPE '|' OR p.chat_title LIKE ? ESCAPE '|' OR a.name LIKE ? ESCAPE '|' OR EXISTS (SELECT 1 FROM users u WHERE u.account_id=p.account_id AND (u.email LIKE ? ESCAPE '|' OR u.name LIKE ? ESCAPE '|')))";
        array_push($args, $like, $like, $like, $like, $like, $like);
    }
    $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $total = (int)db_val('SELECT COUNT(*) FROM pages');
    $rows = db_all('SELECT p.*, a.name AS account_name, a.status AS account_status FROM pages p JOIN accounts a ON a.id=p.account_id' . $sqlWhere . ' LIMIT 2000', $args);

    $v7 = $vAll = $j7 = $jAll = $emails = [];
    foreach (db_all('SELECT page_id a, COUNT(*) n FROM visitors GROUP BY page_id') as $r) {
        $vAll[(int)$r['a']] = (int)$r['n'];
    }
    foreach (db_all('SELECT page_id a, COUNT(*) n FROM visitors WHERE first_seen>=? GROUP BY page_id', [$d7]) as $r) {
        $v7[(int)$r['a']] = (int)$r['n'];
    }
    foreach (db_all('SELECT page_id a, COUNT(*) n FROM joins GROUP BY page_id') as $r) {
        $jAll[(int)$r['a']] = (int)$r['n'];
    }
    foreach (db_all('SELECT page_id a, COUNT(*) n FROM joins WHERE joined_at>=? GROUP BY page_id', [$d7]) as $r) {
        $j7[(int)$r['a']] = (int)$r['n'];
    }
    foreach (db_all('SELECT account_id a, email FROM users ORDER BY id') as $r) {
        $emails[(int)$r['a']][] = $r['email'];
    }

    $cmp = [
        'flag' => fn($x, $y) => [($y['flag_note'] !== '') <=> ($x['flag_note'] !== ''), $y['id'] <=> $x['id']],
        'new' => fn($x, $y) => [strcmp((string)$y['created_at'], (string)$x['created_at']), $y['id'] <=> $x['id']],
        'old' => fn($x, $y) => [strcmp((string)$x['created_at'], (string)$y['created_at']), $x['id'] <=> $y['id']],
        'v7' => fn($x, $y) => [($v7[(int)$y['id']] ?? 0) <=> ($v7[(int)$x['id']] ?? 0), $y['id'] <=> $x['id']],
        'vall' => fn($x, $y) => [($vAll[(int)$y['id']] ?? 0) <=> ($vAll[(int)$x['id']] ?? 0), $y['id'] <=> $x['id']],
        'j7' => fn($x, $y) => [($j7[(int)$y['id']] ?? 0) <=> ($j7[(int)$x['id']] ?? 0), $y['id'] <=> $x['id']],
        'jall' => fn($x, $y) => [($jAll[(int)$y['id']] ?? 0) <=> ($jAll[(int)$x['id']] ?? 0), $y['id'] <=> $x['id']],
        'name' => fn($x, $y) => [strcasecmp((string)$x['name'], (string)$y['name']), $x['id'] <=> $y['id']],
        'client' => fn($x, $y) => [strcasecmp((string)$x['account_name'], (string)$y['account_name']), $y['id'] <=> $x['id']],
    ][$sort];
    usort($rows, function ($x, $y) use ($cmp) {
        $r = $cmp($x, $y);
        return $r[0] !== 0 ? $r[0] : $r[1];
    });
    $found = count($rows);
    $rows = array_slice($rows, 0, 500);

    $back = http_build_query(array_filter(['q' => $q, 'sort' => $sort === 'flag' ? '' : $sort, 'status' => $status], fn($v) => $v !== ''));
    layout_start('All pages', 'admin', admin_tabs('pages'));
    $so = '';
    foreach (LP_PAGE_SORTS as $k => $label) {
        $so .= '<option value="' . e($k) . '"' . ($k === $sort ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    $sto = '';
    foreach (['' => 'All statuses', 'live' => 'Live', 'draft' => 'Draft', 'paused' => 'Paused'] as $k => $label) {
        $sto .= '<option value="' . e($k) . '"' . ($k === $status ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    echo '<form method="get" action="/app/admin/pages" class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px">'
        . '<input type="search" name="q" value="' . e($q) . '" placeholder="Search client name, email, page or channel" aria-label="Search pages" style="flex:1 1 260px;min-width:200px">'
        . '<select name="sort" aria-label="Sort by" style="width:auto" onchange="this.form.submit()">' . $so . '</select>'
        . '<select name="status" aria-label="Status" style="width:auto" onchange="this.form.submit()">' . $sto . '</select>'
        . '<button class="btn" type="submit">Search</button>'
        . ($q !== '' || $status !== '' || $sort !== 'flag' ? '<a class="btn ghost" href="/app/admin/pages">Clear</a>' : '')
        . '</form>';
    echo '<p class="muted" style="margin:0 0 10px">' . ($found === $total ? number_format($total) . ' pages' : number_format($found) . ' of ' . number_format($total) . ' pages match') . ($found > 500 ? ', showing the first 500' : '') . '.</p>';
    echo '<div class="card" style="padding-bottom:12px"><div class="scroll"><table style="min-width:1080px"><thead><tr><th>Page</th><th>Client</th><th>Created</th><th>Status</th><th>Word check</th><th class="r">Visits 7d</th><th class="r">Visits all</th><th class="r">Joins 7d</th><th class="r">Joins all</th><th></th></tr></thead><tbody>';
    if (!$rows) {
        echo '<tr><td colspan="10" class="muted">' . ($total ? 'No pages match. Try a different search.' : 'No pages yet.') . '</td></tr>';
    }
    foreach ($rows as $p) {
        $url = 'https://' . $p['slug'] . '.' . cfg('pages_domain', 'joinpath.in');
        $st = ['live' => ['ok', 'Live'], 'draft' => ['mute', 'Draft'], 'paused' => ['warn', 'Paused']][$p['status']] ?? ['mute', $p['status']];
        $id = (int)$p['id'];
        $em = $emails[(int)$p['account_id']] ?? [];
        $who = $em ? $em[0] : $p['account_name'];
        echo '<tr><td style="font-weight:600">' . e($p['name']) . '<div><a class="mono" href="' . e($url) . '" target="_blank" rel="noopener">' . e($p['slug']) . '</a></div>'
            . ($p['chat_title'] !== '' ? '<div class="muted" style="font-size:12px;font-weight:400">' . e($p['chat_title']) . '</div>' : '') . '</td>'
            . '<td><a href="/app/admin/pages?q=' . e(rawurlencode($who)) . '" title="Show all pages of this client" style="font-weight:600">' . e($p['account_name']) . '</a>'
            . ($p['account_status'] === 'suspended' ? ' ' . chip('bad', 'Suspended') : '')
            . ($em ? '<div class="muted" style="font-size:12px">' . e(implode(', ', array_slice($em, 0, 2))) . '</div>' : '') . '</td>'
            . '<td style="white-space:nowrap">' . e(to_local((string)$p['created_at'], 'd M Y')) . '</td><td>' . chip($st[0], $st[1]) . '</td>'
            . '<td>' . ($p['flag_note'] !== '' ? chip('warn', 'Check') . '<div class="muted" style="font-size:12px;margin-top:4px;max-width:240px">' . e($p['flag_note']) . '</div>' : chip('ok', 'Clean')) . '</td>'
            . '<td class="r">' . number_format($v7[$id] ?? 0) . '</td><td class="r">' . number_format($vAll[$id] ?? 0) . '</td><td class="r">' . number_format($j7[$id] ?? 0) . '</td><td class="r">' . number_format($jAll[$id] ?? 0) . '</td><td class="r">'
            . '<form method="post" action="/app/admin/page" style="display:flex;gap:6px;justify-content:flex-end">' . csrf_field() . '<input type="hidden" name="page_id" value="' . $id . '"><input type="hidden" name="back" value="' . e($back) . '">'
            . ($p['status'] === 'live' ? '<button class="btn danger sm" name="do" value="pause" type="submit">Pause</button>' : '<button class="btn ghost sm" name="do" value="live" type="submit">Make live</button>')
            . '</form></td></tr>';
    }
    echo '</tbody></table></div></div><p class="muted">"Check" means the page text has words that often break Meta or SEBI rules. It is only a hint. Open the page and judge for yourself. Click a client name to see only that client\'s pages.</p>';
    layout_end();
}

/** Ready-to-send email that asks a reporter for the details we need. Nothing is sent until the admin approves it. */
function report_info_mail_draft(array $r): array
{
    $id = (int)$r['id'];
    $domain = (string)cfg('pages_domain', 'joinpath.in');
    $slug = (string)$r['slug'];
    $isSlug = (bool)preg_match('/^[a-z0-9][a-z0-9-]{1,38}$/', $slug);
    $pageTxt = $isSlug ? $slug . '.' . $domain : $slug;
    $reason = LP_REPORT_REASONS[$r['reason']] ?? (string)$r['reason'];
    $subject = 'Your JoinPath abuse report #' . $id . ': we need a few more details';
    $body = "Hello,\n\n"
        . "Thank you for reporting a page hosted on JoinPath (report #" . $id . "). We take every report seriously and want to look into it properly.\n\n"
        . "What we have so far:\nPage: " . ($pageTxt !== '' ? $pageTxt : 'not given') . "\nReason you chose: " . $reason . "\n\n"
        . "To investigate, please reply to this email with the following:\n\n"
        . "1. The full address of the page you are reporting (for example, name." . $domain . ")\n"
        . "2. What exactly the problem is, and which part of the page shows it\n"
        . "3. Screenshots or any other proof you have, such as payment receipts or chat messages\n"
        . "4. If the page is using your name, logo or content: how you are connected to the original brand\n"
        . "5. The date and time you first saw the page\n\n"
        . "Please note that reports are checked against the details you provide, and false or misleading reports may be ignored. Once we have this information, we will review the page and act on it as soon as possible.\n\n"
        . "Thank you for your help.\n\n"
        . "Regards,\nJoinPath Support\n" . support_email() . "\nTelegram: @" . support_telegram();
    return [$subject, $body];
}

function page_admin_reports(): void
{
    require_admin();
    $rows = db_all("SELECT r.*, p.status AS page_status, p.name AS page_name FROM abuse_reports r LEFT JOIN pages p ON p.id=r.page_id ORDER BY (r.status='open') DESC, (r.status='awaiting') DESC, r.id DESC LIMIT 200");
    layout_start('Abuse reports', 'admin', admin_tabs('reports'));
    echo '<p class="muted" style="margin:0 0 12px;max-width:720px">Every report gets a ready-to-send email asking the reporter for details. It stays <b>Pending</b> until you press <b>Approve &amp; send</b>. Nothing is emailed to the reporter before that.</p>';
    echo '<div class="card" style="padding-bottom:12px"><div class="scroll"><table style="min-width:900px"><thead><tr><th>When</th><th>Page</th><th>Reason</th><th>Details</th><th>Status</th><th></th></tr></thead><tbody>';
    if (!$rows) {
        echo '<tr><td colspan="6" class="muted">No reports. They appear here when someone uses the Report abuse link.</td></tr>';
    }
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $st = ['open' => ['warn', 'Pending'], 'awaiting' => ['info', 'Details requested'], 'actioned' => ['ok', 'Action taken'], 'dismissed' => ['mute', 'Dismissed']][$r['status']] ?? ['mute', $r['status']];
        $unresolved = in_array($r['status'], ['open', 'awaiting'], true);
        $pageCell = $r['page_id']
            ? '<a class="mono" href="' . e('https://' . $r['slug'] . '.' . cfg('pages_domain', 'joinpath.in')) . '" target="_blank" rel="noopener">' . e($r['slug']) . '</a><div class="muted" style="font-size:12px">' . e((string)$r['page_status']) . '</div>'
            : '<span class="mono">' . e($r['slug']) . '</span><div class="muted" style="font-size:12px">not found</div>';
        $detail = '<div style="font-size:14px">' . nl2br(e(clip((string)$r['details'], 600))) . '</div>' . ($r['reporter_email'] ? '<div class="muted" style="font-size:12px;margin-top:4px">From ' . e($r['reporter_email']) . '</div>' : '');
        if ($r['status'] === 'open' && filter_var($r['reporter_email'], FILTER_VALIDATE_EMAIL)) {
            [$subj, $body] = report_info_mail_draft($r);
            $detail .= '<details style="margin-top:10px"><summary style="cursor:pointer;font-weight:600;font-size:13.5px">Review the details-request email (ready)</summary>'
                . '<form method="post" action="/app/admin/report-mail" style="margin-top:10px">' . csrf_field() . '<input type="hidden" name="report_id" value="' . $id . '">'
                . '<div class="field"><label>To</label><input type="email" value="' . e($r['reporter_email']) . '" readonly></div>'
                . '<div class="field"><label for="rs' . $id . '">Subject</label><input type="text" id="rs' . $id . '" name="subject" maxlength="190" value="' . e($subj) . '"></div>'
                . '<div class="field"><label for="rb' . $id . '">Message (you can edit it before sending)</label><textarea id="rb' . $id . '" name="body" style="min-height:260px">' . e($body) . '</textarea></div>'
                . '<button class="btn sm" type="submit">Approve &amp; send</button> <span class="muted" style="font-size:12px">Replies go to ' . e(support_email()) . '</span></form></details>';
        } elseif ($r['status'] === 'awaiting') {
            $detail .= '<div class="muted" style="font-size:12px;margin-top:6px">Details email sent ' . e($r['info_sent_at'] ? to_local($r['info_sent_at'], 'd M, H:i') : '') . '. Waiting for the reporter to reply to ' . e(support_email()) . '.</div>';
        }
        echo '<tr><td style="white-space:nowrap">' . e(to_local($r['created_at'], 'd M, H:i')) . '</td><td>' . $pageCell . '</td><td>' . e(LP_REPORT_REASONS[$r['reason']] ?? $r['reason']) . '</td>'
            . '<td style="max-width:420px">' . $detail . '</td>'
            . '<td>' . chip($st[0], $st[1]) . '</td><td>';
        if ($unresolved) {
            echo '<form method="post" action="/app/admin/report" style="display:flex;gap:6px;flex-wrap:wrap">' . csrf_field() . '<input type="hidden" name="report_id" value="' . $id . '">'
                . ($r['page_id'] ? '<button class="btn danger sm" name="do" value="pause" type="submit">Pause page</button>' : '')
                . '<button class="btn ghost sm" name="do" value="done" type="submit">Mark done</button><button class="btn ghost sm" name="do" value="dismiss" type="submit">Dismiss</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div></div>';
    layout_end();
}

/** Admin approves the details-request email for one report; only then is it sent. */
function do_admin_report_mail(): void
{
    require_admin();
    csrf_check();
    $id = (int)($_POST['report_id'] ?? 0);
    $r = db_one('SELECT * FROM abuse_reports WHERE id=?', [$id]);
    if (!$r || $r['status'] !== 'open') {
        flash('bad', 'This report is not waiting for a details email.');
        redirect('/app/admin/reports');
    }
    $to = (string)$r['reporter_email'];
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        flash('bad', 'The reporter did not give a valid email address.');
        redirect('/app/admin/reports');
    }
    [$dSubject, $dBody] = report_info_mail_draft($r);
    $subject = trim(str_replace(["\r", "\n"], ' ', (string)($_POST['subject'] ?? '')));
    $body = trim(str_replace("\r\n", "\n", (string)($_POST['body'] ?? '')));
    $subject = $subject !== '' ? clip($subject, 190) : $dSubject;
    $body = $body !== '' ? clip($body, 6000) : $dBody;
    if (!lp_mail($to, $subject, $body, support_email())) {
        flash('bad', 'The email could not be sent, so the report is still Pending. ' . lp_mail_error());
        redirect('/app/admin/reports');
    }
    db_update('abuse_reports', $id, ['status' => 'awaiting', 'info_sent_at' => now_utc(), 'admin_note' => 'Details requested from reporter']);
    flash('ok', 'Email sent to ' . $to . '. The report now shows "Details requested".');
    redirect('/app/admin/reports');
}

function do_admin_report(): void
{
    require_admin();
    csrf_check();
    $id = (int)($_POST['report_id'] ?? 0);
    $r = db_one('SELECT * FROM abuse_reports WHERE id=?', [$id]);
    if ($r && in_array($r['status'], ['open', 'awaiting'], true)) {
        $do = (string)($_POST['do'] ?? '');
        if ($do === 'pause' && $r['page_id']) {
            db_update('pages', (int)$r['page_id'], ['status' => 'paused']);
            db_update('abuse_reports', $id, ['status' => 'actioned', 'resolved_at' => now_utc(), 'admin_note' => 'Page paused']);
            flash('ok', 'Page paused and report closed.');
        } elseif ($do === 'done') {
            db_update('abuse_reports', $id, ['status' => 'actioned', 'resolved_at' => now_utc()]);
            flash('ok', 'Marked as done.');
        } elseif ($do === 'dismiss') {
            db_update('abuse_reports', $id, ['status' => 'dismissed', 'resolved_at' => now_utc()]);
            flash('ok', 'Report dismissed.');
        }
    }
    redirect('/app/admin/reports');
}

function do_admin_mail(): void
{
    require_admin();
    csrf_check();
    $host = trim((string)($_POST['smtp_host'] ?? ''));
    lp_setting_set('smtp_host', clip($host, 120));
    lp_setting_set('smtp_port', (string)max(1, min(65535, (int)($_POST['smtp_port'] ?? 465))));
    lp_setting_set('smtp_user', clip(trim((string)($_POST['smtp_user'] ?? '')), 120));
    $pw = (string)($_POST['smtp_pass'] ?? '');
    if ($pw !== '') {
        lp_setting_set('smtp_pass', enc($pw));
    }
    if (($_POST['do'] ?? '') === 'test') {
        $me = (current_user()["email"] ?? support_email());
        $ok = lp_mail((string)$me, 'JoinPath test email', "This is a test email from JoinPath.\nIf you can read this, client emails will work.", support_email());
        flash($ok ? 'ok' : 'bad', $ok ? 'Test email sent to ' . $me . '. Check the inbox and the Spam folder.' : 'Test email failed: ' . lp_mail_error());
    } else {
        flash('ok', 'Email settings saved.');
    }
    redirect('/app/admin/emails');
}

function valid_ymd(string $s): bool
{
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s . ' 12:00:00 UTC') !== false;
}

function do_admin_create(): void
{
    require_admin();
    csrf_check();
    $acct = clip(trim((string)($_POST['account'] ?? '')), 150);
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    if ($acct === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('bad', 'Enter a business name and a valid email.');
        redirect('/app/admin/clients');
    }
    if (db_one('SELECT id FROM users WHERE email=?', [$email])) {
        flash('bad', 'That email already has a login.');
        redirect('/app/admin/clients');
    }
    $pw = temp_password();
    $paid = trim((string)($_POST['paid_until'] ?? ''));
    $aid = db_insert('accounts', ['name' => $acct, 'status' => 'active', 'paid_until' => valid_ymd($paid) ? $paid : null, 'renewed_at' => valid_ymd($paid) ? local_today() : null, 'created_at' => now_utc()]);
    $uname = clip(trim((string)($_POST['name'] ?? '')), 110);
    db_insert('users', ['account_id' => $aid, 'email' => $email, 'name' => $uname,
        'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'is_admin' => 0, 'lang' => 'en', 'created_at' => now_utc()]);
    $sent = plan_mail_welcome($uname, $email, $pw, valid_ymd($paid) ? $paid : '');
    $_SESSION['new_cred'] = ['email' => $email, 'password' => $pw, 'mailed' => $sent ? 1 : 0];
    redirect('/app/admin/clients');
}

function do_admin_reset(): void
{
    require_admin();
    csrf_check();
    $uid = (int)($_POST['user_id'] ?? 0);
    $x = db_one('SELECT * FROM users WHERE id=?', [$uid]);
    if (!$x) {
        redirect('/app/admin/clients');
    }
    $pw = temp_password();
    db_update('users', $uid, ['password_hash' => password_hash($pw, PASSWORD_DEFAULT)]);
    remember_forget_user($uid);
    $_SESSION['new_cred'] = ['email' => $x['email'], 'password' => $pw];
    redirect('/app/admin/clients');
}

function do_admin_account(): void
{
    $me = require_admin();
    csrf_check();
    $id = (int)($_POST['account_id'] ?? 0);
    $a = db_one('SELECT * FROM accounts WHERE id=?', [$id]);
    if (!$a || db_one('SELECT id FROM users WHERE account_id=? AND (is_admin=1 OR is_manager=1)', [$id])) {
        flash('bad', 'Account not found.');
        redirect(admin_back());
    }
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'set') {
        $d = trim((string)($_POST['paid_until'] ?? ''));
        db_update('accounts', $id, ['paid_until' => valid_ymd($d) ? $d : null, 'reminded_for' => null]);
        flash('ok', 'Paid-until date saved.');
    } elseif ($do === 'limit') {
        $n = max(1, min(500, (int)($_POST['page_limit'] ?? LP_DEFAULT_PAGE_LIMIT)));
        db_update('accounts', $id, ['page_limit' => $n]);
        flash('ok', $a['name'] . ' can now have ' . $n . ' pages.');
    } elseif ($do === 'extend') {
        $new = plan_extend($id);
        $sent = 0;
        foreach (db_all('SELECT name,email FROM users WHERE account_id=? AND is_admin=0', [$id]) as $x) {
            $sent += plan_mail_renewed((string)$x['name'], (string)$x['email'], $new) ? 1 : 0;
        }
        flash('ok', $a['name'] . ' is extended to ' . ymd_label($new) . '. ' . ($sent ? 'The client was emailed.' : 'The email could not be sent, please tell the client yourself.'));
    } elseif ($do === 'suspend') {
        db_update('accounts', $id, ['status' => 'suspended']);
        flash('ok', $a['name'] . ' is suspended. Their pages stop loading.');
    } elseif ($do === 'resume') {
        db_update('accounts', $id, ['status' => 'active']);
        flash('ok', $a['name'] . ' is active again.');
    }
    redirect(admin_back());
}

function do_admin_page(): void
{
    require_admin();
    csrf_check();
    $id = (int)($_POST['page_id'] ?? 0);
    $p = db_one('SELECT * FROM pages WHERE id=?', [$id]);
    if ($p) {
        $do = (string)($_POST['do'] ?? '');
        if ($do === 'pause') {
            db_update('pages', $id, ['status' => 'paused']);
            flash('ok', 'Page paused. It stops loading right away.');
        } elseif ($do === 'live') {
            db_update('pages', $id, ['status' => 'live']);
            flash('ok', 'Page is live again.');
        }
    }
    $back = (string)($_POST['back'] ?? '');
    redirect('/app/admin/pages' . (preg_match('/^[A-Za-z0-9%&=+._~-]{1,200}$/', $back) ? '?' . $back : ''));
}

/* ---------- sign-up requests (after payment on SuperProfile) ---------- */
function page_admin_requests(): void
{
    require_admin();
    $rows = db_all('SELECT * FROM signup_requests ORDER BY (status=\'pending\') DESC, id DESC LIMIT 100');
    layout_start('Sign-up requests', 'admin', admin_tabs('requests'));
    echo '<div class="card" style="padding-bottom:12px"><p class="muted" style="margin:0 0 12px">Clients land here after paying on SuperProfile. <strong>Check the payment first</strong> (match the phone or email below with the order), then approve.</p><div class="scroll"><table style="min-width:860px"><thead><tr><th>When</th><th>Who</th><th>Login email</th><th>Payment reference</th><th>Status</th><th></th></tr></thead><tbody>';
    if (!$rows) {
        echo '<tr><td colspan="6" class="muted">No requests yet. They appear after someone pays and fills the welcome form.</td></tr>';
    }
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $existing = db_one('SELECT u.id, u.account_id, a.name AS account_name, a.paid_until FROM users u JOIN accounts a ON a.id=u.account_id WHERE u.email=? AND u.is_manager=0', [$r['email']]);
        $st = ['pending' => ['warn', 'Pending'], 'created' => ['ok', 'Done'], 'dismissed' => ['mute', 'Dismissed']][$r['status']] ?? ['mute', $r['status']];
        echo '<tr><td style="white-space:nowrap">' . e(to_local($r['created_at'], 'd M, H:i')) . '</td><td>' . e($r['name']) . '<div class="muted" style="font-size:12px">' . e($r['business']) . '</div></td>'
            . '<td class="mono" style="font-size:13px">' . e($r['email']) . ($existing && $r['status'] === 'pending' ? '<div>' . chip('ok', 'Existing client: renewal') . '</div>' : '') . '</td>'
            . '<td style="max-width:240px;word-break:break-word">' . e($r['pay_ref']) . '</td><td>' . chip($st[0], $st[1]) . (!empty($r['handled_by']) ? '<div class="muted" style="font-size:12px">by ' . e($r['handled_by']) . '</div>' : '') . '</td><td>';
        if ($r['status'] === 'pending') {
            echo '<form method="post" action="/app/admin/request" style="display:flex;gap:6px;flex-wrap:wrap">' . csrf_field() . '<input type="hidden" name="request_id" value="' . $id . '">'
                . '<button class="btn sm" name="do" value="approve" type="submit">' . ($existing ? 'Extend +30 days' : 'Create client +30 days') . '</button>'
                . '<button class="btn ghost sm" name="do" value="dismiss" type="submit">Dismiss</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div></div>';
    layout_end();
}

/**
 * Approve or dismiss one pending sign-up request. Shared by the admin and the manager screens.
 * Returns 'dismissed', 'renewed', 'created' (new client, login details are in the session) or 'bad'.
 */
function request_apply(array $r, string $do, string $by): string
{
    $done = ['handled_at' => now_utc(), 'handled_by' => clip($by, 110)];
    if ($do === 'dismiss') {
        db_update('signup_requests', (int)$r['id'], ['status' => 'dismissed'] + $done);
        flash('ok', 'Request dismissed.');
        return 'dismissed';
    }
    if ($do !== 'approve') {
        return 'bad';
    }
    $existing = db_one('SELECT u.account_id, a.paid_until FROM users u JOIN accounts a ON a.id=u.account_id WHERE u.email=? AND u.is_admin=0 AND u.is_manager=0', [$r['email']]);
    if ($existing) {
        $aid = (int)$existing['account_id'];
        $new = plan_extend($aid);
        $sent = plan_mail_renewed((string)$r['name'], (string)$r['email'], $new);
        flash('ok', 'Renewed until ' . ymd_label($new) . '. ' . ($sent ? 'Confirmation emailed to the client.' : 'Email could not be sent, please tell the client yourself.'));
        db_update('signup_requests', (int)$r['id'], ['status' => 'created', 'account_id' => $aid] + $done);
        return 'renewed';
    }
    if (db_one('SELECT id FROM users WHERE email=?', [$r['email']])) {
        flash('bad', 'That email belongs to a staff login. Dismiss this request.');
        return 'bad';
    }
    $pw = temp_password();
    $paid = gmdate('Y-m-d', strtotime(local_today() . ' 12:00:00 UTC') + 30 * 86400);
    $aid = db_insert('accounts', ['name' => $r['business'] !== '' ? $r['business'] : ($r['name'] !== '' ? $r['name'] : $r['email']), 'status' => 'active', 'paid_until' => $paid, 'renewed_at' => local_today(), 'created_at' => now_utc()]);
    db_insert('users', ['account_id' => $aid, 'email' => $r['email'], 'name' => clip((string)$r['name'], 110),
        'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'is_admin' => 0, 'lang' => 'en', 'created_at' => now_utc()]);
    $_SESSION['new_cred'] = ['email' => $r['email'], 'password' => $pw];
    db_update('signup_requests', (int)$r['id'], ['status' => 'created', 'account_id' => $aid] + $done);
    $sent = plan_mail_welcome((string)$r['name'], (string)$r['email'], $pw, $paid);
    $_SESSION['new_cred']['mailed'] = $sent ? 1 : 0;
    return 'created';
}

function do_admin_request(): void
{
    require_admin();
    csrf_check();
    $r = db_one('SELECT * FROM signup_requests WHERE id=?', [(int)($_POST['request_id'] ?? 0)]);
    if (!$r || $r['status'] !== 'pending') {
        flash('bad', 'Request not found or already handled.');
        redirect('/app/admin/requests');
    }
    $res = request_apply($r, (string)($_POST['do'] ?? ''), 'Admin');
    redirect($res === 'created' ? '/app/admin' : '/app/admin/requests');
}


/* ---------- manager: sees and approves payment requests only ---------- */
function require_manager(): array
{
    $u = require_login();
    if (empty($u['is_manager'])) {
        http_response_code(403);
        echo 'Not allowed';
        exit;
    }
    return $u;
}

function page_manager(): void
{
    require_manager();
    $rows = db_all("SELECT * FROM signup_requests WHERE status='pending' ORDER BY id DESC LIMIT 100");
    $rows = array_merge($rows, db_all("SELECT * FROM signup_requests WHERE status<>'pending' ORDER BY id DESC LIMIT 20"));
    layout_start('Payment requests', 'requests', '');
    admin_show_cred();
    echo '<p class="muted" style="margin:0 0 16px;max-width:720px">People land here after paying. <strong>Check the payment first</strong> (match the phone or email below with the order in the payment dashboard), tick the box, then approve.</p><div class="reqs">';
    if (!$rows) {
        echo '<div class="req muted">No requests yet. They appear after someone pays and fills the welcome form.</div>';
    }
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $pending = $r['status'] === 'pending';
        $renewal = $pending && db_one('SELECT id FROM users WHERE email=? AND is_admin=0 AND is_manager=0', [$r['email']]);
        $st = ['pending' => ['warn', 'Pending'], 'created' => ['ok', 'Done'], 'dismissed' => ['mute', 'Dismissed']][$r['status']] ?? ['mute', $r['status']];
        echo '<div class="req' . ($pending ? '' : ' done') . '"><div class="req-top"><div><b>' . e($r['name']) . '</b>' . ($r['business'] !== '' ? '<div class="muted" style="font-size:13px">' . e($r['business']) . '</div>' : '') . '</div>'
            . '<div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end">' . ($renewal ? chip('ok', 'Renewal') : '') . chip($st[0], $st[1]) . '</div></div>'
            . '<dl class="req-dl"><div><dt>Login email</dt><dd class="mono" style="font-size:13px">' . e($r['email']) . '</dd></div>'
            . '<div><dt>Payment reference</dt><dd>' . e($r['pay_ref']) . '</dd></div>'
            . '<div><dt>When</dt><dd>' . e(to_local($r['created_at'], 'd M, H:i')) . '</dd></div></dl>';
        if ($pending) {
            echo '<form method="post" action="/app/manager/request" class="req-act">' . csrf_field() . '<input type="hidden" name="request_id" value="' . $id . '">'
                . '<label style="display:flex;gap:8px;align-items:center;font-size:14px;flex:1 1 100%"><input type="checkbox" name="verified" value="1" required> I have verified this payment</label>'
                . '<button class="btn sm" name="do" value="approve" type="submit">' . ($renewal ? 'Extend +30 days' : 'Create client +30 days') . '</button>'
                . '<button class="btn ghost sm" name="do" value="dismiss" type="submit" formnovalidate>Dismiss</button></form>';
        }
        echo '</div>';
    }
    echo '</div>';
    layout_end();
}

function do_manager_request(): void
{
    $me = require_manager();
    csrf_check();
    $r = db_one('SELECT * FROM signup_requests WHERE id=?', [(int)($_POST['request_id'] ?? 0)]);
    if (!$r || $r['status'] !== 'pending') {
        flash('bad', 'Request not found or already handled.');
        redirect('/app/manager');
    }
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'approve' && empty($_POST['verified'])) {
        flash('bad', 'Tick "I have verified this payment" before approving.');
        redirect('/app/manager');
    }
    request_apply($r, $do, 'Manager ' . ($me['name'] !== '' ? $me['name'] : $me['email']));
    redirect('/app/manager');
}

/* admin: create, reset or remove the manager login */
function page_admin_manager(): void
{
    require_admin();
    $m = db_one('SELECT * FROM users WHERE is_manager=1 ORDER BY id LIMIT 1');
    layout_start('Manager', 'admin', admin_tabs('manager'));
    admin_show_cred();
    echo '<div class="card"><p class="muted" style="margin:0 0 14px">The manager logs in at the normal login page and sees only the payment requests: who paid, the payment reference, and the Approve / Dismiss buttons. Nothing else (no clients, pages, joins, tokens or settings).</p>';
    if ($m) {
        echo '<p style="margin:0 0 6px"><strong>' . e($m['name']) . '</strong> <span class="mono muted" style="font-size:13px">' . e($m['email']) . '</span></p>'
            . '<p class="muted" style="margin:0 0 14px;font-size:13px">Last login: ' . e($m['last_login_at'] ? to_local($m['last_login_at'], 'd M Y, H:i') : 'never') . '</p>'
            . '<form method="post" action="/app/admin/manager" style="display:flex;gap:8px;flex-wrap:wrap">' . csrf_field()
            . '<button class="btn sm" name="do" value="reset" type="submit">Reset password</button>'
            . '<button class="btn ghost sm" name="do" value="remove" type="submit" onclick="return confirm(\'Remove the manager login? They will not be able to sign in.\')">Remove manager</button></form>';
    } else {
        echo '<form method="post" action="/app/admin/manager" style="display:grid;gap:12px;max-width:420px">' . csrf_field() . '<input type="hidden" name="do" value="create">'
            . '<label>Manager name<input name="name" required maxlength="110"></label>'
            . '<label>Manager email (used to log in)<input name="email" type="email" required maxlength="190"></label>'
            . '<div><button class="btn" type="submit">Create manager login</button></div></form>';
    }
    echo '</div>';
    layout_end();
}

function do_admin_manager(): void
{
    require_admin();
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    $m = db_one('SELECT * FROM users WHERE is_manager=1 ORDER BY id LIMIT 1');
    if ($do === 'create' && !$m) {
        $name = clip(trim((string)($_POST['name'] ?? '')), 110);
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('bad', 'Enter a name and a valid email.');
        } elseif (db_one('SELECT id FROM users WHERE email=?', [$email])) {
            flash('bad', 'That email already has a login. Use a different one.');
        } else {
            $pw = temp_password();
            $aid = db_insert('accounts', ['name' => 'Manager', 'status' => 'active', 'created_at' => now_utc()]);
            db_insert('users', ['account_id' => $aid, 'email' => $email, 'name' => $name, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
                'is_admin' => 0, 'is_manager' => 1, 'lang' => 'en', 'created_at' => now_utc()]);
            $_SESSION['new_cred'] = ['email' => $email, 'password' => $pw, 'for' => 'manager'];
        }
    } elseif ($do === 'reset' && $m) {
        $pw = temp_password();
        db_update('users', (int)$m['id'], ['password_hash' => password_hash($pw, PASSWORD_DEFAULT)]);
        remember_forget_user((int)$m['id']);
        $_SESSION['new_cred'] = ['email' => $m['email'], 'password' => $pw, 'for' => 'manager'];
    } elseif ($do === 'remove' && $m) {
        db_exec('DELETE FROM users WHERE id=? AND is_manager=1', [(int)$m['id']]);
        remember_forget_user((int)$m['id']);
        db_exec('DELETE FROM accounts WHERE id=?', [(int)$m['account_id']]);
        flash('ok', 'Manager login removed.');
    }
    redirect('/app/admin/manager');
}


/* ---------- Vizible payment webhook (capture mode: verify the signature and log, nothing else yet) ---------- */
function vz_signature_ok(string $raw, string $sig, string $secret): bool
{
    $sig = trim($sig);
    if ($sig === '' || $secret === '') {
        return false;
    }
    if (stripos($sig, 'sha256=') === 0) {
        $sig = substr($sig, 7);
    }
    $bin = hash_hmac('sha256', $raw, $secret, true);
    return hash_equals(bin2hex($bin), strtolower($sig)) || hash_equals(base64_encode($bin), $sig);
}

function lp_vizible_webhook(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        return;
    }
    $ip = client_ip();
    if (!rate_hit('vzhook:' . $ip, 120, 600)) {
        http_response_code(429);
        return;
    }
    $raw = (string)($GLOBALS['LP_RAW_BODY'] ?? file_get_contents('php://input'));
    $sig = (string)($_SERVER['HTTP_X_FYNBIT_SIGNATURE'] ?? '');
    $secret = dec(lp_setting('vizible_secret'));
    $ok = strlen($raw) <= 200000 && vz_signature_ok($raw, $sig, $secret);
    $d = json_decode($raw, true);
    $type = '';
    $eid = '';
    if (is_array($d)) {
        foreach (['event', 'type', 'event_type', 'name'] as $k) {
            if (isset($d[$k]) && is_string($d[$k])) {
                $type = $d[$k];
                break;
            }
        }
        foreach (['id', 'event_id'] as $k) {
            if (isset($d[$k]) && (is_string($d[$k]) || is_int($d[$k]))) {
                $eid = (string)$d[$k];
                break;
            }
        }
    }
    db_insert('webhook_events', [
        'received_at' => now_utc(), 'source' => 'vizible', 'event_type' => clip($type, 78), 'event_id' => clip($eid, 118), 'sig_ok' => $ok ? 1 : 0,
        'note' => $ok ? 'Logged only (capture mode)' : ($secret === '' ? 'Secret not saved in JoinPath yet' : 'Signature did not match'),
        'body' => clip($raw, $ok ? 8000 : 500), 'ip' => $ip,
    ]);
    if (!$ok) {
        http_response_code(401);
        echo 'bad signature';
        return;
    }
    header('Content-Type: text/plain');
    echo 'ok';
}

function page_admin_vizible(): void
{
    require_admin();
    $rows = db_all("SELECT * FROM webhook_events WHERE source IN ('vizible','vizible-pay') ORDER BY id DESC LIMIT 40");
    layout_start('Vizible', 'admin', admin_tabs('vizible'));
    $url = rtrim((string)cfg('app_url'), '/') . '/webhooks/vizible';
    $has = lp_setting('vizible_secret') !== '';
    $payUrl = rtrim((string)cfg('app_url'), '/') . '/webhooks/vizible-pay';
    $hasKey = lp_setting('pay_key') !== '';
    $auto = lp_setting('pay_auto') === '1';
    $nk = $_SESSION['new_pay_key'] ?? '';
    unset($_SESSION['new_pay_key']);
    echo '<div class="card"><h2 style="margin-top:0">Auto-activation (payment to login)</h2><p class="muted" style="margin:0 0 14px;max-width:640px">In Vizible, add an <strong>HTTP Request</strong> step to the JoinPath automation (event: Payment Completed). JoinPath then creates the client, or adds 30 days, and emails the login by itself. '
        . 'While it is <strong>off</strong>, requests are only checked and logged as a dry run (nothing is created).</p>'
        . ($nk !== '' ? '<div class="flash ok" role="status" style="margin-bottom:14px">New key (shown once, copy it now): <b class="mono" style="word-break:break-all;user-select:all">' . e($nk) . '</b></div>' : '')
        . '<label style="display:grid;gap:6px;max-width:520px">URL for the Vizible HTTP Request<input class="mono" style="width:100%;font-size:12px;padding-left:8px;padding-right:8px" readonly value="' . e($payUrl) . '" onclick="this.select()"></label>'
        . '<p class="muted" style="margin:12px 0 0;font-size:13.5px">Header name: <span class="mono">X-JP-Key</span> &middot; Key: ' . ($hasKey ? chip('ok', 'Created') : chip('warn', 'Not created')) . '</p>'
        . '<form method="post" action="/app/admin/vizible" style="margin-top:12px;max-width:520px">' . csrf_field()
        . '<label>Plans (rupees:pages, comma separated)<input style="width:100%" name="pay_tiers" value="' . e(implode(',', array_map(fn($a, $p) => $a . ':' . $p, array_keys(pay_tiers()), pay_tiers()))) . '" maxlength="120"></label>'
        . '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px"><button class="btn" name="do" value="tiers" type="submit">Save plans</button>'
        . '<button class="btn ghost" name="do" value="newkey" type="submit">' . ($hasKey ? 'Make a new key' : 'Create key') . '</button>'
        . '<button class="btn ' . ($auto ? 'ghost' : '') . '" name="do" value="' . ($auto ? 'autooff' : 'autoon') . '" type="submit">' . ($auto ? 'Turn auto-activation OFF' : 'Turn auto-activation ON') . '</button></div>'
        . '<p style="margin:12px 0 0">' . ($auto ? chip('ok', 'ON: payments activate clients automatically') : chip('warn', 'OFF: dry run only')) . '</p></form></div>';
    echo '<details class="card" style="margin-top:16px"><summary style="cursor:pointer;font-weight:600">Old Fynbit signature webhook (capture only, not needed)</summary><p style="margin:12px 0 0"></p><p class="muted" style="margin:0 0 14px">Paste this URL in Vizible (Webhook URL), and save the same signing secret here. JoinPath checks the <span class="mono">X-Fynbit-Signature</span> header of every request. '
        . 'Right now it is in <strong>capture mode</strong>: deliveries are only logged below, no client is created or extended automatically.</p>'
        . '<label style="display:grid;gap:6px;max-width:520px">Webhook URL for Vizible<input class="mono" style="width:100%;font-size:12px;padding-left:8px;padding-right:8px" readonly value="' . e($url) . '" onclick="this.select()"></label>'
        . '<form method="post" action="/app/admin/vizible" style="margin-top:14px;max-width:520px">' . csrf_field()
        . '<label>Signing secret from Vizible ' . ($has ? chip('ok', 'Saved') : chip('warn', 'Not saved')) . '<input name="secret" type="password" autocomplete="new-password" maxlength="120" placeholder="' . ($has ? 'Saved. Leave empty to keep it' : 'Paste the webhook secret here') . '"></label>'
        . '<div style="margin-top:12px"><button class="btn" type="submit">Save secret</button></div></form></details>';
    echo '<h2 style="margin:24px 0 6px">Recent deliveries</h2><p class="muted" style="margin:0 0 14px">Payload details are kept for 30 days. They contain buyer details, so only you can see them.</p><div class="reqs">';
    if (!$rows) {
        echo '<div class="req muted">Nothing yet. Payments from Vizible show up here.</div>';
    }
    foreach ($rows as $r) {
        $pretty = json_decode((string)$r['body'], true);
        $body = is_array($pretty) ? json_encode($pretty, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string)$r['body'];
        echo '<div class="req"><div class="req-top"><div><b class="mono" style="font-size:14px;word-break:break-all">' . e($r['event_type'] !== '' ? $r['event_type'] : '(no event name)') . '</b>'
            . '<div class="muted" style="font-size:12.5px;margin-top:2px">' . e(to_local($r['received_at'], 'd M, H:i:s')) . ($r['event_id'] !== '' ? ' &middot; <span class="mono" style="word-break:break-all">' . e($r['event_id']) . '</span>' : '') . '</div></div>'
            . '<div>' . ($r['sig_ok'] ? chip('ok', 'Valid') : chip('bad', 'Invalid')) . '</div></div>'
            . '<div style="font-size:14px">' . e($r['note']) . '</div>'
            . '<details><summary class="muted" style="cursor:pointer;font-size:13px">Show payload</summary><pre class="mono" style="white-space:pre-wrap;word-break:break-word;font-size:12px;margin:8px 0 0;max-height:320px;overflow:auto">' . e($body) . '</pre></details></div>';
    }
    echo '</div>';
    layout_end();
}

/* ---------- Vizible automation -> JoinPath: activate the client when the payment completes ---------- */
/** "1000:5,4000:30" -> [1000=>5, 4000=>30]  (amount in rupees => pages) */
function pay_tiers(): array
{
    $raw = lp_setting('pay_tiers') ?: '1000:5,4000:30';
    $out = [];
    foreach (explode(',', $raw) as $part) {
        if (preg_match('/^\s*(\d{1,7})\s*:\s*(\d{1,3})\s*$/', $part, $m) && (int)$m[2] > 0) {
            $out[(int)$m[1]] = (int)$m[2];
        }
    }
    ksort($out);
    return $out ?: [1000 => 5];
}

/** Pick the first usable value, ignoring empty strings and unresolved {{templates}}. */
function pay_pick(array $d, array $keys): string
{
    foreach ($keys as $k) {
        $v = $d;
        foreach (explode('.', $k) as $part) {
            $v = is_array($v) && array_key_exists($part, $v) ? $v[$part] : null;
        }
        if (is_string($v) || is_int($v) || is_float($v)) {
            $v = trim((string)$v);
            if ($v !== '' && strpos($v, '{{') === false && strtolower($v) !== 'null' && strtolower($v) !== 'undefined') {
                return $v;
            }
        }
    }
    return '';
}

/** Rupees from "4000", "4,000.00", "INR 4,000" or paise (400000) when that matches a plan. Returns -1 when unreadable. */
function pay_amount(string $raw, array $tiers): int
{
    $n = preg_replace('/[^0-9.]/', '', str_replace(',', '', $raw));
    if ($n === '' || !is_numeric($n)) {
        return -1;
    }
    $v = (float)$n;
    if (!isset($tiers[(int)round($v)]) && $v >= 100 && isset($tiers[(int)round($v / 100)])) {
        $v = $v / 100;
    }
    return (int)round($v);
}

function pay_log(string $type, string $eid, int $ok, string $note, string $body): void
{
    db_insert('webhook_events', [
        'received_at' => now_utc(), 'source' => 'vizible-pay', 'event_type' => clip($type, 78), 'event_id' => clip($eid, 118), 'sig_ok' => $ok,
        'note' => clip($note, 195), 'body' => clip($body, 8000), 'ip' => clip(client_ip(), 64),
    ]);
}

/**
 * Core of the auto-activation. Pure enough to test: takes the decoded JSON, returns [status, note].
 * status: activated | renewed | dry | ignored | refund | duplicate | error
 */
function pay_process(array $d, bool $live): array
{
    $tiers = pay_tiers();
    $event = strtolower(pay_pick($d, ['event', 'type', 'event_type', 'trigger']));
    $email = strtolower(pay_pick($d, ['email', 'customer_email', 'buyer_email', 'customer.email', 'data.customer.email']));
    $name = pay_pick($d, ['name', 'customer_name', 'customer.name', 'data.customer.name']);
    $phone = pay_pick($d, ['phone', 'customer_phone', 'mobile', 'customer.phone', 'data.customer.phone']);
    $order = pay_pick($d, ['order', 'order_id', 'order_number', 'orderNumber', 'order.orderNumber', 'data.order.orderNumber']);
    $amountRaw = pay_pick($d, ['amount', 'total', 'order_total', 'payment_amount', 'order.total', 'payment.amount']);
    if (strpos($event, 'refund') !== false) {
        lp_mail(support_email(), 'JoinPath: refund event from Vizible', "Vizible reported a refund.\n\nOrder: $order\nEmail: $email\nPhone: $phone\nAmount: $amountRaw\n\nNothing was changed in JoinPath. If the client should lose access, suspend the account in Admin > Clients & billing.", support_email());
        return ['refund', 'Refund reported. Admin emailed, nothing changed.'];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['error', 'No valid buyer email in the request (got: ' . ($email !== '' ? $email : 'nothing') . ')'];
    }
    $amount = pay_amount($amountRaw, $tiers);
    if ($amount < 0) {
        return ['error', 'Amount missing or unreadable (' . $amountRaw . '). Add the amount to the request body.'];
    }
    if (!isset($tiers[$amount])) {
        return ['ignored', 'Amount INR ' . $amount . ' is not a JoinPath plan (' . implode(', ', array_keys($tiers)) . '). Ignored.'];
    }
    $pages = $tiers[$amount];
    if ($order !== '' && db_one("SELECT id FROM webhook_events WHERE source='vizible-pay' AND event_id=? AND note LIKE 'DONE:%'", [$order])) {
        return ['duplicate', 'Order ' . $order . ' was already handled.'];
    }
    if (db_one('SELECT id FROM users WHERE email=? AND (is_admin=1 OR is_manager=1)', [$email])) {
        return ['error', 'That email is a staff login. Not touched.'];
    }
    $existing = db_one('SELECT u.account_id, u.name, a.page_limit, a.paid_until FROM users u JOIN accounts a ON a.id=u.account_id WHERE u.email=?', [$email]);
    if (!$live) {
        return ['dry', ($existing ? 'WOULD RENEW ' : 'WOULD CREATE ') . $email . ' for ' . $pages . ' pages (INR ' . $amount . ', order ' . ($order ?: '?') . '). Auto-activation is OFF.'];
    }
    $done = ['handled_at' => now_utc(), 'handled_by' => 'Auto (Vizible)'];
    if ($existing) {
        $aid = (int)$existing['account_id'];
        $new = plan_extend($aid);
        if ($pages > (int)$existing['page_limit']) {
            db_update('accounts', $aid, ['page_limit' => $pages]);
        }
        $sent = plan_mail_renewed((string)($existing['name'] ?: $name), $email, $new);
        $status = 'renewed';
        $note = 'DONE: renewed ' . $email . ' until ' . ymd_label($new) . ', ' . $pages . ' pages' . ($sent ? '' : ' (EMAIL FAILED)');
    } else {
        $pw = temp_password();
        $paid = plan_add_days(local_today(), 30);
        $aid = db_insert('accounts', ['name' => clip($name !== '' ? $name : $email, 150), 'status' => 'active', 'page_limit' => $pages, 'paid_until' => $paid, 'renewed_at' => local_today(), 'created_at' => now_utc()]);
        db_insert('users', ['account_id' => $aid, 'email' => clip($email, 190), 'name' => clip($name, 110), 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'is_admin' => 0, 'lang' => 'en', 'created_at' => now_utc()]);
        $sent = plan_mail_welcome($name, $email, $pw, $paid);
        $status = 'activated';
        $note = 'DONE: created ' . $email . ' until ' . ymd_label($paid) . ', ' . $pages . ' pages' . ($sent ? '' : ' (EMAIL FAILED)');
    }
    db_exec("UPDATE signup_requests SET status='created', account_id=?, handled_at=?, handled_by=? WHERE email=? AND status='pending'", [$aid, $done['handled_at'], $done['handled_by'], $email]);
    db_insert('signup_requests', ['name' => clip($name, 110), 'email' => clip($email, 190), 'business' => '', 'pay_ref' => clip($order !== '' ? $order : ($phone !== '' ? $phone : 'vizible'), 190),
        'ip' => '', 'status' => 'created', 'account_id' => $aid, 'created_at' => now_utc()] + $done);
    lp_mail(support_email(), 'JoinPath auto-activation: ' . $email, $note . "\nOrder: $order\nPhone: $phone\nAmount: INR $amount", support_email());
    return [$status, $note];
}

function lp_vizible_pay(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        return;
    }
    $ip = client_ip();
    if (!rate_hit('vzpay:' . $ip, 120, 600)) {
        http_response_code(429);
        return;
    }
    $raw = (string)($GLOBALS['LP_RAW_BODY'] ?? file_get_contents('php://input'));
    $key = dec(lp_setting('pay_key'));
    $d = json_decode($raw, true);
    // The key normally comes in the X-JP-Key header. A "key" field in the JSON body works too (some senders mangle custom headers).
    $given = trim((string)($_SERVER['HTTP_X_JP_KEY'] ?? ''));
    if ($given === '' && is_array($d) && isset($d['key']) && is_string($d['key'])) {
        $given = trim($d['key']);
    }
    $ok = $key !== '' && $given !== '' && hash_equals($key, $given) && strlen($raw) <= 100000;
    if (is_array($d) && array_key_exists('key', $d)) {
        $d2 = $d;
        unset($d2['key']);
        $raw = (string)json_encode($d2, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); // never store the key in the log
        $d = $d2;
    }
    if (!$ok) {
        pay_log('', '', 0, $key === '' ? 'No key generated in JoinPath yet' : 'Wrong or missing X-JP-Key', $raw === '' ? '' : substr($raw, 0, 500));
        http_response_code(401);
        echo 'bad key';
        return;
    }
    if (!is_array($d)) {
        pay_log('', '', 1, 'Body is not JSON', $raw);
        http_response_code(400);
        echo 'bad json';
        return;
    }
    $live = lp_setting('pay_auto') === '1';
    try {
        [$status, $note] = pay_process($d, $live);
    } catch (Throwable $e) {
        error_log('pay_process: ' . $e->getMessage());
        $status = 'error';
        $note = 'Server error: ' . $e->getMessage();
    }
    $order = pay_pick($d, ['order', 'order_id', 'order_number', 'orderNumber', 'order.orderNumber', 'data.order.orderNumber']);
    pay_log($status, $status === 'activated' || $status === 'renewed' ? $order : '', 1, ($status === 'error' ? 'ERROR: ' : ($status === 'ignored' || $status === 'duplicate' || $status === 'dry' ? strtoupper($status) . ': ' : '')) . $note, $raw);
    if ($status === 'error') {
        lp_mail(support_email(), 'JoinPath: a payment could not be activated automatically', $note . "\n\nPlease handle it by hand: " . rtrim((string)cfg('app_url'), '/') . "/app/admin/vizible\n\nPayload:\n" . clip($raw, 1500), support_email());
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => $status !== 'error', 'status' => $status]);
}

function do_admin_vizible(): void
{
    require_admin();
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'newkey') {
        $k = random_hex(24);
        lp_setting_set('pay_key', enc($k));
        $_SESSION['new_pay_key'] = $k;
        flash('ok', 'Key created. Copy it into the Vizible HTTP Request header.');
        redirect('/app/admin/vizible');
    }
    if ($do === 'tiers') {
        $t = trim((string)($_POST['pay_tiers'] ?? ''));
        lp_setting_set('pay_tiers', clip($t, 120));
        flash('ok', 'Plans saved: ' . implode(', ', array_map(fn($a, $p) => 'INR ' . $a . ' = ' . $p . ' pages', array_keys(pay_tiers()), pay_tiers())));
        redirect('/app/admin/vizible');
    }
    if ($do === 'autoon' || $do === 'autooff') {
        if ($do === 'autoon' && lp_setting('pay_key') === '') {
            flash('bad', 'Create the key first.');
        } else {
            lp_setting_set('pay_auto', $do === 'autoon' ? '1' : '0');
            flash('ok', $do === 'autoon' ? 'Auto-activation is ON.' : 'Auto-activation is OFF (dry run).');
        }
        redirect('/app/admin/vizible');
    }
    $secret = trim((string)($_POST['secret'] ?? ''));
    if ($secret !== '') {
        lp_setting_set('vizible_secret', enc(clip($secret, 120)));
        flash('ok', 'Signing secret saved.');
    }
    redirect('/app/admin/vizible');
}
