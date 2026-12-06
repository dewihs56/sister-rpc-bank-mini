# Bank Mini via RPC

Tugas Sistem Terdistribusi: aplikasi **bank mini** dengan **banyak nasabah** dan **satu server pusat**.
Setiap nasabah (lewat web atau REST API) mengirim transaksi sebagai **Remote Procedure Call** ke server pusat Python,
dan **admin pusat** memantau seluruh aktivitas bank secara langsung dari satu dashboard.

## Ringkasan pemenuhan syarat tugas

| Syarat | Implementasi |
|---|---|
| Banyak pengguna, satu pusat | Banyak nasabah (web/API/simulator) → **satu server pusat** Python yang menyimpan semua rekening; admin memantau lewat **Pusat Pemantauan** |
| API | REST API JSON di `web/api.php` (autentikasi API key) **dan** protokol RPC sendiri di atas TCP socket |
| 2 bahasa | **PHP** (web, stub client RPC, REST API) + **Python** (server pusat RPC, database, simulator) |
| Tanpa framework | PHP native; Python hanya library bawaan: `socket`, `socketserver`, `struct`, `json`, `sqlite3`, `hashlib`, `threading`, `urllib` |
| Simulasi banyak user | `simulasi/simulasi_nasabah.py`: ratusan nasabah virtual (thread) memakai REST API bersamaan |
| Topik + 3 subtopik | **Topik: Remote Procedure Call (Bab 3)**, lihat bagian berikut |
| Login & register | Buka rekening & login; password di-hash PBKDF2-SHA256 + salt di server pusat |
| Fitur bank | Cek saldo, mutasi, setor, tarik, transfer antar-rekening; dashboard pemantauan khusus admin |

## Topik dan subtopik

**Topik: Remote Procedure Call (RPC) — Bab 3**

1. **Marshalling & Unmarshalling (3.9, 3.11 Data Representation)**
   Pesan dikemas menjadi `[4 byte panjang body, uint32 big-endian/network byte order] + [body JSON UTF-8]`.
   PHP: `pack('N', ...)` di `web/lib/RpcClient.php`. Python: `struct.Struct("!I")` di `server/rpc_server.py`.
   Halaman **Log RPC** menampilkan byte hasil marshalling (header ungu, body biru) dan hasil unmarshalling balasan.

2. **Timeout, Retransmission & Duplicate Filtering (3.14, 3.15, 3.16)**
   Client menunggu balasan maksimal 1500 ms, lalu mengirim ulang dengan `request_id` yang **sama** (maks. 3 percobaan).
   Server menyimpan *reply cache* per `request_id`; permintaan duplikat langsung dijawab dari cache tanpa menjalankan prosedur lagi.
   Setiap prosedur ditandai idempotent / tidak idempotent (`rekening.setor`, `rekening.tarik`, `rekening.transfer`, dan `auth.register` tidak idempotent).

3. **RPC Call Semantics (3.19)**
   Pengguna bisa memilih semantik di halaman **Simulasi RPC**. Di bank, ini sangat terasa: transfer yang tereksekusi dua kali berarti uang nasabah terpotong dua kali.
   | Semantik | Retransmission | Duplicate filtering | Prosedur dijalankan |
   |---|---|---|---|
   | maybe | tidak | tidak | 0 atau 1 kali (client tidak tahu) |
   | at-least-once | ya | tidak | ≥ 1 kali |
   | at-most-once | ya | ya | paling banyak 1 kali |


**Tambahan: konsistensi data di server pusat.** Semua akses database di server pusat melewati satu kunci
(`db_lock`, *mutual exclusion*), dan transfer (debit + kredit) dijalankan dalam satu transaksi database
sehingga atomik. Saldo juga dijaga `CHECK (saldo >= 0)`. Dashboard pusat selalu memeriksa:
**total saldo semua nasabah = total setor − total tarik** (transfer hanya memindahkan uang).

## Arsitektur

```
 Nasabah 1 (browser) ─┐
 Nasabah 2 (curl/API) ─┤ HTTP
 Nasabah N (simulator)─┤
 Admin pusat (browser)─┘
          │
          ▼
 web/ (PHP native)  ── stub client RPC ──TCP 9090──►  server/rpc_server.py  (SERVER PUSAT, Python)
  login, rekening,      marshalling,                    unmarshalling, reply cache,
  transaksi, REST API,  timeout, retransmission         kunci pusat, prosedur bank,
  pusat pemantauan                                      pemantauan semua nasabah
                                                               │
                                                               ▼
                                                         SQLite (bank.db)
```

## Cara menjalankan

Kebutuhan: **Python 3.8+** dan **PHP 8.0+** (XAMPP/Laragon juga bisa). Tidak perlu install paket apa pun.

1. Jalankan server pusat (terminal 1):
   ```
   python3 server/rpc_server.py
   ```
   (Windows: `python server\rpc_server.py`). Database `server/bank.db` dan akun admin pusat dibuat otomatis:
   **username `admin`, password `admin123`** (ganti dengan `--admin-password ...` saat pertama kali menjalankan).

2. Jalankan web PHP (terminal 2):
   ```
   php -S localhost:8000 -t web
   ```
   Untuk simulasi banyak nasabah, `php -S` bawaan hanya melayani 1 request sekaligus. Di Linux/Mac pakai
   `PHP_CLI_SERVER_WORKERS=8 php -S localhost:8000 -t web`. Di Windows pakai XAMPP: salin folder `web`
   ke `htdocs/bank-rpc` lalu buka `http://localhost/bank-rpc/`.

3. Buka `http://localhost:8000/register.php`, buka rekening (nomor rekening dibuat otomatis), lalu login.
   Login sebagai `admin` di browser lain/incognito untuk membuka **Pusat Pemantauan**.

4. Simulasi banyak nasabah (terminal 3), sambil melihat Pusat Pemantauan:
   ```
   python3 simulasi/simulasi_nasabah.py --host http://localhost:8000 --users 100 --durasi 60
   ```
   Opsi: `--users` (jumlah nasabah), `--ramp` (nasabah baru per detik), `--durasi` (detik),
   `--semantik maybe|at-least-once|at-most-once`, `--jeda-min/--jeda-max`, `--csv hasil.csv`.
   Di akhir muncul tabel waktu respons per endpoint (avg, min, max, p50, p95, p99, req/s) dan
   hasil cek konsistensi dari server pusat.

   Contoh hasil (100 nasabah, 40 detik): 6.591 request, 0% gagal, rata-rata 3 ms, ±146 request/detik,
   total saldo = setor − tarik → **KONSISTEN**.

## Skenario demo untuk presentasi

1. Admin membuka **Pusat Pemantauan**, lalu jalankan simulator 100 nasabah. Dashboard menunjukkan nasabah
   aktif, transaksi terbaru, grafik beban RPC per detik, dan cek konsistensi yang tetap hijau.
2. Login sebagai nasabah, buka **Simulasi RPC**, pilih kombinasi, klik *Simpan pengaturan*, lalu *Jalankan rekening.setor* (Rp10.000):

| Semantik | Simulasi | Hasil yang terlihat |
|---|---|---|
| maybe | lose_request_once | Gagal, saldo tidak berubah (prosedur 0×) |
| maybe | lose_reply_once | Client melihat gagal, padahal saldo naik (prosedur 1×, client tidak tahu) |
| at-least-once | lose_request_once | Benar, saldo naik sekali (retransmission menolong) |
| **at-least-once** | **lose_reply_once** | **Saldo naik Rp20.000, prosedur jalan 2×!** Mutasi ganda ditandai di halaman Rekening, dan Pusat Pemantauan menampilkan peringatan "transaksi ganda" |
| at-most-once | lose_reply_once | Benar, percobaan ke-2 dijawab dari reply cache (DUPLIKAT DIFILTER) |

Tabel log server menampilkan setiap kedatangan pesan: DIEKSEKUSI, REQUEST HILANG, REPLY HILANG, DUPLIKAT DIFILTER.
Selama simulasi kegagalan aktif, setiap prosedur `rekening.*` kehilangan pesan pertamanya, jadi halaman terasa lambat ±1,5 detik (efek timeout). Kembalikan ke `normal` setelah demo. Simulator juga bisa dijalankan dengan `--semantik at-least-once` saat `lose_reply_once` aktif untuk menunjukkan transaksi ganda dalam skala besar.

## REST API

Dokumentasi lengkap beserta API key ada di menu **API**. Contoh:

```
# buka rekening & ambil API key
curl -X POST -H "Content-Type: application/json" \
  -d '{"nama":"Dewi","username":"dewi","password":"rahasia1"}' http://localhost:8000/api.php/register
curl -X POST -H "Content-Type: application/json" \
  -d '{"username":"dewi","password":"rahasia1"}' http://localhost:8000/api.php/login

curl -H "X-API-Key: <key>" http://localhost:8000/api.php/rekening
curl -H "X-API-Key: <key>" http://localhost:8000/api.php/mutasi
curl -X POST -H "X-API-Key: <key>" -H "Content-Type: application/json" -d '{"jumlah":50000}' http://localhost:8000/api.php/setor
curl -X POST -H "X-API-Key: <key>" -H "Content-Type: application/json" -d '{"jumlah":20000}' http://localhost:8000/api.php/tarik
curl -X POST -H "X-API-Key: <key>" -H "Content-Type: application/json" \
  -d '{"tujuan":"8800000003","jumlah":15000,"keterangan":"Bayar"}' http://localhost:8000/api.php/transfer
curl -H "X-API-Key: <key>" http://localhost:8000/api.php/cek/8800000003
curl -H "X-API-Key: <key-admin>" http://localhost:8000/api.php/pusat/monitor
```

Header opsional `X-RPC-Semantics: maybe | at-least-once | at-most-once`. Jika server web tidak mendukung URL `api.php/setor`, gunakan `api.php?path=setor`.
Kode status: 201 transaksi berhasil, 401 API key salah, 403 bukan admin, 404 rekening tidak ada, 422 ditolak (mis. saldo tidak cukup), 504 server pusat tidak menjawab.

## Struktur folder

```
server/
  rpc_server.py        server pusat RPC Python: marshalling, reply cache, simulasi, prosedur bank, pemantauan, SQLite
simulasi/
  simulasi_nasabah.py  simulator banyak nasabah lewat REST API (library bawaan Python)
web/
  config.php           konfigurasi RPC + fungsi bantu (session, CSRF, peran, format rupiah)
  lib/RpcClient.php    stub client RPC: marshalling, timeout, retransmission, unmarshalling
  login.php, register.php, logout.php
  index.php            rekening nasabah: saldo + mutasi
  transaksi.php        setor, tarik, transfer
  pusat.php            Pusat Pemantauan (khusus admin, diperbarui tiap 2 detik)
  simulasi.php         pilih semantik, simulasi kehilangan pesan, statistik & log server
  log.php              log RPC sisi client (byte marshalling, percobaan, balasan)
  api.php              REST API JSON
  api_doc.php          dokumentasi API + API key pengguna
  partials/, assets/style.css
```

## Daftar prosedur remote

| Prosedur | Idempotent | Keterangan |
|---|---|---|
| auth.register | tidak | buka rekening (nomor rekening otomatis) |
| auth.login, auth.verify_key | ya | autentikasi |
| rekening.info, rekening.mutasi, rekening.cek | ya | baca saldo, mutasi, cek nama rekening tujuan |
| rekening.setor | **tidak** | tambah saldo |
| rekening.tarik | **tidak** | kurangi saldo (ditolak kalau saldo tidak cukup) |
| rekening.transfer | **tidak** | debit + kredit atomik ke rekening lain |
| pusat.monitor | ya | pemantauan seluruh bank, **khusus admin** |
| sim.get, sim.set, server.stats, server.reset_stats | ya | panel simulasi (reset khusus admin) |

Setiap prosedur `rekening.*` dan `pusat.*` membawa `api_key`; server pusat memeriksa sendiri siapa pemanggilnya dan perannya.
