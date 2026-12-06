<?php
/** @var string $title */
$user = current_user();
$page = basename($_SERVER['SCRIPT_NAME']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title ?? 'Bank Mini RPC') ?> · Bank Mini RPC</title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="topbar">
  <a class="brand" href="<?= $user ? home() : 'login.php' ?>"><span class="logo">⇄</span> Bank Mini <small>via RPC</small></a>
  <?php if ($user): ?>
  <nav>
    <?php if (($user['role'] ?? '') === 'admin'): ?>
    <a href="pusat.php" class="<?= $page === 'pusat.php' ? 'on' : '' ?>">Pusat Pemantauan</a>
    <?php else: ?>
    <a href="index.php" class="<?= $page === 'index.php' ? 'on' : '' ?>">Rekening</a>
    <a href="transaksi.php" class="<?= $page === 'transaksi.php' ? 'on' : '' ?>">Transaksi</a>
    <?php endif; ?>
    <a href="simulasi.php" class="<?= $page === 'simulasi.php' ? 'on' : '' ?>">Simulasi RPC</a>
    <a href="log.php" class="<?= $page === 'log.php' ? 'on' : '' ?>">Log RPC</a>
    <a href="api_doc.php" class="<?= $page === 'api_doc.php' ? 'on' : '' ?>">API</a>
  </nav>
  <div class="who">
    <span class="sem-badge" title="Semantik RPC aktif"><?= e(semantics()) ?></span>
    <span><?= e($user['nama']) ?><?= ($user['role'] ?? '') === 'admin' ? ' (admin)' : ' · ' . e($user['no_rekening'] ?? '') ?></span>
    <form method="post" action="logout.php" class="inline"><?= csrf_field() ?><button class="link">Keluar</button></form>
  </div>
  <?php endif; ?>
</header>
<main class="<?= $user ? '' : 'narrow' ?>">
<?php foreach (flash() as $f): ?>
  <div class="alert <?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
<?php endforeach; ?>
