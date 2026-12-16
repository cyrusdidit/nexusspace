<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/db_connect.php';

$result = mysqli_query($conn, 'SELECT DATABASE() AS database_name, CURRENT_USER() AS account_name');
$connection = mysqli_fetch_assoc($result);
if (!is_array($connection)) {
    fwrite(STDERR, "Database connection succeeded, but identity verification failed.\n");
    exit(1);
}

echo 'Database connection: OK' . PHP_EOL;
echo 'Database: ' . (string) $connection['database_name'] . PHP_EOL;
echo 'Effective account: ' . (string) $connection['account_name'] . PHP_EOL;
echo 'Effective grants:' . PHP_EOL;

$grants = mysqli_query($conn, 'SHOW GRANTS');
while ($grant = mysqli_fetch_row($grants)) {
    echo '  ' . (string) ($grant[0] ?? '') . PHP_EOL;
}

echo 'Review that the account has only SELECT, INSERT, UPDATE, and DELETE on the application schema.' . PHP_EOL;
