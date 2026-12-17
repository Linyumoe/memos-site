<?php

declare(strict_types=1);

/*
 * Real-file installer entry point (SPEC v1.4).
 *
 * Opening /install.php directly shows the installation wizard even when the
 * host has no rewrite rules configured (so the Nginx instructions are always
 * visible). Once the site is installed this file responds with 404.
 */

require __DIR__ . '/vendor/autoload.php';

\App\Kernel::run(__DIR__, true);
