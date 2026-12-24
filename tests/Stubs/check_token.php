<?php

declare(strict_types=1);

/**
 * Stand-in for the WHMCS CSRF check, which halts the request on a bad token.
 */
function check_token(): void
{
    if (($_REQUEST['token'] ?? '') !== 'valid') {
        throw new RuntimeException('Invalid token');
    }
}
