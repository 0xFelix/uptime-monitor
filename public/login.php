<?php

declare(strict_types=1);

use UptimeMonitor\Web;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = Web::page();
if (isset($_SESSION['user'])) {
    Web::redirect('./');
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = $_POST['username'] ?? '';
    $pass = $_POST['password'] ?? '';
    if (!Web::checkCsrf() || !is_string($user) || !is_string($pass)) {
        $error = 'Your session expired. Please try again.';
    } else {
        $result = $app->login->attempt((string) ($_SERVER['REMOTE_ADDR'] ?? ''), $user, $pass);
        if ($result === 'ok') {
            Web::signIn($app, $user);
            Web::redirect('./');
        }
        $error = $result === 'locked' ? 'Too many failed attempts. Try again in 15 minutes.' : 'Invalid username or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= Web::theme() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Sign in - <?= Web::h($app->config->title) ?></title>
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<link rel="manifest" href="assets/manifest.json">
<link rel="stylesheet" href="assets/style.css">
</head>
<body>
<main class="login">
  <h1><?= Web::h($app->config->title) ?></h1>
  <form method="post" class="card">
    <?php if ($error !== null): ?><p class="error" role="alert"><?= Web::h($error) ?></p><?php endif ?>
    <input type="hidden" name="csrf" value="<?= Web::h(Web::csrfToken()) ?>">
    <label for="username">Username</label>
    <input id="username" name="username" autocomplete="username" autocapitalize="none" required autofocus>
    <label for="password">Password</label>
    <input id="password" name="password" type="password" autocomplete="current-password" required>
    <button type="submit">Sign in</button>
  </form>
</main>
</body>
</html>
