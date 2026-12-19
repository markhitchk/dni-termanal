<?php

declare(strict_types=1);

require_once __DIR__ . '/../../server/php/dni.php';
require_once __DIR__ . '/../../server/php/api-runtime.php';
require_once __DIR__ . '/../../server/php/dni-embedded.php';
require_once __DIR__ . '/../../server/php/dni-authz.php';
require_once __DIR__ . '/../../server/php/dni-clearance.php';

dni_start_session();
$path = rtrim(dni_request_path(), '/') ?: '/';
$explicitRoute = strtolower(trim((string)($_GET['dni_route'] ?? '')));

if ($path === '/api/dni/sc' || str_starts_with($path, '/api/dni/sc/')) {
    require __DIR__ . '/sc.php';
    exit;
}

function dni_public_runtime_status(): array
{
    $health = dni_embedded_health();
    return [
        'databaseConfigured' => true,
        'databaseMode' => 'sqlite',
        'databasePath' => 'data/dni_terminal.db',
        'sqliteConfigured' => (bool)($health['sqliteConfigured'] ?? false),
        'mariadbConfigured' => false,
        'discordConfigured' => true,
        'discordClientId' => '1542715169975836682',
        'discordRedirectUri' => 'https://www.dreadnoughtimperium.org/auth/discord/callback',
        'starCommsConfigured' => dni_is_configured('STAR_COMMS_SHARD_URL') && dni_is_configured('STAR_COMMS_OWNER_KEY'),
    ];
}

function dni_embedded_authorized_session_payload(): array
{
    $session = dni_embedded_session_payload();
    if (!($session['authenticated'] ?? false)) {
        $public = dni_clearance_descriptor(DNI_CLEARANCE_CL_NON) + ['source' => 'public', 'override' => false];
        $session['effectiveClearance'] = $public;
        $session['clearances'] = [$public];
        $session['accessClass'] = 'guest';
        $session['citizen'] = false;
        return $session;
    }

    $db = dni_embedded_transaction();
    $user = dni_embedded_current_user($db);
    $permissions = is_array($session['permissions'] ?? null) ? $session['permissions'] : [];

    if (dni_is_citizen_user($user)) {
        $citizenClearance = dni_clearance_descriptor(DNI_CLEARANCE_CL_NON) + [
            'source' => 'citizen_role',
            'override' => false,
        ];
        $session['accessClass'] = 'citizen';
        $session['citizen'] = true;
        $session['citizenRoleId'] = DNI_CITIZEN_DISCORD_ROLE_ID;
        $session['allowedPanels'] = dni_citizen_allowed_panels();
        $session['permissions'] = dni_citizen_permission_keys();
        $session['effectiveClearance'] = $citizenClearance;
        $session['clearances'] = [$citizenClearance];
        return $session;
    }

    if (dni_is_admin_authorized($user)) {
        $permissions = array_values(array_unique(array_merge($permissions, dni_admin_permission_keys())));
    } elseif (!empty($user['developerAdmin'])) {
        $permissions = array_values(array_diff($permissions, dni_admin_permission_keys()));
    }

    if ($user !== null) {
        $state = dni_embedded_effective_clearance_state($user);
        $session['effectiveClearance'] = $state;
        $session['clearances'] = [$state];
    }

    sort($permissions, SORT_STRING);
    $session['permissions'] = $permissions;
    $session['accessClass'] = dni_is_admin_authorized($user) ? 'admin' : 'member';
    $session['citizen'] = false;
    return $session;
}

function dni_api_current_embedded_user(): ?array
{
    $db = dni_embedded_transaction();
    return dni_embedded_current_user($db);
}

function dni_api_require_member_area(string $resource): void
{
    $user = dni_api_current_embedded_user();
    if ($user !== null && dni_is_citizen_user($user)) {
        dni_json(403, dni_citizen_restricted_payload($resource));
    }
}

if ($path === '/api/dni/health') {
    dni_require_method('GET');
    try {
        $health = dni_embedded_health();
        dni_json(200, [
            'ok' => true,
            'service' => 'dni-terminal',
            'runtime' => 'rocky9-lamp-php',
            'database' => 'online',
            'databaseMode' => 'sqlite',
            'databasePath' => 'data/dni_terminal.db',
            'sqliteConfigured' => (bool)($health['sqliteConfigured'] ?? false),
            'legacyWriteAccess' => false,
        ] + dni_public_runtime_status());
    } catch (Throwable $error) {
        error_log('[DNI SQLite health] ' . $error->getMessage());
        dni_json(503, [
            'ok' => false,
            'service' => 'dni-terminal',
            'runtime' => 'rocky9-lamp-php',
            'database' => 'unavailable',
            'databaseMode' => 'sqlite',
            'databasePath' => 'data/dni_terminal.db',
        ]);
    }
}

if ($path === '/api/dni/runtime') {
    dni_require_method('GET');
    dni_json(200, [
        'frontend' => 'vps-static',
        'backend' => 'php-api',
        'persistence' => 'sqlite',
        'databasePath' => 'data/dni_terminal.db',
        'auth' => 'discord-oauth',
        'operationalAuthorization' => 'effective-clearance-plus-capability',
        'legacyWriteAccess' => false,
        'starComms' => 'server-side-owner-api-proxy',
    ] + dni_public_runtime_status());
}

if ($path === '/api/dni/session') {
    dni_require_method('GET');
    dni_json(200, dni_embedded_authorized_session_payload() + dni_public_runtime_status());
}

if ($path === '/api/dni/presence') {
    dni_require_method('POST');
    // Same-origin only: presence is written for the caller's own PHP
    // session, and a cross-site form must not be able to forge beats.
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '') {
        $originHost = parse_url($origin, PHP_URL_HOST);
        $requestHost = preg_replace('/:\d+$/', '', trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        if (!is_string($originHost) || !hash_equals(strtolower((string)$requestHost), strtolower($originHost))) {
            dni_json(403, ['ok' => false, 'error' => 'Cross-origin presence is not accepted.']);
        }
    }
    require_once __DIR__ . '/../../server/php/dni-presence.php';
    try {
        $db = dni_embedded_transaction();
        $user = dni_embedded_current_user($db);
        $result = dni_presence_record(
            dni_read_json_body(),
            $user === null ? null : (int)$user['id'],
            session_id(),
            $_SERVER
        );
        dni_json(200, $result);
    } catch (RuntimeException $error) {
        $status = (int)$error->getCode();
        dni_json($status >= 400 && $status < 600 ? $status : 500, [
            'ok' => false,
            'error' => $status >= 400 && $status < 600 ? $error->getMessage() : 'Presence unavailable.',
        ]);
    }
}

if ($path === '/api/dni/dashboard') {
    require dirname(__DIR__) . '/dashboard-data.php';
    exit;
}

if ($path === '/api/dni/bounties') {
    require dirname(__DIR__) . '/bounty-data.php';
    exit;
}

if (preg_match('~^/api/dni/bounties/([A-Za-z0-9]{6})$~', $path, $matches)) {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        dni_json(405, ['ok' => false, 'error' => 'Individual bounty records are read-only at this route.']);
    }
    $_GET['action'] = 'detail';
    $_GET['code'] = strtoupper((string)$matches[1]);
    require dirname(__DIR__) . '/bounty-data.php';
    exit;
}

if ($path === '/api/dni/sectors/session') {
    dni_api_require_member_area('Sectors system');
    $_GET['action'] = 'session';
    require dirname(__DIR__) . '/sectors-data.php';
    exit;
}

if ($path === '/api/dni/sectors/network') {
    dni_api_require_member_area('Sectors system');
    $_GET['action'] = 'network';
    require dirname(__DIR__) . '/sectors-data.php';
    exit;
}

if ($path === '/api/dni/services/types') {
    dni_api_require_member_area('Services system');
    $_GET['action'] = 'types';
    require dirname(__DIR__) . '/services-data.php';
    exit;
}

if ($path === '/api/dni/services/requests') {
    dni_api_require_member_area('Services system');
    $_GET['action'] = 'requests';
    require dirname(__DIR__) . '/services-data.php';
    exit;
}

if ($path === '/api/dni/comms/snapshot') {
    dni_api_require_member_area('Communication system');
    dni_require_method('GET');
    try {
        dni_json(200, dni_star_comms_snapshot() + [
            'ok' => true,
            'accessMode' => 'read-only-public-bridge',
        ]);
    } catch (RuntimeException $error) {
        $status = $error->getCode();
        if (!is_int($status) || $status < 400 || $status > 599) $status = 503;
        error_log('[DNI comms snapshot] ' . $error->getMessage());
        dni_json($status, [
            'ok' => false,
            'error' => $status >= 500 ? 'Star Comms Owner API bridge is unavailable.' : $error->getMessage(),
            'starCommsConfigured' => dni_is_configured('STAR_COMMS_SHARD_URL') && dni_is_configured('STAR_COMMS_OWNER_KEY'),
        ]);
    } catch (Throwable $error) {
        error_log('[DNI comms snapshot] ' . $error->getMessage());
        dni_json(503, ['ok' => false, 'error' => 'Star Comms Owner API bridge is unavailable.']);
    }
}

$adminStatusRoute = $path === '/api/dni/admin/status'
    || str_ends_with($path, '/admin/status')
    || $explicitRoute === 'admin/status';

if ($adminStatusRoute) {
    dni_require_method('GET');
    $session = dni_embedded_authorized_session_payload();
    $db = dni_embedded_transaction();
    $user = dni_embedded_current_user($db);
    if (dni_is_citizen_user($user)) {
        dni_json(403, dni_citizen_restricted_payload('Admin system'));
    }
    $admin = dni_is_admin_authorized($user);
    $permissions = is_array($session['permissions'] ?? null) ? $session['permissions'] : [];

    $payload = [
        'ok' => $admin,
        'admin' => $admin,
        'authenticated' => $user !== null,
        'setupRequired' => false,
        'runtime' => 'rocky9-lamp',
        'databaseConfigured' => true,
        'databaseMode' => 'sqlite',
        'databasePath' => 'data/dni_terminal.db',
        'user' => $user ? [
            'username' => $user['username'] ?? null,
            'globalName' => $user['globalName'] ?? null,
            'guildNick' => $user['guildNick'] ?? null,
        ] : null,
        'permissions' => $permissions,
        'migrations' => ['trackingTable' => true, 'applied' => 1, 'mode' => 'sqlite-store-v2'],
        'loginUrl' => '/auth/discord/login?next=/admin',
        'error' => $user === null
            ? 'Discord sign-in required for DNI Admin.'
            : ($admin ? null : 'DNI administrator permission required.'),
    ] + dni_public_runtime_status();

    if ($admin) {
        $payload['counts'] = [
            'users' => count($db['users']),
            'sectors' => count($db['network']['sectors']),
            'serviceRequests' => count($db['services']),
            'auditEntries' => count($db['network']['activity']),
        ];
    }

    dni_json($user === null ? 401 : ($admin ? 200 : 403), $payload);
}

dni_json(404, [
    'ok' => false,
    'error' => 'Unknown DNI API endpoint.',
    'databaseMode' => 'sqlite',
    'databasePath' => 'data/dni_terminal.db',
]);
