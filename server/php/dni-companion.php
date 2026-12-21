<?php

declare(strict_types=1);

/**
 * DNI Companion website integration (flag-gated, default OFF).
 *
 * Adapted from the standalone companion bundle (markhitchk/dni-companion
 * website/) for dni-termanal: every function is dni_companion_* prefixed
 * (site core already owns dni_config/dni_db/dni_csrf_token/dni_read_json_body),
 * tables live as side tables in the shared SQLite DB via
 * dni_embedded_sqlite() (never in the dni_store JSON blob — 1 Hz heartbeats
 * must not rewrite it), and identity/clearance come from the real Discord
 * session + embedded user store.
 *
 * Gate: DNI_COMPANION_ENABLED runtime config, default off. While off, every
 * companion API route and page returns 404. Merging to main auto-deploys to
 * dreadnoughtimperium.org (Vayner's VPS) — do not merge/enable without
 * Vayner approval. Fleet Board pooling also needs the RSI Developer Terms
 * section 5 decision; uploads stay token-gated and opt-in per member.
 *
 * Handlers return [httpStatus, body] and take PDO + clock explicitly so
 * tests/companion/verify-companion.php can run them without HTTP.
 * Server time is authoritative. The game passphrase is never accepted here.
 */

const DNI_COMPANION_PRESENCE_TTL_MS = 15000;
const DNI_COMPANION_EVENT_TYPES = ['spawn', 'dead', 'enter_seat', 'leave_seat', 'respawn', 'downed', 'distress_manual'];

/** Feature flag: default OFF. Only explicit truthy config enables it. */
function dni_companion_enabled(): bool
{
    $raw = strtolower(trim(dni_config('DNI_COMPANION_ENABLED', '0')));
    return in_array($raw, ['1', 'true', 'on', 'yes'], true);
}

function dni_companion_now_ms(): int
{
    return (int) round(microtime(true) * 1000);
}

/** Idempotent schema for the 9 companion side tables. Safe while flag off. */
function dni_companion_ensure_schema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
-- DNI Companion website schema (SQLite). Idempotent: safe to re-run.

CREATE TABLE IF NOT EXISTS dni_telemetry_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    member_id TEXT NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,          -- SHA-256 hex, never the token
    created_at INTEGER NOT NULL,              -- unix ms, server time
    last_used_at INTEGER,
    revoked_at INTEGER
);
CREATE INDEX IF NOT EXISTS idx_dni_tokens_member ON dni_telemetry_tokens(member_id);

CREATE TABLE IF NOT EXISTS dni_telemetry_presence (
    member_id TEXT PRIMARY KEY,
    updated_at INTEGER NOT NULL,              -- unix ms; expires after 15 s
    in_game INTEGER NOT NULL DEFAULT 0,
    mode TEXT, locomotion TEXT, role TEXT,
    ship TEXT, ship_class TEXT,
    location_json TEXT, jurisdiction TEXT,
    health REAL, shields REAL, hull REAL,
    crimestat INTEGER,
    downed INTEGER NOT NULL DEFAULT 0,
    contract TEXT,
    min_clearance INTEGER NOT NULL DEFAULT 0  -- who may see this member
);

CREATE TABLE IF NOT EXISTS dni_telemetry_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    member_id TEXT NOT NULL,
    type TEXT NOT NULL,                       -- spawn|dead|enter_seat|leave_seat|respawn|downed|distress_manual
    ts INTEGER NOT NULL,                      -- server unix ms (authoritative)
    client_ts INTEGER,
    location_json TEXT, jurisdiction TEXT, health REAL,
    payload_json TEXT NOT NULL,
    idempotency_key TEXT NOT NULL UNIQUE
);
CREATE INDEX IF NOT EXISTS idx_dni_events_member_ts ON dni_telemetry_events(member_id, ts);

-- Phase 2: distress dispatch
CREATE TABLE IF NOT EXISTS dni_distress_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    member_id TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'open',      -- open|claimed|resolved|cancelled
    kind TEXT NOT NULL,                       -- downed|dead|distress_manual
    location_json TEXT, jurisdiction TEXT, health REAL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    claimed_by TEXT,
    claimed_at INTEGER,
    resolved_at INTEGER,
    source_event_id INTEGER REFERENCES dni_telemetry_events(id)
);
CREATE INDEX IF NOT EXISTS idx_dni_distress_status ON dni_distress_requests(status, created_at);
-- One open/claimed distress per member.
CREATE UNIQUE INDEX IF NOT EXISTS idx_dni_distress_one_active
    ON dni_distress_requests(member_id) WHERE status IN ('open','claimed');

-- Phase 3: ops, ready-check, after-action, service records
CREATE TABLE IF NOT EXISTS dni_op_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    created_by TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    ended_at INTEGER,
    status TEXT NOT NULL DEFAULT 'ready_check' -- ready_check|active|complete
);

CREATE TABLE IF NOT EXISTS dni_ready_responses (
    op_id INTEGER NOT NULL REFERENCES dni_op_sessions(id),
    member_id TEXT NOT NULL,
    ready INTEGER NOT NULL,                   -- 1 ready, 0 wait
    ship TEXT, role TEXT,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (op_id, member_id)
);

CREATE TABLE IF NOT EXISTS dni_session_summaries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    member_id TEXT NOT NULL,
    started_at INTEGER, ended_at INTEGER NOT NULL,
    deaths INTEGER NOT NULL DEFAULT 0,
    downed INTEGER NOT NULL DEFAULT 0,
    respawns INTEGER NOT NULL DEFAULT 0,
    ships_json TEXT, locations_json TEXT,
    payload_json TEXT NOT NULL,
    idempotency_key TEXT UNIQUE
);
CREATE INDEX IF NOT EXISTS idx_dni_summaries_member ON dni_session_summaries(member_id, ended_at);

-- Per-member website-side privacy settings (enforced server-side too)
CREATE TABLE IF NOT EXISTS dni_member_settings (
    member_id TEXT PRIMARY KEY,
    hide_location INTEGER NOT NULL DEFAULT 0,
    min_clearance INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS dni_rate_limits (
    member_id TEXT NOT NULL,
    bucket TEXT NOT NULL,
    window_start INTEGER NOT NULL,
    count INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (member_id, bucket)
);
SQL);
}

/**
 * Retention cleanup, called opportunistically from heartbeat/event handlers
 * (no cron assumed). Presence is read-side expired after 15 s; rows are
 * dropped after 1 day. Events/summaries/distress kept 90 days, rate-limit
 * windows 2 days. Adjust with the org privacy decision before launch.
 */
function dni_companion_cleanup(PDO $pdo, int $now): void
{
    static $lastRun = 0;
    if ($now - $lastRun < 3600000) {
        return; // at most hourly per process
    }
    $lastRun = $now;
    $day = 86400000;
    $pdo->prepare('DELETE FROM dni_telemetry_presence WHERE updated_at < ?')->execute([$now - $day]);
    $pdo->prepare('DELETE FROM dni_telemetry_events WHERE ts < ?')->execute([$now - 90 * $day]);
    $pdo->prepare('DELETE FROM dni_session_summaries WHERE ended_at < ?')->execute([$now - 90 * $day]);
    $pdo->prepare("DELETE FROM dni_distress_requests WHERE status IN ('resolved','cancelled') AND updated_at < ?")
        ->execute([$now - 90 * $day]);
    $pdo->prepare('DELETE FROM dni_rate_limits WHERE window_start < ?')
        ->execute([intdiv($now, 60000) - 2880]);
}

// ---------- identity / clearance (real site hooks) ----------

/** Signed-in non-citizen member from the Discord session, or null. */
function dni_companion_current_user(): ?array
{
    dni_start_session();
    $db = dni_embedded_transaction();
    $user = dni_embedded_current_user($db);
    if ($user === null || dni_is_citizen_user($user)) {
        return null; // citizens are excluded from companion entirely
    }
    return $user;
}

function dni_companion_member_id(array $user): string
{
    return (string) (int) $user['id'];
}

function dni_companion_display_name(array $user): string
{
    return (string) ($user['personnel']['displayName'] ?? $user['guildNick']
        ?? $user['globalName'] ?? $user['username'] ?? $user['id']);
}

/** Effective clearance level 0..6 (CL_NON..CLA_DIS). */
function dni_companion_clearance(array $user): int
{
    return (int) dni_embedded_effective_clearance_state($user)['level'];
}

/**
 * Who may create ops / run ready-checks.
 * Decision: CL4_MET (5) or admin. The standalone bundle used >=5 on its own
 * scale; on the site ladder 5 is CL4_MET, keeping ready-check creation at
 * command level. Lower to DNI_CLEARANCE_CL3_CON (4) only by org decision.
 */
function dni_companion_can_command(array $user): bool
{
    return dni_companion_clearance($user) >= DNI_CLEARANCE_CL4_MET
        || dni_is_admin_authorized($user);
}

/** Who may claim/resolve distress: Services responders (Medical Corps) + Admin. */
function dni_companion_can_claim(array $user): bool
{
    return dni_is_services_responder_authorized($user);
}

/** Look a member up in the embedded store by companion member id. */
function dni_companion_user_by_id(string $memberId): ?array
{
    $db = dni_embedded_transaction();
    foreach ((array) ($db['users'] ?? []) as $user) {
        if (is_array($user) && (string) (int) ($user['id'] ?? 0) === $memberId
            && ($user['accountStatus'] ?? 'active') === 'active') {
            return $user;
        }
    }
    return null;
}

function dni_companion_member_display_name(string $memberId): string
{
    $user = dni_companion_user_by_id($memberId);
    return $user === null ? $memberId : dni_companion_display_name($user);
}

function dni_companion_clearance_for_member_id(string $memberId): int
{
    $user = dni_companion_user_by_id($memberId);
    return $user === null ? 0 : dni_companion_clearance($user);
}

function dni_companion_can_command_member_id(string $memberId): bool
{
    $user = dni_companion_user_by_id($memberId);
    return $user !== null && !dni_is_citizen_user($user) && dni_companion_can_command($user);
}

/**
 * Distress Discord ping via runtime config webhook. No-op when
 * DNI_COMPANION_DISTRESS_WEBHOOK_URL is unset; never commit a webhook URL.
 * Fire-and-forget with a short timeout so event ingest cannot hang on it.
 */
function dni_companion_notify_distress(array $distress): void
{
    $url = trim(dni_config('DNI_COMPANION_DISTRESS_WEBHOOK_URL', ''));
    if ($url === '' || !str_starts_with($url, 'https://')) {
        return;
    }
    $name = dni_companion_member_display_name((string) ($distress['member_id'] ?? ''));
    $kind = (string) ($distress['kind'] ?? 'distress');
    $location = is_array($distress['location'] ?? null)
        ? implode(' · ', array_map('strval', $distress['location'])) : '';
    $content = 'DNI Companion distress: ' . $name . ' (' . $kind . ')'
        . ($location !== '' ? ' at ' . $location : '')
        . ' — claim at https://www.dreadnoughtimperium.org/companion.php?view=services';
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json
",
        'content' => json_encode(['content' => $content]),
        'timeout' => 3,
        'ignore_errors' => true,
    ]]);
    @file_get_contents($url, false, $context);
}


// ---------- tokens ----------

/** Generate a token; shown once. One active token per member. */
function dni_companion_token_generate(PDO $pdo, string $memberId, int $now): string {
    $token = 'dni_' . bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE dni_telemetry_tokens SET revoked_at = ? WHERE member_id = ? AND revoked_at IS NULL')
        ->execute([$now, $memberId]);
    $pdo->prepare('INSERT INTO dni_telemetry_tokens (member_id, token_hash, created_at) VALUES (?, ?, ?)')
        ->execute([$memberId, hash('sha256', $token), $now]);
    return $token;
}

function dni_companion_token_revoke(PDO $pdo, string $memberId, int $now): void {
    $pdo->prepare('UPDATE dni_telemetry_tokens SET revoked_at = ? WHERE member_id = ? AND revoked_at IS NULL')
        ->execute([$now, $memberId]);
}

function dni_companion_token_status(PDO $pdo, string $memberId): ?array {
    $stmt = $pdo->prepare(
        'SELECT created_at, last_used_at FROM dni_telemetry_tokens
         WHERE member_id = ? AND revoked_at IS NULL ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$memberId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Resolve Authorization: Bearer <token> to a member id, or null. */
function dni_companion_authenticate_token(PDO $pdo, ?string $authHeader, int $now, ?string $fallbackToken = null): ?string {
    // Authorization is primary; X-DNI-Token is the fallback for Apache/FastCGI
    // setups that strip Authorization before PHP (verify on the VPS).
    $token = '';
    if (is_string($authHeader) && str_starts_with($authHeader, 'Bearer ')) {
        $token = trim(substr($authHeader, 7));
    } elseif (is_string($fallbackToken)) {
        $token = trim($fallbackToken);
    }
    if ($token === '' || strlen($token) > 200) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT id, member_id FROM dni_telemetry_tokens WHERE token_hash = ? AND revoked_at IS NULL'
    );
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    // Citizens / removed members lose companion access even with a token
    // issued earlier; identity comes from the embedded user store.
    $user = dni_companion_user_by_id((string) $row['member_id']);
    if ($user === null || dni_is_citizen_user($user)) {
        return null;
    }
    $pdo->prepare('UPDATE dni_telemetry_tokens SET last_used_at = ? WHERE id = ?')
        ->execute([$now, $row['id']]);
    return $row['member_id'];
}

// ---------- validation helpers ----------

function dni_companion_str($value, int $maxLen): ?string {
    return is_string($value) && strlen($value) <= $maxLen ? $value : null;
}

function dni_companion_ratio($value): ?float {
    return (is_int($value) || is_float($value)) && $value >= 0 && $value <= 1
        ? (float) $value : null;
}

function dni_companion_location($value): ?array {
    if (!is_array($value) || count($value) > 6) {
        return null;
    }
    $out = [];
    foreach ($value as $part) {
        $s = dni_companion_str($part, 80);
        if ($s === null) {
            return null;
        }
        $out[] = $s;
    }
    return $out;
}

function dni_companion_rate_limited(PDO $pdo, string $memberId, string $bucket, int $now, int $maxPerMinute): bool {
    $window = intdiv($now, 60000);
    $stmt = $pdo->prepare('SELECT window_start, count FROM dni_rate_limits WHERE member_id = ? AND bucket = ?');
    $stmt->execute([$memberId, $bucket]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int) $row['window_start'] !== $window) {
        $pdo->prepare('INSERT OR REPLACE INTO dni_rate_limits (member_id, bucket, window_start, count) VALUES (?, ?, ?, 1)')
            ->execute([$memberId, $bucket, $window]);
        return false;
    }
    if ((int) $row['count'] >= $maxPerMinute) {
        return true;
    }
    $pdo->prepare('UPDATE dni_rate_limits SET count = count + 1 WHERE member_id = ? AND bucket = ?')
        ->execute([$memberId, $bucket]);
    return false;
}

function dni_companion_member_settings(PDO $pdo, string $memberId): array {
    $stmt = $pdo->prepare('SELECT hide_location, min_clearance FROM dni_member_settings WHERE member_id = ?');
    $stmt->execute([$memberId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row
        ? ['hide_location' => (bool) $row['hide_location'], 'min_clearance' => (int) $row['min_clearance']]
        : ['hide_location' => false, 'min_clearance' => 0];
}

// ---------- heartbeat ----------

/** POST /api/dni/telemetry/heartbeat — schema v1, 1 Hz max per member. */
function dni_companion_handle_heartbeat(PDO $pdo, string $memberId, array $body, int $now): array {
    dni_companion_cleanup($pdo, $now);
    if (($body['v'] ?? null) !== 1) {
        return [400, ['error' => 'unsupported schema version']];
    }
    if (dni_companion_rate_limited($pdo, $memberId, 'heartbeat', $now, 90)) {
        return [429, ['error' => 'heartbeat too frequent (1 Hz max)']];
    }
    $settings = dni_companion_member_settings($pdo, $memberId);
    $location = array_key_exists('location', $body) ? dni_companion_location($body['location']) : null;
    if (array_key_exists('location', $body) && $location === null) {
        return [400, ['error' => 'invalid location']];
    }
    if ($settings['hide_location']) {
        $location = null; // website-side hide wins, enforced server-side
    }
    $stmt = $pdo->prepare(
        'INSERT INTO dni_telemetry_presence
           (member_id, updated_at, in_game, mode, locomotion, role, ship, ship_class,
            location_json, jurisdiction, health, shields, hull, crimestat, downed, contract, min_clearance)
         VALUES (:m, :t, :in_game, :mode, :locomotion, :role, :ship, :ship_class,
            :location, :jurisdiction, :health, :shields, :hull, :crimestat, :downed, :contract, :min_clearance)
         ON CONFLICT(member_id) DO UPDATE SET
            updated_at = excluded.updated_at, in_game = excluded.in_game, mode = excluded.mode,
            locomotion = excluded.locomotion, role = excluded.role, ship = excluded.ship,
            ship_class = excluded.ship_class, location_json = excluded.location_json,
            jurisdiction = excluded.jurisdiction, health = excluded.health,
            shields = excluded.shields, hull = excluded.hull, crimestat = excluded.crimestat,
            downed = excluded.downed, contract = excluded.contract,
            min_clearance = excluded.min_clearance'
    );
    $stmt->execute([
        ':m' => $memberId,
        ':t' => $now,
        ':in_game' => !empty($body['in_game']) ? 1 : 0,
        ':mode' => dni_companion_str($body['mode'] ?? null, 40),
        ':locomotion' => dni_companion_str($body['locomotion'] ?? null, 20),
        ':role' => dni_companion_str($body['role'] ?? null, 20),
        ':ship' => dni_companion_str($body['ship'] ?? null, 80),
        ':ship_class' => dni_companion_str($body['ship_class'] ?? null, 80),
        ':location' => $location === null ? null : json_encode($location),
        ':jurisdiction' => $settings['hide_location'] ? null : dni_companion_str($body['jurisdiction'] ?? null, 80),
        ':health' => dni_companion_ratio($body['health'] ?? null),
        ':shields' => dni_companion_ratio($body['shields'] ?? null),
        ':hull' => dni_companion_ratio($body['hull'] ?? null),
        ':crimestat' => isset($body['crimestat']) && is_int($body['crimestat'])
            ? max(0, min(5, $body['crimestat'])) : null,
        ':downed' => !empty($body['downed']) ? 1 : 0,
        ':contract' => dni_companion_str($body['contract'] ?? null, 120),
        ':min_clearance' => $settings['min_clearance'],
    ]);
    return [200, [
        'ok' => true,
        'server_ts' => $now,
        'sdk_version' => dni_config('DNI_COMPANION_SDK_VERSION', '5.0.4'),
        'min_companion_version' => dni_config('DNI_COMPANION_MIN_VERSION', '0.1.0'),
    ]];
}

// ---------- events + distress ----------

/** POST /api/dni/telemetry/event — idempotent discrete events. */
function dni_companion_handle_event(PDO $pdo, string $memberId, array $body, int $now): array {
    dni_companion_cleanup($pdo, $now);
    if (($body['v'] ?? null) !== 1) {
        return [400, ['error' => 'unsupported schema version']];
    }
    $type = $body['type'] ?? null;
    if (!is_string($type) || !in_array($type, DNI_COMPANION_EVENT_TYPES, true)) {
        return [400, ['error' => 'unknown event type']];
    }
    $key = dni_companion_str($body['idempotency_key'] ?? null, 120);
    if ($key === null || $key === '') {
        return [400, ['error' => 'idempotency_key required']];
    }
    if (dni_companion_rate_limited($pdo, $memberId, 'event', $now, 60)) {
        return [429, ['error' => 'too many events']];
    }
    $settings = dni_companion_member_settings($pdo, $memberId);
    $location = array_key_exists('location', $body) ? dni_companion_location($body['location']) : null;
    if ($settings['hide_location']) {
        $location = null;
    }
    $stmt = $pdo->prepare(
        'INSERT OR IGNORE INTO dni_telemetry_events
           (member_id, type, ts, client_ts, location_json, jurisdiction, health, payload_json, idempotency_key)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $memberId, $type, $now,
        isset($body['ts']) && is_int($body['ts']) ? $body['ts'] : null,
        $location === null ? null : json_encode($location),
        $settings['hide_location'] ? null : dni_companion_str($body['jurisdiction'] ?? null, 80),
        dni_companion_ratio($body['health'] ?? null),
        json_encode($body),
        $key,
    ]);
    if ($stmt->rowCount() === 0) {
        return [200, ['ok' => true, 'duplicate' => true]];
    }
    $eventId = (int) $pdo->lastInsertId();

    if (in_array($type, ['downed', 'dead', 'distress_manual'], true)) {
        dni_companion_open_distress($pdo, $memberId, $type, $location, $body, $now, $eventId);
    }
    if ($type === 'respawn' || $type === 'spawn') {
        // Back on their feet: close any active distress.
        $pdo->prepare(
            "UPDATE dni_distress_requests SET status = 'resolved', resolved_at = ?, updated_at = ?
             WHERE member_id = ? AND status IN ('open', 'claimed')"
        )->execute([$now, $now, $memberId]);
    }
    return [200, ['ok' => true, 'duplicate' => false]];
}

function dni_companion_open_distress(PDO $pdo, string $memberId, string $kind, ?array $location, array $body, int $now, int $eventId): void {
    $stmt = $pdo->prepare(
        "SELECT id FROM dni_distress_requests WHERE member_id = ? AND status IN ('open','claimed')"
    );
    $stmt->execute([$memberId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        $pdo->prepare('UPDATE dni_distress_requests SET kind = ?, updated_at = ? WHERE id = ?')
            ->execute([$kind, $now, $existing['id']]);
        return;
    }
    $pdo->prepare(
        'INSERT INTO dni_distress_requests
           (member_id, status, kind, location_json, jurisdiction, health, created_at, updated_at, source_event_id)
         VALUES (?, \'open\', ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $memberId, $kind,
        $location === null ? null : json_encode($location),
        dni_companion_str($body['jurisdiction'] ?? null, 80),
        dni_companion_ratio($body['health'] ?? null),
        $now, $now, $eventId,
    ]);
    dni_companion_notify_distress(['member_id' => $memberId, 'kind' => $kind, 'location' => $location]);
}

function dni_companion_active_distress(PDO $pdo): array {
    $rows = $pdo->query(
        "SELECT * FROM dni_distress_requests WHERE status IN ('open','claimed') ORDER BY created_at ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
    return array_map('dni_companion_distress_view', $rows);
}

function dni_companion_distress_view(array $row): array {
    return [
        'id' => (int) $row['id'],
        'member_id' => $row['member_id'],
        'member_name' => dni_companion_member_display_name($row['member_id']),
        'status' => $row['status'],
        'kind' => $row['kind'],
        'location' => $row['location_json'] ? json_decode($row['location_json'], true) : null,
        'jurisdiction' => $row['jurisdiction'],
        'health' => $row['health'] === null ? null : (float) $row['health'],
        'created_at' => (int) $row['created_at'],
        'claimed_by' => $row['claimed_by'],
        'claimed_by_name' => $row['claimed_by'] ? dni_companion_member_display_name($row['claimed_by']) : null,
    ];
}

/** Claim a rescue (session-authenticated member). */
function dni_companion_claim_distress(PDO $pdo, int $distressId, string $claimerId, int $now): array {
    $stmt = $pdo->prepare(
        "UPDATE dni_distress_requests SET status = 'claimed', claimed_by = ?, claimed_at = ?, updated_at = ?
         WHERE id = ? AND status = 'open' AND member_id != ?"
    );
    $stmt->execute([$claimerId, $now, $now, $distressId, $claimerId]);
    return $stmt->rowCount() === 1
        ? [200, ['ok' => true]]
        : [409, ['error' => 'distress not open, or it is your own']];
}

function dni_companion_resolve_distress(PDO $pdo, int $distressId, string $memberId, int $now, bool $responderOverride = false): array {
    // The downed member, the claimer, or command may resolve.
    $stmt = $pdo->prepare('SELECT member_id, claimed_by FROM dni_distress_requests WHERE id = ?');
    $stmt->execute([$distressId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return [404, ['error' => 'not found']];
    }
    if ($row['member_id'] !== $memberId && $row['claimed_by'] !== $memberId
        && !$responderOverride
        && !dni_companion_can_command_member_id($memberId)) {
        return [403, ['error' => 'not yours to resolve']];
    }
    $pdo->prepare(
        "UPDATE dni_distress_requests SET status = 'resolved', resolved_at = ?, updated_at = ? WHERE id = ?"
    )->execute([$now, $now, $distressId]);
    return [200, ['ok' => true]];
}

// ---------- roster ----------

/** GET /api/dni/telemetry/roster — clearance-filtered, 15 s expiry. */
function dni_companion_roster(PDO $pdo, string $viewerId, int $now): array {
    $clearance = dni_companion_clearance_for_member_id($viewerId);
    $stmt = $pdo->prepare(
        'SELECT * FROM dni_telemetry_presence
         WHERE updated_at >= ? AND min_clearance <= ?
         ORDER BY downed DESC, member_id ASC'
    );
    $stmt->execute([$now - DNI_COMPANION_PRESENCE_TTL_MS, $clearance]);
    $members = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $members[] = [
            'member_id' => $row['member_id'],
            'member_name' => dni_companion_member_display_name($row['member_id']),
            'in_game' => (bool) $row['in_game'],
            'mode' => $row['mode'],
            'locomotion' => $row['locomotion'],
            'role' => $row['role'],
            'ship' => $row['ship'],
            'location' => $row['location_json'] ? json_decode($row['location_json'], true) : null,
            'jurisdiction' => $row['jurisdiction'],
            'health' => $row['health'] === null ? null : (float) $row['health'],
            'shields' => $row['shields'] === null ? null : (float) $row['shields'],
            'crimestat' => $row['crimestat'] === null ? null : (int) $row['crimestat'],
            'downed' => (bool) $row['downed'],
            'contract' => $row['contract'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }
    return [200, ['ok' => true, 'server_ts' => $now, 'members' => $members]];
}

// ---------- ready-check / ops ----------

function dni_companion_create_op(PDO $pdo, string $creatorId, string $name, int $now): array {
    if (!dni_companion_can_command_member_id($creatorId)) {
        return [403, ['error' => 'command clearance required']];
    }
    $name = dni_companion_str($name, 80);
    if ($name === null || trim($name) === '') {
        return [400, ['error' => 'op name required']];
    }
    // One live ready-check at a time keeps the companion UI simple.
    $pdo->exec("UPDATE dni_op_sessions SET status = 'complete', ended_at = $now WHERE status = 'ready_check'");
    $pdo->prepare('INSERT INTO dni_op_sessions (name, created_by, created_at) VALUES (?, ?, ?)')
        ->execute([trim($name), $creatorId, $now]);
    return [200, ['ok' => true, 'op_id' => (int) $pdo->lastInsertId()]];
}

function dni_companion_current_op(PDO $pdo): ?array {
    $row = $pdo->query(
        "SELECT * FROM dni_op_sessions WHERE status IN ('ready_check','active') ORDER BY id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM dni_ready_responses WHERE op_id = ? ORDER BY member_id');
    $stmt->execute([$row['id']]);
    $responses = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $responses[] = [
            'member_id' => $r['member_id'],
            'member_name' => dni_companion_member_display_name($r['member_id']),
            'ready' => (bool) $r['ready'],
            'ship' => $r['ship'],
            'role' => $r['role'],
            'updated_at' => (int) $r['updated_at'],
        ];
    }
    return [
        'id' => (int) $row['id'],
        'name' => $row['name'],
        'status' => $row['status'],
        'created_by' => dni_companion_member_display_name($row['created_by']),
        'created_at' => (int) $row['created_at'],
        'responses' => $responses,
    ];
}

/** Companion (token) or web (session) ready response. */
function dni_companion_ready_response(PDO $pdo, string $memberId, array $body, int $now): array {
    $op = dni_companion_current_op($pdo);
    if ($op === null) {
        return [404, ['error' => 'no active ready-check']];
    }
    if (!array_key_exists('ready', $body) || !is_bool($body['ready'])) {
        return [400, ['error' => 'ready (bool) required']];
    }
    // Ship/role snapshot from presence if the companion didn't send it.
    $ship = dni_companion_str($body['ship'] ?? null, 80);
    $role = dni_companion_str($body['role'] ?? null, 20);
    if ($ship === null) {
        $stmt = $pdo->prepare('SELECT ship, role FROM dni_telemetry_presence WHERE member_id = ?');
        $stmt->execute([$memberId]);
        if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $ship = $row['ship'];
            $role = $role ?? $row['role'];
        }
    }
    $pdo->prepare(
        'INSERT INTO dni_ready_responses (op_id, member_id, ready, ship, role, updated_at)
         VALUES (?, ?, ?, ?, ?, ?)
         ON CONFLICT(op_id, member_id) DO UPDATE SET
           ready = excluded.ready, ship = excluded.ship, role = excluded.role,
           updated_at = excluded.updated_at'
    )->execute([$op['id'], $memberId, $body['ready'] ? 1 : 0, $ship, $role, $now]);
    return [200, ['ok' => true, 'op_id' => $op['id']]];
}

// ---------- session summary / after-action ----------

/** POST /api/dni/telemetry/session-summary — service record. */
function dni_companion_handle_session_summary(PDO $pdo, string $memberId, array $body, int $now): array {
    if (($body['v'] ?? null) !== 1) {
        return [400, ['error' => 'unsupported schema version']];
    }
    $key = dni_companion_str($body['idempotency_key'] ?? null, 120);
    $count = fn($k) => isset($body[$k]) && is_int($body[$k]) ? max(0, min(100000, $body[$k])) : 0;
    $stmt = $pdo->prepare(
        'INSERT OR IGNORE INTO dni_session_summaries
           (member_id, started_at, ended_at, deaths, downed, respawns, ships_json, locations_json, payload_json, idempotency_key)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $memberId,
        isset($body['started_at']) && is_int($body['started_at']) ? $body['started_at'] : null,
        $now,
        $count('deaths'), $count('downed'), $count('respawns'),
        isset($body['ships']) && is_array($body['ships']) ? json_encode(array_slice($body['ships'], 0, 20)) : null,
        isset($body['locations']) && is_array($body['locations']) ? json_encode(array_slice($body['locations'], 0, 50)) : null,
        json_encode($body),
        $key,
    ]);
    return [200, ['ok' => true, 'duplicate' => $stmt->rowCount() === 0]];
}

/** After-action timeline: recent events + summaries, newest first. */
function dni_companion_after_action(PDO $pdo, int $limit = 100): array {
    $stmt = $pdo->prepare(
        'SELECT member_id, type, ts, location_json FROM dni_telemetry_events ORDER BY ts DESC LIMIT ?'
    );
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $events = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $events[] = [
            'member_name' => dni_companion_member_display_name($row['member_id']),
            'type' => $row['type'],
            'ts' => (int) $row['ts'],
            'location' => $row['location_json'] ? json_decode($row['location_json'], true) : null,
        ];
    }
    $summaries = $pdo->query(
        'SELECT * FROM dni_session_summaries ORDER BY ended_at DESC LIMIT 25'
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($summaries as &$s) {
        $s['member_name'] = dni_companion_member_display_name($s['member_id']);
    }
    return ['events' => $events, 'summaries' => $summaries];
}
