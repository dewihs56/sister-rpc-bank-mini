<?php
/**
 * REST API (JSON) Bank Mini — PHP native, tanpa framework.
 * Setiap endpoint diteruskan sebagai RPC ke server pusat Python.
 *
 *   POST /api.php/register        {nama, username, password}   -> buka rekening
 *   POST /api.php/login           {username, password}         -> api_key
 *   GET  /api.php/rekening                                     -> no. rekening & saldo
 *   GET  /api.php/mutasi[?limit=50]                            -> riwayat mutasi
 *   GET  /api.php/cek/{no_rekening}                            -> nama pemilik rekening
 *   POST /api.php/setor           {jumlah, keterangan?}
 *   POST /api.php/tarik           {jumlah, keterangan?}
 *   POST /api.php/transfer        {tujuan, jumlah, keterangan?}
 *   GET  /api.php/pusat/monitor                                -> khusus API key admin
 *
 * Autentikasi : header "X-API-Key: <key>" atau "Authorization: Bearer <key>"
 * Semantik RPC: header opsional "X-RPC-Semantics: maybe|at-least-once|at-most-once"
 * Jika server tidak mendukung PATH_INFO, pakai ?path=setor
 */

define('NO_SESSION', true);   // API bersifat stateless, tidak memakai session
require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

function respond(int $code, $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function body(): array
{
    $raw = file_get_contents('php://input');
    $json = json_decode($raw ?: '[]', true);
    return is_array($json) ? $json : $_POST;
}

$method = $_SERVER['REQUEST_METHOD'];
$path = trim($_SERVER['PATH_INFO'] ?? ($_GET['path'] ?? ''), '/');
$parts = $path === '' ? [] : explode('/', $path);
$resource = $parts[0] ?? '';

$semantics = $_SERVER['HTTP_X_RPC_SEMANTICS'] ?? 'at-most-once';
if (!in_array($semantics, RpcClient::SEMANTICS, true)) {
    $semantics = 'at-most-once';
}
$rpc = rpc();

try {
    // ---- endpoint publik ----
    if ($resource === 'register' && $method === 'POST') {
        $b = body();
        $user = $rpc->call('auth.register', [
            'nama' => $b['nama'] ?? '', 'username' => $b['username'] ?? '', 'password' => $b['password'] ?? '',
        ]);
        respond(201, ['message' => 'rekening dibuka', 'user' => $user]);
    }
    if ($resource === 'login' && $method === 'POST') {
        $b = body();
        $user = $rpc->call('auth.login', ['username' => $b['username'] ?? '', 'password' => $b['password'] ?? '']);
        respond(200, ['api_key' => $user['api_key'], 'user' => $user]);
    }
    if ($resource === '') {
        respond(200, ['name' => 'Bank Mini RPC API', 'endpoints' => [
            'POST /register', 'POST /login', 'GET /rekening', 'GET /mutasi', 'GET /cek/{no_rekening}',
            'POST /setor', 'POST /tarik', 'POST /transfer', 'GET /pusat/monitor (admin)',
        ]]);
    }

    // ---- endpoint yang butuh API key (diperiksa oleh server pusat di setiap RPC) ----
    $key = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if ($key === '' && preg_match('/^Bearer\s+(\S+)$/i', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $m)) {
        $key = $m[1];
    }
    if ($key === '') {
        respond(401, ['error' => 'API key diperlukan (header X-API-Key)']);
    }
    $call = fn(string $proc, array $params = []) => $rpc->call($proc, $params + ['api_key' => $key], $semantics);
    $sub = $parts[1] ?? '';

    switch (true) {
        case $resource === 'rekening' && $method === 'GET':
            respond(200, $call('rekening.info'));
        case $resource === 'mutasi' && $method === 'GET':
            respond(200, $call('rekening.mutasi', ['limit' => (int) ($_GET['limit'] ?? 50)]));
        case $resource === 'cek' && $method === 'GET' && $sub !== '':
            respond(200, $call('rekening.cek', ['tujuan' => $sub]));
        case in_array($resource, ['setor', 'tarik'], true) && $method === 'POST':
            $b = body();
            respond(201, $call("rekening.$resource", ['jumlah' => $b['jumlah'] ?? '', 'keterangan' => $b['keterangan'] ?? '']));
        case $resource === 'transfer' && $method === 'POST':
            $b = body();
            respond(201, $call('rekening.transfer', [
                'tujuan' => (string) ($b['tujuan'] ?? ''), 'jumlah' => $b['jumlah'] ?? '', 'keterangan' => $b['keterangan'] ?? '',
            ]));
        case $resource === 'pusat' && $sub === 'monitor' && $method === 'GET':
            respond(200, $rpc->call('pusat.monitor', ['api_key' => $key]));
    }

    respond(404, ['error' => "endpoint /$path tidak ditemukan"]);
} catch (RpcRemoteException $ex) {
    $msg = $ex->getMessage();
    $code = match (true) {
        str_contains($msg, 'API key') => 401,
        str_contains($msg, 'akses ditolak') => 403,
        str_contains($msg, 'tidak ditemukan') => 404,
        default => 422,
    };
    respond($code, ['error' => $msg]);
} catch (RpcTransportException $ex) {
    respond(504, ['error' => $ex->getMessage(), 'rpc' => $rpc->lastCall['attempts'] ?? []]);
}
