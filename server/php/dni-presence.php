<?php

declare(strict_types=1);

/**
 * Real live-presence telemetry for DNI Admin.
 *
 * A signed-in session only proves somebody logged in at some point. This
 * layer records what browsers are actually doing right now: every open tab
 * sends a small heartbeat (current route/panel, tab visibility, idle time,
 * viewport, device) and Admin reads the rows back as ACTIVE / IDLE /
 * HIDDEN TAB / AWAY / LEFT. Identity always comes from the server-side PHP
 * session, never from the request body, so a client cannot heartbeat as
 * another user. Query strings are never stored.
 */

require_once __DIR__ . '/dni-embedded.php';

const DNI_PRESENCE_LIVE_WINDOW_SECONDS = 45;
const DNI_PRESENCE_AWAY_WINDOW_SECONDS = 180;
const DNI_PRESENCE_RECENT_WINDOW_SECONDS = 86400;
const DNI_PRESENCE_RETENTION_SECONDS = 604800;
const DNI_PRESENCE_IDLE_SECONDS = 120;

function dni_presence_ensure_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS dni_presence (\n"
        . "  presence_key TEXT PRIMARY KEY,\n"
        . "  user_id INTEGER,\n"
        . "  path TEXT NOT NULL DEFAULT '/',\n"
        . "  panel TEXT NOT NULL DEFAULT '',\n"
        . "  page_title TEXT NOT NULL DEFAULT '',\n"
        . "  visibility TEXT NOT NULL DEFAULT 'visible',\n"
        . "  focused INTEGER NOT NULL DEFAULT 1,\n"
        . "  idle_seconds INTEGER NOT NULL DEFAULT 0,\n"
        . "  started_at INTEGER NOT NULL,\n"
        . "  page_started_at INTEGER NOT NULL,\n"
        . "  last_seen_at INTEGER NOT NULL,\n"
        . "  ended_at INTEGER,\n"
        . "  heartbeat_count INTEGER NOT NULL DEFAULT 0,\n"
        . "  page_views INTEGER NOT NULL DEFAULT 1,\n"
        . "  ip_address TEXT NOT NULL DEFAULT '',\n"
        . "  user_agent TEXT NOT NULL DEFAULT '',\n"
        . "  language TEXT NOT NULL DEFAULT '',\n"
        . "  timezone TEXT NOT NULL DEFAULT '',\n"
        . "  viewport_width INTEGER NOT NULL DEFAULT 0,\n"
        . "  viewport_height INTEGER NOT NULL DEFAULT 0,\n"
        . "  screen_width INTEGER NOT NULL DEFAULT 0,\n"
        . "  screen_height INTEGER NOT NULL DEFAULT 0,\n"
        . "  connection_type TEXT NOT NULL DEFAULT '',\n"
        . "  referrer_host TEXT NOT NULL DEFAULT ''\n"
        . ")"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_dni_presence_last_seen ON dni_presence (last_seen_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_dni_presence_user ON dni_presence (user_id, last_seen_at)');
}

function dni_presence_key(string $sessionId, string $tabId): string
{
    return hash('sha256', $sessionId . '|' . $tabId);
}

function dni_presence_clean_text(mixed $value, int $max): string
{
    $text = trim((string)($value ?? ''));
    $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $max, 'UTF-8');
    }
    return substr($text, 0, $max);
}

function dni_presence_clean_path(mixed $value): string
{
    $path = trim((string)($value ?? '/'));
    // Never store a query string or fragment: they can carry tokens and are
    // not needed to show where somebody is on the site.
    $path = preg_split('/[?#]/', $path)[0] ?? '/';
    if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) {
        $path = '/';
    }
    return dni_presence_clean_text($path, 200);
}

function dni_presence_clamp_int(mixed $value, int $min, int $max): int
{
    return max($min, min($max, (int)($value ?? 0)));
}

/**
 * Record one heartbeat (or a leave beacon) for the current PHP session.
 * Returns the derived status so the client can confirm it is being seen.
 */
function dni_presence_record(array $body, ?int $userId, string $sessionId, array $server, ?PDO $pdo = null, ?int $now = null): array
{
    $pdo ??= dni_embedded_sqlite();
    $now ??= time();
    dni_presence_ensure_table($pdo);

    $tabId = trim((string)($body['tabId'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $tabId)) {
        throw new RuntimeException('Valid presence tab id required.', 422);
    }
    $event = strtolower(trim((string)($body['event'] ?? 'heartbeat')));
    if (!in_array($event, ['heartbeat', 'leave'], true)) {
        $event = 'heartbeat';
    }

    $key = dni_presence_key($sessionId, $tabId);
    $path = dni_presence_clean_path($body['path'] ?? '/');
    $panel = preg_replace('/[^a-z0-9-]/', '', strtolower(trim((string)($body['panel'] ?? '')))) ?? '';
    $panel = substr($panel, 0, 32);

    $statement = $pdo->prepare('SELECT * FROM dni_presence WHERE presence_key = ? LIMIT 1');
    $statement->execute([$key]);
    $existing = $statement->fetch();
    $existing = is_array($existing) ? $existing : null;

    // Throttle duplicate beats from the same tab so a misbehaving client
    // cannot turn presence into a write amplifier.
    if (
        $event === 'heartbeat' && $existing !== null
        && ($now - (int)$existing['last_seen_at']) < 4
        && (string)$existing['path'] === $path
        && (string)$existing['panel'] === $panel
        && empty($existing['ended_at'])
    ) {
        return ['ok' => true, 'status' => dni_presence_status($existing, $now), 'throttled' => true];
    }

    $visibility = strtolower(trim((string)($body['visibility'] ?? 'visible'))) === 'hidden' ? 'hidden' : 'visible';
    if ($event === 'leave') {
        $visibility = 'hidden';
    }

    $samePage = $existing !== null
        && (string)$existing['path'] === $path
        && (string)$existing['panel'] === $panel;
    $longGap = $existing === null || ($now - (int)$existing['last_seen_at']) > 1800;

    $startedAt = $longGap ? $now : (int)$existing['started_at'];
    $pageStartedAt = ($longGap || !$samePage) ? $now : (int)$existing['page_started_at'];
    $pageViews = $longGap ? 1 : (int)$existing['page_views'] + ($samePage ? 0 : 1);
    $heartbeats = $longGap ? 1 : (int)$existing['heartbeat_count'] + 1;

    $referrerHost = '';
    $referrer = trim((string)($body['referrer'] ?? ''));
    if ($referrer !== '') {
        $host = parse_url($referrer, PHP_URL_HOST);
        $referrerHost = is_string($host) ? dni_presence_clean_text($host, 120) : '';
    }

    $row = [
        'presence_key' => $key,
        'user_id' => $userId,
        'path' => $path,
        'panel' => $panel,
        'page_title' => dni_presence_clean_text($body['title'] ?? '', 120),
        'visibility' => $visibility,
        'focused' => !empty($body['focused']) ? 1 : 0,
        'idle_seconds' => dni_presence_clamp_int($body['idleSeconds'] ?? 0, 0, 86400),
        'started_at' => $startedAt,
        'page_started_at' => $pageStartedAt,
        'last_seen_at' => $now,
        'ended_at' => $event === 'leave' ? $now : null,
        'heartbeat_count' => $heartbeats,
        'page_views' => $pageViews,
        'ip_address' => dni_presence_clean_text($server['REMOTE_ADDR'] ?? '', 64),
        'user_agent' => dni_presence_clean_text($server['HTTP_USER_AGENT'] ?? '', 300),
        'language' => dni_presence_clean_text($body['language'] ?? '', 35),
        'timezone' => dni_presence_clean_text($body['timezone'] ?? '', 64),
        'viewport_width' => dni_presence_clamp_int($body['viewportWidth'] ?? 0, 0, 20000),
        'viewport_height' => dni_presence_clamp_int($body['viewportHeight'] ?? 0, 0, 20000),
        'screen_width' => dni_presence_clamp_int($body['screenWidth'] ?? 0, 0, 20000),
        'screen_height' => dni_presence_clamp_int($body['screenHeight'] ?? 0, 0, 20000),
        'connection_type' => dni_presence_clean_text($body['connectionType'] ?? '', 32),
        'referrer_host' => $referrerHost,
    ];

    $columns = array_keys($row);
    $updates = implode(', ', array_map(static fn(string $c): string => $c . ' = excluded.' . $c, array_slice($columns, 1)));
    $sql = 'INSERT INTO dni_presence (' . implode(', ', $columns) . ') VALUES ('
        . implode(', ', array_fill(0, count($columns), '?')) . ') '
        . 'ON CONFLICT(presence_key) DO UPDATE SET ' . $updates;
    $pdo->prepare($sql)->execute(array_values($row));

    // Opportunistic retention sweep; indexed and bounded.
    $pdo->prepare('DELETE FROM dni_presence WHERE last_seen_at < ?')
        ->execute([$now - DNI_PRESENCE_RETENTION_SECONDS]);

    return ['ok' => true, 'status' => dni_presence_status($row, $now), 'throttled' => false];
}

function dni_presence_status(array $row, int $now): string
{
    $age = max(0, $now - (int)($row['last_seen_at'] ?? 0));
    if (!empty($row['ended_at']) && $age > 10) {
        return 'left';
    }
    if ($age <= DNI_PRESENCE_LIVE_WINDOW_SECONDS) {
        if ((string)($row['visibility'] ?? 'visible') === 'hidden') {
            return 'hidden';
        }
        if ((int)($row['idle_seconds'] ?? 0) >= DNI_PRESENCE_IDLE_SECONDS) {
            return 'idle';
        }
        return 'active';
    }
    if ($age <= DNI_PRESENCE_AWAY_WINDOW_SECONDS) {
        return 'away';
    }
    return 'offline';
}

function dni_presence_device_label(string $userAgent): string
{
    $ua = $userAgent;
    $device = 'Desktop';
    if (preg_match('/iPad|Tablet/i', $ua)) {
        $device = 'Tablet';
    } elseif (preg_match('/Android|iPhone|Mobile/i', $ua)) {
        $device = 'Phone';
    }
    $browser = 'Browser';
    foreach ([
        'Edg/' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet',
        'Firefox/' => 'Firefox', 'CriOS' => 'Chrome iOS', 'Chrome/' => 'Chrome',
        'Safari/' => 'Safari',
    ] as $needle => $label) {
        if (str_contains($ua, $needle)) {
            $browser = $label;
            break;
        }
    }
    $os = '';
    foreach ([
        'Windows' => 'Windows', 'Android' => 'Android', 'iPhone' => 'iOS',
        'iPad' => 'iPadOS', 'Mac OS X' => 'macOS', 'Linux' => 'Linux',
    ] as $needle => $label) {
        if (str_contains($ua, $needle)) {
            $os = $label;
            break;
        }
    }
    return trim($device . ' · ' . $browser . ($os !== '' ? ' · ' . $os : ''));
}

/**
 * Admin read model. $visibleUserIds limits signed-in rows to users the
 * actor may see (clearance boundary); guests have no account to protect.
 * $selfKey marks the admin's own tab.
 */
function dni_presence_admin_snapshot(array $usersById, ?array $visibleUserIds, string $selfKey = '', ?PDO $pdo = null, ?int $now = null): array
{
    $pdo ??= dni_embedded_sqlite();
    $now ??= time();
    dni_presence_ensure_table($pdo);

    $statement = $pdo->prepare(
        'SELECT * FROM dni_presence WHERE last_seen_at >= ? ORDER BY last_seen_at DESC LIMIT 200'
    );
    $statement->execute([$now - DNI_PRESENCE_RECENT_WINDOW_SECONDS]);

    $sessions = [];
    $counts = [
        'live' => 0, 'active' => 0, 'idle' => 0, 'hidden' => 0, 'away' => 0,
        'guestsLive' => 0, 'signedInLive' => 0, 'tabsLive' => 0,
    ];
    $liveUsers = [];

    foreach ($statement->fetchAll() as $row) {
        $userId = isset($row['user_id']) && $row['user_id'] !== null ? (int)$row['user_id'] : null;
        if ($userId !== null && $visibleUserIds !== null && !isset($visibleUserIds[$userId])) {
            continue;
        }
        $status = dni_presence_status($row, $now);
        $isLive = in_array($status, ['active', 'idle', 'hidden'], true);
        if ($isLive) {
            $counts['live']++;
            $counts['tabsLive']++;
            $counts[$status]++;
            if ($userId === null) {
                $counts['guestsLive']++;
            } else {
                $liveUsers[$userId] = true;
            }
        } elseif ($status === 'away') {
            $counts['away']++;
        }

        $user = $userId !== null ? ($usersById[$userId] ?? null) : null;
        $personnel = is_array($user['personnel'] ?? null) ? $user['personnel'] : [];
        $sessions[] = [
            'status' => $status,
            'isGuest' => $userId === null,
            'isSelfTab' => $selfKey !== '' && hash_equals($selfKey, (string)$row['presence_key']),
            'userId' => $userId,
            'displayName' => $user === null ? 'Guest' : (string)($personnel['displayName'] ?? $user['guildNick'] ?? $user['globalName'] ?? $user['username'] ?? 'Unknown'),
            'username' => $user['username'] ?? null,
            'discordUserId' => $user['discordUserId'] ?? null,
            'lastLoginAt' => $user['lastLoginAt'] ?? null,
            'path' => (string)$row['path'],
            'panel' => (string)$row['panel'],
            'pageTitle' => (string)$row['page_title'],
            'visibility' => (string)$row['visibility'],
            'focused' => (bool)$row['focused'],
            'idleSeconds' => (int)$row['idle_seconds'],
            'startedAt' => (int)$row['started_at'],
            'pageStartedAt' => (int)$row['page_started_at'],
            'lastSeenAt' => (int)$row['last_seen_at'],
            'endedAt' => isset($row['ended_at']) && $row['ended_at'] !== null ? (int)$row['ended_at'] : null,
            'secondsAgo' => max(0, $now - (int)$row['last_seen_at']),
            'sessionSeconds' => max(0, (int)$row['last_seen_at'] - (int)$row['started_at']),
            'pageSeconds' => max(0, (int)$row['last_seen_at'] - (int)$row['page_started_at']),
            'heartbeatCount' => (int)$row['heartbeat_count'],
            'pageViews' => (int)$row['page_views'],
            'ipAddress' => (string)$row['ip_address'],
            'device' => dni_presence_device_label((string)$row['user_agent']),
            'userAgent' => (string)$row['user_agent'],
            'language' => (string)$row['language'],
            'timezone' => (string)$row['timezone'],
            'viewport' => [(int)$row['viewport_width'], (int)$row['viewport_height']],
            'screen' => [(int)$row['screen_width'], (int)$row['screen_height']],
            'connectionType' => (string)$row['connection_type'],
            'referrerHost' => (string)$row['referrer_host'],
        ];
    }

    $counts['signedInLive'] = count($liveUsers);

    return [
        'ok' => true,
        'generatedAt' => $now,
        'liveWindowSeconds' => DNI_PRESENCE_LIVE_WINDOW_SECONDS,
        'counts' => $counts,
        'sessions' => $sessions,
    ];
}
