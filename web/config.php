<?php
/**
 * Konfigurasi & fungsi bantu bersama. Di-include oleh semua halaman.
 */

const RPC_HOST = '127.0.0.1';
const RPC_PORT = 9090;
const RPC_TIMEOUT_MS = 1500;   // batas tunggu balasan per percobaan
const RPC_MAX_ATTEMPTS = 3;    // 1 kirim + 2 kali retransmission

date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/lib/RpcClient.php';

if (!defined('NO_SESSION') && session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
    ]);
}

function rpc(): RpcClient
{
    static $client = null;
    return $client ??= new RpcClient(RPC_HOST, RPC_PORT, RPC_TIMEOUT_MS, RPC_MAX_ATTEMPTS);
}

/** Semantik RPC yang sedang dipilih pengguna (disimpan di session). */
function semantics(): string
{
    return $_SESSION['semantics'] ?? 'at-most-once';
}

/** Panggil prosedur remote memakai semantik pilihan pengguna. */
function call(string $procedure, array $params = [])
{
    return rpc()->call($procedure, $params, semantics());
}

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function rupiah($n): string
{
    return 'Rp' . number_format((int) $n, 0, ',', '.');
}

function redirect(string $url): void
{
    header("Location: $url");
    exit;
}

function flash(?string $type = null, ?string $msg = null)
{
    if ($type !== null) {
        $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
        return null;
    }
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $items;
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        flash('error', 'Silakan login terlebih dahulu.');
        redirect('login.php');
    }
    return $u;
}

function is_admin(): bool
{
    return (current_user()['role'] ?? '') === 'admin';
}

/** Halaman khusus nasabah (admin diarahkan ke dashboard pusat). */
function require_nasabah(): array
{
    $u = require_login();
    if ($u['role'] === 'admin') {
        redirect('pusat.php');
    }
    return $u;
}

/** Halaman khusus admin pusat. */
function require_admin(): array
{
    $u = require_login();
    if ($u['role'] !== 'admin') {
        flash('error', 'Halaman ini hanya untuk admin pusat.');
        redirect('index.php');
    }
    return $u;
}

/**
 * Panggil prosedur bank atas nama pengguna yang login.
 * api_key ikut dikirim di setiap RPC, jadi server pusat memeriksa sendiri siapa pemanggilnya.
 */
function bank(string $procedure, array $params = [])
{
    return call($procedure, $params + ['api_key' => current_user()['api_key'] ?? '']);
}

/** Beranda sesuai peran. */
function home(): string
{
    return is_admin() ? 'pusat.php' : 'index.php';
}

const JENIS_LABEL = [
    'setor' => 'Setor tunai', 'tarik' => 'Tarik tunai',
    'transfer_keluar' => 'Transfer keluar', 'transfer_masuk' => 'Transfer masuk',
];

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function check_csrf(): void
{
    if (!hash_equals(csrf_token(), (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Token CSRF tidak valid. Muat ulang halaman lalu coba lagi.');
    }
}
