#!/usr/bin/env python3
"""
Server RPC Pusat Bank Mini — Sistem Terdistribusi, Bab 3 (Remote Procedure Call)
=================================================================

Ditulis hanya dengan library bawaan Python (socket, socketserver, struct,
json, sqlite3, hashlib, threading). Tidak memakai framework apa pun.

Peran server ini dalam alur RPC (10 langkah):
  client PHP  -> [stub client: marshalling] -> jaringan TCP
              -> [stub server: unmarshalling] -> prosedur dijalankan di sini
              -> [stub server: marshalling hasil] -> jaringan TCP
              -> [stub client: unmarshalling] -> client PHP

Subtopik yang didemonstrasikan:
  1. Marshalling & Unmarshalling
     Format pesan (data representation):
        +----------------------+----------------------------------+
        | 4 byte panjang body  | body JSON (UTF-8)                |
        | unsigned, big-endian |                                  |
        | (network byte order) |                                  |
        +----------------------+----------------------------------+
  2. Timeout, Retransmission & Duplicate Filtering
     Client mengirim ulang (retransmit) dengan request_id yang SAMA.
     Server menyimpan "reply cache" per request_id sehingga permintaan
     duplikat tidak dieksekusi dua kali (duplicate filtering).
  3. RPC Call Semantics
     - maybe          : client tidak mengulang, server tidak memfilter
     - at-least-once  : client mengulang, server TIDAK memfilter
                        (prosedur bisa tereksekusi lebih dari sekali)
     - at-most-once   : client mengulang, server memfilter duplikat
                        (prosedur paling banyak tereksekusi sekali)

Jalankan:  python3 rpc_server.py            (default 127.0.0.1:9090)
           python3 rpc_server.py --port 9091 --db bank.db
"""

import argparse
import hashlib
import hmac
import json
import os
import random
import secrets
import socketserver
import sqlite3
import struct
import threading
import time
from collections import OrderedDict, deque
from contextlib import contextmanager
from datetime import datetime

# ---------------------------------------------------------------------------
# Konfigurasi
# ---------------------------------------------------------------------------
HEADER = struct.Struct("!I")          # "!" = network byte order (big-endian), I = uint32
MAX_BODY = 1024 * 1024                # tolak pesan > 1 MB
REPLY_CACHE_SIZE = 1000               # jumlah balasan yang disimpan untuk duplicate filtering
SEMANTICS = ("maybe", "at-least-once", "at-most-once")

DB_PATH = os.path.join(os.path.dirname(os.path.abspath(__file__)), "bank.db")


# ---------------------------------------------------------------------------
# Marshalling / Unmarshalling
# ---------------------------------------------------------------------------
def marshal(obj: dict) -> bytes:
    """Ubah objek Python -> deretan byte siap kirim (header panjang + JSON)."""
    body = json.dumps(obj, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
    return HEADER.pack(len(body)) + body


def recv_exact(sock, n: int) -> bytes:
    """TCP adalah byte-stream: satu recv() belum tentu berisi satu pesan utuh."""
    chunks, remaining = [], n
    while remaining > 0:
        chunk = sock.recv(remaining)
        if not chunk:
            raise ConnectionError("koneksi ditutup oleh client")
        chunks.append(chunk)
        remaining -= len(chunk)
    return b"".join(chunks)


def unmarshal(sock) -> dict:
    """Baca satu pesan dari socket -> objek Python."""
    (length,) = HEADER.unpack(recv_exact(sock, HEADER.size))
    if length > MAX_BODY:
        raise ValueError(f"ukuran pesan {length} byte melebihi batas")
    body = recv_exact(sock, length)
    msg = json.loads(body.decode("utf-8"))
    if not isinstance(msg, dict):
        raise ValueError("pesan harus berupa objek JSON")
    return msg


# ---------------------------------------------------------------------------
# Database (SQLite bawaan Python)
# ---------------------------------------------------------------------------
# Database (SQLite bawaan Python)
# ---------------------------------------------------------------------------
# db_lock = kunci tunggal di server pusat. Semua akses database lewat kunci ini,
# jadi dua nasabah yang bertransaksi bersamaan tidak bisa saling menimpa saldo
# (mutual exclusion). Transfer = debit + kredit dalam SATU transaksi database
# sehingga bersifat atomik: berhasil semua atau batal semua.
db_lock = threading.Lock()
ADMIN_PASSWORD = "admin123"


def db_connect():
    conn = sqlite3.connect(DB_PATH, check_same_thread=False)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys = ON")
    return conn


@contextmanager
def db():
    """Satu koneksi per pemanggilan, dikunci agar aman dipakai banyak thread."""
    with db_lock:
        conn = db_connect()
        try:
            with conn:          # commit otomatis, rollback bila error
                yield conn
        finally:
            conn.close()


def db_init():
    with db() as conn:
        conn.executescript(
            """
            CREATE TABLE IF NOT EXISTS users (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                username      TEXT NOT NULL UNIQUE,
                nama          TEXT NOT NULL,
                password_hash TEXT NOT NULL,
                salt          TEXT NOT NULL,
                api_key       TEXT NOT NULL UNIQUE,
                role          TEXT NOT NULL DEFAULT 'nasabah' CHECK (role IN ('nasabah', 'admin')),
                no_rekening   TEXT UNIQUE,
                saldo         INTEGER NOT NULL DEFAULT 0 CHECK (saldo >= 0),
                created_at    TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS mutasi (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id     INTEGER NOT NULL REFERENCES users(id),
                jenis       TEXT NOT NULL CHECK (jenis IN ('setor', 'tarik', 'transfer_keluar', 'transfer_masuk')),
                jumlah      INTEGER NOT NULL CHECK (jumlah > 0),
                saldo_akhir INTEGER NOT NULL,
                keterangan  TEXT NOT NULL DEFAULT '',
                lawan       TEXT,
                request_id  TEXT,
                created_at  TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_mutasi_user ON mutasi(user_id, id);
            """
        )
        if conn.execute("SELECT 1 FROM users WHERE role = 'admin'").fetchone() is None:
            salt = secrets.token_hex(16)
            conn.execute(
                "INSERT INTO users (username, nama, password_hash, salt, api_key, role, created_at)"
                " VALUES ('admin', 'Admin Pusat', ?, ?, ?, 'admin', ?)",
                (hash_password(ADMIN_PASSWORD, salt), salt, secrets.token_hex(20), now()),
            )
            print(f"[RPC] Akun admin pusat dibuat: username 'admin', password '{ADMIN_PASSWORD}'")


def now():
    return datetime.now().strftime("%Y-%m-%d %H:%M:%S")


def hash_password(password: str, salt: str) -> str:
    return hashlib.pbkdf2_hmac("sha256", password.encode(), bytes.fromhex(salt), 120_000).hex()


def public_user(row):
    return {"id": row["id"], "username": row["username"], "nama": row["nama"], "api_key": row["api_key"],
            "role": row["role"], "no_rekening": row["no_rekening"], "saldo": row["saldo"]}


# ---------------------------------------------------------------------------
# Registry prosedur remote
# ---------------------------------------------------------------------------
class RpcError(Exception):
    """Error aplikasi yang dikirim balik ke client (bukan error jaringan)."""


PROCEDURES = {}


def remote(name, idempotent, simulated=True):
    """Dekorator untuk mendaftarkan prosedur yang boleh dipanggil dari jauh.

    idempotent : True kalau menjalankan prosedur berkali-kali hasilnya sama
                 dengan menjalankan sekali (aman untuk at-least-once).
    simulated  : True kalau prosedur ikut terkena simulasi kehilangan pesan.
    """
    def wrap(fn):
        PROCEDURES[name] = {"fn": fn, "idempotent": idempotent, "simulated": simulated}
        return fn
    return wrap


def need(params, *keys):
    missing = [k for k in keys if params.get(k) in (None, "")]
    if missing:
        raise RpcError("parameter wajib diisi: " + ", ".join(missing))


def nominal(p, key="jumlah"):
    need(p, key)
    try:
        n = int(p[key])
    except (TypeError, ValueError):
        raise RpcError("jumlah harus berupa angka")
    if n <= 0:
        raise RpcError("jumlah harus lebih dari 0")
    if n > 1_000_000_000:
        raise RpcError("jumlah maksimal Rp1.000.000.000 per transaksi")
    return n


def keterangan(p, default):
    ket = str(p.get("keterangan") or default).strip()
    if len(ket) > 120:
        raise RpcError("keterangan maksimal 120 karakter")
    return ket


# ---- Pemantauan pusat (diisi setiap kali nasabah memanggil prosedur) -------
monitor_lock = threading.Lock()
aktivitas = {}                          # user_id -> {nama, no_rekening, waktu, prosedur}
riwayat_panggilan = deque(maxlen=100_000)  # waktu (epoch) setiap prosedur yang dieksekusi
hitung_prosedur = {}                    # nama prosedur -> jumlah eksekusi


def catat_aktivitas(row, ctx):
    with monitor_lock:
        aktivitas[row["id"]] = {"nama": row["nama"], "no_rekening": row["no_rekening"],
                                "waktu": time.time(), "prosedur": ctx.get("procedure", "")}


def login_dari_key(conn, p, ctx, role="nasabah"):
    """Setiap prosedur rekening.* membawa api_key; server pusat memeriksanya sendiri."""
    need(p, "api_key")
    row = conn.execute("SELECT * FROM users WHERE api_key = ?", (str(p["api_key"]),)).fetchone()
    if row is None:
        raise RpcError("API key tidak valid")
    if role and row["role"] != role:
        raise RpcError("akses ditolak: prosedur ini hanya untuk " + role)
    catat_aktivitas(row, ctx)
    return row


def tulis_mutasi(conn, user_id, jenis, jumlah, saldo_akhir, ket, lawan, ctx):
    cur = conn.execute(
        "INSERT INTO mutasi (user_id, jenis, jumlah, saldo_akhir, keterangan, lawan, request_id, created_at)"
        " VALUES (?,?,?,?,?,?,?,?)",
        (user_id, jenis, jumlah, saldo_akhir, ket, lawan, ctx["request_id"], now()),
    )
    return cur.lastrowid


# ---- Autentikasi ----------------------------------------------------------
@remote("auth.register", idempotent=False, simulated=False)
def auth_register(p, ctx):
    need(p, "username", "password", "nama")
    username = str(p["username"]).strip().lower()
    if not (3 <= len(username) <= 30) or not username.replace("_", "").isalnum():
        raise RpcError("username 3–30 karakter, hanya huruf/angka/underscore")
    if len(str(p["password"])) < 6:
        raise RpcError("password minimal 6 karakter")
    salt = secrets.token_hex(16)
    pw_hash = hash_password(str(p["password"]), salt)   # dihitung di luar kunci (lambat, ±0,1 detik)
    with db() as conn:
        try:
            cur = conn.execute(
                "INSERT INTO users (username, nama, password_hash, salt, api_key, role, created_at)"
                " VALUES (?,?,?,?,?,'nasabah',?)",
                (username, str(p["nama"]).strip()[:80], pw_hash, salt, secrets.token_hex(20), now()),
            )
        except sqlite3.IntegrityError:
            raise RpcError("username sudah dipakai")
        # nomor rekening dibuat dari id: 8800 + 6 digit
        conn.execute("UPDATE users SET no_rekening = ? WHERE id = ?", (f"8800{cur.lastrowid:06d}", cur.lastrowid))
        row = conn.execute("SELECT * FROM users WHERE id = ?", (cur.lastrowid,)).fetchone()
    return public_user(row)


@remote("auth.login", idempotent=True, simulated=False)
def auth_login(p, ctx):
    need(p, "username", "password")
    with db() as conn:
        row = conn.execute("SELECT * FROM users WHERE username = ?", (str(p["username"]).strip().lower(),)).fetchone()
    if row is None or not hmac.compare_digest(row["password_hash"], hash_password(str(p["password"]), row["salt"])):
        raise RpcError("username atau password salah")
    return public_user(row)


@remote("auth.verify_key", idempotent=True, simulated=False)
def auth_verify_key(p, ctx):
    need(p, "api_key")
    with db() as conn:
        row = conn.execute("SELECT * FROM users WHERE api_key = ?", (str(p["api_key"]),)).fetchone()
    if row is None:
        raise RpcError("API key tidak valid")
    return public_user(row)


# ---- Layanan rekening nasabah ---------------------------------------------
def info_rekening(row):
    return {"no_rekening": row["no_rekening"], "nama": row["nama"], "saldo": row["saldo"]}


@remote("rekening.info", idempotent=True)
def rekening_info(p, ctx):
    with db() as conn:
        row = login_dari_key(conn, p, ctx)
    return info_rekening(row)


@remote("rekening.mutasi", idempotent=True)
def rekening_mutasi(p, ctx):
    limit = max(1, min(200, int(p.get("limit") or 50)))
    with db() as conn:
        row = login_dari_key(conn, p, ctx)
        rows = conn.execute(
            "SELECT m.*, u.nama AS nama_lawan FROM mutasi m LEFT JOIN users u ON u.no_rekening = m.lawan"
            " WHERE m.user_id = ? ORDER BY m.id DESC LIMIT ?", (row["id"], limit)).fetchall()
    return {"rekening": info_rekening(row), "mutasi": [dict(r) for r in rows]}


@remote("rekening.cek", idempotent=True)
def rekening_cek(p, ctx):
    """Cek nama pemilik rekening tujuan sebelum transfer."""
    need(p, "tujuan")
    with db() as conn:
        login_dari_key(conn, p, ctx)
        r = conn.execute("SELECT nama, no_rekening FROM users WHERE no_rekening = ? AND role = 'nasabah'",
                         (str(p["tujuan"]).strip(),)).fetchone()
    if r is None:
        raise RpcError(f"rekening {p['tujuan']} tidak ditemukan")
    return {"no_rekening": r["no_rekening"], "nama": r["nama"]}


@remote("rekening.setor", idempotent=False)    # TIDAK idempotent: dua kali eksekusi = saldo naik dua kali
def rekening_setor(p, ctx):
    jumlah = nominal(p)
    ket = keterangan(p, "Setor tunai")
    with db() as conn:
        row = login_dari_key(conn, p, ctx)
        saldo = row["saldo"] + jumlah
        conn.execute("UPDATE users SET saldo = ? WHERE id = ?", (saldo, row["id"]))
        mid = tulis_mutasi(conn, row["id"], "setor", jumlah, saldo, ket, None, ctx)
    return {"mutasi_id": mid, "jenis": "setor", "jumlah": jumlah, "saldo": saldo}


@remote("rekening.tarik", idempotent=False)    # TIDAK idempotent: dua kali eksekusi = saldo turun dua kali
def rekening_tarik(p, ctx):
    jumlah = nominal(p)
    ket = keterangan(p, "Tarik tunai")
    with db() as conn:
        row = login_dari_key(conn, p, ctx)
        if row["saldo"] < jumlah:
            raise RpcError(f"saldo tidak cukup (saldo Rp{row['saldo']:,})".replace(",", "."))
        saldo = row["saldo"] - jumlah
        conn.execute("UPDATE users SET saldo = ? WHERE id = ?", (saldo, row["id"]))
        mid = tulis_mutasi(conn, row["id"], "tarik", jumlah, saldo, ket, None, ctx)
    return {"mutasi_id": mid, "jenis": "tarik", "jumlah": jumlah, "saldo": saldo}


@remote("rekening.transfer", idempotent=False)  # TIDAK idempotent: transfer ganda kalau dieksekusi ulang
def rekening_transfer(p, ctx):
    need(p, "tujuan")
    jumlah = nominal(p)
    ket = keterangan(p, "Transfer")
    tujuan = str(p["tujuan"]).strip()
    with db() as conn:                       # debit + kredit dalam satu transaksi (atomik)
        row = login_dari_key(conn, p, ctx)
        dst = conn.execute("SELECT * FROM users WHERE no_rekening = ? AND role = 'nasabah'", (tujuan,)).fetchone()
        if dst is None:
            raise RpcError(f"rekening tujuan {tujuan} tidak ditemukan")
        if dst["id"] == row["id"]:
            raise RpcError("tidak bisa transfer ke rekening sendiri")
        if row["saldo"] < jumlah:
            raise RpcError(f"saldo tidak cukup (saldo Rp{row['saldo']:,})".replace(",", "."))
        saldo_asal = row["saldo"] - jumlah
        saldo_tujuan = dst["saldo"] + jumlah
        conn.execute("UPDATE users SET saldo = ? WHERE id = ?", (saldo_asal, row["id"]))
        conn.execute("UPDATE users SET saldo = ? WHERE id = ?", (saldo_tujuan, dst["id"]))
        mid = tulis_mutasi(conn, row["id"], "transfer_keluar", jumlah, saldo_asal, ket, dst["no_rekening"], ctx)
        tulis_mutasi(conn, dst["id"], "transfer_masuk", jumlah, saldo_tujuan, ket, row["no_rekening"], ctx)
    return {"mutasi_id": mid, "jenis": "transfer", "jumlah": jumlah, "saldo": saldo_asal,
            "tujuan": {"no_rekening": dst["no_rekening"], "nama": dst["nama"]}}


# ---- Server pusat: pemantauan seluruh nasabah (khusus admin) ---------------
@remote("pusat.monitor", idempotent=True, simulated=False)
def pusat_monitor(p, ctx):
    t = time.time()
    with db() as conn:
        login_dari_key(conn, p, ctx, role="admin")
        r = conn.execute(
            "SELECT COUNT(*) AS n, COALESCE(SUM(saldo),0) AS total, COALESCE(SUM(saldo < 0),0) AS minus"
            " FROM users WHERE role='nasabah'").fetchone()
        m = conn.execute(
            """SELECT COUNT(*) AS n,
                 COALESCE(SUM(CASE WHEN jenis='setor' THEN jumlah END),0) AS setor,
                 COALESCE(SUM(CASE WHEN jenis='tarik' THEN jumlah END),0) AS tarik,
                 COALESCE(SUM(CASE WHEN jenis='transfer_keluar' THEN jumlah END),0) AS transfer,
                 COALESCE(SUM(jenis='transfer_keluar'),0) AS n_transfer
               FROM mutasi""").fetchone()
        feed = conn.execute(
            "SELECT m.id, m.created_at, m.jenis, m.jumlah, m.saldo_akhir, m.lawan, m.request_id,"
            " u.nama, u.no_rekening FROM mutasi m JOIN users u ON u.id = m.user_id"
            " WHERE m.jenis != 'transfer_masuk' ORDER BY m.id DESC LIMIT 15").fetchall()
        top = conn.execute(
            "SELECT nama, no_rekening, saldo FROM users WHERE role='nasabah' ORDER BY saldo DESC LIMIT 8").fetchall()
        ganda = conn.execute(
            "SELECT COUNT(*) FROM (SELECT request_id FROM mutasi WHERE request_id != '' AND jenis != 'transfer_masuk'"
            " GROUP BY request_id HAVING COUNT(*) > 1)").fetchone()[0]

    with monitor_lock:
        aktif = sorted(
            ({"nama": a["nama"], "no_rekening": a["no_rekening"], "detik_lalu": round(t - a["waktu"], 1),
              "prosedur": a["prosedur"]} for a in aktivitas.values() if t - a["waktu"] <= 30 and a["no_rekening"]),
            key=lambda a: a["detik_lalu"])
        per_detik = [0] * 60                  # jumlah RPC per detik, 60 detik terakhir
        for ts in reversed(riwayat_panggilan):
            umur = int(t - ts)
            if umur >= 60:
                break
            per_detik[59 - umur] += 1
        per_prosedur = dict(sorted(hitung_prosedur.items()))
    with state_lock:
        srv = dict(stats, reply_cache=len(reply_cache))

    return {
        "waktu": datetime.now().strftime("%H:%M:%S"),
        "ringkasan": {
            "jumlah_nasabah": r["n"], "nasabah_aktif": len(aktif), "total_saldo": r["total"],
            "total_setor": m["setor"], "total_tarik": m["tarik"], "total_transfer": m["transfer"],
            "jumlah_transaksi": m["n"] - m["n_transfer"],
            "rpc_per_detik": round(sum(per_detik[-10:]) / 10, 1),
        },
        # uang di bank harus = semua setoran - semua penarikan (transfer hanya memindahkan)
        "konsistensi": {"ok": r["total"] == m["setor"] - m["tarik"] and r["minus"] == 0,
                        "total_saldo": r["total"], "setor_dikurangi_tarik": m["setor"] - m["tarik"],
                        "saldo_minus": r["minus"], "request_tereksekusi_ganda": ganda},
        "nasabah_aktif": aktif[:50],
        "rpc_per_detik_60s": per_detik,
        "per_prosedur": per_prosedur,
        "transaksi_terbaru": [dict(x) for x in feed],
        "saldo_terbesar": [dict(x) for x in top],
        "server": srv,
    }


def admin_saja(p, ctx):
    with db() as conn:
        login_dari_key(conn, p, ctx, role="admin")


# ---- Simulasi kegagalan & statistik --------------------------------------
SIM_MODES = {
    "normal": "Jaringan normal, tidak ada pesan hilang",
    "lose_request_once": "Pesan REQUEST pertama dari setiap panggilan hilang (prosedur belum dijalankan)",
    "lose_reply_once": "Pesan REPLY pertama dari setiap panggilan hilang (prosedur SUDAH dijalankan)",
    "random_loss": "Acak: 30% request hilang, 30% reply hilang",
}
sim = {"mode": "normal"}
INTERNAL = ("sim.", "server.", "pusat.")  # prosedur panel, tidak dihitung di statistik

state_lock = threading.Lock()
arrivals = {}                       # request_id -> jumlah kedatangan
reply_cache = OrderedDict()         # request_id -> reply (untuk duplicate filtering)
server_log = deque(maxlen=30)
stats = {"diterima": 0, "dieksekusi": 0, "duplikat_difilter": 0, "request_hilang": 0, "reply_hilang": 0}


def log_event(request_id, procedure, semantics, attempt, aksi, detail=""):
    if procedure.startswith(INTERNAL):
        return  # panggilan internal panel simulasi tidak dicatat agar log mudah dibaca
    server_log.appendleft({
        "waktu": datetime.now().strftime("%H:%M:%S.%f")[:-3],
        "request_id": request_id, "procedure": procedure, "semantics": semantics,
        "kedatangan_ke": attempt, "aksi": aksi, "detail": detail,
    })


@remote("sim.get", idempotent=True, simulated=False)
def sim_get(p, ctx):
    return {"mode": sim["mode"], "modes": SIM_MODES}


@remote("sim.set", idempotent=True, simulated=False)
def sim_set(p, ctx):
    with db() as conn:              # cukup login (nasabah atau admin) agar demo mudah
        login_dari_key(conn, p, ctx, role=None)
    if p.get("mode") not in SIM_MODES:
        raise RpcError("mode simulasi tidak dikenal")
    sim["mode"] = p["mode"]
    return {"mode": sim["mode"]}


@remote("server.stats", idempotent=True, simulated=False)
def server_stats(p, ctx):
    with state_lock:
        return {
            "stats": dict(stats),
            "reply_cache": len(reply_cache),
            "log": list(server_log),
            "procedures": {k: {"idempotent": v["idempotent"]} for k, v in PROCEDURES.items()},
        }


@remote("server.reset_stats", idempotent=True, simulated=False)
def server_reset(p, ctx):
    admin_saja(p, ctx)
    with state_lock:
        for k in stats:
            stats[k] = 0
        server_log.clear()
        arrivals.clear()
        reply_cache.clear()
    return {"ok": True}


# ---------------------------------------------------------------------------
# Stub server: terima, unmarshal, (filter), eksekusi, marshal, kirim
# ---------------------------------------------------------------------------
def dispatch(msg):
    procedure = msg.get("procedure")
    params = msg.get("params") or {}
    request_id = str(msg.get("request_id") or "")
    if procedure not in PROCEDURES:
        return {"status": "error", "error": f"prosedur '{procedure}' tidak dikenal"}
    if not isinstance(params, dict):
        return {"status": "error", "error": "params harus objek"}
    try:
        result = PROCEDURES[procedure]["fn"](params, {"request_id": request_id, "procedure": procedure})
        return {"status": "ok", "result": result}
    except RpcError as e:
        return {"status": "error", "error": str(e)}
    except Exception as e:  # error tak terduga tetap dibalas, server tidak boleh mati
        return {"status": "error", "error": f"kesalahan server: {e.__class__.__name__}"}


class RpcHandler(socketserver.BaseRequestHandler):
    def handle(self):
        sock = self.request
        sock.settimeout(15)
        try:
            msg = unmarshal(sock)
        except Exception as e:
            try:
                sock.sendall(marshal({"status": "error", "error": f"pesan rusak: {e}"}))
            except OSError:
                pass
            return

        request_id = str(msg.get("request_id") or "")
        procedure = str(msg.get("procedure") or "")
        semantics = msg.get("semantics") if msg.get("semantics") in SEMANTICS else "at-most-once"
        info = PROCEDURES.get(procedure, {})
        simulated = info.get("simulated", False)

        with state_lock:
            if not procedure.startswith(INTERNAL):
                stats["diterima"] += 1
            arrivals[request_id] = arrivals.get(request_id, 0) + 1
            attempt = arrivals[request_id]
            mode = sim["mode"] if simulated else "normal"

            # (a) Simulasi: request hilang di jalan -> server "tidak pernah menerimanya"
            lose_request = (mode == "lose_request_once" and attempt == 1) or \
                           (mode == "random_loss" and random.random() < 0.3)
            if lose_request:
                stats["request_hilang"] += 1
                log_event(request_id, procedure, semantics, attempt, "REQUEST HILANG",
                          "prosedur tidak dijalankan, client akan timeout")

            # (b) Duplicate filtering — hanya untuk at-most-once
            cached = None
            if not lose_request and semantics == "at-most-once" and request_id in reply_cache:
                cached = reply_cache[request_id]
                stats["duplikat_difilter"] += 1
                log_event(request_id, procedure, semantics, attempt, "DUPLIKAT DIFILTER",
                          "balasan diambil dari reply cache, prosedur TIDAK dijalankan ulang")

        if lose_request:
            self._stay_silent()
            return

        if cached is not None:
            reply = dict(cached, from_cache=True)
        else:
            reply = dispatch(msg)
            reply["from_cache"] = False
            with state_lock:
                if not procedure.startswith(INTERNAL):
                    stats["dieksekusi"] += 1
            if not procedure.startswith(INTERNAL):
                with monitor_lock:
                    riwayat_panggilan.append(time.time())
                    hitung_prosedur[procedure] = hitung_prosedur.get(procedure, 0) + 1
            with state_lock:
                log_event(request_id, procedure, semantics, attempt, "DIEKSEKUSI",
                          reply.get("error", "status ok"))
                if semantics == "at-most-once" and request_id:
                    reply_cache[request_id] = reply
                    while len(reply_cache) > REPLY_CACHE_SIZE:
                        reply_cache.popitem(last=False)

        reply["request_id"] = request_id
        reply["server_attempt"] = attempt

        # (c) Simulasi: reply hilang di jalan -> prosedur sudah jalan tapi client tidak tahu
        with state_lock:
            lose_reply = (mode == "lose_reply_once" and attempt == 1) or \
                         (mode == "random_loss" and random.random() < 0.3)
            if lose_reply:
                stats["reply_hilang"] += 1
                log_event(request_id, procedure, semantics, attempt, "REPLY HILANG",
                          "prosedur sudah dijalankan, tetapi balasan tidak sampai")
        if lose_reply:
            self._stay_silent()
            return

        try:
            sock.sendall(marshal(reply))
        except OSError:
            pass

    def _stay_silent(self):
        """Pura-pura pesan hilang: tidak membalas, tunggu client menyerah (timeout)."""
        try:
            while self.request.recv(1024):
                pass
        except OSError:
            pass


class ThreadedServer(socketserver.ThreadingMixIn, socketserver.TCPServer):
    allow_reuse_address = True
    daemon_threads = True


def main():
    global DB_PATH
    global ADMIN_PASSWORD
    ap = argparse.ArgumentParser(description="Server RPC pusat Bank Mini")
    ap.add_argument("--host", default="127.0.0.1")
    ap.add_argument("--port", type=int, default=9090)
    ap.add_argument("--db", default=DB_PATH)
    ap.add_argument("--admin-password", default=ADMIN_PASSWORD, help="password akun admin pusat (dibuat sekali)")
    args = ap.parse_args()
    DB_PATH = args.db
    ADMIN_PASSWORD = args.admin_password
    db_init()
    with ThreadedServer((args.host, args.port), RpcHandler) as srv:
        print(f"[RPC] Server berjalan di {args.host}:{args.port}  (database: {DB_PATH})")
        print(f"[RPC] Prosedur terdaftar: {', '.join(sorted(PROCEDURES))}")
        try:
            srv.serve_forever()
        except KeyboardInterrupt:
            print("\n[RPC] Server dihentikan.")


if __name__ == "__main__":
    main()
