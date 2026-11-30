<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$step = 'load the private database configuration';

try {
    $dbConfig = @require 'C:/xampp/deaddrop_private/db_config.php';
    if ($dbConfig['host'] !== 'localhost' || $dbConfig['db'] !== 'deaddrop_db'
        || $dbConfig['user'] === '' || strcasecmp($dbConfig['user'], 'root') === 0
        || $dbConfig['pass'] === ''
    ) {
        throw new RuntimeException('Invalid application credentials.');
    }

    $step = 'read schema.sql';
    $schema = @file_get_contents(__DIR__ . '/schema.sql');
    if ($schema === false || trim($schema) === '') {
        throw new RuntimeException('Missing or empty schema.');
    }

    $step = 'connect to the local database server as root';
    $rootPassword = getenv('DEADDROP_SETUP_PASSWORD');
    $admin = mysqli_connect('localhost', 'root', $rootPassword === false ? '' : $rootPassword);
    mysqli_set_charset($admin, 'utf8mb4');

    foreach (explode(';', $schema) as $index => $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $step = 'execute schema.sql statement ' . ($index + 1);
            mysqli_query($admin, $statement);
        }
    }

    $appUser = mysqli_real_escape_string($admin, $dbConfig['user']);
    $appPassword = mysqli_real_escape_string($admin, $dbConfig['pass']);
    $account = "'$appUser'@'localhost'";

    $step = 'create the application database account';
    mysqli_query($admin, "CREATE USER IF NOT EXISTS $account IDENTIFIED BY '$appPassword'");

    $step = 'grant the application account access to deaddrop_db';
    mysqli_query($admin, "GRANT SELECT, INSERT, UPDATE, DELETE ON deaddrop_db.* TO $account");
    mysqli_close($admin);

    $step = 'verify the application account can connect';
    $appConnection = mysqli_connect($dbConfig['host'], $dbConfig['user'], $dbConfig['pass'], $dbConfig['db']);
    mysqli_close($appConnection);

    $step = 'create the uploads directory';
    $uploads = __DIR__ . '/uploads';
    if (!is_dir($uploads) && !@mkdir($uploads) && !is_dir($uploads)) {
        throw new RuntimeException('Cannot create uploads directory.');
    }

    $step = 'write the uploads access rules';
    $rules = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n";
    if (@file_put_contents($uploads . '/.htaccess', $rules, LOCK_EX) !== strlen($rules)) {
        throw new RuntimeException('Cannot write uploads access rules.');
    }

    echo "DeadDrop setup complete.\n";
} catch (Throwable $error) {
    $code = $error->getCode();
    $detail = $code ? " (error $code)" : '';
    fwrite(STDERR, "Setup failed while trying to $step$detail.\n");
    exit(1);
}
