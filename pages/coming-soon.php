<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/session.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$features = [
    'settings' => 'Settings',
];

$featureKey = $_GET['feature'] ?? '';
$featureName = $features[$featureKey] ?? 'This feature';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="../assets/images/nexusspace-favicon.png?v=<?= filemtime(__DIR__ . '/../assets/images/nexusspace-favicon.png') ?>">
    <title><?= htmlspecialchars($featureName, ENT_QUOTES, 'UTF-8') ?> · NexusSpace</title>
    <script src="../assets/js/site-theme.js?v=<?= filemtime(__DIR__ . '/../assets/js/site-theme.js') ?>"></script>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    <script src="../assets/js/activity.js?v=<?= filemtime(__DIR__ . '/../assets/js/activity.js') ?>" defer></script>
</head>
<body data-activity-endpoint="../activity-ping.php" data-security-csrf="<?= htmlspecialchars(securityCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
    <main class="card">
        <h1><?= htmlspecialchars($featureName, ENT_QUOTES, 'UTF-8') ?></h1>
        <p>This area is planned for a later NexusSpace week.</p>
        <p><a class="button" href="../index.php">Back to dashboard</a></p>
    </main>
</body>
</html>
