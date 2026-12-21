<?php

declare(strict_types=1);

/*
 * Public thin controller. Canonical implementation: server-http/companion.php
 * Flag-gated DNI Companion pages (DNI_COMPANION_ENABLED, default off -> 404).
 */
require_once dirname(__DIR__) . '/server/php/dni.php';
require_once dirname(__DIR__) . '/server/php/dni-embedded.php';
require_once dirname(__DIR__) . '/server/php/dni-authz.php';
require_once dirname(__DIR__) . '/server/php/dni-clearance.php';
require_once dirname(__DIR__) . '/server/php/dni-companion.php';

if (!dni_companion_enabled()) {
    http_response_code(404);
    echo 'Not found.';
    exit;
}

dni_start_session();
$citizenDb = dni_embedded_transaction();
$citizenUser = dni_embedded_current_user($citizenDb);
if ($citizenUser !== null && dni_is_citizen_user($citizenUser)) {
    http_response_code(403);
    echo 'ACCESS RESTRICTED // Citizen access does not authorize the DNI Companion system.';
    exit;
}

require dirname(__DIR__) . '/server-http/' . basename(__FILE__);
