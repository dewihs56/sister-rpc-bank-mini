<?php
require __DIR__ . '/config.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    unset($_SESSION['rpc_log']);
    redirect('log.php');
}
$log = $_SESSION['rpc_log'] ?? [];
// sembunyikan sebagian api_key agar aman saat ditampilkan/presentasi
foreach ($log as &$c) {
    if (isset($c['request']['params']['api_key'])) {
        $c['request']['params']['api_key'] = substr($c['request']['params']['api_key'], 0, 6) . '…';
    }
}
unset($c);

$title = 'Log RPC';
require __DIR__ . '/partials/header.php';
?>
<section class="card">
  <div class="row between">
    <h2>Log RPC sisi client (PHP)</h2>
    <form method="post" class="inline"><?= csrf_field() ?><button class="btn sm">Kosongkan</button></form>
  </div>
  <p class="muted">Setiap panggilan memperlihatkan proses <b>marshalling</b> (objek → byte), percobaan kirim beserta <b>timeout/retransmission</b>, dan hasil <b>unmarshalling</b> balasan dari server Python.</p>

  <div class="frame-legend">
    Format pesan: <span class="hdr">4 byte panjang body (uint32, big-endian)</span> + <span class="bdy">body JSON UTF-8</span>
  </div>

  <?php if (!$log): ?><p class="muted empty">Belum ada panggilan.</p><?php endif; ?>
  <?php foreach ($log as $c):
      $bytes = explode(' ', $c['frame_hex']); ?>
    <details class="call <?= $c['outcome'] === 'sukses' ? 'ok' : 'bad' ?>">
      <summary>
        <span class="t"><?= e($c['waktu']) ?></span>
        <code><?= e($c['procedure']) ?></code>
        <span class="sem"><?= e($c['semantics']) ?></span>
        <span><?= count($c['attempts']) ?> percobaan</span>
        <span class="out"><?= e($c['outcome']) ?></span>
      </summary>
      <div class="call-body">
        <div>
          <h4>1. Marshalling request <small>(<?= (int) $c['frame_len'] ?> byte)</small></h4>
          <pre class="hex"><?php foreach ($bytes as $i => $b): ?><span class="<?= $i < 4 ? 'hdr' : 'bdy' ?>"><?= e($b) ?></span> <?php endforeach; ?></pre>
          <pre><?= e(json_encode($c['request'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
        </div>
        <div>
          <h4>2. Pengiriman (timeout & retransmission)</h4>
          <ol class="timeline">
            <?php foreach ($c['attempts'] as $a): ?>
              <li class="<?= str_starts_with($a['status'], 'balasan') ? 'got' : 'lost' ?>">Percobaan <?= (int) $a['ke'] ?>: <b><?= e($a['status']) ?></b> · <?= (int) $a['ms'] ?> ms<?= !empty($a['from_cache']) ? ' · dari reply cache' : '' ?></li>
            <?php endforeach; ?>
          </ol>
          <h4>3. Unmarshalling reply</h4>
          <pre><?= $c['reply'] ? e(json_encode($c['reply'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : '— tidak ada balasan —' ?></pre>
        </div>
      </div>
    </details>
  <?php endforeach; ?>
</section>
<?php require __DIR__ . '/partials/footer.php'; ?>
