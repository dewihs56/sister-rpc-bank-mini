<?php
require __DIR__ . '/config.php';
$user = require_nasabah();

$rek = ['no_rekening' => $user['no_rekening'], 'nama' => $user['nama'], 'saldo' => 0];
$rows = [];
$error = null;

try {
    // READ lewat RPC: info rekening + mutasi milik nasabah yang login
    $data = bank('rekening.mutasi', ['limit' => 50]);
    $rek = $data['rekening'];
    $rows = $data['mutasi'];
} catch (Exception $ex) {
    $error = $ex->getMessage();
}

// Mutasi dari request_id yang sama -> bukti satu RPC tereksekusi ganda (at-least-once)
$perRequest = array_count_values(array_filter(array_column($rows, 'request_id')));
$masuk = $keluar = 0;
foreach ($rows as $r) {
    in_array($r['jenis'], ['setor', 'transfer_masuk'], true) ? $masuk += $r['jumlah'] : $keluar += $r['jumlah'];
}

$title = 'Rekening';
require __DIR__ . '/partials/header.php';
?>
<?php if ($error): ?>
  <div class="alert error"><?= e($error) ?><br><small>Pastikan server pusat (Python) sudah berjalan: <code>python3 server/rpc_server.py</code></small></div>
<?php endif; ?>

<section class="stats">
  <div class="stat"><span>Saldo</span><b><?= rupiah($rek['saldo']) ?></b></div>
  <div class="stat"><span>No. rekening</span><b><?= e($rek['no_rekening']) ?></b></div>
  <div class="stat in"><span>Uang masuk (50 mutasi terakhir)</span><b><?= rupiah($masuk) ?></b></div>
  <div class="stat out"><span>Uang keluar (50 mutasi terakhir)</span><b><?= rupiah($keluar) ?></b></div>
</section>

<section class="card">
  <div class="row between">
    <h2>Mutasi rekening</h2>
    <div class="row">
      <a class="btn primary" href="transaksi.php?jenis=setor">Setor</a>
      <a class="btn" href="transaksi.php?jenis=tarik">Tarik</a>
      <a class="btn" href="transaksi.php?jenis=transfer">Transfer</a>
    </div>
  </div>

  <?php if (!$rows): ?>
    <p class="muted empty">Belum ada mutasi. Mulai dengan setor tunai.</p>
  <?php else: ?>
  <div class="table-wrap">
  <table>
    <thead><tr>
      <th>#</th><th>Waktu</th><th>Jenis</th><th>Keterangan</th><th>Lawan</th>
      <th class="num">Jumlah</th><th class="num">Saldo akhir</th><th title="request_id RPC yang membuat mutasi ini">request_id</th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        $dup = $r['request_id'] && ($perRequest[$r['request_id']] ?? 0) > 1;
        $in = in_array($r['jenis'], ['setor', 'transfer_masuk'], true); ?>
      <tr class="<?= $dup ? 'dup' : '' ?>">
        <td><?= (int) $r['id'] ?></td>
        <td><?= e($r['created_at']) ?></td>
        <td><span class="tag <?= $in ? 'masuk' : 'keluar' ?>"><?= e(JENIS_LABEL[$r['jenis']] ?? $r['jenis']) ?></span></td>
        <td><?= e($r['keterangan']) ?></td>
        <td><?= $r['lawan'] ? e($r['lawan'] . ' · ' . ($r['nama_lawan'] ?? '')) : '—' ?></td>
        <td class="num"><?= ($in ? '+' : '−') . rupiah($r['jumlah']) ?></td>
        <td class="num"><?= rupiah($r['saldo_akhir']) ?></td>
        <td><code><?= e(substr((string) $r['request_id'], 0, 8)) ?></code><?= $dup ? ' <span class="warn" title="Satu RPC tereksekusi lebih dari sekali">ganda!</span>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if (array_filter($perRequest, fn($n) => $n > 1)): ?>
    <p class="note warnbox">Baris bertanda <b>ganda!</b> dibuat oleh <b>satu</b> panggilan RPC yang tereksekusi lebih dari sekali, akibat semantik <i>at-least-once</i> pada prosedur yang tidak idempotent (setor/tarik/transfer) ketika balasan hilang.</p>
  <?php endif; ?>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/partials/footer.php'; ?>
