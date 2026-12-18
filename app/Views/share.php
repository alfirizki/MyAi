<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="color-scheme" content="light dark">
<title><?= $snapshot ? esc($snapshot['title']) . ' · ' : '' ?>Percakapan dibagikan</title>
<link rel="stylesheet" href="/assets/fontawesome/css/fontawesome.min.css?v=6.7.2">
<link rel="stylesheet" href="/assets/fontawesome/css/solid.min.css?v=6.7.2">
<link rel="stylesheet" href="/style.css">
<link rel="stylesheet" href="/share.css">
</head>
<body class="share-page">
<?php if (! $snapshot): ?>
  <main class="share-wrap"><div class="card share-missing empty-state">
    <i class="fa-solid fa-link-slash ui-icon" aria-hidden="true"></i>
    <strong>Tautan tidak tersedia</strong>
    <span>Tautan berbagi ini tidak valid, sudah dicabut, atau kedaluwarsa.</span>
    <a href="/">Buka aplikasi</a>
  </div></main>
<?php else: ?>
  <header class="share-head">
    <div class="share-head-inner">
      <span class="share-brand"><i class="fa-solid fa-comments" aria-hidden="true"></i> <?= esc($appName) ?></span>
      <h1><?= esc($snapshot['title']) ?></h1>
      <small>Snapshot hanya-baca · berlaku hingga <?= esc($expires) ?> UTC · lampiran privat tidak disertakan</small>
    </div>
  </header>
  <main class="messages-inner">
  <?php foreach ($snapshot['messages'] as $m): ?>
    <div class="msg <?= $m['role'] === 'user' ? 'user' : 'assistant' ?>">
      <?php if ($m['role'] !== 'user'): ?><div class="msg-avatar"><i class="fa-solid fa-robot" aria-hidden="true"></i></div><?php endif ?>
      <div class="msg-body">
        <?php if ($m['role'] !== 'user'): ?><div class="msg-name">Asisten</div><?php endif ?>
        <?php if ($m['role'] === 'user'): ?>
          <div class="msg-content"><?= esc($m['content']) ?></div>
        <?php else: ?>
          <div class="msg-content md"><?= $m['html'] ?></div>
        <?php endif ?>
      </div>
    </div>
  <?php endforeach ?>
  </main>
<?php endif ?>
</body>
</html>
