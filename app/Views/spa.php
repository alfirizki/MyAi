<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#5b4ff5">
<meta name="robots" content="noindex">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
<title><?= esc($appName) ?></title>
<link rel="stylesheet" href="/assets/fontawesome/css/fontawesome.min.css?v=6.7.2">
<link rel="stylesheet" href="/assets/fontawesome/css/solid.min.css?v=6.7.2">
<link rel="stylesheet" href="/style.css?v=<?= $v('style.css') ?>">
</head>
<body>
<div id="app"><noscript>Aktifkan JavaScript untuk memakai <?= esc($appName) ?>.</noscript></div>
<script src="/app.js?v=<?= $v('app.js') ?>" defer></script>
</body>
</html>
