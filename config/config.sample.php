<?php

declare(strict_types=1);

/* Copy this file to config.php and adjust the defaults for your server. */
return [
    'host' => getenv('FOXYDB_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('FOXYDB_PORT') ?: 2002),
    // DISABLED connects over plaintext TCP (no TLS); REQUIRED, VERIFY_CA, and VERIFY_IDENTITY enforce TLS.
    'ssl_mode' => getenv('FOXYDB_SSL_MODE') ?: 'DISABLED',
    // Required for VERIFY_CA and VERIFY_IDENTITY. Keep this outside the web root when possible.
    'ssl_ca' => getenv('FOXYDB_SSL_CA') ?: null,
    'result_rows' => 1000,
    'timeout' => 10.0,
    'app_name' => 'MyFoxyDB',
];
