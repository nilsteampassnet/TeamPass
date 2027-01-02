<?php

declare(strict_types=1);

/**
 * Proxy: receives the Content-Security-Policy reports of the browsers (app/sources/csp_report.php).
 */

if (!defined("TEAMPASS_ROOT")) {
    define("TEAMPASS_ROOT", realpath(__DIR__ . '/..'));
}
if (!defined("TEAMPASS_APP")) {
    define("TEAMPASS_APP", TEAMPASS_ROOT . '/app');
}
if (!defined("TEAMPASS_STORAGE")) {
    define("TEAMPASS_STORAGE", TEAMPASS_ROOT . '/storage');
}

require_once TEAMPASS_ROOT . "/app/sources/csp_report.php";
