<?php

declare(strict_types=1);

/**
 * Live presence telemetry: a heartbeat proves a tab is actually on the
 * site, distinct from merely holding a login session.
 */

require_once __DIR__ . '/../../server/php/dni-presence.php';

function presence_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Presence verification failed: {$message}\n");
        exit(1);
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$now = 1_800_000_000;
$server = ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 14) Chrome/120.0 Mobile Safari/537.36'];
$body = [
    'tabId' => 'tab-abc-123', 'path' => '/admin?token=secret', 'panel' => 'admin',
    'title' => 'DNI Admin', 'visibility' => 'visible', 'focused' => true,
    'idleSeconds' => 3, 'language' => 'en-US', 'timezone' => 'America/Los_Angeles',
    'viewportWidth' => 390, 'viewportHeight' => 844,
];

$result = dni_presence_record($body, 42, 'session-one', $server, $pdo, $now);
presence_assert($result['status'] === 'active', 'fresh visible heartbeat is active');

$row = $pdo->query('SELECT * FROM dni_presence')->fetch();
presence_assert($row['path'] === '/admin', 'query string is never stored');
presence_assert((int)$row['user_id'] === 42, 'identity comes from the server session user id');

// Duplicate beat inside the throttle window does not write again.
$again = dni_presence_record($body, 42, 'session-one', $server, $pdo, $now + 2);
presence_assert($again['throttled'] === true, 'duplicate heartbeat is throttled');

// Moving panels counts a page view and restarts the page clock.
$moved = $body;
$moved['path'] = '/mail';
$moved['panel'] = 'mail';
dni_presence_record($moved, 42, 'session-one', $server, $pdo, $now + 20);
$row = $pdo->query('SELECT * FROM dni_presence')->fetch();
presence_assert((int)$row['page_views'] === 2, 'panel change counts a page view');
presence_assert((int)$row['page_started_at'] === $now + 20, 'page clock restarts on move');
presence_assert((int)$row['started_at'] === $now, 'session clock survives page moves');

// Guest tab in a background window.
$guest = $body;
$guest['tabId'] = 'tab-guest-9';
$guest['visibility'] = 'hidden';
$guest['focused'] = false;
dni_presence_record($guest, null, 'session-two', $server, $pdo, $now + 25);

$users = [42 => [
    'id' => 42, 'username' => 'harleytg', 'discordUserId' => '123',
    'lastLoginAt' => '2026-12-18T00:00:00Z', 'personnel' => ['displayName' => 'HarleyTG'],
]];
$snapshot = dni_presence_admin_snapshot($users, [42 => true], dni_presence_key('session-one', 'tab-abc-123'), $pdo, $now + 30);
presence_assert($snapshot['counts']['live'] === 2, 'both tabs are live');
presence_assert($snapshot['counts']['signedInLive'] === 1, 'one signed-in user live');
presence_assert($snapshot['counts']['guestsLive'] === 1, 'one guest live');
presence_assert($snapshot['counts']['hidden'] === 1, 'background tab is hidden, not active');
$self = array_values(array_filter($snapshot['sessions'], static fn(array $s): bool => $s['isSelfTab']));
presence_assert(count($self) === 1 && $self[0]['displayName'] === 'HarleyTG', 'admin own tab is marked');
presence_assert($self[0]['lastLoginAt'] === '2026-12-18T00:00:00Z', 'login time is kept alongside live telemetry');
presence_assert(str_contains($self[0]['device'], 'Phone'), 'device is derived from the user agent');

// Clearance visibility: a user the actor may not see is omitted entirely.
$filtered = dni_presence_admin_snapshot($users, [], '', $pdo, $now + 30);
presence_assert($filtered['counts']['signedInLive'] === 0, 'invisible user is omitted from counts');
presence_assert(count($filtered['sessions']) === 1, 'only the guest remains for a filtered actor');

// Idle and away derivation from real heartbeat age.
$idle = $body;
$idle['idleSeconds'] = 300;
dni_presence_record($idle, 42, 'session-one', $server, $pdo, $now + 60);
$snapshot = dni_presence_admin_snapshot($users, [42 => true], '', $pdo, $now + 65);
$mine = array_values(array_filter($snapshot['sessions'], static fn(array $s): bool => $s['userId'] === 42))[0];
presence_assert($mine['status'] === 'idle', 'no input past the idle window reads idle');
$snapshot = dni_presence_admin_snapshot($users, [42 => true], '', $pdo, $now + 180);
$mine = array_values(array_filter($snapshot['sessions'], static fn(array $s): bool => $s['userId'] === 42))[0];
presence_assert($mine['status'] === 'away', 'missed heartbeats read away, not live');

// Leave beacon ends the session.
$leave = $body;
$leave['event'] = 'leave';
dni_presence_record($leave, 42, 'session-one', $server, $pdo, $now + 200);
$snapshot = dni_presence_admin_snapshot($users, [42 => true], '', $pdo, $now + 230);
$mine = array_values(array_filter($snapshot['sessions'], static fn(array $s): bool => $s['userId'] === 42))[0];
presence_assert($mine['status'] === 'left', 'leave beacon reads left');

echo "DNI live presence telemetry verified: active/idle/hidden/away/left, guest + signed-in, clearance filtering, no query strings stored.\n";
