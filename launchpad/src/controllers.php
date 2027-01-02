<?php
declare(strict_types=1);

require_once LP_SRC . '/ui.php';
require_once LP_SRC . '/public_pages.php';
require_once LP_SRC . '/admin.php';
require_once LP_SRC . '/recovery.php';

const RESERVED_SLUGS = ['www', 'app', 'api', 'mail', 'admin', 'dashboard', 'login', 'static', 'assets', 'cdn', 'ftp', 'smtp', 'cpanel', 'webmail', 'hook', 'test'];

function account_pages(int $accountId): array
{
    return db_all('SELECT * FROM pages WHERE account_id=? ORDER BY id DESC', [$accountId]);
}

function own_page(array $user, int $id): ?array
{
    return db_one('SELECT * FROM pages WHERE id=? AND account_id=?', [$id, $user['account_id']]);
}

function in_clause(array $ids): string
{
    return implode(',', array_fill(0, count($ids), '?'));
}

/** Join filter: all joins, sent to Meta, joined without a JoinPath (bot) link, or matched but not sent yet. */
const LP_JOIN_FILTERS = [
    'all' => 'All joins',
    'sent' => 'Sent to Meta',
    'nolink' => 'Joined without a bot link',
    'unsent' => 'Failed or retrying',
];

function join_filter_param(): string
{
    $f = (string)($_GET['jf'] ?? 'all');
    return isset(LP_JOIN_FILTERS[$f]) ? $f : 'all';
}

/** Extra SQL (starts with AND) for the chosen join filter. $alias is the joins table alias, if any. */
function join_filter_sql(string $f, string $alias = ''): string
{
    $p = $alias !== '' ? $alias . '.' : '';
    $map = [
        'sent' => " AND {$p}sent_status='sent'",
        'nolink' => " AND {$p}matched=0",
        'unsent' => " AND {$p}matched=1 AND {$p}sent_status<>'sent'",
    ];
    return $map[$f] ?? '';
}

function join_filter_select(string $current, string $name = 'jf'): string
{
    $o = '<select name="' . $name . '" aria-label="Join type" style="width:auto">';
    foreach (LP_JOIN_FILTERS as $k => $l) {
        $o .= '<option value="' . $k . '"' . ($k === $current ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    return $o . '</select>';
}

function sec_headers(): void
{
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');
}

/* ======================================================= routing */
function app_main(): void
{
    if (!lp_installed()) {
        require_once LP_SRC . '/install.php';
        install_main();
        return;
    }
    lp_migrate();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    $path = $path !== '/' ? rtrim($path, '/') : '/';

    if (preg_match('#^/hook/(\d+)/([a-f0-9]{32})$#', $path, $m)) {
        if ($method !== 'POST') {
            http_response_code(405);
            return;
        }
        lp_webhook((int)$m[1], $m[2]);
        return;
    }
    if ($path === '/webhooks/vizible') {
        lp_vizible_webhook();
        return;
    }
    if ($path === '/webhooks/vizible-pay') {
        lp_vizible_pay();
        return;
    }
    if ($path === '/cron') {
        // optional web cron: /cron?key=...
        if (!hash_equals((string)cfg('cron_key', 'x'), (string)($_GET['key'] ?? ''))) {
            http_response_code(403);
            return;
        }
        require_once LP_ROOT . '/cron.php';
        cron_run();
        echo "done\n";
        return;
    }
    sec_headers();
    header('Content-Security-Policy: frame-ancestors \'none\'');

    $routes = [
        ['GET', '#^/$#', 'page_home'],
        ['GET', '#^/login$#', 'page_login'],
        ['POST', '#^/login$#', 'do_login'],
        ['POST', '#^/logout$#', 'do_logout'],
        ['GET', '#^/app$#', 'page_overview'],
        ['GET', '#^/app/pages$#', 'page_pages'],
        ['GET', '#^/app/pages/new$#', 'page_page_form'],
        ['POST', '#^/app/pages/new$#', 'do_page_save'],
        ['GET', '#^/app/pages/(\d+)$#', 'page_page_form'],
        ['POST', '#^/app/pages/(\d+)$#', 'do_page_save'],
        ['POST', '#^/app/pages/(\d+)/delete$#', 'do_page_delete'],
        ['GET', '#^/app/tpl$#', 'page_tpl'],
        ['POST', '#^/app/preview$#', 'do_preview'],
        ['GET', '#^/app/joins$#', 'page_joins'],
        ['GET', '#^/app/reconciliation$#', 'page_reconciliation'],
        ['GET', '#^/app/health$#', 'page_health'],
        ['POST', '#^/app/health/run$#', 'do_health_run'],
        ['POST', '#^/app/health/test$#', 'do_health_test'],
        ['GET', '#^/app/account$#', 'page_account'],
        ['POST', '#^/app/account$#', 'do_account'],
        ['GET', '#^/report$#', 'page_report'],
        ['GET', '#^/app/support$#', 'page_support'],
        ['GET', '#^/app/how-to$#', 'page_howto'],
        ['POST', '#^/report$#', 'do_report'],
        ['GET', '#^/terms$#', 'page_terms_doc'],
        ['GET', '#^/privacy$#', 'page_privacy_doc'],
        ['GET', '#^/refund$#', 'page_refund_doc'],
        ['GET', '#^/welcome$#', 'page_welcome'],
        ['POST', '#^/welcome$#', 'do_welcome'],
        ['GET', '#^/app/terms$#', 'page_app_terms'],
        ['POST', '#^/app/terms$#', 'do_app_terms'],
        ['GET', '#^/app/admin$#', 'page_admin'],
        ['GET', '#^/app/admin/pages$#', 'page_admin_pages'],
        ['GET', '#^/app/admin/reports$#', 'page_admin_reports'],
        ['GET', '#^/app/admin/requests$#', 'page_admin_requests'],
        ['POST', '#^/app/admin/request$#', 'do_admin_request'],
        ['GET', '#^/app/admin/vizible$#', 'page_admin_vizible'],
        ['POST', '#^/app/admin/vizible$#', 'do_admin_vizible'],
        ['GET', '#^/app/admin/manager$#', 'page_admin_manager'],
        ['POST', '#^/app/admin/manager$#', 'do_admin_manager'],
        ['GET', '#^/app/manager$#', 'page_manager'],
        ['POST', '#^/app/manager/request$#', 'do_manager_request'],
        ['POST', '#^/app/admin/mail$#', 'do_admin_mail'],
        ['GET', '#^/app/admin/clients$#', 'page_admin_clients'],
        ['GET', '#^/app/admin/emails$#', 'page_admin_emails'],
        ['POST', '#^/app/admin/create$#', 'do_admin_create'],
        ['POST', '#^/app/admin/reset$#', 'do_admin_reset'],
        ['POST', '#^/app/admin/account$#', 'do_admin_account'],
        ['POST', '#^/app/admin/page$#', 'do_admin_page'],
        ['POST', '#^/app/admin/report$#', 'do_admin_report'],
        ['POST', '#^/app/admin/report-mail$#', 'do_admin_report_mail'],
        ['GET', '#^/app/admin/recovery$#', 'page_admin_recovery'],
        ['POST', '#^/app/admin/recovery/upload$#', 'do_admin_recovery_upload'],
        ['POST', '#^/app/admin/recovery/import$#', 'do_admin_recovery_import'],
        ['POST', '#^/app/admin/recovery/cancel$#', 'do_admin_recovery_cancel'],
        ['POST', '#^/app/admin/recovery/send$#', 'do_admin_recovery_send'],
        ['POST', '#^/app/admin/recovery/skip$#', 'do_admin_recovery_skip'],
        ['GET', '#^/unsubscribe$#', 'page_unsubscribe'],
        ['POST', '#^/unsubscribe$#', 'do_unsubscribe'],
    ];
    foreach ($routes as [$mth, $re, $fn]) {
        if ($mth === $method && preg_match($re, $path, $m)) {
            array_shift($m);
            $fn(...array_map(fn($x) => (int)$x, $m));
            return;
        }
    }
    http_response_code(404);
    echo '<!doctype html><title>Not found</title><p style="font-family:sans-serif;padding:40px">Page not found. <a href="/">Home</a></p>';
}

/* ======================================================= public pages */
function page_home(): void
{
    session_boot();
    if (current_user()) {
        redirect('/app');
    }
    header('Content-Type: text/html; charset=utf-8');
    echo lp_home_html();
}

function auth_page(string $title, string $inner): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($title) . ' · JoinPath</title><meta name="robots" content="noindex">'
        . '<script>try{document.documentElement.setAttribute(\'data-theme\',localStorage.getItem(\'jp_theme\')||\'dark\')}catch(e){document.documentElement.setAttribute(\'data-theme\',\'dark\')}</script>'
        . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500;12..96,700;12..96,800&family=Instrument+Sans:wght@400;500;600&display=swap">'
        . '<link rel="stylesheet" href="/assets/app.css?v=3"></head><body><div class="auth"><div class="card">'
        . '<div style="display:flex;align-items:center;gap:10px;margin-bottom:24px"><span class="logo-mark"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4 18c6 0 4-12 16-12M15 6h5v5"/></svg></span><span class="h" style="font-size:22px">JoinPath</span></div>' . flash_html() . $inner . '</div>' . public_footer_links() . '</div></body></html>';
}

function page_login(): void
{
    session_boot();
    if (current_user()) {
        redirect('/app');
    }
    auth_page('Log in', '<h1 style="font-size:26px;margin-bottom:20px">Log in</h1><form method="post" action="/login" autocomplete="on">' . csrf_field()
        . '<div class="field"><label for="email">Email</label><input id="email" name="email" type="email" autocomplete="username" required autofocus></div>'
        . '<div class="field"><label for="pw">Password</label><input id="pw" name="password" type="password" autocomplete="current-password" required></div>'
        . '<label style="display:flex;gap:8px;align-items:center;margin:0 0 16px;font-size:14px;font-weight:400"><input type="checkbox" name="remember" value="1" checked style="width:auto;margin:0"> Keep me signed in (30 days)</label>'
        . '<button class="btn" type="submit" style="width:100%">Log in</button></form>');
}

function do_login(): void
{
    csrf_check();
    $ip = client_ip();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $pw = (string)($_POST['password'] ?? '');
    $recent = (int)db_val('SELECT COUNT(*) FROM login_attempts WHERE ip=? AND created_at>?', [$ip, utc_plus(-900)]);
    if ($recent >= 10) {
        flash('bad', 'Too many attempts. Wait 15 minutes and try again.');
        redirect('/login');
    }
    $u = $email !== '' ? db_one('SELECT * FROM users WHERE email=?', [$email]) : null;
    $hash = $u ? $u['password_hash'] : '$2y$10$abcdefghijklmnopqrstuuJ0C8mSxY9m6yBq2kM1m0Z8zQwq3mR1a';
    $ok = password_verify($pw, $hash) && $u;
    if (!$ok) {
        db_insert('login_attempts', ['ip' => $ip, 'email' => clip($email, 180), 'created_at' => now_utc()]);
        flash('bad', 'Email or password is not right.');
        redirect('/login');
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['csrf'] = random_hex(16);
    db_update('users', (int)$u['id'], ['last_login_at' => now_utc()]);
    if (!empty($_POST['remember'])) {
        remember_issue((int)$u['id']);
    }
    redirect('/app');
}

function do_logout(): void
{
    csrf_check();
    remember_forget_here();
    $_SESSION = [];
    session_destroy();
    redirect('/login');
}

/* ======================================================= overview */
function page_overview(): void
{
    $u = require_login();
    $pages = account_pages((int)$u['account_id']);
    $dRaw = (string)($_GET['days'] ?? '7');
    $days = in_array($dRaw, ['0', '1', '7', '30'], true) ? (int)$dRaw : 7;   // 0 = Today (since local midnight), 1 = last 24 hours
    $hourly = $days <= 1;
    $jf = join_filter_param();
    $pid = (int)($_GET['page'] ?? 0);
    $sel = array_values(array_filter($pages, fn($p) => !$pid || (int)$p['id'] === $pid));
    $ids = array_map(fn($p) => (int)$p['id'], $sel);

    $since = $days === 0 ? local_midnight_utc() : gmdate('Y-m-d H:i:s', time() - $days * 86400);
    $visits = $clicks = $joins = $sent = $unmatched = 0;
    $campaigns = $feed = [];
    $dayJoins = $daySent = [];
    if ($ids) {
        $in = in_clause($ids);
        $visits = (int)db_val("SELECT COUNT(*) FROM visitors WHERE page_id IN ($in) AND first_seen>=?", array_merge($ids, [$since]));
        $clicks = (int)db_val("SELECT COUNT(*) FROM invite_links WHERE page_id IN ($in) AND created_at>=?", array_merge($ids, [$since]));
        $rows = db_all("SELECT joined_at, sent_status, matched FROM joins WHERE page_id IN ($in) AND joined_at>=?" . join_filter_sql($jf), array_merge($ids, [$since]));
        foreach ($rows as $r) {
            $joins++;
            $d = $hourly ? to_local($r['joined_at'], 'Y-m-d H') : local_day($r['joined_at']);
            $dayJoins[$d] = ($dayJoins[$d] ?? 0) + 1;
            if ($r['sent_status'] === 'sent') {
                $sent++;
                $daySent[$d] = ($daySent[$d] ?? 0) + 1;
            }
            if (!(int)$r['matched']) {
                $unmatched++;
            }
        }
        $cv = db_all("SELECT utm_campaign c, COUNT(*) n FROM visitors WHERE page_id IN ($in) AND first_seen>=? GROUP BY utm_campaign", array_merge($ids, [$since]));
        $cj = db_all("SELECT v.utm_campaign c, COUNT(*) n FROM joins j JOIN visitors v ON v.id=j.visitor_id WHERE j.page_id IN ($in) AND j.joined_at>=?" . join_filter_sql($jf, 'j') . " GROUP BY v.utm_campaign", array_merge($ids, [$since]));
        foreach ($cv as $r) {
            $campaigns[$r['c']] = ['visits' => (int)$r['n'], 'joins' => 0];
        }
        foreach ($cj as $r) {
            $campaigns[$r['c']] = ($campaigns[$r['c']] ?? ['visits' => 0, 'joins' => 0]);
            $campaigns[$r['c']]['joins'] = (int)$r['n'];
        }
        uasort($campaigns, fn($a, $b) => $b['joins'] <=> $a['joins'] ?: $b['visits'] <=> $a['visits']);
        $campaigns = array_slice($campaigns, 0, 8, true);
        $feed = db_all("SELECT j.*, p.name pname, v.utm_campaign FROM joins j JOIN pages p ON p.id=j.page_id LEFT JOIN visitors v ON v.id=j.visitor_id WHERE j.page_id IN ($in)" . join_filter_sql($jf, 'j') . " ORDER BY j.id DESC LIMIT 8", $ids);
    }
    $gap = $joins > 0 ? round(($joins - $sent) / $joins * 100, 1) : 0.0;
    $labels = [];
    $vJ = $vS = [];
    if ($hourly) {
        // Today and Last 24 hours: one point per hour, in local time.
        $tz = new DateTimeZone((string)cfg('timezone', 'Asia/Kolkata'));
        $end = new DateTime('now', $tz);
        $cur = $days === 0 ? new DateTime('today', $tz) : (new DateTime('now', $tz))->modify('-24 hours');
        $cur->setTime((int)$cur->format('G'), 0, 0);
        while ($cur <= $end) {
            $k = $cur->format('Y-m-d H');
            $labels[] = $cur->format('g A');
            $vJ[] = $dayJoins[$k] ?? 0;
            $vS[] = $daySent[$k] ?? 0;
            $cur->modify('+1 hour');
        }
    } else {
        foreach (last_days($days) as $d) {
            $labels[] = day_label($d);
            $vJ[] = $dayJoins[$d] ?? 0;
            $vS[] = $daySent[$d] ?? 0;
        }
    }

    $opts = '<form method="get" style="display:flex;gap:10px;flex-wrap:wrap"><select name="page" aria-label="Page" style="width:auto"><option value="0">All pages</option>';
    foreach ($pages as $p) {
        $opts .= '<option value="' . $p['id'] . '"' . ((int)$p['id'] === $pid ? ' selected' : '') . '>' . e($p['name']) . '</option>';
    }
    $opts .= '</select><select name="days" aria-label="Range" style="width:auto">';
    foreach ([0 => 'Today', 1 => 'Last 24 hours', 7 => 'Last 7 days', 30 => 'Last 30 days'] as $k => $l) {
        $opts .= '<option value="' . $k . '"' . ($k === $days ? ' selected' : '') . '>' . $l . '</option>';
    }
    $opts .= '</select>' . join_filter_select($jf) . '<button class="btn ghost sm" type="submit">Apply</button></form>';
    layout_start('Overview', 'overview', $opts);

    if (!$pages) {
        echo '<div class="card"><h2>Start here</h2><p class="muted">Create your first page, connect Meta and Telegram, then publish.</p><a class="btn" href="/app/pages/new">Add a page</a></div>';
        layout_end();
        return;
    }
    $unhealthy = (int)db_val('SELECT COUNT(*) FROM health_checks WHERE status=\'bad\' AND page_id IN (' . in_clause(array_map(fn($p) => (int)$p['id'], $pages)) . ')', array_map(fn($p) => (int)$p['id'], $pages));
    if ($unhealthy > 0) {
        echo '<div class="flash warn"><strong>' . $unhealthy . ' setup check' . ($unhealthy > 1 ? 's' : '') . ' failing.</strong> <a href="/app/health" style="text-decoration:underline">Open the health check</a></div>';
    }
    $rate = $visits ? round($joins / $visits * 100, 1) : 0;
    echo '<div class="card hero"><div class="hl"><div class="hk">' . e($jf === 'all' ? 'Telegram joins' : LP_JOIN_FILTERS[$jf]) . '</div><div class="hv num">' . number_format($joins) . '</div>'
        . '<div class="hs">' . ($visits ? $rate . '% of visits' : 'Counted from your bot') . '</div>'
        . '<dl><div><dt>Visits</dt><dd>' . number_format($visits) . '</dd></div><div><dt>Join rate</dt><dd>' . ($visits ? $rate . '%' : '–') . '</dd></div><div><dt>Sent to Meta</dt><dd>' . number_format($sent) . '</dd></div></dl></div>'
        . '<div class="hr"><div class="hh"><h2>Joins per ' . ($hourly ? 'hour' : 'day') . '</h2>' . legend_html(array_merge([[$jf === 'all' ? 'Telegram joins' : LP_JOIN_FILTERS[$jf], 'var(--c-join)', false]], $jf === 'all' ? [['Sent to Meta', 'var(--c-sent)', true]] : [])) . '</div>'
        . svg_line_chart($labels, array_merge([['values' => $vJ, 'color' => 'var(--c-join)']], $jf === 'all' ? [['values' => $vS, 'color' => 'var(--c-sent)', 'dashed' => true]] : []), 'Line chart of Telegram joins and joins sent to Meta per ' . ($hourly ? 'hour' : 'day')) . '</div></div>';
    echo '<div class="grid g5">'
        . kpi_card('Visits', number_format($visits), 'Unique visitors', 'eye', 'visit')
        . kpi_card('Join-link clicks', number_format($clicks), $visits ? round($clicks / $visits * 100, 1) . '% of visits' : '', 'link', 'click')
        . kpi_card('Sent to Meta', number_format($sent), ($joins - $sent) . ' not sent', 'send', 'sent')
        . kpi_card('Not sent', $gap . '%', $unmatched . ' joined without a JoinPath link', 'scale', 'bad')
        . '</div>';

    echo '<div class="split"><div class="a">';

    $bar = function (string $label, int $val, float $pct, string $color): string {
        return '<div style="margin-bottom:18px"><div style="display:flex;justify-content:space-between;font-size:14px;margin-bottom:8px"><span style="font-weight:500">' . e($label)
            . '</span><span class="num" style="font-size:15px">' . number_format($val) . '</span></div><div class="bar"><i style="width:' . max(1, min(100, $pct)) . '%;background:' . $color . '"></i></div></div>';
    };
    $base = max(1, $visits);
    echo '<div class="card"><h2>Visitor to join</h2>'
        . $bar('Visited the page', $visits, 100, 'var(--c-visit)')
        . $bar('Clicked the join button', $clicks, $clicks / $base * 100, 'var(--c-click)')
        . $bar('Joined Telegram', $joins, $joins / $base * 100, 'var(--c-join)')
        . $bar('Sent to Meta', $sent, $sent / $base * 100, 'var(--c-sent)') . '</div></div>';

    echo '<div class="b"><div class="card"><h2>Latest joins</h2><div class="feed">';
    if (!$feed) {
        echo '<p class="muted" style="margin:0">No joins yet. They appear here the moment someone joins your channel.</p>';
    }
    foreach ($feed as $f) {
        echo '<div><div><div style="font-weight:600">Joined channel</div><div class="muted" style="font-size:13px">'
            . e($f['utm_campaign'] ?: e($f['pname'])) . ' · ' . e(ago($f['joined_at'])) . '</div></div>' . status_chip($f['sent_status']) . '</div>';
    }
    echo '</div></div></div></div>';

    echo '<div class="card" style="padding-bottom:12px"><h2>Campaigns</h2><div class="scroll"><table style="min-width:480px"><thead><tr><th>Campaign (utm_campaign)</th><th class="r">Visits</th><th class="r">Joins</th><th class="r">Join rate</th></tr></thead><tbody>';
    if (!$campaigns) {
        echo '<tr><td colspan="4" class="muted">No data yet. Add <span class="mono">utm_campaign={{campaign.name}}</span> to your ad URL parameters.</td></tr>';
    }
    foreach ($campaigns as $c => $r) {
        echo '<tr><td>' . e($c !== '' ? $c : '(no campaign)') . '</td><td class="r">' . number_format($r['visits']) . '</td><td class="r">' . number_format($r['joins']) . '</td><td class="r">'
            . ($r['visits'] ? round($r['joins'] / $r['visits'] * 100, 1) . '%' : '–') . '</td></tr>';
    }
    echo '</tbody></table></div></div>';
    layout_end();
}

/* ======================================================= pages */
function page_pages(): void
{
    $u = require_login();
    $pages = account_pages((int)$u['account_id']);
    $q = page_quota((int)$u['account_id']);
    layout_start('Pages', 'pages', $q['full'] ? '' : '<a class="btn" href="/app/pages/new">Add a page</a>');
    if (!$q['unlimited']) {
        echo '<p class="muted" style="margin:0 0 14px">' . ($q['full'] ? page_limit_message($q) : 'Pages in use: ' . $q['used'] . ' of ' . $q['limit'] . '. Paused pages do not count.') . '</p>';
    }
    echo '<div class="card" style="padding-bottom:12px"><div class="scroll"><table style="min-width:720px"><thead><tr><th>Page</th><th>Address</th><th>Status</th><th>Channel</th><th></th></tr></thead><tbody>';
    if (!$pages) {
        echo '<tr><td colspan="5" class="muted">No pages yet.</td></tr>';
    }
    foreach ($pages as $p) {
        $url = 'https://' . $p['slug'] . '.' . cfg('pages_domain', 'joinpath.in');
        $st = ['live' => ['ok', 'Live'], 'draft' => ['mute', 'Draft'], 'paused' => ['warn', 'Paused']][$p['status']] ?? ['mute', $p['status']];
        echo '<tr><td style="font-weight:600">' . e($p['name']) . '</td><td><a class="mono" href="' . e($url) . '" target="_blank" rel="noopener">' . e($p['slug'] . '.' . cfg('pages_domain')) . '</a></td><td>'
            . chip($st[0], $st[1]) . '</td><td>' . e($p['chat_title'] ?: 'Not connected') . '</td><td class="r"><button class="btn ghost sm" type="button" data-copy="' . e($url) . '">Copy link</button> <a class="btn ghost sm" href="/app/pages/' . $p['id'] . '">Edit</a> ' . ($q['full'] ? '' : '<a class="btn ghost sm" href="/app/pages/new?copy=' . $p['id'] . '">Duplicate</a>') . '</td></tr>';
    }
    echo '</tbody></table></div></div>';
    echo '<script>document.querySelectorAll("[data-copy]").forEach(function(b){b.onclick=function(){var t=b.getAttribute("data-copy"),o=b.textContent;function ok(){b.textContent="Copied";setTimeout(function(){b.textContent=o},1600)}function old(){var a=document.createElement("textarea");a.value=t;a.style.position="fixed";a.style.opacity="0";document.body.appendChild(a);a.select();try{document.execCommand("copy")}catch(e){}document.body.removeChild(a);ok()}if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(ok,old)}else{old()}}})</script>';
    layout_end();
}

/** Suggest a free address for a copy: name-2, name-3 ... */
function lp_free_slug(string $slug): string
{
    $base = preg_replace('/-\d+$/', '', $slug);
    for ($i = 2; $i < 100; $i++) {
        $try = substr($base, 0, 26) . '-' . $i;
        if (!db_one('SELECT id FROM pages WHERE slug=?', [$try]) && !in_array($try, RESERVED_SLUGS, true)) {
            return $try;
        }
    }
    return '';
}

function page_page_form(int $id = 0): void
{
    $u = require_login();
    $page = null;
    if ($id) {
        $page = own_page($u, $id);
        if (!$page) {
            http_response_code(404);
            echo 'Page not found';
            return;
        }
    }
    if (!$page) {
        $q = page_quota((int)$u['account_id']);
        if ($q['full']) {
            flash('bad', page_limit_message($q));
            redirect('/app/pages');
        }
    }
    $old = $_SESSION['form_old'] ?? null;
    unset($_SESSION['form_old']);
    // Duplicate: open the new-page form prefilled from an existing page of this account
    $src = null;
    $copyId = 0;
    if (!$page) {
        $copyId = (int)($_POST['copy_from'] ?? $_GET['copy'] ?? ($old['copy_from'] ?? 0));
        $src = $copyId ? own_page($u, $copyId) : null;
        if (!$src) {
            $copyId = 0;
        } elseif (!is_array($old)) {
            $old = [];
            foreach (['pixel_id', 'test_event_code', 'event_name', 'chat_ref', 'event_on', 'join_mode', 'template', 'custom_html'] as $k) {
                $old[$k] = (string)($src[$k] ?? '');
            }
            $old['name'] = clip((string)$src['name'], 140) . ' copy';
            $old['slug'] = lp_free_slug((string)$src['slug']);
            $old['status'] = 'draft';
        }
    }
    $g = function (string $k, $def = '') use ($page, $old) {
        if (is_array($old) && array_key_exists($k, $old)) {
            return $old[$k];
        }
        if ($page && array_key_exists($k, $page)) {
            return $page[$k];
        }
        return $def;
    };
    $c = $page ? page_content($page) : page_content(['content_json' => $src['content_json'] ?? '']);
    if (is_array($old)) {
        foreach (['layout', 'headline', 'sub', 'badge', 'bullets', 'button', 'join_link', 'note', 'members', 'accent', 'footer'] as $k) {
            if (isset($old[$k])) {
                $c[$k] = $old[$k];
            }
        }
    }
    $domain = (string)cfg('pages_domain', 'joinpath.in');
    layout_start($page ? 'Edit page' : ($src ? 'Duplicate page' : 'Add a page'), 'pages');
    if ($src) {
        echo '<div class="flash info" style="margin-bottom:16px"><b>Copy of ' . e($src['name']) . '.</b> Design, Pixel and Telegram settings are copied. Change what you need, pick a new address and save. The copy starts as a draft.</div>';
    }
    $act = $page ? '/app/pages/' . $page['id'] : '/app/pages/new';
    $field = function (string $label, string $name, string $val, string $help = '', string $type = 'text', bool $mono = false, string $ph = '', bool $req = false) {
        return '<div class="field"><label for="f_' . $name . '">' . e($label) . '</label><input id="f_' . $name . '" name="' . $name . '" type="' . $type . '" value="' . e($val) . '"'
            . ($mono ? ' class="mono"' : '') . ($ph !== '' ? ' placeholder="' . e($ph) . '"' : '') . ($req ? ' required' : '') . ' autocomplete="off">'
            . ($help !== '' ? '<div class="help">' . $help . '</div>' : '') . '</div>';
    };
    echo '<form method="post" action="' . $act . '" enctype="multipart/form-data" id="pageform">' . csrf_field() . ($src ? '<input type="hidden" name="copy_from" value="' . $copyId . '">' : '') . '<div class="split"><div class="a">';

    echo '<div class="card"><h2>Basics</h2>' . $field('Page name', 'name', (string)$g('name'), '', 'text', false, '', true);
    if ($page) {
        echo '<div class="field"><label>Address</label><div class="mono">' . e($page['slug'] . '.' . $domain) . '</div></div>';
    } else {
        echo '<div class="field"><label for="f_slug">Address</label><div style="display:flex;align-items:center;gap:8px"><input id="f_slug" name="slug" type="text" class="mono" value="' . e((string)$g('slug')) . '" required pattern="[a-z0-9\-]{3,30}" placeholder="yourname" autocomplete="off"><span class="mono">.' . e($domain) . '</span></div>'
            . '<div class="help">Letters, numbers and dashes. You cannot change it later.</div></div>';
    }
    echo '<div class="field"><label for="f_status">Status</label><select id="f_status" name="status">';
    foreach (['draft' => 'Draft (not public)', 'live' => 'Live', 'paused' => 'Paused'] as $k => $l) {
        echo '<option value="' . $k . '"' . ($g('status', 'draft') === $k ? ' selected' : '') . '>' . $l . '</option>';
    }
    echo '</select></div></div>';

    echo '<div class="card"><h2>Connect Meta</h2><p class="muted" style="margin-top:-8px">Your Pixel receives the joins.</p>'
        . $field('Pixel ID', 'pixel_id', (string)$g('pixel_id'), 'Events Manager, Data sources, your Pixel.', 'text', true, '1234567890123456');
    $hasTok = ($page && $page['capi_token_enc']) || ($src && $src['capi_token_enc']);
    echo '<div class="field"><label for="f_capi_token">Conversions API access token</label><input id="f_capi_token" name="capi_token" type="password" class="mono" autocomplete="new-password" placeholder="' . ($hasTok ? 'Saved. Paste a new one to replace it' : 'Paste the token') . '">'
        . '<div class="help">Events Manager, Settings, Conversions API, Generate access token. Stored encrypted and never shown again.' . ($src ? ' The token of the original page is copied unless you paste a new one.' : '') . '</div></div>'
        . $field('Test event code (optional)', 'test_event_code', (string)$g('test_event_code'), 'Events Manager, Test events. Needed for the "Send test event" button.', 'text', true, 'TEST12345')
        . '<div class="field"><label for="f_event_name">Event sent to Meta on each join</label><input id="f_event_name" name="event_name" type="text" class="mono" value="' . e((string)$g('event_name', 'Lead')) . '" list="evlist">'
        . '<datalist id="evlist"><option value="Lead"><option value="Subscribe"><option value="CompleteRegistration"><option value="Contact"></datalist>'
        . '<div class="help">"Lead" is a standard event you can optimise campaigns for. Use the same name your ad set optimises on.</div></div></div>';

    echo '</div><div class="b">';
    echo '<div class="card"><h2>Connect Telegram</h2><p class="muted" style="margin-top:-8px">Your bot watches for joins.</p>';
    $hasBot = ($page && $page['bot_token_enc']) || ($src && $src['bot_token_enc']);
    $botUser = $page ? ($page['bot_username'] ?? '') : ($src['bot_username'] ?? '');
    echo '<div class="field"><label for="f_bot_token">Bot token</label><input id="f_bot_token" name="bot_token" type="password" class="mono" autocomplete="new-password" placeholder="' . ($hasBot ? ($src ? 'Copied' : 'Saved') . ($botUser ? ' for @' . $botUser : '') . '. Paste a new one to replace it' : 'Paste the token from BotFather') . '">'
        . '<div class="help">Create a bot in BotFather and paste its token. Stored encrypted.</div></div>'
        . $field('Channel or group', 'chat_ref', (string)$g('chat_ref'), 'Use @channelname. For a private channel, leave this empty, add the bot as admin and we detect it.' . ($page && $page['chat_title'] ? ' Connected: <strong>' . e($page['chat_title']) . '</strong>' : ''), 'text', false, '@yourchannel')
        . '<div class="help">The bot must be an admin with permission to invite users via link.</div></div>';
    $eo = (string)$g('event_on', $page['event_on'] ?? 'request');
    echo '<div class="field"><label for="f_event_on">Send the Meta event</label><select id="f_event_on" name="event_on">'
        . '<option value="request"' . ($eo === 'request' ? ' selected' : '') . '>When the visitor sends the join request</option>'
        . '<option value="join"' . ($eo === 'join' ? ' selected' : '') . '>When the visitor actually joins (after approval)</option></select>'
        . '<div class="help">Applies to the two Request to join modes. On request counts people who asked, even if you approve later or never.</div></div>';
    $jm = (string)$g('join_mode', $page ? ($page['join_mode'] ?? 'direct') : 'request');
    echo '<div class="field"><label for="f_join_mode">How visitors join</label><select id="f_join_mode" name="join_mode">'
        . '<option value="request"' . ($jm === 'request' ? ' selected' : '') . '>Request to join (you approve in Telegram)</option>'
        . '<option value="auto"' . ($jm === 'auto' ? ' selected' : '') . '>Request to join, approved automatically</option>'
        . '<option value="direct"' . ($jm === 'direct' ? ' selected' : '') . '>Join directly (single-use link)</option></select>'
        . '<div class="help">Request to join shows a Request to join button in Telegram. With manual approval, the channel admin accepts each request in Telegram. Tracking works the same in every mode. Save the page after changing this.</div></div>';

    echo '</div></div>';
    echo lp_design_editor($c, (string)$g('template', 'channel'), (string)$g('custom_html', $page['custom_html'] ?? ''));
    echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:24px"><button class="btn" type="submit">Save</button>';
    if ($page) {
        echo '<a class="btn ghost" href="/app/health?page=' . $page['id'] . '">Health check</a>';
        echo '<a class="btn ghost" href="/app/pages/new?copy=' . $page['id'] . '">Duplicate</a>';
        if ($page['status'] === 'live') {
            echo '<a class="btn ghost" target="_blank" rel="noopener" href="' . e('https://' . $page['slug'] . '.' . $domain) . '">View page</a>';
        }
    }
    echo '</div></form>';
    if ($page) {
        echo '<div class="card" style="margin-top:28px;max-width:520px"><h2>Delete this page</h2><p class="muted" style="margin-top:0">This removes the page and its visit and join history. It cannot be undone. To stop a page without losing data, set its status to Paused instead.</p>'
            . '<form method="post" action="/app/pages/' . (int)$page['id'] . '/delete" onsubmit="return confirm(\'Delete this page and all its data? This cannot be undone.\')">' . csrf_field()
            . '<button class="btn danger" type="submit">Delete page</button></form></div>';
    }
    layout_end();
}

function do_page_delete(int $id): void
{
    $u = require_login();
    csrf_check();
    $page = own_page($u, $id);
    if (!$page) {
        http_response_code(404);
        return;
    }
    page_delete($page);
    flash('ok', 'Page "' . $page['name'] . '" was deleted.');
    redirect('/app/pages');
}

function do_page_save(int $id = 0): void
{
    $u = require_login();
    csrf_check();
    $page = null;
    if ($id) {
        $page = own_page($u, $id);
        if (!$page) {
            http_response_code(404);
            return;
        }
    }
    $src = (!$page && !empty($_POST['copy_from'])) ? own_page($u, (int)$_POST['copy_from']) : null;
    $p = fn(string $k) => trim((string)($_POST[$k] ?? ''));
    $prevRef = $page ? (string)$page['chat_ref'] : '';
    $errors = [];
    $name = clip($p('name'), 150);
    if ($name === '') {
        $errors[] = 'Give the page a name.';
    }
    $status = in_array($p('status'), ['draft', 'live', 'paused'], true) ? $p('status') : 'draft';
    $template = $p('template') === 'custom' ? 'custom' : 'channel';
    $pixel = $p('pixel_id');
    if ($pixel !== '' && !valid_pixel_id($pixel)) {
        $errors[] = 'Pixel ID should be digits only.';
    }
    $event = $p('event_name') ?: 'Lead';
    if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{1,39}$/', $event)) {
        $errors[] = 'Event name can use letters, numbers and underscores.';
    }
    $testCode = strtoupper($p('test_event_code'));
    if ($testCode !== '' && !preg_match('/^[A-Z0-9]{3,30}$/', $testCode)) {
        $errors[] = 'Test event code looks wrong. Copy it from Events Manager, Test events.';
    }
    $joinLink = $p('join_link');
    if ($joinLink !== '' && safe_join_link($joinLink) === '') {
        $errors[] = 'Telegram link should look like https://t.me/yourchannel';
    }
    $html = (string)($_POST['custom_html'] ?? '');
    if (strlen($html) > 600000) {
        $errors[] = 'Your HTML is too large (600 KB limit).';
    }
    if ($template === 'custom' && trim($html) === '' && $status === 'live') {
        $errors[] = 'Paste your HTML or switch to the built-in template.';
    }
    if ($template === 'channel' && $status === 'live' && safe_join_link($joinLink) === '') {
        $errors[] = 'Add your Telegram link before going live.';
    }
    $q = page_quota((int)$u['account_id']);
    if (!$page && $q['full']) {
        $errors[] = page_limit_message($q);
    } elseif ($page && $page['status'] === 'paused' && $status !== 'paused' && $q['full']) {
        $errors[] = 'Your plan allows ' . $q['limit'] . ' pages at a time, and all of them are in use. Delete or pause another page first, or email ' . support_email() . ' to get more.';
    }
    $slug = '';
    if (!$page) {
        $slug = strtolower($p('slug'));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{2,29}$/', $slug) || in_array($slug, RESERVED_SLUGS, true)) {
            $errors[] = 'Choose another address (3 to 30 letters, numbers or dashes).';
        } elseif (db_one('SELECT id FROM pages WHERE slug=?', [$slug])) {
            $errors[] = 'That address is taken. Try another.';
        }
    }
    $botToken = $p('bot_token');
    if ($botToken !== '' && !tg_token_looks_valid($botToken)) {
        $errors[] = 'That bot token does not look right. Copy it again from BotFather.';
    }
    if ($errors) {
        foreach ($errors as $er) {
            flash('bad', $er);
        }
        $_SESSION['form_old'] = $_POST;
        redirect($page ? '/app/pages/' . $page['id'] : '/app/pages/new' . ($src ? '?copy=' . (int)$src['id'] : ''));
    }

    $cdata = lp_content_from_post();
    $cdata['image'] = lp_safe_image((string)($_POST['image_current'] ?? ''));
    if (!empty($_POST['remove_image'])) {
        $cdata['image'] = '';
    }
    $up = lp_upload_image($page ? (string)$page['slug'] : $slug);
    if (!empty($up['error'])) {
        flash('bad', $up['error']);
    } elseif (!empty($up['url'])) {
        $cdata['image'] = $up['url'];
    }
    if ($template === 'custom' && trim($html) !== '' && !preg_match('~t\.me/|telegram\.me/|telegram\.dog/|data-lp-join|tg://~i', $html)) {
        flash('info', 'Your HTML has no Telegram link. Add a link to your t.me address, or put data-lp-join on your button, so visitors get a personal invite link.');
    }
    $content = json_encode($cdata, JSON_UNESCAPED_UNICODE);
    $row = [
        'name' => $name, 'status' => $status, 'template' => $template, 'content_json' => $content, 'custom_html' => $html,
        'pixel_id' => $pixel, 'test_event_code' => $testCode, 'event_name' => $event, 'chat_ref' => clip($p('chat_ref'), 110),
        'event_on' => $p('event_on') === 'request' ? 'request' : 'join',
        'join_mode' => in_array($p('join_mode'), ['direct', 'auto'], true) ? $p('join_mode') : 'request',
        'updated_at' => now_utc(),
    ];
    $capi = $p('capi_token');
    if ($capi !== '') {
        $row['capi_token_enc'] = enc($capi);
    } elseif ($src && $src['capi_token_enc']) {
        $row['capi_token_enc'] = $src['capi_token_enc'];
    }
    if ($src && $botToken === '' && $src['bot_token_enc']) {
        $row += ['bot_token_enc' => $src['bot_token_enc'], 'bot_id' => $src['bot_id'], 'bot_username' => $src['bot_username']];
        if ($row['chat_ref'] === (string)$src['chat_ref'] && $src['chat_id']) {
            $row += ['chat_id' => $src['chat_id'], 'chat_title' => $src['chat_title']];
        }
    }
    if ($page) {
        db_update('pages', (int)$page['id'], $row);
        $pageId = (int)$page['id'];
    } else {
        $row += ['account_id' => $u['account_id'], 'slug' => $slug, 'webhook_key' => random_hex(16), 'webhook_secret' => random_hex(24), 'created_at' => now_utc()];
        $pageId = db_insert('pages', $row);
    }
    $page = db_one('SELECT * FROM pages WHERE id=?', [$pageId]);
    $risky = lp_risky_terms(lp_page_text($page));
    db_update('pages', $pageId, ['flag_note' => clip(implode(', ', $risky), 290)]);
    if ($risky) {
        flash('info', 'Heads up: your page has wording that often breaks Meta ad rules or Indian law (' . implode(', ', $risky) . '). Meta may reject ads that link to it. Please rewrite it.');
    }

    // Telegram wiring
    $token = '';
    if ($botToken !== '') {
        $me = tg_get_me($botToken);
        if (!$me['ok']) {
            flash('bad', 'Telegram did not accept that bot token: ' . $me['error']);
        } else {
            db_update('pages', $pageId, ['bot_token_enc' => enc($botToken), 'bot_id' => (int)$me['result']['id'], 'bot_username' => clip((string)($me['result']['username'] ?? ''), 70)]);
            $page = db_one('SELECT * FROM pages WHERE id=?', [$pageId]);
            $token = $botToken;
        }
    } elseif ($page['bot_token_enc']) {
        $token = page_bot_token($page);
    }
    if ($token !== '') {
        $ref = (string)$page['chat_ref'];
        if ($ref !== '' && (empty($page['chat_id']) || $ref !== $prevRef || $botToken !== '')) {
            $ch = tg_resolve_chat($token, $ref);
            if ($ch['ok']) {
                db_update('pages', $pageId, ['chat_id' => (int)$ch['result']['id'], 'chat_title' => clip((string)($ch['result']['title'] ?? ''), 180)]);
            } else {
                flash('info', 'Could not read the channel yet (' . ($ch['error'] ?? 'unknown') . '). Add the bot as an admin, then save again.');
            }
        } elseif ($ref === '' && empty($page['chat_id'])) {
            flash('info', 'No channel yet. Add the bot as an admin of your channel and we will detect it.');
        }
        $page = db_one('SELECT * FROM pages WHERE id=?', [$pageId]);
        $w = tg_set_webhook($token, page_webhook_url($page), (string)$page['webhook_secret']);
        if ($w['ok']) {
            db_update('pages', $pageId, ['webhook_set_at' => now_utc()]);
        } else {
            flash('bad', 'Could not connect the Telegram webhook: ' . $w['error']);
        }
    }
    flash('ok', $src ? 'Page copied. Check the details, then set it live when ready.' : 'Saved.');
    redirect('/app/pages/' . $pageId);
}

/* ======================================================= joins */
function page_joins(): void
{
    $u = require_login();
    $pages = account_pages((int)$u['account_id']);
    $ids = array_map(fn($p) => (int)$p['id'], $pages);
    $jf = join_filter_param();
    layout_start('Joins', 'joins', '<form method="get" style="display:flex;gap:10px;flex-wrap:wrap">' . join_filter_select($jf) . '<button class="btn ghost sm" type="submit">Apply</button></form>');
    echo '<div class="card" style="padding-bottom:12px"><div class="scroll"><table style="min-width:640px"><thead><tr><th>When</th><th>Page</th><th>Campaign</th><th>Matched</th><th>Meta</th></tr></thead><tbody>';
    $rows = $ids ? db_all('SELECT j.*, p.name pname, v.utm_campaign FROM joins j JOIN pages p ON p.id=j.page_id LEFT JOIN visitors v ON v.id=j.visitor_id WHERE j.page_id IN (' . in_clause($ids) . ')' . join_filter_sql($jf, 'j') . ' ORDER BY j.id DESC LIMIT 200', $ids) : [];
    if (!$rows) {
        echo '<tr><td colspan="5" class="muted">' . ($jf === 'all' ? 'No joins yet.' : 'No joins of this type.') . '</td></tr>';
    }
    foreach ($rows as $r) {
        echo '<tr><td>' . e(to_local($r['joined_at'], 'd M, H:i')) . '</td><td>' . e($r['pname']) . '</td><td>' . e($r['utm_campaign'] ?: '–') . '</td><td>'
            . ((int)$r['matched'] ? 'Yes' : 'No') . '</td><td>' . status_chip($r['sent_status']) . ($r['last_error'] && $r['sent_status'] !== 'sent' ? ' <span class="muted" style="font-size:13px">' . e($r['last_error']) . '</span>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div></div><p class="muted">Showing the latest 200' . ($jf === 'all' ? '' : ' (' . e(LP_JOIN_FILTERS[$jf]) . ')') . '. Times are in India time. "Without a bot link" means the person joined the channel through a link that did not come from your JoinPath page, so there is no ad visit to match and nothing is sent to Meta.</p>';
    layout_end();
}

/* ======================================================= reconciliation */
function page_reconciliation(): void
{
    $u = require_login();
    $pages = account_pages((int)$u['account_id']);
    $ids = array_map(fn($p) => (int)$p['id'], $pages);
    $days = (int)($_GET['days'] ?? 7);
    $days = in_array($days, [7, 14, 30], true) ? $days : 7;
    $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);
    $rows = $ids ? db_all('SELECT joined_at, sent_status, matched FROM joins WHERE page_id IN (' . in_clause($ids) . ') AND joined_at>=?', array_merge($ids, [$since])) : [];
    $d = [];
    $tot = ['j' => 0, 's' => 0, 'u' => 0, 'f' => 0];
    foreach ($rows as $r) {
        $k = local_day($r['joined_at']);
        $d[$k] = $d[$k] ?? ['j' => 0, 's' => 0];
        $d[$k]['j']++;
        $tot['j']++;
        if ($r['sent_status'] === 'sent') {
            $d[$k]['s']++;
            $tot['s']++;
        }
        if (!(int)$r['matched']) {
            $tot['u']++;
        } elseif ($r['sent_status'] === 'failed' || $r['sent_status'] === 'pending') {
            $tot['f']++;
        }
    }
    $labels = $vj = $vs = [];
    $tableRows = '';
    $list = last_days($days);
    foreach ($list as $day) {
        $labels[] = day_label($day);
        $j = $d[$day]['j'] ?? 0;
        $s = $d[$day]['s'] ?? 0;
        $vj[] = $j;
        $vs[] = $s;
    }
    foreach (array_reverse($list) as $day) {
        $j = $d[$day]['j'] ?? 0;
        $s = $d[$day]['s'] ?? 0;
        $tableRows .= '<tr><td>' . e(day_label($day)) . '</td><td class="r">' . $j . '</td><td class="r">' . $s . '</td><td class="r">' . ($j - $s) . '</td><td class="r">' . ($j ? round(($j - $s) / $j * 100, 1) . '%' : '–') . '</td></tr>';
    }
    $gapPct = $tot['j'] ? round(($tot['j'] - $tot['s']) / $tot['j'] * 100, 1) : 0;
    layout_start('Reconciliation', 'reconciliation', '<form method="get"><select name="days" aria-label="Range" style="width:auto" onchange="this.form.submit()">'
        . implode('', array_map(fn($k) => '<option value="' . $k . '"' . ($k === $days ? ' selected' : '') . '>Last ' . $k . ' days</option>', [7, 14, 30])) . '</select></form>');
    echo '<p class="muted" style="margin:-8px 0 0">Your joins against what was sent to Meta. Ads Manager numbers are added when you connect your ad account (coming next).</p>';
    echo '<div class="grid g4">' . kpi_card('Telegram joins', number_format($tot['j']), 'Counted from your bot', 'users', 'join')
        . kpi_card('Sent to Meta', number_format($tot['s']), ($tot['j'] - $tot['s']) . ' not sent', 'send', 'sent')
        . kpi_card('Joined without a link', number_format($tot['u']), 'Counted, never sent', 'link', 'click')
        . kpi_card('Not sent', $gapPct . '%', $tot['f'] . ' still retrying or failed', 'scale', 'bad') . '</div>';
    echo '<div class="split"><div class="a"><div class="card"><div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:16px"><h2 style="margin:0">Daily comparison</h2>'
        . legend_html([['Telegram joins', 'var(--c-join)', false], ['Sent to Meta', 'var(--c-sent)', true]]) . '</div>'
        . svg_line_chart($labels, [['values' => $vj, 'color' => 'var(--c-join)'], ['values' => $vs, 'color' => 'var(--c-sent)', 'dashed' => true]], 'Daily Telegram joins versus joins sent to Meta', 760, 260) . '</div>'
        . '<div class="card" style="padding-bottom:12px"><h2>Day by day</h2><div class="scroll"><table style="min-width:480px"><thead><tr><th>Day</th><th class="r">Telegram joins</th><th class="r">Sent to Meta</th><th class="r">Not sent</th><th class="r">Not sent (%)</th></tr></thead><tbody>'
        . $tableRows . '</tbody></table></div></div></div>'
        . '<div class="b"><div class="card"><h2>Why a join may not be sent</h2><p class="muted" style="margin:0 0 12px">A join is sent only when we know which ad visit it came from.</p>'
        . '<p style="margin:0 0 12px"><strong>' . $tot['u'] . '</strong> joined through a link that did not come from your page, so there is no ad to match.</p>'
        . '<p style="margin:0"><strong>' . $tot['f'] . '</strong> are waiting to be retried or failed. Open <a href="/app/health" style="text-decoration:underline">Setup health</a> to see why.</p></div></div></div>';
    layout_end();
}

/* ======================================================= health */
function page_health(): void
{
    $u = require_login();
    $pages = account_pages((int)$u['account_id']);
    layout_start('Setup health', 'health');
    if (!$pages) {
        echo '<div class="card"><p class="muted">Add a page first.</p><a class="btn" href="/app/pages/new">Add a page</a></div>';
        layout_end();
        return;
    }
    $pid = (int)($_GET['page'] ?? $pages[0]['id']);
    $page = own_page($u, $pid) ?: $pages[0];
    echo '<form method="get" style="max-width:360px"><label for="pg">Page</label><select id="pg" name="page" onchange="this.form.submit()">';
    foreach ($pages as $p) {
        echo '<option value="' . $p['id'] . '"' . ((int)$p['id'] === (int)$page['id'] ? ' selected' : '') . '>' . e($p['name']) . '</option>';
    }
    echo '</select></form>';
    $hc = health_get((int)$page['id']);
    $pass = 0;
    foreach (HEALTH_KEYS as $k => $_) {
        if (($hc[$k]['status'] ?? '') === 'ok') {
            $pass++;
        }
    }
    echo '<div class="split"><div class="a"><div class="card"><div style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap"><div><div class="muted" style="font-weight:500">Checks passing</div><div class="num" style="font-size:44px;margin-top:6px">'
        . $pass . ' of ' . count(HEALTH_KEYS) . '</div></div>'
        . '<form method="post" action="/app/health/run">' . csrf_field() . '<input type="hidden" name="page" value="' . $page['id'] . '"><button class="btn ghost" type="submit">Run all checks</button></form></div></div>'
        . '<div class="card"><h2>Setup checks</h2>';
    foreach (HEALTH_KEYS as $k => $label) {
        $r = $hc[$k] ?? null;
        $st = $r ? $r['status'] : 'warn';
        $chipLabel = ['ok' => 'Passing', 'warn' => 'Needs a look', 'bad' => 'Failing'][$st] ?? 'Not checked';
        echo '<div class="check"><div style="display:flex;gap:16px;align-items:flex-start;flex:1 1 320px"><div style="padding-top:2px">' . ($r ? chip($st, $chipLabel) : chip('mute', 'Not checked')) . '</div>'
            . '<div><div class="t">' . e($label) . '</div><div class="muted" style="font-size:14px;margin-top:4px">' . e($r ? $r['detail'] : 'Press "Run all checks".') . '</div></div></div></div>';
    }
    echo '</div></div><div class="b"><div class="card"><h2>Test event</h2><p class="muted" style="margin-top:-8px">Sends one event to your Pixel with your test code. It appears in Events Manager under Test events within a few seconds.</p>'
        . '<form method="post" action="/app/health/test">' . csrf_field() . '<input type="hidden" name="page" value="' . $page['id'] . '"><button class="btn" type="submit" style="width:100%">Send test event</button></form>';
    if ($page['last_test_at']) {
        echo '<div style="margin-top:20px;display:flex;justify-content:space-between;align-items:center"><strong>Last result</strong><span class="muted">' . e(ago($page['last_test_at'])) . '</span></div><div style="margin-top:10px">'
            . ((int)$page['last_test_ok'] ? chip('ok', 'Received by Meta') : chip('bad', 'Failed')) . '</div>'
            . ($page['last_test_msg'] ? '<p class="muted" style="font-size:14px">' . e($page['last_test_msg']) . '</p>' : '');
    }
    echo '</div></div></div>';
    layout_end();
}

function do_health_run(): void
{
    $u = require_login();
    csrf_check();
    $page = own_page($u, (int)($_POST['page'] ?? 0));
    if ($page) {
        health_run_all($page);
        flash('ok', 'Checks finished.');
    }
    redirect('/app/health?page=' . (int)($_POST['page'] ?? 0));
}

function do_health_test(): void
{
    $u = require_login();
    csrf_check();
    $page = own_page($u, (int)($_POST['page'] ?? 0));
    if ($page) {
        if (!rate_hit('test:' . $page['id'], 10, 600)) {
            flash('bad', 'Too many test events. Wait a few minutes.');
        } else {
            $r = health_send_test_event($page);
            flash($r['ok'] ? 'ok' : 'bad', $r['ok'] ? 'Test event sent. Check Events Manager, Test events.' : 'Meta said: ' . $r['msg']);
            health_run_all(db_one('SELECT * FROM pages WHERE id=?', [$page['id']]));
        }
    }
    redirect('/app/health?page=' . (int)($_POST['page'] ?? 0));
}

/* ======================================================= account */
function page_support(): void
{
    require_login();
    layout_start('Support', 'support');
    echo '<div class="card" style="max-width:560px"><h2>Need help?</h2><p class="muted" style="margin-top:-8px">Write to us on Telegram. It is the fastest way to reach us.</p>'
        . '<div style="display:flex;gap:10px;flex-wrap:wrap;margin:16px 0 8px">'
        . '<a class="btn" href="' . e(support_telegram_url()) . '" target="_blank" rel="noopener">Message us on Telegram</a>'
        . '<a class="btn ghost" href="' . e(support_channel_url()) . '" target="_blank" rel="noopener">Join our Telegram channel</a></div>'
        . '<p class="help" style="margin:12px 0 0">Direct message: @' . e(support_telegram()) . '. The channel has updates and offers.</p>'
        . '<p class="help" style="margin:8px 0 0">You can also email <a href="mailto:' . e(support_email()) . '" style="text-decoration:underline">' . e(support_email()) . '</a>.</p></div>';
    layout_end();
}

function page_howto(): void
{
    require_login();
    layout_start('How to use', 'howto');
    $v = '1';
    $ch = [[0, 'Intro and how it works', 'How it works'], [33, 'What you need', 'What you need'], [53, 'Log in and open Pages', 'Log in'], [77, 'Page name and address', 'Basics'], [91, 'Connect Meta', 'Meta'],
        [104, 'Connect Telegram and join settings', 'Telegram'], [132, 'Built-in page designs', 'Design'], [143, 'Your own HTML page', 'Custom HTML'], [191, 'Save, Setup health and go live', 'Go live'],
        [230, 'The link to use in your ad', 'Ad link'], [251, 'Joins and Reconciliation', 'Reports'], [278, 'Common mistakes', 'Mistakes']];
    echo '<div class="card" style="max-width:1000px"><h2>Watch: set up JoinPath step by step</h2>'
        . '<p class="muted" style="margin-top:-8px">About 5 minutes. The video is in Hindi, with Hinglish captions on the screen.</p>'
        . '<video id="howto-video" controls preload="metadata" playsinline poster="/assets/joinpath-how-to-use.jpg?v=' . $v . '" style="width:100%;border-radius:12px;background:#0a0f1e;display:block;margin:14px 0 4px">'
        . '<source src="/assets/joinpath-how-to-use.mp4?v=' . $v . '" type="video/mp4">Your browser cannot play this video.</video>'
        . '<p class="help" style="margin:8px 0 6px">Jump to a part:</p><div style="display:flex;flex-wrap:wrap;gap:8px">';
    foreach ($ch as [$t, $title, $short]) {
        echo '<button type="button" class="btn ghost" style="padding:6px 12px;font-size:13px" data-t="' . (int)$t . '" title="' . e($title) . '">' . e(sprintf('%d:%02d', intdiv($t, 60), $t % 60)) . ' · ' . e($short) . '</button>';
    }
    echo '</div></div>';
    echo '<div class="card" style="max-width:1000px"><h2>Using your own HTML page</h2>'
        . '<p class="muted" style="margin-top:-8px">On the page form, open <b>Page design</b>, choose <b>My own HTML</b>, then load your .html file or paste the code. Three rules:</p>'
        . '<ol style="margin:12px 0 0 20px;padding:0;line-height:1.7">'
        . '<li>Link your button to your t.me address, or add <code>data-lp-join</code> to any button or link. JoinPath swaps in a personal invite link for each visitor.</li>'
        . '<li>Images and fonts must be online, with full <code>https://</code> addresses. Files on your computer will not load.</li>'
        . '<li>Remove your own Pixel code. JoinPath adds the Pixel you saved on the page and removes any other.</li></ol>'
        . '<p class="help" style="margin-top:12px">Keep the file under 600 KB. After you save, press <b>View page</b> to check it, then run <b>Setup health</b>.</p></div>';
    echo '<div class="card" style="max-width:1000px"><h2>Still stuck?</h2><p class="muted" style="margin-top:-8px">Write to us on Telegram or open the Support page.</p>'
        . '<a class="btn" href="/app/support">Open Support</a></div>';
    echo '<script>(function(){var v=document.getElementById("howto-video");if(!v)return;document.querySelectorAll("[data-t]").forEach(function(b){b.addEventListener("click",function(){v.currentTime=parseInt(b.getAttribute("data-t"),10)||0;var p=v.play();if(p&&p.catch)p.catch(function(){});v.scrollIntoView({behavior:"smooth",block:"center"})})})})();</script>';
    layout_end();
}

function page_account(): void
{
    $u = require_login();
    layout_start('Account', 'account');
    if (!$u['is_admin']) {
        $pi = plan_info(['status' => $u['account_status'] ?? 'active', 'paid_until' => $u['paid_until'] ?? null, 'renewed_at' => $u['renewed_at'] ?? null]);
        if ($pi['state'] !== 'none') {
            echo '<div class="card" style="max-width:520px"><h2>Your plan</h2><div style="margin-bottom:12px">' . plan_state_chip($pi) . '</div>'
                . '<dl class="kv"><dt>Last renewed</dt><dd>' . e($pi['renewed'] !== '' ? ymd_label($pi['renewed']) . ' ' . date('Y', strtotime($pi['renewed'] . ' 12:00:00 UTC')) : '–') . '</dd>'
                . '<dt>Plan ends</dt><dd>' . e($pi['end'] !== '' ? ymd_label($pi['end']) . ' ' . date('Y', strtotime($pi['end'] . ' 12:00:00 UTC')) : '–') . ' · ' . e(plan_days_text($pi)) . '</dd>'
                . '<dt>After it ends</dt><dd>Pages stay online for ' . LP_GRACE_DAYS . ' more days, then go offline until you renew. Your data is kept.</dd></dl>'
                . '<a class="btn" href="' . e(buy_url()) . '" target="_blank" rel="noopener">Renew plan</a>'
                . '<p class="help" style="margin-top:12px">After you pay, fill the short form on the page you land on. We check the payment and extend your plan, usually the same day.</p></div>';
        }
    }
    $q = page_quota((int)$u['account_id']);
    if (!$q['unlimited']) {
        echo '<div class="card" style="max-width:520px"><h2>Pages</h2><p style="margin:0">' . $q['used'] . ' of ' . $q['limit'] . ' pages in use</p><p class="help" style="margin-top:6px">Live and draft pages count, paused pages do not. Need more? Email ' . e(support_email()) . '.</p></div>';
    }
    if (!$u['is_admin'] && empty($u['is_manager'])) {
        echo '<div class="card" style="max-width:520px"><h2>Page branding</h2><form method="post" action="/app/account">' . csrf_field()
            . '<label style="display:flex;gap:10px;align-items:flex-start;cursor:pointer;margin:0;font-weight:400"><input type="checkbox" name="hide_branding" value="1"' . (!empty($u['hide_branding']) ? ' checked' : '') . ' style="width:auto;margin:3px 0 0">'
            . '<span>Hide &ldquo;Built with JoinPath&rdquo; on my pages</span></label>'
            . '<p class="help" style="margin:8px 0 12px">Applies to all your pages. A small &ldquo;Report abuse&rdquo; link stays at the bottom.</p>'
            . '<button class="btn" name="do" value="branding" type="submit">Save</button></form></div>';
    }
    echo '<div class="card" style="max-width:520px"><h2>Change password</h2><form method="post" action="/app/account">' . csrf_field()
        . '<input type="text" name="username" value="' . e($u['email']) . '" autocomplete="username" readonly tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;opacity:0">'
        . '<div class="field"><label for="cur">Current password</label><input id="cur" name="current" type="password" autocomplete="current-password" required></div>'
        . '<div class="field"><label for="new">New password</label><input id="new" name="new" type="password" autocomplete="new-password" minlength="10" required><div class="help">At least 10 characters.</div></div>'
        . '<button class="btn" type="submit">Update password</button></form></div>'
        . '<div class="card" style="max-width:520px"><h2>Your account</h2><p style="margin:0">' . e($u['account_name']) . '</p><p class="muted" style="margin:4px 0 0">' . e($u['email']) . '</p></div>';
    layout_end();
}

function do_account(): void
{
    $u = require_login();
    csrf_check();
    if (($_POST['do'] ?? '') === 'branding') {
        if (!$u['is_admin'] && empty($u['is_manager'])) {
            db_update('accounts', (int)$u['account_id'], ['hide_branding' => !empty($_POST['hide_branding']) ? 1 : 0]);
            flash('ok', !empty($_POST['hide_branding']) ? 'Branding is hidden on your pages.' : 'Branding is shown on your pages.');
        }
        redirect('/app/account');
    }
    $cur = (string)($_POST['current'] ?? '');
    $new = (string)($_POST['new'] ?? '');
    if (!password_verify($cur, $u['password_hash'])) {
        flash('bad', 'Current password is not right.');
    } elseif (strlen($new) < 10) {
        flash('bad', 'Use at least 10 characters.');
    } else {
        db_update('users', (int)$u['id'], ['password_hash' => password_hash($new, PASSWORD_DEFAULT)]);
        $keep = !empty($_COOKIE['lp_rm']);
        remember_forget_user((int)$u['id']);          // other devices must sign in again with the new password
        if ($keep) {
            remember_issue((int)$u['id']);
        }
        flash('ok', 'Password updated.');
    }
    redirect('/app/account');
}

/* ======================================================= page design helpers */
function lp_content_from_post(): array
{
    $p = fn(string $k) => trim((string)($_POST[$k] ?? ''));
    return [
        'layout' => isset(LP_LAYOUTS[$p('layout')]) ? $p('layout') : 'classic',
        'headline' => clip($p('headline') ?: 'Join our Telegram channel', 120),
        'sub' => clip($p('sub'), 240),
        'badge' => clip($p('badge'), 40),
        'bullets' => implode("\n", lp_bullets((string)($_POST['bullets'] ?? ''))),
        'button' => clip($p('button') ?: 'Join on Telegram', 40),
        'join_link' => $p('join_link'),
        'note' => clip($p('note'), 90),
        'members' => clip($p('members'), 40),
        'accent' => valid_hex_color($p('accent')),
        'footer' => clip($p('footer'), 240),
        'image' => '',
    ];
}

/** Optional image upload. Returns ['none'=>true] | ['url'=>..] | ['error'=>..]. */
function lp_upload_image(string $slug): array
{
    $f = $_FILES['image_file'] ?? null;
    if (!$f || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['none' => true];
    }
    $err = (int)$f['error'];
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int)$f['size'] > 2 * 1024 * 1024) {
        return ['error' => 'That image is too big. Use a file under 2 MB.'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return ['error' => 'The image did not upload. Try again.'];
    }
    $info = @getimagesize($f['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif'];
    if (defined('IMAGETYPE_WEBP')) {
        $types[IMAGETYPE_WEBP] = 'webp';
    }
    if (!$info || !isset($types[$info[2]])) {
        return ['error' => 'Use a JPG, PNG or WebP image.'];
    }
    if ($info[0] > 5000 || $info[1] > 5000) {
        return ['error' => 'That image is very large in pixels. Resize it under 3000 px wide.'];
    }
    $dir = (string)cfg('uploads_dir', dirname(LP_ROOT) . '/joinpath.in/u');
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return ['error' => 'Could not create the uploads folder.'];
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, 'Options -Indexes -ExecCGI' . "\n" . '<FilesMatch "\.(php|phtml|phar|pl|py|cgi|sh)$">' . "\n" . 'Require all denied' . "\n" . '</FilesMatch>' . "\n");
    }
    $name = preg_replace('/[^a-z0-9-]/', '', $slug) . '-' . random_hex(5) . '.' . $types[$info[2]];
    $dest = $dir . '/' . $name;
    $ok = is_uploaded_file($f['tmp_name']) ? move_uploaded_file($f['tmp_name'], $dest) : (!empty($GLOBALS['LP_TESTING']) && copy($f['tmp_name'], $dest));
    if (!$ok) {
        return ['error' => 'Could not save the image.'];
    }
    @chmod($dest, 0644);
    return ['url' => 'https://' . $slug . '.' . cfg('pages_domain', 'joinpath.in') . '/u/' . $name];
}

function page_tpl(): void
{
    require_login();
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: frame-ancestors 'self'");
    $k = (string)($_GET['l'] ?? 'classic');
    $c = lp_sample_content();
    $c['layout'] = isset(LP_LAYOUTS[$k]) ? $k : 'classic';
    if ($c['layout'] === 'profile') {
        $c['headline'] = 'Daily Learning';
    }
    header('Content-Type: text/html; charset=utf-8');
    echo render_builtin($c);
}

function render_builtin_preview(array $c): string
{
    $data = '';
    if (strpos((string)$c['image'], 'data:image/') === 0) {
        $data = (string)$c['image'];
        $c['image'] = 'https://preview.invalid/img';
    }
    $html = render_builtin($c);
    return $data !== '' ? str_replace('https://preview.invalid/img', $data, $html) : $html;
}

function do_preview(): void
{
    require_login();
    csrf_check();
    header('Content-Type: text/html; charset=utf-8');
    if (($_POST['template'] ?? '') === 'custom') {
        $h = (string)($_POST['custom_html'] ?? '');
        echo strlen($h) > 600000 ? '<p>Too large</p>' : ($h !== '' ? $h : '<p style="font-family:sans-serif;padding:24px;color:#555B6A">Paste or load your HTML to see it here.</p>');
        return;
    }
    $c = lp_content_from_post();
    $c['image'] = lp_safe_image((string)($_POST['image_current'] ?? ''));
    if (!empty($_POST['remove_image'])) {
        $c['image'] = '';
    }
    $f = $_FILES['image_file'] ?? null;
    if ($f && (int)$f['error'] === UPLOAD_ERR_OK && (int)$f['size'] <= 2 * 1024 * 1024) {
        $info = @getimagesize($f['tmp_name']);
        $ok = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF];
        if (defined('IMAGETYPE_WEBP')) {
            $ok[] = IMAGETYPE_WEBP;
        }
        if ($info && in_array($info[2], $ok, true)) {
            $c['image'] = 'data:' . $info['mime'] . ';base64,' . base64_encode((string)file_get_contents($f['tmp_name']));
        }
    }
    echo render_builtin_preview($c);
}

function lp_design_editor(array $c, string $template, string $customHtml): string
{
    $f = function (string $label, string $name, string $val, string $help = '', string $ph = '', string $type = 'text') {
        return '<div class="field"><label for="f_' . $name . '">' . e($label) . '</label><input id="f_' . $name . '" name="' . $name . '" type="' . $type . '" value="' . e($val) . '"'
            . ($ph !== '' ? ' placeholder="' . e($ph) . '"' : '') . ' autocomplete="off">' . ($help !== '' ? '<div class="help">' . $help . '</div>' : '') . '</div>';
    };
    $tpl = $template === 'custom' ? 'custom' : 'channel';
    $h = '<div class="split" style="margin-top:24px"><div class="a"><div class="card"><h2>Page design</h2>'
        . '<div class="seg" role="radiogroup" aria-label="Page type"><label class="segopt"><input type="radio" name="template" value="channel"' . ($tpl === 'channel' ? ' checked' : '') . '><span>Built-in design</span></label>'
        . '<label class="segopt"><input type="radio" name="template" value="custom"' . ($tpl === 'custom' ? ' checked' : '') . '><span>My own HTML</span></label></div>';

    $h .= '<div id="sec-built"' . ($tpl === 'custom' ? ' hidden' : '') . '>';
    $h .= '<div class="field"><label for="preset">Start from an example (optional)</label><select id="preset"><option value="">Choose an example text</option>';
    foreach (lp_presets() as $k => $pr) {
        $h .= '<option value="' . e($k) . '">' . e($pr[0]) . '</option>';
    }
    $h .= '</select><div class="help">Fills in the words. You can change everything after.</div></div>';
    $h .= '<label>Design</label><div class="tpls">';
    foreach (LP_LAYOUTS as $k => $meta) {
        $h .= '<label class="tplc"><input type="radio" name="layout" value="' . e($k) . '"' . ($c['layout'] === $k ? ' checked' : '') . '><span class="tplb">'
            . '<span class="thumb"><iframe src="/app/tpl?l=' . e($k) . '" loading="lazy" tabindex="-1" title="" aria-hidden="true"></iframe></span>'
            . '<span class="tn">' . e($meta[0]) . '</span><span class="td">' . e($meta[1]) . '</span></span></label>';
    }
    $h .= '</div><div style="height:20px"></div>'
        . $f('Headline', 'headline', (string)$c['headline']) . $f('Sub text', 'sub', (string)$c['sub'])
        . $f('Small badge (optional)', 'badge', (string)$c['badge'], '', 'Free to join')
        . '<div class="field"><label for="f_bullets">What they get (one per line, up to 6)</label><textarea id="f_bullets" name="bullets" style="min-height:120px">' . e((string)$c['bullets']) . '</textarea></div>'
        . $f('Button text', 'button', (string)$c['button'])
        . $f('Telegram link', 'join_link', (string)$c['join_link'], 'Your normal t.me link. Each visitor gets a personal one-time link instead.', 'https://t.me/yourchannel', 'url')
        . $f('Line under the button (optional)', 'note', (string)$c['note'], '', 'Free. No spam.')
        . $f('Members line (optional)', 'members', (string)$c['members'], 'Only write a number that is true.', '12,000+ members')
        . '<div class="field"><label for="f_accent">Main colour</label><input id="f_accent" name="accent" type="color" value="' . e(valid_hex_color((string)$c['accent'])) . '" style="width:84px;min-height:48px;padding:4px"></div>'
        . '<div class="field"><label for="f_image_file">Picture or logo (optional)</label><input id="f_image_file" name="image_file" type="file" accept="image/jpeg,image/png,image/webp,image/gif">'
        . '<div class="help">JPG, PNG or WebP under 2 MB. Used as the picture, or as the round logo in "Channel profile".</div>';
    if ($c['image'] !== '') {
        $h .= '<div style="margin-top:10px;display:flex;align-items:center;gap:12px"><img src="' . e($c['image']) . '" alt="" style="height:56px;border-radius:8px;border:1px solid var(--line)"> <label style="margin:0;font-weight:500"><input type="checkbox" name="remove_image" value="1"> Remove picture</label></div>';
    }
    $h .= '<input type="hidden" name="image_current" value="' . e((string)$c['image']) . '"></div>'
        . $f('Small print at the bottom (optional)', 'footer', (string)$c['footer'], 'Good place for a disclaimer.')
        . '</div>';

    $h .= '<div id="sec-custom"' . ($tpl === 'channel' ? ' hidden' : '') . '>'
        . '<div class="field"><label for="htmlfile">Load an .html file</label><input id="htmlfile" type="file" accept=".html,.htm,text/html"><div class="help">Or paste the code below. One single file works best.</div></div>'
        . '<div class="field"><label for="f_custom_html">Your HTML</label><textarea id="f_custom_html" name="custom_html" class="mono" style="min-height:260px" placeholder="&lt;!doctype html&gt;...">' . e($customHtml) . '</textarea></div>'
        . '<div class="flash info" style="font-size:14px;font-weight:400"><strong>For it to work well:</strong><br>'
        . '1. Link your button to your t.me address, or add <span class="mono">data-lp-join</span> to any button. We swap in a personal invite link.<br>'
        . '2. Images and fonts must be online with full <span class="mono">https://</span> addresses. Files on your computer will not load.<br>'
        . '3. Remove your own Pixel code. We add the Pixel you saved above and remove any other one.</div>'
        . '</div></div></div>';

    $h .= '<div class="b"><div class="card pvcard"><h2>Preview</h2><div class="phone"><iframe id="pv" title="Page preview" sandbox="" referrerpolicy="no-referrer"></iframe></div>'
        . '<p class="muted" style="font-size:13px;margin:10px 0 0">Shows how it looks on a phone. Save to publish changes.</p></div></div></div>';

    $presets = [];
    foreach (lp_presets() as $k => $pr) {
        $presets[$k] = $pr[1];
    }
    $h .= '<script>(function(){var form=document.getElementById("pageform"),pv=document.getElementById("pv"),t=null;'
        . 'var PRESETS=' . json_encode($presets, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';'
        . 'function mode(){var m=form.querySelector("input[name=template]:checked").value;document.getElementById("sec-built").hidden=m!=="channel";document.getElementById("sec-custom").hidden=m!=="custom";}'
        . 'function render(){var fd=new FormData(form);fetch("/app/preview",{method:"POST",body:fd,credentials:"same-origin"}).then(function(r){return r.text()}).then(function(h){pv.srcdoc=h}).catch(function(){});}'
        . 'function later(){clearTimeout(t);t=setTimeout(render,350);}'
        . 'form.addEventListener("input",function(e){if(e.target.id==="preset")return;later()});'
        . 'form.addEventListener("change",function(e){if(e.target.name==="template")mode();if(e.target.id!=="preset")later()});'
        . 'document.getElementById("preset").addEventListener("change",function(){var p=PRESETS[this.value];if(!p)return;for(var k in p){var el=document.getElementById("f_"+k);if(el)el.value=p[k]}later()});'
        . 'document.getElementById("htmlfile").addEventListener("change",function(){var f=this.files[0];if(!f)return;if(f.size>600000){alert("File is over 600 KB");return}var r=new FileReader();r.onload=function(){document.getElementById("f_custom_html").value=r.result;later()};r.readAsText(f)});'
        . 'mode();render();})();</script>';
    return $h;
}
