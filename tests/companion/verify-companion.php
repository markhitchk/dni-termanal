<?php

declare(strict_types=1);

/**
 * DNI Companion integration tests: php tests/companion/verify-companion.php
 * Temp PDO + fake embedded users; site auth/clearance functions are stubbed
 * with the same signatures as server/php/{dni,dni-embedded,dni-authz,
 * dni-clearance}.php. Exits non-zero on failure.
 */

// ---- site function stubs (same signatures as production) ----
const DNI_CLEARANCE_CL_NON = 0;
const DNI_CLEARANCE_CL0_UTO = 1;
const DNI_CLEARANCE_CL4_MET = 5;

function dni_config(string $key, ?string $default = null): string
{
    $value = getenv($key);
    if ($value !== false && trim((string) $value) !== '') {
        return trim((string) $value);
    }
    if ($default !== null) {
        return $default;
    }
    throw new RuntimeException("Missing DNI runtime configuration: {$key}");
}
function dni_start_session(): void {}
function dni_embedded_transaction(?callable $mutator = null): array
{
    return $GLOBALS['__dni_companion_test_db'];
}
function dni_embedded_current_user(array $db): ?array
{
    $id = $_SESSION['dni_embedded_user_id'] ?? null;
    foreach ($db['users'] as $user) {
        if ((int) $user['id'] === (int) $id) {
            return $user;
        }
    }
    return null;
}
function dni_is_citizen_user(?array $user): bool
{
    return $user !== null && !empty($user['testCitizen']);
}
function dni_is_admin_authorized(?array $user): bool
{
    return $user !== null && !empty($user['testAdmin']);
}
function dni_is_services_responder_authorized(?array $user): bool
{
    return $user !== null && !dni_is_citizen_user($user)
        && (!empty($user['testResponder']) || dni_is_admin_authorized($user));
}
function dni_embedded_effective_clearance_state(array $user): array
{
    return ['level' => (int) ($user['testClearance'] ?? 0)];
}

$GLOBALS['__dni_companion_test_db'] = ['users' => [
    ['id' => 1, 'username' => 'alice', 'globalName' => 'Alice', 'accountStatus' => 'active', 'testClearance' => 1],
    ['id' => 2, 'username' => 'bob', 'globalName' => 'Bob Medic', 'accountStatus' => 'active', 'testClearance' => 2, 'testResponder' => true],
    ['id' => 3, 'username' => 'carol', 'globalName' => 'Carol', 'accountStatus' => 'active', 'testClearance' => 1],
    ['id' => 4, 'username' => 'command', 'globalName' => 'Commander', 'accountStatus' => 'active', 'testClearance' => 5],
    ['id' => 5, 'username' => 'citizen', 'globalName' => 'Citizen', 'accountStatus' => 'active', 'testClearance' => 0, 'testCitizen' => true],
    ['id' => 6, 'username' => 'spammer', 'globalName' => 'Spammer', 'accountStatus' => 'active', 'testClearance' => 1],
]];

require_once dirname(__DIR__, 2) . '/server/php/dni-companion.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? "ok   " : "FAIL ") . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

// Feature flag default off, explicit on.
putenv('DNI_COMPANION_ENABLED');
check('flag default off', dni_companion_enabled() === false);
putenv('DNI_COMPANION_ENABLED=0');
check('flag off with 0', dni_companion_enabled() === false);
putenv('DNI_COMPANION_ENABLED=1');
check('flag on with 1', dni_companion_enabled() === true);
putenv('DNI_COMPANION_ENABLED');

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
dni_companion_ensure_schema($pdo);
dni_companion_ensure_schema($pdo); // idempotent
check('schema applies twice', true);
$tables = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name LIKE 'dni_%'")
    ->fetchColumn();
check('9 companion tables', (int) $tables === 9);

$now = dni_companion_now_ms();

// Citizens excluded from session identity.
$_SESSION['dni_embedded_user_id'] = 5;
check('citizen excluded from current user', dni_companion_current_user() === null);
$_SESSION['dni_embedded_user_id'] = 1;
check('member current user', (dni_companion_current_user()['username'] ?? null) === 'alice');
check('command gate CL4', dni_companion_can_command($GLOBALS['__dni_companion_test_db']['users'][3]) === true
    && dni_companion_can_command($GLOBALS['__dni_companion_test_db']['users'][0]) === false);
check('claim gate responder', dni_companion_can_claim($GLOBALS['__dni_companion_test_db']['users'][1]) === true
    && dni_companion_can_claim($GLOBALS['__dni_companion_test_db']['users'][0]) === false);

// Token lifecycle (member ids are embedded user ids as strings).
$token = dni_companion_token_generate($pdo, '1', $now);
check('token format', str_starts_with($token, 'dni_') && strlen($token) > 40);
check('token authenticates (Bearer)', dni_companion_authenticate_token($pdo, 'Bearer ' . $token, $now) === '1');
check('token authenticates (X-DNI-Token fallback)', dni_companion_authenticate_token($pdo, null, $now, $token) === '1');
check('wrong token refused', dni_companion_authenticate_token($pdo, 'Bearer dni_nope', $now) === null);
check('no header refused', dni_companion_authenticate_token($pdo, null, $now) === null);
$citizenToken = dni_companion_token_generate($pdo, '5', $now);
check('citizen token refused', dni_companion_authenticate_token($pdo, 'Bearer ' . $citizenToken, $now) === null);
$token2 = dni_companion_token_generate($pdo, '1', $now);
check('regenerate revokes old', dni_companion_authenticate_token($pdo, 'Bearer ' . $token, $now) === null);
check('new token works', dni_companion_authenticate_token($pdo, 'Bearer ' . $token2, $now) === '1');
$stored = $pdo->query("SELECT token_hash FROM dni_telemetry_tokens WHERE member_id='1' AND revoked_at IS NULL")
    ->fetchColumn();
check('only SHA-256 stored', $stored === hash('sha256', $token2) && $stored !== $token2);

// Heartbeat + roster + expiry + clearance + hide-location.
[$s, $b] = dni_companion_handle_heartbeat($pdo, '1', [
    'v' => 1, 'in_game' => true, 'role' => 'pilot', 'ship' => 'Hammerhead',
    'location' => ['Stanton', 'Crusader'], 'jurisdiction' => 'Crusader Security',
    'health' => 0.96, 'shields' => 0.78, 'crimestat' => 0,
], $now);
check('heartbeat ok + version info', $s === 200 && $b['sdk_version'] === '5.0.4');
[$s] = dni_companion_handle_heartbeat($pdo, '1', ['v' => 2], $now);
check('bad schema rejected', $s === 400);
[$s, $b] = dni_companion_roster($pdo, '4', $now + 1000);
check('roster shows alice with display name', $s === 200 && count($b['members']) === 1
    && $b['members'][0]['ship'] === 'Hammerhead' && $b['members'][0]['member_name'] === 'Alice');
[$s, $b] = dni_companion_roster($pdo, '4', $now + 20000);
check('presence expires after 15s', count($b['members']) === 0);
$pdo->exec("INSERT INTO dni_member_settings (member_id, hide_location, min_clearance)
            VALUES ('1', 0, 6) ON CONFLICT(member_id) DO UPDATE SET min_clearance = 6");
dni_companion_handle_heartbeat($pdo, '1', ['v' => 1, 'in_game' => true], $now + 21000);
[$s, $b] = dni_companion_roster($pdo, '4', $now + 22000); // CL4=5 < 6
check('clearance filters roster', count($b['members']) === 0);
$pdo->exec("UPDATE dni_member_settings SET min_clearance = 0, hide_location = 1 WHERE member_id = '1'");
dni_companion_handle_heartbeat($pdo, '1', [
    'v' => 1, 'in_game' => true, 'location' => ['Pyro'], 'jurisdiction' => 'None',
], $now + 23000);
[$s, $b] = dni_companion_roster($pdo, '4', $now + 24000);
check('website hide-location enforced server-side',
    count($b['members']) === 1 && $b['members'][0]['location'] === null);
$pdo->exec("UPDATE dni_member_settings SET hide_location = 0 WHERE member_id = '1'");

// Events: idempotency + distress lifecycle.
$downed = ['v' => 1, 'type' => 'downed', 'ts' => $now, 'idempotency_key' => 'k1',
           'location' => ['Pyro', 'Checkmate'], 'health' => 0.18];
[$s, $b] = dni_companion_handle_event($pdo, '1', $downed, $now + 30000);
check('downed event ok', $s === 200 && $b['duplicate'] === false);
[$s, $b] = dni_companion_handle_event($pdo, '1', $downed, $now + 31000);
check('duplicate event deduped', $s === 200 && $b['duplicate'] === true);
check('distress opened once', count(dni_companion_active_distress($pdo)) === 1);
[$s] = dni_companion_handle_event($pdo, '1',
    ['v' => 1, 'type' => 'kill', 'idempotency_key' => 'k2'], $now + 32000);
check('unknown event type rejected', $s === 400);
$distressId = dni_companion_active_distress($pdo)[0]['id'];
[$s] = dni_companion_claim_distress($pdo, $distressId, '1', $now + 33000);
check('cannot claim own distress', $s === 409);
[$s] = dni_companion_claim_distress($pdo, $distressId, '2', $now + 33000);
check('responder claim works', $s === 200);
[$s] = dni_companion_claim_distress($pdo, $distressId, '3', $now + 34000);
check('double claim refused', $s === 409);
dni_companion_handle_event($pdo, '1',
    ['v' => 1, 'type' => 'respawn', 'idempotency_key' => 'k3'], $now + 35000);
check('respawn resolves distress', count(dni_companion_active_distress($pdo)) === 0);

// Ready-check.
[$s, $b] = dni_companion_create_op($pdo, '4', 'Strike Group', $now + 40000);
check('command creates op', $s === 200 && $b['op_id'] > 0);
[$s] = dni_companion_create_op($pdo, '1', 'Nope', $now + 40000);
check('non-command cannot create op', $s === 403);
[$s] = dni_companion_ready_response($pdo, '1', ['ready' => true, 'ship' => 'Hammerhead', 'role' => 'pilot'], $now + 41000);
check('ready response ok', $s === 200);
$op = dni_companion_current_op($pdo);
check('op shows response', $op !== null && count($op['responses']) === 1 && $op['responses'][0]['ready']);

// Session summary + after-action.
[$s, $b] = dni_companion_handle_session_summary($pdo, '1', [
    'v' => 1, 'started_at' => $now, 'deaths' => 1, 'downed' => 2, 'respawns' => 1,
    'ships' => ['Hammerhead'], 'locations' => ['Stanton · Crusader'],
    'idempotency_key' => 'sum1',
], $now + 50000);
check('session summary ok', $s === 200 && $b['duplicate'] === false);
$aa = dni_companion_after_action($pdo);
check('after-action has events + summaries',
    count($aa['events']) >= 2 && count($aa['summaries']) === 1);

// Rate limit.
$limited = false;
for ($i = 0; $i < 100; $i++) {
    [$s] = dni_companion_handle_heartbeat($pdo, '6', ['v' => 1, 'in_game' => true], $now + 60000);
    if ($s === 429) {
        $limited = true;
        break;
    }
}
check('heartbeat rate-limited', $limited);

// Revoke.
dni_companion_token_revoke($pdo, '1', $now + 70000);
check('revoked token refused', dni_companion_authenticate_token($pdo, 'Bearer ' . $token2, $now) === null);

echo $failures === 0 ? "\nALL PASS\n" : "\n{$failures} FAILURES\n";
exit($failures === 0 ? 0 : 1);
