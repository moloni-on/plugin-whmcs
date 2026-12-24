<?php

/**
 * PHPUnit bootstrap.
 *
 * Loads the Composer autoloader so `MoloniOn\` and `MoloniOn\Tests\` namespaces resolve.
 * WHMCS itself is not available under test; tests/Stubs holds minimal stand-ins for
 * its database layer and CSRF check.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/Stubs/Builder.php';
require_once __DIR__ . '/Stubs/Capsule.php';
require_once __DIR__ . '/Stubs/check_token.php';
