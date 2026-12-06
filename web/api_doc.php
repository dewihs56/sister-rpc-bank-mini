<?php
require __DIR__ . '/config.php';
$user = require_login();

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost:8000') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/api.php';
$key = $user['api_key'];

$h = "-H \"X-API-Key: $key\"";
$j = '-H "Content-Type: application/json"';
$examples = [
    ['POST', '/login', 'Ambil API key dengan username & password', "curl -X POST $j \\\n  -d '{\"username\":\"" . $user['username'] . "\",\"password\":\"...\"}' $base/login"],
    ['GET', '/rekening', 'No. rekening dan saldo', "curl $h $base/rekening"],
    ['GET', '/mutasi', 'Riwayat mutasi (opsional ?limit=50)', "curl $h $base/mutasi"],
    ['GET', '/cek/{no_rekening}', 'Cek nama pemilik rekening tujuan', "curl $h $base/cek/8800000002"],
    ['POST', '/setor', 'Setor tunai', "curl -X POST $h $j \\\n  -d '{\"jumlah\":50000,\"keterangan\":\"Gaji\"}' $base/setor"],
    ['POST', '/tarik', 'Tarik tunai', "curl -X POST $h $j \\\n  -d '{\"jumlah\":20000}' $base/tarik"],
    ['POST', '/transfer', 'Transfer ke rekening lain', "curl -X POST $h $j \\\n  -d '{\"tujuan\":\"8800000002\",\"jumlah\":15000,\"keterangan\":\"Bayar utang\"}' \\\n  $base/transfer"],
    ['GET', '/pusat/monitor', 'Pemantauan seluruh bank (khusus API key admin)', "curl $h $base/pusat/monitor"],
];

$title = 'API';
require __DIR__ . '/partials/header.php';
?>
<section class="card">
  <h2>REST API</h2>
  <p class="muted">API JSON ini ditulis dengan PHP native. Setiap request HTTP diterjemahkan menjadi panggilan RPC ke server Python, jadi alurnya: <b>client HTTP (banyak nasabah) → api.php (stub client RPC) → server pusat Python → SQLite</b>.</p>
  <label>API key kamu <input readonly value="<?= e($key) ?>" onclick="this.select()"></label>
  <p class="muted small">Kirim lewat header <code>X-API-Key</code> atau <code>Authorization: Bearer …</code>. Header opsional <code>X-RPC-Semantics</code> memilih semantik RPC (default <code>at-most-once</code>).</p>
  <div class="table-wrap"><table>
    <thead><tr><th>Metode</th><th>Endpoint</th><th>Fungsi</th></tr></thead>
    <tbody>
    <?php foreach ($examples as [$m, $p, $d]): ?>
      <tr><td><span class="method <?= strtolower($m) ?>"><?= $m ?></span></td><td><code>/api.php<?= e($p) ?></code></td><td><?= e($d) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <h3>Contoh dengan curl</h3>
  <?php foreach ($examples as [$m, $p, $d, $cmd]): ?>
    <p class="small"><b><?= e($d) ?></b></p>
    <pre><?= e($cmd) ?></pre>
  <?php endforeach; ?>
</section>
<?php require __DIR__ . '/partials/footer.php'; ?>
