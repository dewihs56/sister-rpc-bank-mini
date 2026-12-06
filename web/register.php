<?php
require __DIR__ . '/config.php';

if (current_user()) {
    redirect(home());
}

$old = ['nama' => '', 'username' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $old = ['nama' => trim($_POST['nama'] ?? ''), 'username' => trim($_POST['username'] ?? '')];
    $password = $_POST['password'] ?? '';
    if ($password !== ($_POST['password2'] ?? '')) {
        flash('error', 'Konfirmasi password tidak sama.');
    } else {
        try {
            $u = rpc()->call('auth.register', $old + ['password' => $password]);
            flash('ok', 'Rekening ' . $u['no_rekening'] . ' berhasil dibuka. Silakan masuk.');
            redirect('login.php');
        } catch (Exception $ex) {
            flash('error', $ex->getMessage());
        }
    }
}

$title = 'Daftar';
require __DIR__ . '/partials/header.php';
?>
<section class="card auth">
  <h1>Buka rekening</h1>
  <form method="post">
    <?= csrf_field() ?>
    <label>Nama lengkap <input name="nama" value="<?= e($old['nama']) ?>" required maxlength="80"></label>
    <label>Username <input name="username" value="<?= e($old['username']) ?>" required pattern="[A-Za-z0-9_]{3,30}" title="3–30 huruf/angka/underscore"></label>
    <label>Password <input type="password" name="password" required minlength="6"></label>
    <label>Ulangi password <input type="password" name="password2" required minlength="6"></label>
    <button class="btn primary wide">Daftar</button>
  </form>
  <p class="muted center">Sudah punya akun? <a href="login.php">Masuk</a></p>
</section>
<?php require __DIR__ . '/partials/footer.php'; ?>
