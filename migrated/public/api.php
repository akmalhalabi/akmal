<?php

declare(strict_types=1);

/**
 * MedCare CRM - API gateway entry point.
 *
 * Apache rewrites /api and /api/* here (docker/Dockerfile.php83). On Apache without mod_rewrite
 * the same routes are reachable as /api.php/... (PATH_INFO). Routes: routes/routes.php.
 * Handlers: routes/api.php.
 * The HTML pages in this directory are not affected.
 */

require_once __DIR__ . '/../routes/api.php';

api_run(require __DIR__ . '/../routes/routes.php');
