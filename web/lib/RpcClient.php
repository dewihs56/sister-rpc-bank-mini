<?php
/**
 * Stub client RPC (PHP native, tanpa framework).
 *
 * Tugas stub client:
 *   1. Marshalling   : prosedur + parameter -> JSON -> diberi header 4 byte
 *                      panjang (big-endian / network byte order, pack('N')).
 *   2. Mengirim lewat TCP socket ke server Python.
 *   3. Timeout       : kalau balasan tidak datang dalam RPC_TIMEOUT_MS, anggap hilang.
 *   4. Retransmission: kirim ulang dengan request_id yang SAMA (kecuali semantik "maybe").
 *   5. Unmarshalling : baca 4 byte header, baca body sepanjang itu, decode JSON.
 */

class RpcTransportException extends Exception {}   // gagal di jaringan (timeout, server mati)
class RpcRemoteException extends Exception {}      // server membalas dengan status error

class RpcClient
{
    public const SEMANTICS = ['maybe', 'at-least-once', 'at-most-once'];

    private string $host;
    private int $port;
    private int $timeoutMs;
    private int $maxAttempts;

    /** Catatan detail panggilan terakhir (untuk halaman log). */
    public ?array $lastCall = null;

    public function __construct(string $host, int $port, int $timeoutMs = 1500, int $maxAttempts = 3)
    {
        $this->host = $host;
        $this->port = $port;
        $this->timeoutMs = $timeoutMs;
        $this->maxAttempts = $maxAttempts;
    }

    /** Marshalling: objek PHP -> deretan byte. */
    public static function marshal(array $message): string
    {
        $body = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return pack('N', strlen($body)) . $body;   // N = uint32 big-endian
    }

    /**
     * Panggil prosedur di server seolah-olah fungsi lokal.
     * @return mixed hasil prosedur
     */
    public function call(string $procedure, array $params = [], string $semantics = 'at-most-once')
    {
        if (!in_array($semantics, self::SEMANTICS, true)) {
            $semantics = 'at-most-once';
        }
        $requestId = bin2hex(random_bytes(8));
        $message = [
            'request_id' => $requestId,
            'procedure'  => $procedure,
            'params'     => $params,
            'semantics'  => $semantics,
        ];
        $frame = self::marshal($message);
        $maxAttempts = ($semantics === 'maybe') ? 1 : $this->maxAttempts;

        $this->lastCall = [
            'waktu'      => date('H:i:s'),
            'request_id' => $requestId,
            'procedure'  => $procedure,
            'semantics'  => $semantics,
            'request'    => $message,
            'frame_hex'  => self::hexPreview($frame),
            'frame_len'  => strlen($frame),
            'attempts'   => [],
            'reply'      => null,
            'outcome'    => null,
        ];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $t0 = microtime(true);
            try {
                $reply = $this->sendOnce($frame);
                $ms = (int) round((microtime(true) - $t0) * 1000);
                $this->lastCall['attempts'][] = [
                    'ke' => $attempt, 'status' => 'balasan diterima', 'ms' => $ms,
                    'from_cache' => !empty($reply['from_cache']),
                ];
                $this->lastCall['reply'] = $reply;
                $this->lastCall['outcome'] = ($reply['status'] ?? '') === 'ok' ? 'sukses' : 'error dari server';
                $this->remember();

                if (($reply['status'] ?? '') !== 'ok') {
                    throw new RpcRemoteException($reply['error'] ?? 'error tidak diketahui');
                }
                return $reply['result'] ?? null;
            } catch (RpcTransportException $e) {
                $ms = (int) round((microtime(true) - $t0) * 1000);
                $this->lastCall['attempts'][] = ['ke' => $attempt, 'status' => $e->getMessage(), 'ms' => $ms];
                // lanjut ke retransmission (kalau masih ada jatah)
            }
        }

        $this->lastCall['outcome'] = 'gagal (tidak ada balasan)';
        $this->remember();
        $hint = $semantics === 'maybe'
            ? 'Semantik "maybe" tidak mengirim ulang; status prosedur di server tidak diketahui.'
            : "Tidak ada balasan setelah $maxAttempts kali percobaan.";
        throw new RpcTransportException("RPC $procedure gagal: $hint");
    }

    /** Satu kali kirim-terima. Melempar RpcTransportException bila timeout/putus. */
    private function sendOnce(string $frame): array
    {
        $timeoutSec = $this->timeoutMs / 1000;
        $sock = @stream_socket_client("tcp://{$this->host}:{$this->port}", $errno, $errstr, $timeoutSec);
        if (!$sock) {
            throw new RpcTransportException("tidak bisa terhubung ke server RPC ($errstr)");
        }
        stream_set_timeout($sock, intdiv($this->timeoutMs, 1000), ($this->timeoutMs % 1000) * 1000);
        try {
            fwrite($sock, $frame);
            $header = $this->readExact($sock, 4);
            $length = unpack('N', $header)[1];
            if ($length > 4 * 1024 * 1024) {
                throw new RpcTransportException('balasan terlalu besar');
            }
            $body = $this->readExact($sock, $length);
        } finally {
            fclose($sock);
        }
        $reply = json_decode($body, true);
        if (!is_array($reply)) {
            throw new RpcTransportException('balasan tidak bisa di-unmarshal');
        }
        return $reply;
    }

    /** TCP adalah byte-stream: baca sampai tepat $n byte. */
    private function readExact($sock, int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($sock, $n - strlen($buf));
            $meta = stream_get_meta_data($sock);
            if ($meta['timed_out']) {
                throw new RpcTransportException("timeout ({$this->timeoutMs} ms)");
            }
            if ($chunk === false || ($chunk === '' && feof($sock))) {
                throw new RpcTransportException('koneksi ditutup server');
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private static function hexPreview(string $bytes, int $max = 48): string
    {
        $hex = strtoupper(implode(' ', str_split(bin2hex(substr($bytes, 0, $max)), 2)));
        return strlen($bytes) > $max ? $hex . ' …' : $hex;
    }

    /** Simpan ringkasan panggilan ke session (maks 25) untuk halaman Log RPC. */
    private function remember(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        // panggilan internal panel simulasi (sim.*, server.*) tidak dicatat agar log mudah dibaca
        if (preg_match('/^(sim|server)\./', $this->lastCall['procedure'])) {
            return;
        }
        $entry = $this->lastCall;
        // potong hasil berupa daftar panjang agar session tidak membengkak
        $res = $entry['reply']['result'] ?? null;
        if (is_array($res) && array_is_list($res) && count($res) > 3) {
            $entry['reply']['result'] = array_merge(array_slice($res, 0, 3), ['… (' . (count($res) - 3) . ' item lain disembunyikan)']);
        }
        $log = $_SESSION['rpc_log'] ?? [];
        // ganti entri dengan request_id sama (kalau sudah ada), lalu taruh di depan
        $log = array_values(array_filter($log, fn($c) => $c['request_id'] !== $this->lastCall['request_id']));
        array_unshift($log, $entry);
        $_SESSION['rpc_log'] = array_slice($log, 0, 25);
    }
}
