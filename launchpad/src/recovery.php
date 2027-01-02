<?php
declare(strict_types=1);

/**
 * Incomplete payments: the admin uploads the daily export from Vizible (CSV or Excel), JoinPath finds the people who filled in
 * the payment page but did not pay, and prepares a follow-up email. Nothing is emailed until the admin presses "Approve & send".
 */

const LP_RECOVERY_MAX_AGE_DAYS = 5;   // attempts older than this are not mailed
const LP_RECOVERY_MIN_AGE_MIN = 30;   // too fresh: the person may still be paying
const LP_RECOVERY_MAX_MAILS = 2;      // the first mail and one reminder, never more
const LP_RECOVERY_GAP_HOURS = 20;     // at least this long between two mails to the same person
const LP_RECOVERY_BATCH = 40;         // most mails in one approval
const LP_RECOVERY_MAX_ROWS = 5000;

/* ---------------------------------------------------------------- reading the file */

/** @return array{0:?array,1:string} [table (first row = headers), error] */
function recovery_read_file(string $path, string $name): array
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'xlsx') {
        return recovery_read_xlsx($path);
    }
    if ($ext === 'xls') {
        return [null, 'Old .xls files cannot be read. In Excel choose Save As > CSV or .xlsx and upload that.'];
    }
    $raw = (string)@file_get_contents($path);
    if ($raw === '') {
        return [null, 'The file is empty.'];
    }
    if (substr($raw, 0, 2) === 'PK') {
        return recovery_read_xlsx($path);
    }
    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
        $raw = substr($raw, 3);
    }
    if (substr($raw, 0, 2) === "\xFF\xFE" || substr($raw, 0, 2) === "\xFE\xFF") {
        $raw = (string)@mb_convert_encoding($raw, 'UTF-8', 'UTF-16');
    } elseif (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = (string)@mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }
    $first = (string)strtok($raw, "\n");
    $best = ',';
    $bestN = -1;
    foreach ([',', ';', "\t", '|'] as $d) {
        $n = substr_count($first, $d);
        if ($n > $bestN) {
            $bestN = $n;
            $best = $d;
        }
    }
    $fp = fopen('php://temp', 'r+');
    fwrite($fp, $raw);
    rewind($fp);
    $rows = [];
    while (($r = fgetcsv($fp, 0, $best, '"', '')) !== false) {
        if ($r === [null] || !array_filter($r, fn($c) => trim((string)$c) !== '')) {
            continue;
        }
        $rows[] = array_map(fn($c) => trim((string)$c), $r);
        if (count($rows) > LP_RECOVERY_MAX_ROWS + 1) {
            break;
        }
    }
    fclose($fp);
    return recovery_finish_table($rows);
}

/** @return array{0:?array,1:string} */
function recovery_finish_table(array $rows): array
{
    // the header row is the first row that has at least two filled cells (skips title lines)
    while ($rows && count(array_filter($rows[0], fn($c) => $c !== '')) < 2) {
        array_shift($rows);
    }
    if (count($rows) < 2) {
        return [null, 'No rows found. The first line of the file should have the column names, then one line per person.'];
    }
    if (count($rows) - 1 > LP_RECOVERY_MAX_ROWS) {
        return [null, 'The file has more than ' . LP_RECOVERY_MAX_ROWS . ' rows. Export a shorter date range.'];
    }
    return [$rows, ''];
}

/** @return array{0:?array,1:string} */
function recovery_read_xlsx(string $path): array
{
    if (!class_exists('ZipArchive')) {
        return [null, 'This server cannot read Excel files. Save the file as CSV and upload that.'];
    }
    $z = new ZipArchive();
    if ($z->open($path) !== true) {
        return [null, 'This Excel file could not be opened.'];
    }
    $shared = [];
    $ss = $z->getFromName('xl/sharedStrings.xml');
    if ($ss !== false) {
        $x = @simplexml_load_string($ss, 'SimpleXMLElement', LIBXML_NONET);
        if ($x) {
            foreach ($x->si as $si) {
                $t = '';
                if (isset($si->t)) {
                    $t = (string)$si->t;
                } else {
                    foreach ($si->r as $r) {
                        $t .= (string)$r->t;
                    }
                }
                $shared[] = $t;
            }
        }
    }
    $sheet = $z->getFromName('xl/worksheets/sheet1.xml');
    if ($sheet === false) {
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = (string)$z->getNameIndex($i);
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $n)) {
                $sheet = $z->getFromName($n);
                break;
            }
        }
    }
    $z->close();
    if ($sheet === false) {
        return [null, 'No sheet was found in this Excel file.'];
    }
    $x = @simplexml_load_string($sheet, 'SimpleXMLElement', LIBXML_NONET);
    if (!$x || !isset($x->sheetData)) {
        return [null, 'This Excel file could not be read.'];
    }
    $rows = [];
    foreach ($x->sheetData->row as $row) {
        $line = [];
        $max = -1;
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            $col = 0;
            if (preg_match('/^([A-Z]+)/', $ref, $m)) {
                foreach (str_split($m[1]) as $ch) {
                    $col = $col * 26 + (ord($ch) - 64);
                }
                $col--;
            } else {
                $col = $max + 1;
            }
            $t = (string)$c['t'];
            if ($t === 's') {
                $v = $shared[(int)$c->v] ?? '';
            } elseif ($t === 'inlineStr') {
                $v = (string)($c->is->t ?? '');
            } else {
                $v = (string)$c->v;
            }
            $line[$col] = trim($v);
            $max = max($max, $col);
        }
        $out = [];
        for ($i = 0; $i <= $max; $i++) {
            $out[] = $line[$i] ?? '';
        }
        if (array_filter($out, fn($c) => $c !== '')) {
            $rows[] = $out;
        }
        if (count($rows) > LP_RECOVERY_MAX_ROWS + 1) {
            break;
        }
    }
    return recovery_finish_table($rows);
}

/* ---------------------------------------------------------------- understanding the columns */

function recovery_norm(string $h): string
{
    return preg_replace('/[^a-z0-9]/', '', strtolower($h)) ?? '';
}

/** Best guess of which column holds what. Returns field => column index or -1. */
function recovery_guess_cols(array $headers, array $rows = []): array
{
    $rules = [
        'email' => ['/^(customer|buyer|user|billing|contact)?e?mail(id|address)?$/', '/mail/'],
        'name' => ['/^(customer|buyer|user|billing|full|first)?name$/', '/name/'],
        'phone' => ['/^(customer|buyer|user|billing|contact)?(phone|mobile|whatsapp|cell)(number|no|num)?$/', '/phone|mobile|whatsapp/'],
        'status' => ['/^(payment|order|checkout|transaction)?status$/', '/status|state/'],
        'amount' => ['/^(total|amount|price|orderamount|orderTotal|grandtotal|paymentamount)$/i', '/amount|total|price/'],
        'date' => ['/^(created|order|payment|attempt)?(date|time|datetime|at|on)$/', '/date|time|createdat/'],
        'product' => ['/^(products?|items?|plans?|offers?|services?)$/', '/product|item|offer|service/'],
    ];
    $skip = ['name' => '/product|plan|item|offer|coupon|business|company|page|channel/', 'amount' => '/discount|tax|fee|gst/', 'date' => '/update|expire|valid/'];
    $norm = array_map('recovery_norm', $headers);
    $used = [];
    $res = [];
    foreach ($rules as $field => $res_) {
        $res[$field] = -1;
        foreach ($res_ as $re) {
            foreach ($norm as $i => $h) {
                if ($h === '' || isset($used[$i]) || !preg_match($re, $h)) {
                    continue;
                }
                if (isset($skip[$field]) && preg_match($skip[$field], $h)) {
                    continue;
                }
                $res[$field] = $i;
                $used[$i] = true;
                break 2;
            }
        }
    }
    // Some exports have one "Customer" column that holds the email (and sometimes a phone or a name instead).
    // So the email column is also found by looking at the values.
    $ratio = function (int $i) use ($rows): float {
        $n = $hit = 0;
        foreach (array_slice($rows, 1, 200) as $r) {
            $v = trim((string)($r[$i] ?? ''));
            if ($v === '') {
                continue;
            }
            $n++;
            if (filter_var($v, FILTER_VALIDATE_EMAIL)) {
                $hit++;
            }
        }
        return $n > 0 ? $hit / $n : 0.0;
    };
    if ($rows && ($res['email'] < 0 || $ratio($res['email']) < 0.3)) {
        $best = -1;
        $bestR = 0.3;
        foreach (array_keys($headers) as $i) {
            $r = $ratio($i);
            if ($r >= $bestR) {
                $bestR = $r;
                $best = $i;
            }
        }
        if ($best >= 0) {
            foreach ($res as $f => $i) {
                if ($i === $best) {
                    $res[$f] = -1;
                }
            }
            $res['email'] = $best;
        }
    }
    return $res;
}

/** 'paid' | 'incomplete' | 'unknown' for a status word from the export. */
function recovery_classify(string $s): string
{
    $t = strtolower(trim($s));
    if ($t === '') {
        return 'unknown';
    }
    if (preg_match('/incomplete|not\s*paid|unpaid|abandon|fail|pending|cancel|declin|expire|drop|initiat|attempt|error|reject|abort|unsuccess|created|lead/', $t)) {
        return 'incomplete';
    }
    if (preg_match('/paid|success|complet|captur|confirm|settled|done|deliver|active|refund/', $t)) {
        return 'paid';
    }
    return 'unknown';
}

/** A date from the file (often dd/mm/yyyy) to a UTC DATETIME string, or null. */
function recovery_parse_date(string $s): ?string
{
    $s = trim($s);
    if ($s === '') {
        return null;
    }
    $tz = new DateTimeZone((string)cfg('timezone', 'Asia/Kolkata'));
    if (preg_match('/^\d{4,6}(\.\d+)?$/', $s) && (float)$s > 30000 && (float)$s < 80000) { // Excel serial date
        $ts = (int)round(((float)$s - 25569) * 86400);
        return gmdate('Y-m-d H:i:s', $ts - (int)$tz->getOffset(new DateTime('@' . $ts)));
    }
    if (preg_match('#^(\d{1,2})[/\-.](\d{1,2})[/\-.](\d{2,4})(.*)$#', $s, $m)) {
        $y = (int)$m[3] < 100 ? 2000 + (int)$m[3] : (int)$m[3];
        $s = sprintf('%04d-%02d-%02d', $y, (int)$m[2], (int)$m[1]) . ' ' . trim($m[4]);
    }
    try {
        $d = new DateTime($s, $tz);
    } catch (Throwable $e) {
        return null;
    }
    $d->setTimezone(new DateTimeZone('UTC'));
    $y = (int)$d->format('Y');
    return ($y < 2020 || $y > 2100) ? null : $d->format('Y-m-d H:i:s');
}

/* ---------------------------------------------------------------- importing */

/**
 * @param array $rows      rows without the header row
 * @param array $cols      field => column index (or -1)
 * @param array $mailVals  lower-cased status value => true when people with that status should be mailed
 */
function recovery_import(array $rows, array $cols, array $mailVals, array $prodVals = []): array
{
    $st = ['other_product' => 0, 'rows' => count($rows), 'new' => 0, 'updated' => 0, 'paid' => 0, 'client' => 0, 'invalid' => 0, 'skipped_status' => 0, 'unsub' => 0, 'old' => 0, 'marked' => 0];
    $hasStatus = $cols['status'] >= 0;
    $hasProd = ($cols['product'] ?? -1) >= 0;
    $get = fn(array $r, string $f): string => $cols[$f] >= 0 ? trim((string)($r[$cols[$f]] ?? '')) : '';
    $now = now_utc();
    // pass 1: who is shown as paid anywhere in the file (paid wins over a failed attempt by the same person)
    $paidSet = [];
    foreach ($rows as $r) {
        if ($hasProd && empty($prodVals[strtolower($get($r, 'product'))])) {
            continue;
        }
        $em = strtolower($get($r, 'email'));
        if ($hasStatus && $em !== '' && recovery_classify($get($r, 'status')) === 'paid' && empty($mailVals[strtolower($get($r, 'status'))])) {
            $paidSet[$em] = true;
        }
    }
    // pass 2: the people to keep, one per email, newest attempt
    $keep = [];
    foreach ($rows as $r) {
        if ($hasProd && empty($prodVals[strtolower($get($r, 'product'))])) {
            $st['other_product']++;
            continue;
        }
        $em = strtolower($get($r, 'email'));
        if (!filter_var($em, FILTER_VALIDATE_EMAIL) || strlen($em) > 190) {
            $st['invalid']++;
            continue;
        }
        $sv = strtolower($get($r, 'status'));
        if ($hasStatus && empty($mailVals[$sv])) {
            if (recovery_classify($sv) !== 'paid') {
                $st['skipped_status']++;
            }
            continue;
        }
        // no usable date in the file: treat the attempt as an hour old, so it is not held back as "too fresh"
        $seen = recovery_parse_date($get($r, 'date')) ?? utc_plus(-3600);
        if (!isset($keep[$em]) || $seen > $keep[$em]['seen_at']) {
            $keep[$em] = ['email' => $em, 'name' => $get($r, 'name'), 'phone' => $get($r, 'phone'), 'status' => $get($r, 'status'), 'amount' => $get($r, 'amount'), 'seen_at' => $seen];
        }
    }
    foreach (array_keys($paidSet) as $em) {
        $st['marked'] += db_exec('UPDATE recovery_leads SET paid_at=? WHERE email=? AND paid_at IS NULL', [$now, $em]);
    }
    $oldCut = utc_plus(-LP_RECOVERY_MAX_AGE_DAYS * 86400);
    foreach ($keep as $em => $k) {
        if (isset($paidSet[$em])) {
            $st['paid']++;
            continue;
        }
        if (db_one('SELECT id FROM users WHERE email=?', [$em])) {
            $st['client']++;
            continue;
        }
        $ex = db_one('SELECT * FROM recovery_leads WHERE email=?', [$em]);
        if ($ex && $ex['unsub_at']) {
            $st['unsub']++;
            continue;
        }
        $phone = clip(preg_replace('/[^0-9+]/', '', $k['phone']) ?? '', 40);
        if ($ex) {
            $upd = ['last_status' => clip($k['status'], 60), 'uploaded_at' => $now];
            if ($k['seen_at'] > $ex['seen_at']) {
                $upd['seen_at'] = $k['seen_at'];
            }
            if ($ex['name'] === '' && $k['name'] !== '') {
                $upd['name'] = clip($k['name'], 110);
            }
            if ($ex['phone'] === '' && $phone !== '') {
                $upd['phone'] = $phone;
            }
            if ($k['amount'] !== '') {
                $upd['amount'] = clip($k['amount'], 30);
            }
            db_update('recovery_leads', (int)$ex['id'], $upd);
            $st['updated']++;
        } else {
            db_insert('recovery_leads', ['email' => $em, 'name' => clip($k['name'], 110), 'phone' => $phone, 'last_status' => clip($k['status'], 60), 'amount' => clip($k['amount'], 30),
                'seen_at' => $k['seen_at'], 'uploaded_at' => $now]);
            $st['new']++;
        }
        if ($k['seen_at'] < $oldCut) {
            $st['old']++;
        }
    }
    return $st;
}

function recovery_summary(array $s): string
{
    $m = 'Read ' . $s['rows'] . ' rows. ' . $s['new'] . ' new' . ($s['updated'] ? ', ' . $s['updated'] . ' already in the list' : '') . '.';
    $skip = [];
    foreach (['paid' => 'paid', 'client' => 'already JoinPath clients', 'unsub' => 'asked not to be mailed', 'invalid' => 'without an email address (phone or name only)', 'other_product' => 'who tried another product', 'skipped_status' => 'with a status you chose not to mail'] as $k => $l) {
        if ($s[$k] > 0) {
            $skip[] = $s[$k] . ' ' . $l;
        }
    }
    if ($skip) {
        $m .= ' Left out: ' . implode(', ', $skip) . '.';
    }
    if ($s['marked'] > 0) {
        $m .= ' ' . $s['marked'] . ' earlier ' . ($s['marked'] === 1 ? 'person has' : 'people have') . ' paid since, so they will not be mailed.';
    }
    if ($s['old'] > 0) {
        $m .= ' ' . $s['old'] . ' tried more than ' . LP_RECOVERY_MAX_AGE_DAYS . ' days ago, so they will not be mailed.';
    }
    return $m;
}

/** Default for a product in the file: JoinPath products yes, everything else no (unless the file has only one product). */
function recovery_product_default(string $value, int $distinct): bool
{
    return $distinct <= 1 || (bool)preg_match('/join\s*-?\s*path/i', $value);
}

function recovery_prodmap(): array
{
    $r = db_one("SELECT body FROM recovery_templates WHERE k='prodmap'");
    $m = $r ? json_decode((string)$r['body'], true) : [];
    return is_array($m) ? $m : [];
}

function recovery_prodmap_save(array $m): void
{
    $m = array_slice($m, -60, null, true);
    db_exec("DELETE FROM recovery_templates WHERE k='prodmap'");
    db_insert('recovery_templates', ['k' => 'prodmap', 'subject' => '-', 'body' => (string)json_encode($m, JSON_UNESCAPED_UNICODE)]);
}

/** product value (lower case) => true when people who tried it should be mailed, using saved choices first. */
function recovery_product_choices(array $products): array
{
    $saved = recovery_prodmap();
    $out = [];
    foreach ($products as $p) {
        $k = strtolower((string)$p['value']);
        $out[$k] = array_key_exists($k, $saved) ? (bool)$saved[$k] : recovery_product_default((string)$p['value'], count($products));
    }
    return $out;
}

/* ---------------------------------------------------------------- templates and sending */

function recovery_buy_link(): string
{
    return 'https://dream-growth-agency.vizible.in/p/join-path-one-month-plan';
}

function recovery_defaults(): array
{
    $link = recovery_buy_link();
    $sig = "JoinPath Support\n" . support_email() . "\nTelegram: @" . support_telegram();
    return [
        '1' => [
            'subject' => 'Your JoinPath order was not completed',
            'body' => "Hi {name},\n\n"
                . "You started an order for JoinPath (it tracks every Telegram join in your Meta Ads), but the payment does not look complete.\n\n"
                . "If something went wrong, you can try again here:\n$link\n\n"
                . "JoinPath is Rs 1,000 for 30 days. If it is not a fit, you can ask for a refund within 7 days of your first payment.\n"
                . "A short video that shows the whole setup: https://joinpath.in\n\n"
                . "If you have a question, or the payment kept failing, just reply to this email and I will help.\n\n"
                . "Regards,\n$sig",
        ],
        '2' => [
            'subject' => 'Still want to set up JoinPath?',
            'body' => "Hi {name},\n\n"
                . "A quick follow-up on your JoinPath order. If you still want to track your Telegram joins in Meta Ads, this is the link:\n$link\n\n"
                . "If you have a doubt about how it works, or the payment did not go through, reply to this email. I usually answer the same day.\n\n"
                . "This is my last email about this. Thank you for your time.\n\n"
                . "Regards,\n$sig",
        ],
    ];
}

function recovery_templates(): array
{
    $t = recovery_defaults();
    foreach (db_all('SELECT * FROM recovery_templates') as $r) {
        if (isset($t[$r['k']]) && trim((string)$r['subject']) !== '' && trim((string)$r['body']) !== '') {
            $t[$r['k']] = ['subject' => (string)$r['subject'], 'body' => (string)$r['body']];
        }
    }
    return $t;
}

function recovery_save_template(string $k, string $subject, string $body): void
{
    db_exec('DELETE FROM recovery_templates WHERE k=?', [$k]);
    db_insert('recovery_templates', ['k' => $k, 'subject' => $subject, 'body' => $body]);
}

function recovery_token(int $id): string
{
    return substr(hash_hmac('sha256', 'recovery-unsub:' . $id, app_key()), 0, 32);
}

function recovery_unsub_url(int $id): string
{
    return rtrim((string)cfg('app_url'), '/') . '/unsubscribe?i=' . $id . '&t=' . recovery_token($id);
}

function recovery_first_name(string $name): string
{
    $w = preg_split('/\s+/', trim($name))[0] ?? '';
    $w = preg_replace('/[^\p{L}\'-]/u', '', $w) ?? '';
    if ($w === '' || mb_strlen($w) < 2 || mb_strlen($w) > 20 || filter_var($name, FILTER_VALIDATE_EMAIL)) {
        return 'there';
    }
    return mb_strtoupper(mb_substr($w, 0, 1)) . mb_strtolower(mb_substr($w, 1));
}

/** Fills in {name} and {unsubscribe}. The stop link is always present, even if the admin deleted it from the text. */
function recovery_render(array $tpl, array $lead): array
{
    $url = recovery_unsub_url((int)$lead['id']);
    $rep = ['{name}' => recovery_first_name((string)$lead['name']), '{unsubscribe}' => $url];
    $subject = trim(str_replace(["\r", "\n"], ' ', strtr($tpl['subject'], $rep)));
    $body = strtr($tpl['body'], $rep);
    if (strpos($body, $url) === false) {
        $body = rtrim($body) . "\n\n--\nYou got this because you entered your details on the JoinPath payment page. JoinPath is a product of Dream Growth Agency.\nTo stop these emails: $url";
    }
    return [$subject, $body, $url];
}

/** People who can be mailed right now. */
function recovery_eligible(int $limit = 300): array
{
    return db_all(
        'SELECT l.* FROM recovery_leads l WHERE l.paid_at IS NULL AND l.unsub_at IS NULL AND l.send_count < ? AND (l.last_sent_at IS NULL OR l.last_sent_at <= ?) AND l.seen_at >= ? AND l.seen_at <= ? '
        . 'AND NOT EXISTS (SELECT 1 FROM users u WHERE u.email=l.email) ORDER BY l.seen_at DESC LIMIT ' . (int)$limit,
        [LP_RECOVERY_MAX_MAILS, utc_plus(-LP_RECOVERY_GAP_HOURS * 3600), utc_plus(-LP_RECOVERY_MAX_AGE_DAYS * 86400), utc_plus(-LP_RECOVERY_MIN_AGE_MIN * 60)]
    );
}

/** Same checks again at the moment of sending (someone may have paid, or asked to stop, since the page was opened). */
function recovery_can_mail(array $l): bool
{
    if ($l['paid_at'] || $l['unsub_at'] || (int)$l['send_count'] >= LP_RECOVERY_MAX_MAILS) {
        return false;
    }
    if ($l['last_sent_at'] && $l['last_sent_at'] > utc_plus(-LP_RECOVERY_GAP_HOURS * 3600)) {
        return false;
    }
    if ($l['seen_at'] < utc_plus(-LP_RECOVERY_MAX_AGE_DAYS * 86400) || $l['seen_at'] > utc_plus(-LP_RECOVERY_MIN_AGE_MIN * 60)) {
        return false;
    }
    return !db_one('SELECT id FROM users WHERE email=?', [$l['email']]);
}

/* ---------------------------------------------------------------- admin page */

function page_admin_recovery(): void
{
    require_admin();
    session_boot();
    $pend = $_SESSION['rec_import'] ?? null;
    layout_start('Incomplete payments', 'admin', admin_tabs('recovery'));
    if ($pend) {
        recovery_confirm_html($pend);
        layout_end();
        return;
    }
    $eligible = recovery_eligible();
    $sent7 = (int)db_val('SELECT COUNT(*) FROM recovery_leads WHERE last_sent_at>=?', [utc_plus(-7 * 86400)]);
    $unsub = (int)db_val('SELECT COUNT(*) FROM recovery_leads WHERE unsub_at IS NOT NULL');
    $recovered = (int)db_val('SELECT COUNT(*) FROM recovery_leads l WHERE l.first_sent_at IS NOT NULL AND EXISTS (SELECT 1 FROM users u WHERE u.email=l.email AND u.created_at>=l.first_sent_at)');
    echo '<p class="muted" style="margin:0 0 14px;max-width:760px">People who filled in the payment page but did not pay. Upload the daily export from Vizible, check the list, and press <b>Approve &amp; send</b>. '
        . 'Nothing is emailed before that. Each person gets at most ' . LP_RECOVERY_MAX_MAILS . ' emails, at least a day apart, and every email has a stop link.</p>';
    echo '<div class="kpis" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-bottom:16px">'
        . kpi_card('Ready to mail', (string)count($eligible), 'Tried in the last ' . LP_RECOVERY_MAX_AGE_DAYS . ' days', 'send')
        . kpi_card('Mailed (7 days)', (string)$sent7, '', 'users')
        . kpi_card('Came back and paid', (string)$recovered, 'Became a client after our email', 'check', 'sent')
        . kpi_card('Asked to stop', (string)$unsub, 'Never mailed again', 'x')
        . '</div>';

    echo '<div class="card" style="margin-bottom:16px"><h3 style="margin:0 0 6px">1. Upload the Vizible export</h3>'
        . '<p class="muted" style="margin:0 0 12px;font-size:14px">CSV or Excel (.xlsx). It needs at least an email column. A status column (paid, failed, abandoned) is best. You check how the columns were read before anything is saved.</p>'
        . '<form method="post" action="/app/admin/recovery/upload" enctype="multipart/form-data" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">' . csrf_field()
        . '<input type="file" name="file" accept=".csv,.txt,.xlsx,text/csv" required style="max-width:340px"><button class="btn" type="submit">Read file</button></form></div>';

    $tpl = recovery_templates();
    echo '<div class="card"><h3 style="margin:0 0 6px">2. Check the list and send</h3>';
    if (!$eligible) {
        $fresh = (int)db_val('SELECT COUNT(*) FROM recovery_leads WHERE paid_at IS NULL AND unsub_at IS NULL AND send_count=0 AND seen_at>?', [utc_plus(-LP_RECOVERY_MIN_AGE_MIN * 60)]);
        echo '<p class="muted" style="margin:0">Nobody is waiting. Upload today\'s export above. People who paid, are already clients, asked to stop, or were already mailed ' . LP_RECOVERY_MAX_MAILS . ' times are left out automatically.'
            . ($fresh ? ' ' . $fresh . ' tried in the last ' . LP_RECOVERY_MIN_AGE_MIN . ' minutes. They may still be paying, so they appear here a little later.' : '') . '</p></div>';
    } else {
        echo '<form method="post" action="/app/admin/recovery/send">' . csrf_field();
        echo '<div class="scroll"><table style="min-width:760px"><thead><tr><th style="width:34px"><input type="checkbox" id="recall" checked aria-label="Select all"></th><th>Person</th><th>Phone</th><th>Tried</th><th>Status in file</th><th>Mail</th><th></th></tr></thead><tbody>';
        foreach ($eligible as $l) {
            $id = (int)$l['id'];
            $n = (int)$l['send_count'];
            echo '<tr><td><input type="checkbox" class="recbox" name="ids[]" value="' . $id . '" checked aria-label="Send to ' . e($l['email']) . '"></td>'
                . '<td><b>' . e($l['name'] !== '' ? $l['name'] : $l['email']) . '</b>' . ($l['name'] !== '' ? '<div class="muted" style="font-size:12.5px">' . e($l['email']) . '</div>' : '') . '</td>'
                . '<td class="mono">' . e($l['phone']) . '</td>'
                . '<td style="white-space:nowrap">' . e(to_local($l['seen_at'], 'd M, H:i')) . '<div class="muted" style="font-size:12px">' . e(ago($l['seen_at'])) . '</div></td>'
                . '<td>' . e($l['last_status']) . ($l['amount'] !== '' ? '<div class="muted" style="font-size:12px">' . e($l['amount']) . '</div>' : '') . '</td>'
                . '<td>' . ($n === 0 ? chip('info', 'First email') : chip('warn', 'Reminder')) . ($l['last_error'] !== '' ? '<div style="font-size:12px;color:var(--bad,#c0392b);margin-top:4px">' . e(clip($l['last_error'], 90)) . '</div>' : '') . '</td>'
                . '<td><button class="btn ghost sm" type="submit" formaction="/app/admin/recovery/skip" name="skip" value="' . $id . '" formnovalidate title="Never email this person">Never mail</button></td></tr>';
        }
        echo '</tbody></table></div>';
        foreach (['1' => 'First email', '2' => 'Reminder (sent a day or more after the first)'] as $k => $label) {
            echo '<details style="margin-top:12px"><summary style="cursor:pointer;font-weight:600;font-size:14px">Edit the ' . e(strtolower($label)) . ' text</summary>'
                . '<div class="field" style="margin-top:10px"><label for="s' . $k . '">Subject</label><input type="text" id="s' . $k . '" name="s' . $k . '" maxlength="190" value="' . e($tpl[$k]['subject']) . '"></div>'
                . '<div class="field"><label for="b' . $k . '">Message</label><textarea id="b' . $k . '" name="b' . $k . '" style="min-height:300px">' . e($tpl[$k]['body']) . '</textarea>'
                . '<div class="help"><code>{name}</code> becomes the first name, or "there" if the name is missing. A stop link is added to every email automatically. Your edits are saved for next time.</div></div></details>';
        }
        $ex = $eligible[0];
        $first = (int)$ex['send_count'] === 0 ? '1' : '2';
        [$ps, $pb] = recovery_render($tpl[$first], $ex);
        echo '<details style="margin-top:12px"><summary style="cursor:pointer;font-weight:600;font-size:14px">Preview (saved text): how the email looks for ' . e($ex['email']) . '</summary>'
            . '<div class="card" style="margin-top:10px;background:var(--bg2,transparent)"><div class="muted" style="font-size:12.5px">Subject</div><div style="font-weight:600;margin-bottom:10px">' . e($ps) . '</div><pre style="white-space:pre-wrap;font-family:inherit;margin:0;font-size:14px">' . e($pb) . '</pre></div></details>';
        echo '<div style="margin-top:16px;display:flex;gap:12px;align-items:center;flex-wrap:wrap"><button class="btn" type="submit">Approve &amp; send</button>'
            . '<span class="muted" style="font-size:13px">Sends to the ticked people only (at most ' . LP_RECOVERY_BATCH . ' at a time). Replies go to ' . e(support_email()) . '.</span></div></form></div>';
        echo '<script>(function(){var a=document.getElementById("recall");if(!a)return;a.addEventListener("change",function(){document.querySelectorAll(".recbox").forEach(function(c){c.checked=a.checked})})})();</script>';
    }

    $hist = db_all('SELECT * FROM recovery_leads WHERE send_count>0 OR unsub_at IS NOT NULL ORDER BY COALESCE(last_sent_at, unsub_at) DESC LIMIT 40');
    if ($hist) {
        echo '<div class="card" style="margin-top:16px"><h3 style="margin:0 0 10px">Already mailed</h3><div class="scroll"><table style="min-width:640px"><thead><tr><th>Person</th><th>Last email</th><th>Emails sent</th><th>Now</th></tr></thead><tbody>';
        foreach ($hist as $l) {
            $client = db_one('SELECT id FROM users WHERE email=?', [$l['email']]);
            $now = $client ? chip('ok', 'Became a client') : ($l['unsub_at'] ? chip('mute', 'Asked to stop') : ($l['paid_at'] ? chip('ok', 'Paid') : ((int)$l['send_count'] >= LP_RECOVERY_MAX_MAILS ? chip('mute', 'Finished') : chip('info', 'Reminder possible'))));
            echo '<tr><td><b>' . e($l['name'] !== '' ? $l['name'] : $l['email']) . '</b>' . ($l['name'] !== '' ? '<div class="muted" style="font-size:12.5px">' . e($l['email']) . '</div>' : '') . '</td>'
                . '<td style="white-space:nowrap">' . e($l['last_sent_at'] ? to_local($l['last_sent_at'], 'd M, H:i') : '-') . '</td><td>' . (int)$l['send_count'] . '</td><td>' . $now . '</td></tr>';
        }
        echo '</tbody></table></div></div>';
    }
    layout_end();
}

/** The "check how the file was read" step. */
function recovery_confirm_html(array $p): void
{
    $headers = $p['rows'][0];
    $cols = $p['cols'];
    $fields = ['email' => 'Email (required)', 'name' => 'Name', 'phone' => 'Phone', 'status' => 'Payment status', 'date' => 'Date of the attempt', 'amount' => 'Amount', 'product' => 'Product'];
    echo '<div class="card"><h3 style="margin:0 0 6px">Check how the file was read</h3><p class="muted" style="margin:0 0 14px;font-size:14px">' . e($p['file']) . ': ' . (count($p['rows']) - 1) . ' rows. Nothing is saved or emailed yet.</p>'
        . '<form method="post" action="/app/admin/recovery/import">' . csrf_field()
        . '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px">';
    foreach ($fields as $f => $label) {
        echo '<div class="field" style="margin:0"><label for="c_' . $f . '">' . e($label) . '</label><select id="c_' . $f . '" name="col_' . $f . '"><option value="-1">' . ($f === 'email' ? 'Choose the column' : 'None') . '</option>';
        foreach ($headers as $i => $h) {
            echo '<option value="' . $i . '"' . ($cols[$f] === $i ? ' selected' : '') . '>' . e($h !== '' ? $h : 'Column ' . ($i + 1)) . '</option>';
        }
        echo '</select></div>';
    }
    echo '</div>';
    if (!empty($p['products'])) {
        $choices = recovery_product_choices($p['products']);
        echo '<h4 style="margin:18px 0 6px">Products in the file</h4><p class="muted" style="margin:0 0 10px;font-size:13.5px">Only people who tried a JoinPath product should get the JoinPath email. Other products are left out unless you change it.</p>'
            . '<div class="scroll"><table style="min-width:420px"><thead><tr><th>Product</th><th>Rows</th><th>Email these people?</th></tr></thead><tbody>';
        foreach ($p['products'] as $i => $s) {
            $yes = $choices[strtolower((string)$s['value'])] ?? false;
            echo '<tr><td><b>' . e($s['value'] !== '' ? $s['value'] : '(empty)') . '</b><input type="hidden" name="pv[' . $i . ']" value="' . e($s['value']) . '"></td><td>' . (int)$s['n'] . '</td>'
                . '<td><select name="pa[' . $i . ']" aria-label="Action for ' . e($s['value']) . '"><option value="mail"' . ($yes ? ' selected' : '') . '>Yes, email them</option>'
                . '<option value="skip"' . (!$yes ? ' selected' : '') . '>No, leave them out</option></select></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    if ($p['statuses']) {
        echo '<h4 style="margin:18px 0 6px">Payment status values in the file</h4><p class="muted" style="margin:0 0 10px;font-size:13.5px">Choose who gets the email. People marked paid are never mailed. If the status column is changed above, re-upload the file.</p>'
            . '<div class="scroll"><table style="min-width:420px"><thead><tr><th>Status</th><th>Rows</th><th>Email these people?</th></tr></thead><tbody>';
        foreach ($p['statuses'] as $i => $s) {
            $cl = recovery_classify((string)$s['value']);
            echo '<tr><td><b>' . e($s['value'] !== '' ? $s['value'] : '(empty)') . '</b><input type="hidden" name="sv[' . $i . ']" value="' . e($s['value']) . '"></td><td>' . (int)$s['n'] . '</td>'
                . '<td><select name="sa[' . $i . ']" aria-label="Action for ' . e($s['value']) . '"><option value="mail"' . ($cl === 'incomplete' ? ' selected' : '') . '>Yes, email them (payment not completed)</option>'
                . '<option value="skip"' . ($cl !== 'incomplete' ? ' selected' : '') . '>No, leave them out' . ($cl === 'paid' ? ' (paid)' : '') . '</option></select></td></tr>';
        }
        echo '</tbody></table></div>';
    } else {
        echo '<div class="flash warn" style="margin-top:16px">No status column chosen, so every row is treated as an incomplete payment. People who are already JoinPath clients are still left out.</div>';
    }
    echo '<h4 style="margin:18px 0 6px">First rows of the file</h4><div class="scroll"><table style="min-width:520px"><thead><tr>';
    foreach ($headers as $h) {
        echo '<th>' . e($h) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach (array_slice($p['rows'], 1, 4) as $r) {
        echo '<tr>';
        foreach (array_keys($headers) as $i) {
            echo '<td>' . e(clip((string)($r[$i] ?? ''), 40)) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>'
        . '<div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap"><button class="btn" type="submit">Save the list</button>'
        . '<button class="btn ghost" type="submit" formaction="/app/admin/recovery/cancel" formnovalidate>Cancel</button></div></form></div>';
}

/* ---------------------------------------------------------------- actions */

function recovery_distinct_statuses(array $rows, int $col): array
{
    if ($col < 0) {
        return [];
    }
    $seen = [];
    foreach (array_slice($rows, 1) as $r) {
        $v = trim((string)($r[$col] ?? ''));
        $k = strtolower($v);
        if (!isset($seen[$k])) {
            $seen[$k] = ['value' => $v, 'n' => 0];
        }
        $seen[$k]['n']++;
    }
    return array_slice(array_values($seen), 0, 30);
}

function do_admin_recovery_upload(): void
{
    require_admin();
    csrf_check();
    $f = $_FILES['file'] ?? null;
    if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
        flash('bad', 'The file did not upload. Choose a CSV or Excel file and try again.');
        redirect('/app/admin/recovery');
    }
    if ((int)$f['size'] > 5 * 1024 * 1024) {
        flash('bad', 'The file is bigger than 5 MB. Export a shorter date range.');
        redirect('/app/admin/recovery');
    }
    [$rows, $err] = recovery_read_file((string)$f['tmp_name'], (string)$f['name']);
    if ($rows === null) {
        flash('bad', $err);
        redirect('/app/admin/recovery');
    }
    $cols = recovery_guess_cols($rows[0], $rows);
    $sig = md5(implode('|', array_map('recovery_norm', $rows[0])));
    $saved = json_decode(lp_setting('recovery_map'), true);
    if (is_array($saved) && ($saved['sig'] ?? '') === $sig) {
        foreach (['email', 'name', 'phone', 'status', 'date', 'amount', 'product'] as $fld) {
            if (isset($saved[$fld])) {
                $cols[$fld] = (int)$saved[$fld];
            }
        }
    }
    $statuses = recovery_distinct_statuses($rows, $cols['status']);
    $products = recovery_distinct_statuses($rows, $cols['product']);
    $allKnown = true;
    foreach ($statuses as $s) {
        if (recovery_classify((string)$s['value']) === 'unknown') {
            $allKnown = false;
        }
    }
    // The same file layout as last time, and every status word is a familiar one: import straight away.
    if ($cols['email'] >= 0 && is_array($saved) && ($saved['sig'] ?? '') === $sig && $allKnown) {
        $mailVals = [];
        foreach ($statuses as $s) {
            $mailVals[strtolower((string)$s['value'])] = recovery_classify((string)$s['value']) === 'incomplete';
        }
        $stats = recovery_import(array_slice($rows, 1), $cols, $mailVals, recovery_product_choices($products));
        flash('ok', recovery_summary($stats));
        redirect('/app/admin/recovery');
    }
    $_SESSION['rec_import'] = ['rows' => $rows, 'cols' => $cols, 'statuses' => $statuses, 'products' => $products, 'file' => clip((string)$f['name'], 80), 'sig' => $sig];
    redirect('/app/admin/recovery');
}

function do_admin_recovery_import(): void
{
    require_admin();
    csrf_check();
    $p = $_SESSION['rec_import'] ?? null;
    if (!$p) {
        flash('bad', 'The uploaded file is no longer here. Upload it again.');
        redirect('/app/admin/recovery');
    }
    $n = count($p['rows'][0]);
    $cols = [];
    foreach (['email', 'name', 'phone', 'status', 'date', 'amount', 'product'] as $fld) {
        $i = (int)($_POST['col_' . $fld] ?? -1);
        $cols[$fld] = ($i >= 0 && $i < $n) ? $i : -1;
    }
    if ($cols['email'] < 0) {
        flash('bad', 'Choose which column has the email address.');
        redirect('/app/admin/recovery');
    }
    $mailVals = [];
    if ($cols['status'] >= 0) {
        $statuses = recovery_distinct_statuses($p['rows'], $cols['status']);
        $posted = (array)($_POST['sv'] ?? []);
        $acts = (array)($_POST['sa'] ?? []);
        if ($cols['status'] === $p['cols']['status']) {
            foreach ($posted as $i => $val) {
                $mailVals[strtolower(trim((string)$val))] = ($acts[$i] ?? 'skip') === 'mail';
            }
        } else {
            foreach ($statuses as $s) {
                $mailVals[strtolower((string)$s['value'])] = recovery_classify((string)$s['value']) === 'incomplete';
            }
        }
    }
    $prodVals = [];
    if ($cols['product'] >= 0) {
        $products = recovery_distinct_statuses($p['rows'], $cols['product']);
        if ($cols['product'] === ($p['cols']['product'] ?? -1)) {
            $posted = (array)($_POST['pv'] ?? []);
            $acts = (array)($_POST['pa'] ?? []);
            foreach ($posted as $i => $val) {
                $prodVals[strtolower(trim((string)$val))] = ($acts[$i] ?? 'skip') === 'mail';
            }
            recovery_prodmap_save(array_merge(recovery_prodmap(), $prodVals));
        } else {
            $prodVals = recovery_product_choices($products);
        }
    }
    $stats = recovery_import(array_slice($p['rows'], 1), $cols, $mailVals, $prodVals);
    lp_setting_set('recovery_map', (string)json_encode(['sig' => $p['sig']] + $cols));
    unset($_SESSION['rec_import']);
    flash('ok', recovery_summary($stats));
    redirect('/app/admin/recovery');
}

function do_admin_recovery_cancel(): void
{
    require_admin();
    csrf_check();
    unset($_SESSION['rec_import']);
    redirect('/app/admin/recovery');
}

function do_admin_recovery_skip(): void
{
    require_admin();
    csrf_check();
    $id = (int)($_POST['skip'] ?? 0);
    if ($id > 0) {
        db_exec('UPDATE recovery_leads SET unsub_at=? WHERE id=? AND unsub_at IS NULL', [now_utc(), $id]);
        flash('ok', 'This person will not be emailed.');
    }
    redirect('/app/admin/recovery');
}

/** The admin approves: only the ticked people get mail, with the text as shown on the page. */
function do_admin_recovery_send(): void
{
    require_admin();
    csrf_check();
    @set_time_limit(300);
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
    if (!$ids) {
        flash('bad', 'Tick at least one person.');
        redirect('/app/admin/recovery');
    }
    $tpl = recovery_templates();
    foreach (['1', '2'] as $k) {
        $s = trim(str_replace(["\r", "\n"], ' ', (string)($_POST['s' . $k] ?? '')));
        $b = trim(str_replace("\r\n", "\n", (string)($_POST['b' . $k] ?? '')));
        if ($s !== '' && $b !== '') {
            $s = clip($s, 190);
            $b = clip($b, 6000);
            if ($s !== $tpl[$k]['subject'] || $b !== $tpl[$k]['body']) {
                recovery_save_template($k, $s, $b);
            }
            $tpl[$k] = ['subject' => $s, 'body' => $b];
        }
    }
    $sent = $failed = $skipped = $left = 0;
    $lastErr = '';
    $streak = 0;
    foreach ($ids as $n => $id) {
        if ($n >= LP_RECOVERY_BATCH) {
            $left++;
            continue;
        }
        $l = db_one('SELECT * FROM recovery_leads WHERE id=?', [$id]);
        if (!$l || !recovery_can_mail($l)) {
            $skipped++;
            continue;
        }
        if ($streak >= 3) {
            $left++;
            continue;
        }
        [$subject, $body, $url] = recovery_render($tpl[(int)$l['send_count'] === 0 ? '1' : '2'], $l);
        $extra = ['List-Unsubscribe' => '<' . $url . '>, <mailto:' . support_email() . '?subject=Unsubscribe>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
        if (lp_mail((string)$l['email'], $subject, $body, support_email(), $extra)) {
            db_update('recovery_leads', $id, ['send_count' => (int)$l['send_count'] + 1, 'last_sent_at' => now_utc(), 'first_sent_at' => $l['first_sent_at'] ?: now_utc(), 'last_error' => '']);
            $sent++;
            $streak = 0;
        } else {
            $lastErr = lp_mail_error();
            db_update('recovery_leads', $id, ['last_error' => clip($lastErr, 240)]);
            $failed++;
            $streak++;
        }
        usleep(250000);
    }
    $msg = 'Sent ' . $sent . ' email' . ($sent === 1 ? '' : 's') . '.';
    if ($skipped) {
        $msg .= ' ' . $skipped . ' skipped (paid, asked to stop, or mailed too recently).';
    }
    if ($failed) {
        $msg .= ' ' . $failed . ' failed: ' . $lastErr;
    }
    if ($left) {
        $msg .= ' ' . $left . ' not sent this time. Press Approve & send again for them.';
    }
    flash($failed && !$sent ? 'bad' : 'ok', $msg);
    redirect('/app/admin/recovery');
}

/* ---------------------------------------------------------------- public stop link */

function recovery_unsub_lookup(): ?array
{
    $id = (int)($_GET['i'] ?? $_POST['i'] ?? 0);
    $t = (string)($_GET['t'] ?? $_POST['t'] ?? '');
    if ($id <= 0 || $t === '' || !hash_equals(recovery_token($id), $t)) {
        return null;
    }
    return db_one('SELECT * FROM recovery_leads WHERE id=?', [$id]);
}

function page_unsubscribe(): void
{
    session_boot();
    $l = recovery_unsub_lookup();
    if (!$l) {
        public_shell('Stop emails', '<h1 style="font-size:30px">This link is not valid</h1><p>It may be incomplete. Write to ' . e(support_email()) . ' and we will stop the emails for you.</p>');
        return;
    }
    if ($l['unsub_at']) {
        public_shell('Stop emails', '<h1 style="font-size:30px">You are already unsubscribed</h1><p>We will not email you again about this.</p>');
        return;
    }
    public_shell('Stop emails', '<h1 style="font-size:30px">Stop these emails?</h1><p class="muted">We will not email ' . e($l['email']) . ' about JoinPath again.</p>'
        . '<form method="post" action="/unsubscribe" class="card">' . csrf_field() . '<input type="hidden" name="i" value="' . (int)$l['id'] . '"><input type="hidden" name="t" value="' . e((string)$_GET['t']) . '">'
        . '<button class="btn" type="submit">Yes, stop the emails</button></form>');
}

function do_unsubscribe(): void
{
    session_boot();
    // Mail apps send a one-click request with no page token; the signed link itself is the proof.
    $oneClick = (string)($_POST['List-Unsubscribe'] ?? '') === 'One-Click';
    if (!$oneClick) {
        csrf_check();
    }
    $l = recovery_unsub_lookup();
    if (!$l) {
        http_response_code(400);
        public_shell('Stop emails', '<h1 style="font-size:30px">This link is not valid</h1><p>Write to ' . e(support_email()) . ' and we will stop the emails for you.</p>');
        return;
    }
    db_exec('UPDATE recovery_leads SET unsub_at=? WHERE id=? AND unsub_at IS NULL', [now_utc(), (int)$l['id']]);
    public_shell('Stop emails', '<h1 style="font-size:30px">Done</h1><p>We will not email you about this again.</p>');
}
