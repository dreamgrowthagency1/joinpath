<?php
declare(strict_types=1);

/* ---------- plan state (30 day plans, 5 day warning, 3 day grace) ---------- */
function local_today(): string
{
    return to_local(now_utc(), 'Y-m-d');
}

function ymd_label(string $ymd): string
{
    return date('j M', strtotime($ymd . ' 12:00:00 UTC'));
}

const LP_WARN_DAYS = 5;
const LP_GRACE_DAYS = 3;

function buy_url(): string
{
    return (string)cfg('buy_url', 'https://dream-growth-agency.vizible.in/p/join-path-one-month-plan');
}

function plan_days_between(string $fromYmd, string $toYmd): int
{
    return (int)round((strtotime($toYmd . ' 12:00:00 UTC') - strtotime($fromYmd . ' 12:00:00 UTC')) / 86400);
}

function plan_add_days(string $ymd, int $days): string
{
    return gmdate('Y-m-d', strtotime($ymd . ' 12:00:00 UTC') + $days * 86400);
}

/**
 * state: none (no end date, never limited), active, expiring (5 days or less left),
 * grace (ended, pages still online), paused (pages offline), suspended (set by admin).
 */
function plan_info(array $a): array
{
    $end = (string)($a['paid_until'] ?? '');
    $info = ['state' => 'none', 'end' => $end, 'left' => null, 'grace_end' => null, 'online' => true,
        'renewed' => (string)($a['renewed_at'] ?? '')];
    if (($a['status'] ?? '') === 'suspended') {
        $info['state'] = 'suspended';
        $info['online'] = false;
        return $info;
    }
    if ($end === '') {
        return $info;
    }
    $left = plan_days_between(local_today(), $end);
    $info['left'] = $left;
    $info['grace_end'] = plan_add_days($end, LP_GRACE_DAYS);
    if ($left > LP_WARN_DAYS) {
        $info['state'] = 'active';
    } elseif ($left >= 0) {
        $info['state'] = 'expiring';
    } elseif ($left >= -LP_GRACE_DAYS) {
        $info['state'] = 'grace';
    } else {
        $info['state'] = 'paused';
        $info['online'] = false;
    }
    return $info;
}

function plan_state_chip(array $i): string
{
    switch ($i['state']) {
        case 'suspended':
            return chip('bad', 'Suspended');
        case 'none':
            return chip('mute', 'No end date');
        case 'active':
            return chip('ok', 'Active');
        case 'expiring':
            return chip('warn', $i['left'] === 0 ? 'Ends today' : 'Ends in ' . $i['left'] . ($i['left'] === 1 ? ' day' : ' days'));
        case 'grace':
            return chip('warn', 'Grace until ' . ymd_label($i['grace_end']));
        default:
            return chip('bad', 'Pages offline');
    }
}

function plan_days_text(array $i): string
{
    if ($i['left'] === null) {
        return '–';
    }
    if ($i['left'] > 1) {
        return $i['left'] . ' days left';
    }
    if ($i['left'] === 1) {
        return '1 day left';
    }
    if ($i['left'] === 0) {
        return 'Ends today';
    }
    return abs($i['left']) . ($i['left'] === -1 ? ' day' : ' days') . ' ago';
}

/** New end date after paying for one more month: from today, or from the current end date if the plan is still running. */
function plan_extend_date(array $a): string
{
    $base = (!empty($a['paid_until']) && $a['paid_until'] >= local_today()) ? $a['paid_until'] : local_today();
    return plan_add_days($base, 30);
}

function plan_extend(int $accountId): string
{
    $a = db_one('SELECT * FROM accounts WHERE id=?', [$accountId]);
    $new = plan_extend_date($a ?: []);
    db_update('accounts', $accountId, ['paid_until' => $new, 'status' => 'active', 'renewed_at' => local_today(), 'reminded_for' => null]);
    return $new;
}

/* ---------- emails to clients ---------- */
function plan_mail_welcome(string $name, string $email, string $password, string $paid): bool
{
    return lp_mail($email, 'Your JoinPath login',
        'Hi ' . ($name !== '' ? $name : 'there') . ",\n\nThank you for your payment. Your JoinPath account is ready" . ($paid !== '' ? ' (active until ' . ymd_label($paid) . ')' : '') . ".\n\nLog in: "
        . rtrim((string)cfg('app_url', ''), '/') . "/app\nEmail: " . $email . "\nTemporary password: " . $password
        . "\n\nPlease change your password after you log in (Account page).\n\nNeed help? Reply to this email or write to " . support_email() . ".\n\nJoinPath by Dream Growth Agency", support_email());
}

function plan_mail_renewed(string $name, string $email, string $new): bool
{
    return lp_mail($email, 'JoinPath renewed until ' . ymd_label($new),
        'Hi ' . ($name !== '' ? $name : 'there') . ",\n\nThank you. Your JoinPath plan is renewed until " . ymd_label($new) . ".\n\nLog in: "
        . rtrim((string)cfg('app_url', ''), '/') . "/app\nUse your existing password.\n\nNeed help? Reply to this email or write to " . support_email() . ".\n\nJoinPath by Dream Growth Agency", support_email());
}

function plan_mail_reminder(string $name, string $email, string $end, int $left): bool
{
    $when = $left <= 0 ? 'today' : 'in ' . $left . ($left === 1 ? ' day' : ' days');
    return lp_mail($email, 'Your JoinPath plan ends ' . ($left <= 0 ? 'today' : 'on ' . ymd_label($end)),
        'Hi ' . ($name !== '' ? $name : 'there') . ",\n\nYour JoinPath plan ends " . $when . ' (' . ymd_label($end) . ").\n\nTo keep your pages running, renew here:\n" . buy_url()
        . "\n\nAfter you pay, fill in the short form on the page you land on. We check the payment and extend your plan.\n\nIf the plan ends, your pages stay online for " . LP_GRACE_DAYS
        . " more days. After that they go offline until you renew. Your data is kept.\n\nQuestions? Reply to this email or write to " . support_email() . ".\n\nJoinPath by Dream Growth Agency", support_email());
}

/** Called from cron. At most once an hour. One reminder per plan period. */
function plan_send_reminders(): void
{
    if (!rate_hit('cron:remind', 1, 3600)) {
        return;
    }
    $rows = db_all("SELECT * FROM accounts WHERE status='active' AND paid_until IS NOT NULL AND id NOT IN (SELECT account_id FROM users WHERE is_admin=1 OR is_manager=1) ORDER BY id LIMIT 200");
    $n = 0;
    foreach ($rows as $a) {
        $i = plan_info($a);
        if ($i['state'] !== 'expiring' || ($a['reminded_for'] ?? '') === $a['paid_until']) {
            continue;
        }
        $ok = false;
        foreach (db_all('SELECT name,email FROM users WHERE account_id=? AND is_admin=0', [$a['id']]) as $u) {
            $ok = plan_mail_reminder((string)$u['name'], (string)$u['email'], (string)$a['paid_until'], (int)$i['left']) || $ok;
        }
        if ($ok) {
            db_update('accounts', (int)$a['id'], ['reminded_for' => $a['paid_until']]);
        }
        if (++$n >= 20) {
            break;
        }
    }
}

/* ------------------------------------------------------------ page limit */
const LP_DEFAULT_PAGE_LIMIT = 5;

/**
 * How many pages an account may have. Live and draft pages count, paused ones do not.
 * The admin's own account has no limit (limit 0).
 */
function page_quota(int $accountId): array
{
    $a = db_one('SELECT page_limit FROM accounts WHERE id=?', [$accountId]);
    $unlimited = (bool)db_one('SELECT id FROM users WHERE account_id=? AND is_admin=1', [$accountId]);
    $limit = $a ? (int)$a['page_limit'] : LP_DEFAULT_PAGE_LIMIT;
    $used = (int)db_val("SELECT COUNT(*) FROM pages WHERE account_id=? AND status<>'paused'", [$accountId]);
    return ['used' => $used, 'limit' => $limit, 'unlimited' => $unlimited, 'full' => !$unlimited && $used >= $limit];
}

function page_limit_message(array $q): string
{
    return 'You are using all ' . $q['limit'] . ' pages of your plan. Delete or pause a page you no longer need, or email ' . support_email() . ' to get more pages.';
}

/** Remove a page and everything recorded for it. */
function page_delete(array $page): void
{
    $id = (int)$page['id'];
    foreach (['visitors', 'invite_links', 'joins', 'meta_events', 'health_checks'] as $t) {
        db_exec("DELETE FROM $t WHERE page_id=?", [$id]);
    }
    db_exec('DELETE FROM pages WHERE id=?', [$id]);
    // Stop the bot's webhook, unless another page of this account still uses the same bot.
    if (!empty($page['bot_token_enc']) && !db_one('SELECT id FROM pages WHERE bot_id=? AND account_id=?', [$page['bot_id'], $page['account_id']])) {
        $tok = dec((string)$page['bot_token_enc']);
        if ($tok !== '') {
            tg_call($tok, 'deleteWebhook');
        }
    }
}
