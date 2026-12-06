<?php
require __DIR__ . '/config.php';
$user = require_nasabah();

$jenis = $_POST['jenis'] ?? $_GET['jenis'] ?? 'setor';
if (!in_array($jenis, ['setor', 'tarik', 'transfer'], true)) {
    $jenis = 'setor';
}
$old = ['jumlah' => '', 'keterangan' => '', 'tujuan' => ''];
$formError = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $old = [
        'jumlah'     => (int) ($_POST['jumlah'] ?? 0),
        'keterangan' => trim($_POST['keterangan'] ?? ''),
        'tujuan'     => trim($_POST['tujuan'] ?? ''),
    ];
    try {
        if ($jenis === 'transfer') {
            $res = bank('rekening.transfer', $old);
            flash('ok', 'Transfer ' . rupiah($res['jumlah']) . ' ke ' . $res['tujuan']['nama'] . ' (' . $res['tujuan']['no_rekening'] . ') berhasil. Saldo: ' . rupiah($res['saldo']));
        } else {
            $res = bank("rekening.$jenis", ['jumlah' => $old['jumlah'], 'keterangan' => $old['keterangan']]);
            flash('ok', ($jenis === 'setor' ? 'Setor ' : 'Tarik ') . rupiah($res['jumlah']) . ' berhasil. Saldo: ' . rupiah($res['saldo']));
        }
        redirect('index.php');
    } catch (RpcTransportException $ex) {
        flash('error', $ex->getMessage() . ' Status transaksi tidak pasti: cek mutasi dan halaman Log RPC.');
        redirect('index.php');
    } catch (RpcRemoteException $ex) {
        $formError = $ex->getMessage();
    }
}

$saldo = null;
try {
    $saldo = bank('rekening.info')['saldo'];
} catch (Exception $ex) {
    $formError ??= $ex->getMessage();
}

$judul = ['setor' => 'Setor tunai', 'tarik' => 'Tarik tunai', 'transfer' => 'Transfer antar-rekening'];
$title = $judul[$jenis];
require __DIR__ . '/partials/header.php';
?>
<section class="card form-card">
  <div class="row">
    <?php foreach ($judul as $k => $label): ?>
      <a class="btn <?= $k === $jenis ? 'primary' : '' ?>" href="?jenis=<?= $k ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
  </div>
  <h2><?= e($title) ?></h2>
  <p class="muted">Saldo kamu: <b><?= $saldo === null ? '—' : rupiah($saldo) ?></b>. Dikirim lewat RPC
    <code>rekening.<?= e($jenis) ?></code> ke server pusat dengan semantik <b><?= e(semantics()) ?></b>.</p>
  <?php if ($formError): ?><div class="alert error"><?= e($formError) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="jenis" value="<?= e($jenis) ?>">
    <?php if ($jenis === 'transfer'): ?>
      <label>No. rekening tujuan <input name="tujuan" value="<?= e($old['tujuan']) ?>" required pattern="[0-9]{10}" placeholder="mis. 8800000002"></label>
    <?php endif; ?>
    <label>Jumlah (Rp) <input type="number" name="jumlah" value="<?= e($old['jumlah']) ?>" min="1" required></label>
    <label>Keterangan (opsional) <input name="keterangan" value="<?= e($old['keterangan']) ?>" maxlength="120"></label>
    <div class="row">
      <button class="btn primary">Kirim</button>
      <a class="btn" href="index.php">Batal</a>
    </div>
  </form>
</section>
<?php require __DIR__ . '/partials/footer.php'; ?>
