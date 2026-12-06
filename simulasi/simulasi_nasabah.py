"""
Simulasi banyak nasabah ke REST API Bank Mini RPC — TANPA framework.
Hanya library bawaan Python: threading, urllib, json, time, random, csv, argparse, statistics.

Setiap nasabah virtual (1 thread) meniru pengguna sungguhan:
  1. buka rekening            POST /api.php/register
  2. login -> dapat api_key   POST /api.php/login
  3. setoran awal             POST /api.php/setor
  4. selama durasi uji, berulang: cek saldo, lihat mutasi, setor, tarik,
     transfer ke nasabah lain (header X-API-Key), jeda 1-3 detik.
Di akhir, simulator login sebagai admin pusat dan memeriksa konsistensi:
total saldo semua nasabah harus = total setor - total tarik, dan tidak ada saldo minus.

Contoh:
  python simulasi_nasabah.py --host http://localhost:8000 --users 50 --durasi 60
  python simulasi_nasabah.py --users 100 --durasi 120 --semantik at-least-once --csv hasil.csv
"""
import argparse
import csv
import json
import random
import statistics
import threading
import time
import urllib.error
import urllib.request
import uuid

# ---------------- pencatat statistik (dipakai bersama oleh semua thread) ----------------
lock = threading.Lock()
catatan = []          # (waktu_mulai, nama_endpoint, status, durasi_ms, ok, pesan)
rekening_aktif = []   # nomor rekening semua nasabah virtual (tujuan transfer)


def catat(nama, status, durasi_ms, ok, pesan=""):
    with lock:
        catatan.append((time.time(), nama, status, durasi_ms, ok, pesan))


def panggil(base, method, path, nama, body=None, headers=None, sukses=(200, 201), dicatat=True):
    """Kirim 1 request HTTP, ukur waktunya, catat hasilnya. Mengembalikan (status, json)."""
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(base + path, data=data, method=method)
    req.add_header("Content-Type", "application/json")
    for k, v in (headers or {}).items():
        req.add_header(k, v)
    mulai = time.perf_counter()
    status, isi, pesan = 0, None, ""
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            status = r.status
            isi = r.read()
    except urllib.error.HTTPError as e:      # 4xx / 5xx tetap dapat body
        status = e.code
        isi = e.read()
    except Exception as e:                   # koneksi ditolak, timeout, dll.
        pesan = type(e).__name__ + ": " + str(e)
    durasi = (time.perf_counter() - mulai) * 1000
    try:
        hasil = json.loads(isi) if isi else None
    except ValueError:
        hasil = None
    ok = status in sukses
    if not ok and not pesan:
        pesan = (hasil or {}).get("error", "") if isinstance(hasil, dict) else str(isi)[:100]
    if dicatat:
        catat(nama, status, durasi, ok, pesan)
    return status, hasil


# ---------------- perilaku satu nasabah virtual ----------------
def nasabah_virtual(base, semantik, batas_waktu, jeda):
    api = "/api.php"
    username = "n" + uuid.uuid4().hex[:10]
    password = "rahasia123"

    st, r = panggil(base, "POST", f"{api}/register", "POST /register",
                    {"nama": f"Nasabah {username[1:6].upper()}", "username": username, "password": password})
    if st != 201:
        return
    st, r = panggil(base, "POST", f"{api}/login", "POST /login", {"username": username, "password": password})
    if st != 200 or not r or "api_key" not in r:
        return
    h = {"X-API-Key": r["api_key"], "X-RPC-Semantics": semantik}
    saya = r["user"]["no_rekening"]
    panggil(base, "POST", f"{api}/setor", "POST /setor", {"jumlah": random.choice([100_000, 200_000, 500_000]),
                                                          "keterangan": "Setoran awal"}, h)
    with lock:
        rekening_aktif.append(saya)

    # bobot aksi: makin besar makin sering dipilih
    aksi = ["saldo"] * 4 + ["mutasi"] * 2 + ["setor"] * 2 + ["tarik"] * 2 + ["transfer"] * 3
    while time.time() < batas_waktu:
        a = random.choice(aksi)
        if a == "saldo":
            panggil(base, "GET", f"{api}/rekening", "GET /rekening", headers=h)
        elif a == "mutasi":
            panggil(base, "GET", f"{api}/mutasi?limit=20", "GET /mutasi", headers=h)
        elif a == "setor":
            panggil(base, "POST", f"{api}/setor", "POST /setor",
                    {"jumlah": random.choice([10_000, 25_000, 50_000])}, h)
        elif a == "tarik":
            # "saldo tidak cukup" (422) adalah penolakan bisnis yang wajar, bukan kegagalan sistem
            panggil(base, "POST", f"{api}/tarik", "POST /tarik",
                    {"jumlah": random.choice([10_000, 20_000, 50_000])}, h, sukses=(201, 422))
        elif a == "transfer":
            with lock:
                lain = [x for x in rekening_aktif if x != saya]
            if lain:
                panggil(base, "POST", f"{api}/transfer", "POST /transfer",
                        {"tujuan": random.choice(lain), "jumlah": random.choice([5_000, 15_000, 30_000])},
                        h, sukses=(201, 422))
        time.sleep(random.uniform(*jeda))


# ---------------- laporan ----------------
def persentil(data, p):
    if not data:
        return 0
    data = sorted(data)
    k = max(0, min(len(data) - 1, round(p / 100 * len(data) + 0.5) - 1))
    return data[k]


def laporan(durasi_uji, file_csv=None):
    per_ep = {}
    for _, nama, _, d, ok, _ in catatan:
        e = per_ep.setdefault(nama, {"waktu": [], "gagal": 0})
        e["waktu"].append(d)
        e["gagal"] += 0 if ok else 1

    baris = []
    semua = [c[3] for c in catatan]
    for nama in sorted(per_ep) + ["TOTAL"]:
        if nama == "TOTAL":
            w, gagal = semua, sum(e["gagal"] for e in per_ep.values())
        else:
            w, gagal = per_ep[nama]["waktu"], per_ep[nama]["gagal"]
        if not w:
            continue
        baris.append([nama, len(w), gagal, f"{gagal / len(w) * 100:.1f}%",
                      f"{statistics.mean(w):.0f}", f"{min(w):.0f}", f"{max(w):.0f}",
                      f"{persentil(w, 50):.0f}", f"{persentil(w, 95):.0f}", f"{persentil(w, 99):.0f}",
                      f"{len(w) / durasi_uji:.2f}"])

    kepala = ["Endpoint", "Request", "Gagal", "%Gagal", "Avg ms", "Min", "Max", "p50", "p95", "p99", "req/s"]
    lebar = [max(len(str(r[i])) for r in baris + [kepala]) for i in range(len(kepala))]
    fmt = lambda r: "  ".join(str(v).ljust(lebar[i]) if i == 0 else str(v).rjust(lebar[i]) for i, v in enumerate(r))
    print("\n" + fmt(kepala))
    print("-" * (sum(lebar) + 2 * len(lebar)))
    for r in baris:
        print(fmt(r))

    ditolak = sum(1 for c in catatan if c[2] == 422)
    if ditolak:
        print(f"\nCatatan: {ditolak} tarik/transfer ditolak karena saldo tidak cukup (422, dihitung berhasil).")

    contoh_error = {}
    for _, nama, st, _, ok, pesan in catatan:
        if not ok:
            contoh_error[(nama, st, pesan)] = contoh_error.get((nama, st, pesan), 0) + 1
    if contoh_error:
        print("\nKegagalan:")
        for (nama, st, pesan), n in sorted(contoh_error.items(), key=lambda x: -x[1])[:10]:
            print(f"  {n:>5}x  {nama}  [{st}]  {pesan}")

    if file_csv:
        with open(file_csv, "w", newline="", encoding="utf-8") as f:
            w = csv.writer(f)
            w.writerow(kepala)
            w.writerows(baris)
        detail = file_csv.rsplit(".", 1)[0] + "_detail.csv"
        with open(detail, "w", newline="", encoding="utf-8") as f:
            w = csv.writer(f)
            w.writerow(["waktu_unix", "endpoint", "status", "durasi_ms", "ok", "pesan"])
            w.writerows([[f"{t:.3f}", n, s, f"{d:.1f}", int(o), p] for t, n, s, d, o, p in catatan])
        print(f"\nRingkasan disimpan ke {file_csv}, detail per request ke {detail}")


def cek_pusat(base, admin_user, admin_pass):
    """Login sebagai admin pusat lalu baca hasil cek konsistensi dari pusat.monitor."""
    st, r = panggil(base, "POST", "/api.php/login", "", {"username": admin_user, "password": admin_pass}, dicatat=False)
    if st != 200:
        print("\n[Pusat] Tidak bisa login admin, cek konsistensi dilewati.")
        return
    st, m = panggil(base, "GET", "/api.php/pusat/monitor", "", headers={"X-API-Key": r["api_key"]}, dicatat=False)
    if st != 200:
        print(f"\n[Pusat] Gagal membaca monitor: {m}")
        return
    k, s = m["konsistensi"], m["ringkasan"]
    rp = lambda n: "Rp" + f"{n:,}".replace(",", ".")
    print("\n=== Cek dari server pusat ===")
    print(f"Jumlah nasabah      : {s['jumlah_nasabah']}")
    print(f"Total saldo nasabah : {rp(k['total_saldo'])}")
    print(f"Total setor - tarik : {rp(k['setor_dikurangi_tarik'])}")
    print(f"Saldo minus         : {k['saldo_minus']} rekening")
    print(f"Transaksi ganda     : {k['request_tereksekusi_ganda']}")
    print("HASIL               : " + ("KONSISTEN ✔" if k["ok"] and not k["request_tereksekusi_ganda"] else "TIDAK KONSISTEN ✘"))


def main():
    ap = argparse.ArgumentParser(description="Simulasi banyak nasabah ke REST API Bank Mini RPC")
    ap.add_argument("--host", default="http://localhost:8000", help="alamat web PHP")
    ap.add_argument("--users", type=int, default=20, help="jumlah nasabah virtual")
    ap.add_argument("--ramp", type=float, default=5, help="nasabah baru per detik")
    ap.add_argument("--durasi", type=float, default=60, help="lama uji (detik)")
    ap.add_argument("--semantik", default="at-most-once", choices=["maybe", "at-least-once", "at-most-once"])
    ap.add_argument("--jeda-min", type=float, default=1.0)
    ap.add_argument("--jeda-max", type=float, default=3.0)
    ap.add_argument("--csv", help="simpan hasil ke file CSV")
    ap.add_argument("--admin-user", default="admin")
    ap.add_argument("--admin-pass", default="admin123")
    a = ap.parse_args()

    base = a.host.rstrip("/")
    print(f"Simulasi {a.users} nasabah ke {base} selama {a.durasi:.0f} detik, semantik {a.semantik} ...")
    print("Buka halaman Pusat Pemantauan (login admin) untuk melihat aktivitasnya secara langsung.")
    mulai = time.time()
    batas = mulai + a.durasi
    threads = []
    for i in range(a.users):
        t = threading.Thread(target=nasabah_virtual, args=(base, a.semantik, batas, (a.jeda_min, a.jeda_max)),
                             daemon=True)
        t.start()
        threads.append(t)
        if a.ramp > 0 and i < a.users - 1:
            time.sleep(1 / a.ramp)

    while any(t.is_alive() for t in threads):
        time.sleep(5)
        with lock:
            n, g = len(catatan), sum(1 for c in catatan if not c[4])
        sisa = max(0, batas - time.time())
        print(f"  {time.time() - mulai:5.0f}s  request={n}  gagal={g}  sisa={sisa:.0f}s")
        if time.time() > batas + 35:   # request terakhir sudah lewat timeout
            break
    laporan(time.time() - mulai, a.csv)
    cek_pusat(base, a.admin_user, a.admin_pass)


if __name__ == "__main__":
    main()
