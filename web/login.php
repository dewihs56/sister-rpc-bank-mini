<?php
require __DIR__ . '/config.php';

if (current_user()) {
    redirect(home());
}

$username = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $username = trim($_POST['username'] ?? '');
    try {
        // Login dikirim sebagai RPC ke server Python (password diverifikasi di sana)
        $user = rpc()->call('auth.login', [
            'username' => $username,
            'password' => $_POST['password'] ?? '',
        ]);
        session_regenerate_id(true);
        $_SESSION['user'] = $user;
        flash('ok', 'Selamat datang, ' . $user['nama'] . '!');
        redirect(home());
    } catch (Exception $ex) {
        flash('error', $ex->getMessage());
    }
}

$title = 'Login';
require __DIR__ . '/partials/header.php';
?>
<section class="card auth">
  <h1>Masuk</h1>
  <p class="muted">Bank mini: banyak nasabah, satu server pusat. Setiap transaksi dikirim sebagai Remote Procedure Call ke server Python.</p>
  <form method="post">
    <?= csrf_field() ?>
    <label>Username <input name="username" value="<?= e($username) ?>" required autofocus></label>
    <label>Password <input type="password" name="password" required></label>
    <button class="btn primary wide">Masuk</button>
  </form>
  <p class="muted center">Belum punya akun? <a href="register.php">Daftar</a></p>
</section>
<?php require __DIR__ . '/partials/footer.php'; ?>
