<?php
require __DIR__ . '/config.php';
$user = require_login();
$nasabah = $user['role'] === 'nasabah';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'setting') {
            $sem = $_POST['semantics'] ?? '';
            if (in_array($sem, RpcClient::SEMANTICS, true)) {
                $_SESSION['semantics'] = $sem;
            }
            bank('sim.set', ['mode' => $_POST['mode'] ?? 'normal']);
            flash('ok', 'Pengaturan disimpan.');
        } elseif ($action === 'reset') {
            bank('server.reset_stats');
            unset($_SESSION['demo']);
            flash('ok', 'Statistik, log, dan reply cache server dikosongkan.');
        } elseif ($action === 'demo' && $nasabah) {
            // Uji coba: setor Rp10.000 lalu bandingkan saldo sebelum & sesudah
            $mode = rpc()->call('sim.get')['mode'];
            $before = rpc()->call('rekening.info', ['api_key' => $user['api_key']], 'at-most-once')['saldo'];
            $ok = true;
            $msg = '';
            try {
                bank('rekening.setor', [
                    'jumlah' => 10000,
                    'keterangan' => 'Demo setoran (' . semantics() . ', ' . $mode . ')',
                ]);
            } catch (Exception $ex) {
                $ok = false;
                $msg = $ex->getMessage();
            }
            $trace = rpc()->lastCall;
            // beri jeda agar server sempat selesai memproses retransmission terakhir
            usleep(200000);
            $after = rpc()->call('rekening.info', ['api_key' => $user['api_key']], 'at-most-once')['saldo'];
            $_SESSION['demo'] = compact('mode', 'before', 'after', 'ok', 'msg', 'trace') + ['semantics' => semantics()];
        }
    } catch (Exception $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('simulasi.php');
}

$sim = ['mode' => 'normal', 'modes' => []];
$srv = null;
try {
    $sim = rpc()->call('sim.get');
    $srv = rpc()->call('server.stats');
} catch (Exception $ex) {
    flash('error', $ex->getMessage());
}
$demo = $_SESSION['demo'] ?? null;

$semInfo = [
    'maybe' => ['Tidak ada retransmission', 'Tidak ada duplicate filtering', 'Prosedur dijalankan 0 atau 1 kali — client tidak tahu yang mana'],
    'at-least-once' => ['Retransmission sampai dapat balasan', 'Tidak ada duplicate filtering', 'Prosedur dijalankan ≥ 1 kali — aman hanya untuk operasi idempotent'],
    'at-most-once' => ['Retransmission sampai dapat balasan', 'Duplicate filtering (reply cache)', 'Prosedur dijalankan paling banyak 1 kali'],
];

$title = 'Simulasi RPC';
require __DIR__ . '/partials/header.php';
?>
<section class="card">
  <h2>Pengaturan</h2>
  <form method="post" class="settings">
    <?= csrf_field() ?><input type="hidden" name="action" value="setting">
    <fieldset>
      <legend>RPC Call Semantics (sisi client & server)</legend>
      <?php foreach ($semInfo as $key => $info): ?>
        <label class="choice">
          <input type="radio" name="semantics" value="<?= $key ?>" <?= semantics() === $key ? 'checked' : '' ?>>
          <span><b><?= $key ?></b><small><?= e(implode(' · ', $info)) ?></small></span>
        </label>
      <?php endforeach; ?>
    </fieldset>
    <fieldset>
      <legend>Simulasi kegagalan jaringan (di server)</legend>
      <?php foreach ($sim['modes'] as $key => $desc): ?>
        <label class="choice">
          <input type="radio" name="mode" value="<?= e($key) ?>" <?= $sim['mode'] === $key ? 'checked' : '' ?>>
          <span><b><?= e($key) ?></b><small><?= e($desc) ?></small></span>
        </label>
      <?php endforeach; ?>
      <p class="muted small">Simulasi hanya berlaku untuk prosedur <code>rekening.*</code>; login dan pemantauan pusat tetap normal. Timeout client: <?= RPC_TIMEOUT_MS ?> ms, maksimal <?= RPC_MAX_ATTEMPTS ?> percobaan.</p>
    </fieldset>
    <button class="btn primary">Simpan pengaturan</button>
  </form>
</section>

<?php if (!$nasabah): ?>
<section class="card"><p class="muted">Uji coba setoran hanya bisa dijalankan oleh akun nasabah. Login sebagai nasabah di browser lain (atau jendela incognito) untuk menjalankannya, lalu pantau hasilnya di <a href="pusat.php">Pusat Pemantauan</a>.</p></section>
<?php else: ?>
<section class="card">
  <div class="row between">
    <h2>Uji coba: setor Rp10.000</h2>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="demo">
      <button class="btn primary">Jalankan <code>rekening.setor</code></button></form>
  </div>
  <p class="muted">Semantik aktif <b><?= e(semantics()) ?></b>, simulasi <b><?= e($sim['mode']) ?></b>. Seharusnya saldo naik tepat Rp10.000.</p>

  <?php if ($demo):
      $delta = $demo['after'] - $demo['before'];
      $times = intdiv($delta, 10000);
      $verdict = $times === 1 ? 'ok' : 'bad'; ?>
    <div class="demo <?= $verdict ?>">
      <div class="demo-head">
        <div><span>Semantik</span><b><?= e($demo['semantics']) ?></b></div>
        <div><span>Simulasi</span><b><?= e($demo['mode']) ?></b></div>
        <div><span>Saldo sebelum</span><b><?= rupiah($demo['before']) ?></b></div>
        <div><span>Saldo sesudah</span><b><?= rupiah($demo['after']) ?></b></div>
        <div><span>Prosedur tereksekusi</span><b><?= $times ?>×</b></div>
      </div>
      <ol class="timeline">
        <?php foreach ($demo['trace']['attempts'] as $a): ?>
          <li class="<?= str_starts_with($a['status'], 'balasan') ? 'got' : 'lost' ?>">
            Percobaan <?= $a['ke'] ?> (request_id <code><?= e(substr($demo['trace']['request_id'], 0, 8)) ?></code>):
            <b><?= e($a['status']) ?></b> — <?= $a['ms'] ?> ms<?= !empty($a['from_cache']) ? ' · <i>balasan dari reply cache</i>' : '' ?>
          </li>
        <?php endforeach; ?>
      </ol>
      <p class="verdict">
        <?php if ($times === 1 && $demo['ok']): ?>
          ✔ Benar: setoran tercatat tepat satu kali dan client menerima balasan.
        <?php elseif ($times > 1): ?>
          ✘ Setoran tercatat <?= $times ?> kali! Balasan hilang, client mengirim ulang, dan server tanpa duplicate filtering menjalankan <code>rekening.setor</code> lagi. Inilah risiko <i>at-least-once</i> pada operasi yang tidak idempotent.
        <?php elseif ($times === 1 && !$demo['ok']): ?>
          ⚠ Setoran sebenarnya tercatat, tetapi client menerima kegagalan (<?= e($demo['msg']) ?>). Client tidak tahu bahwa prosedurnya sudah jalan — ciri semantik <i>maybe</i>.
        <?php else: ?>
          ⚠ Setoran tidak tercatat. <?= e($demo['msg']) ?>
        <?php endif; ?>
      </p>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($srv): ?>
<section class="card">
  <div class="row between">
    <h2>Sisi server (Python)</h2>
    <?php if (!$nasabah): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><button class="btn sm">Reset statistik</button></form><?php endif; ?>
  </div>
  <div class="minis">
    <?php foreach ($srv['stats'] as $k => $v): ?><div><span><?= e(str_replace('_', ' ', $k)) ?></span><b><?= (int) $v ?></b></div><?php endforeach; ?>
    <div><span>isi reply cache</span><b><?= (int) $srv['reply_cache'] ?></b></div>
  </div>
  <h3>Prosedur terdaftar</h3>
  <div class="procs">
    <?php foreach ($srv['procedures'] as $name => $p): ?>
      <span class="proc <?= $p['idempotent'] ? 'idem' : 'nonidem' ?>"><code><?= e($name) ?></code> <?= $p['idempotent'] ? 'idempotent' : 'TIDAK idempotent' ?></span>
    <?php endforeach; ?>
  </div>
  <h3>Log server terbaru</h3>
  <?php if (!$srv['log']): ?><p class="muted">Belum ada aktivitas.</p><?php else: ?>
  <div class="table-wrap"><table class="compact">
    <thead><tr><th>Waktu</th><th>request_id</th><th>Prosedur</th><th>Semantik</th><th>Kedatangan</th><th>Aksi</th><th>Detail</th></tr></thead>
    <tbody>
    <?php foreach ($srv['log'] as $l): ?>
      <tr class="ev-<?= e(strtolower(strtok($l['aksi'], ' '))) ?>">
        <td><?= e($l['waktu']) ?></td><td><code><?= e(substr($l['request_id'], 0, 8)) ?></code></td>
        <td><code><?= e($l['procedure']) ?></code></td><td><?= e($l['semantics']) ?></td>
        <td class="num"><?= (int) $l['kedatangan_ke'] ?></td><td><b><?= e($l['aksi']) ?></b></td><td><?= e($l['detail']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php require __DIR__ . '/partials/footer.php'; ?>
