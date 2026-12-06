<?php
/**
 * Pusat Pemantauan — satu titik pusat yang memantau semua nasabah.
 * Halaman ini memanggil RPC pusat.monitor setiap 2 detik (lewat ?json=1)
 * dan menampilkan nasabah aktif, transaksi terbaru, beban RPC, dan cek konsistensi saldo.
 */
require __DIR__ . '/config.php';
require_admin();

if (isset($_GET['json'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    session_write_close();   // jangan kunci session selama polling
    try {
        echo json_encode(['ok' => true, 'data' => rpc()->call('pusat.monitor', ['api_key' => current_user()['api_key']])]);
    } catch (Exception $ex) {
        http_response_code(502);
        echo json_encode(['ok' => false, 'error' => $ex->getMessage()]);
    }
    exit;
}

$title = 'Pusat Pemantauan';
require __DIR__ . '/partials/header.php';
?>
<style>
  .live { display:inline-block; width:9px; height:9px; border-radius:50%; background:#16a34a; margin-right:6px; animation: blink 1s infinite; }
  .live.off { background:#dc2626; animation:none; }
  @keyframes blink { 50% { opacity:.3; } }
  .bars { display:flex; align-items:flex-end; gap:2px; height:90px; padding:6px 0; border-bottom:1px solid #ddd; }
  .bars div { flex:1; background:#6366f1; min-height:1px; border-radius:2px 2px 0 0; }
  .grid-2 { display:grid; grid-template-columns: 1fr 1fr; gap:16px; }
  @media (max-width: 900px) { .grid-2 { grid-template-columns: 1fr; } }
  .okbox { padding:10px 14px; border-radius:8px; background:#dcfce7; color:#14532d; }
  .badbox { padding:10px 14px; border-radius:8px; background:#fee2e2; color:#7f1d1d; }
</style>

<section class="card">
  <div class="row between">
    <h2>Pusat Pemantauan Bank</h2>
    <span class="muted"><span id="live" class="live"></span>diperbarui <b id="waktu">—</b> (tiap 2 detik)</span>
  </div>
  <p class="muted">Semua nasabah bertransaksi lewat server pusat. Halaman ini memanggil RPC <code>pusat.monitor</code> (khusus admin) untuk melihat keadaan seluruh bank secara langsung.</p>
  <div id="err" class="alert error" style="display:none"></div>
</section>

<section class="stats">
  <div class="stat"><span>Total uang nasabah</span><b id="s_total">—</b></div>
  <div class="stat"><span>Jumlah nasabah</span><b id="s_nasabah">—</b></div>
  <div class="stat in"><span>Nasabah aktif (30 detik)</span><b id="s_aktif">—</b></div>
  <div class="stat"><span>RPC / detik</span><b id="s_tps">—</b></div>
</section>
<section class="stats">
  <div class="stat in"><span>Total setor</span><b id="s_setor">—</b></div>
  <div class="stat out"><span>Total tarik</span><b id="s_tarik">—</b></div>
  <div class="stat"><span>Total transfer</span><b id="s_transfer">—</b></div>
  <div class="stat"><span>Jumlah transaksi</span><b id="s_trx">—</b></div>
</section>

<section class="card">
  <h3>Cek konsistensi saldo</h3>
  <div id="konsistensi">—</div>
  <h3>Beban RPC per detik (60 detik terakhir)</h3>
  <div class="bars" id="bars"></div>
</section>

<div class="grid-2">
  <section class="card">
    <h3>Nasabah aktif</h3>
    <div class="table-wrap"><table class="compact">
      <thead><tr><th>Nasabah</th><th>No. rekening</th><th>Prosedur terakhir</th><th class="num">Detik lalu</th></tr></thead>
      <tbody id="aktif"></tbody>
    </table></div>
  </section>
  <section class="card">
    <h3>Transaksi terbaru (semua nasabah)</h3>
    <div class="table-wrap"><table class="compact">
      <thead><tr><th>Waktu</th><th>Nasabah</th><th>Jenis</th><th class="num">Jumlah</th></tr></thead>
      <tbody id="feed"></tbody>
    </table></div>
  </section>
</div>

<div class="grid-2">
  <section class="card">
    <h3>Saldo terbesar</h3>
    <div class="table-wrap"><table class="compact">
      <thead><tr><th>Nasabah</th><th>No. rekening</th><th class="num">Saldo</th></tr></thead>
      <tbody id="top"></tbody>
    </table></div>
  </section>
  <section class="card">
    <h3>Server RPC</h3>
    <div class="minis" id="srv"></div>
    <h3>Eksekusi per prosedur</h3>
    <div class="minis" id="proc"></div>
  </section>
</div>

<script>
const rp = n => 'Rp' + Number(n).toLocaleString('id-ID');
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const $ = id => document.getElementById(id);
const label = {setor:'Setor', tarik:'Tarik', transfer_keluar:'Transfer'};

async function refresh() {
  try {
    const r = await fetch('pusat.php?json=1', {cache: 'no-store'});
    const j = await r.json();
    if (!j.ok) throw new Error(j.error);
    const d = j.data, s = d.ringkasan, k = d.konsistensi;
    $('err').style.display = 'none'; $('live').className = 'live';
    $('waktu').textContent = d.waktu;
    $('s_total').textContent = rp(s.total_saldo);
    $('s_nasabah').textContent = s.jumlah_nasabah;
    $('s_aktif').textContent = s.nasabah_aktif;
    $('s_tps').textContent = s.rpc_per_detik;
    $('s_setor').textContent = rp(s.total_setor);
    $('s_tarik').textContent = rp(s.total_tarik);
    $('s_transfer').textContent = rp(s.total_transfer);
    $('s_trx').textContent = s.jumlah_transaksi;

    $('konsistensi').innerHTML = (k.ok && !k.request_tereksekusi_ganda)
      ? `<div class="okbox">✔ Konsisten: total saldo ${rp(k.total_saldo)} = total setor − total tarik ${rp(k.setor_dikurangi_tarik)}, tidak ada saldo minus, tidak ada transaksi ganda.</div>`
      : `<div class="badbox">✘ Perhatian: total saldo ${rp(k.total_saldo)}, setor − tarik ${rp(k.setor_dikurangi_tarik)}, saldo minus: ${k.saldo_minus}, request tereksekusi ganda: <b>${k.request_tereksekusi_ganda}</b> (lihat semantik at-least-once di Simulasi RPC).</div>`;

    const max = Math.max(1, ...d.rpc_per_detik_60s);
    $('bars').innerHTML = d.rpc_per_detik_60s.map(v => `<div title="${v} RPC" style="height:${v / max * 100}%"></div>`).join('');

    $('aktif').innerHTML = d.nasabah_aktif.length ? d.nasabah_aktif.map(a =>
      `<tr><td>${esc(a.nama)}</td><td>${esc(a.no_rekening)}</td><td><code>${esc(a.prosedur)}</code></td><td class="num">${a.detik_lalu}</td></tr>`).join('')
      : '<tr><td colspan="4" class="muted">Belum ada nasabah aktif.</td></tr>';
    $('feed').innerHTML = d.transaksi_terbaru.length ? d.transaksi_terbaru.map(t =>
      `<tr><td>${esc(t.created_at.slice(11))}</td><td>${esc(t.nama)}</td><td><span class="tag ${t.jenis === 'setor' ? 'masuk' : 'keluar'}">${label[t.jenis] || esc(t.jenis)}</span>${t.lawan ? ' → ' + esc(t.lawan) : ''}</td><td class="num">${rp(t.jumlah)}</td></tr>`).join('')
      : '<tr><td colspan="4" class="muted">Belum ada transaksi.</td></tr>';
    $('top').innerHTML = d.saldo_terbesar.map(t =>
      `<tr><td>${esc(t.nama)}</td><td>${esc(t.no_rekening)}</td><td class="num">${rp(t.saldo)}</td></tr>`).join('');
    $('srv').innerHTML = Object.entries(d.server).map(([k, v]) => `<div><span>${esc(k.replace(/_/g, ' '))}</span><b>${v}</b></div>`).join('');
    $('proc').innerHTML = Object.entries(d.per_prosedur).map(([k, v]) => `<div><span>${esc(k)}</span><b>${v}</b></div>`).join('') || '<p class="muted">—</p>';
  } catch (e) {
    $('live').className = 'live off';
    $('err').style.display = ''; $('err').textContent = 'Gagal menghubungi server pusat: ' + e.message;
  }
}
refresh();
setInterval(refresh, 2000);
</script>
<?php require __DIR__ . '/partials/footer.php'; ?>
