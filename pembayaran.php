<?php
session_start();
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once 'koneksi.php';
$koneksi->set_charset('utf8mb4');

function aman($v)
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function rp($v)
{
    return 'Rp ' . number_format((float)$v, 0, ',', '.');
}

function satu($db, $sql, $id)
{
    $s = $db->prepare($sql);
    $s->bind_param('s', $id);
    $s->execute();
    $r = $s->get_result()->fetch_assoc();
    $s->close();
    return $r;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$edit = false;
$input = [
    'id_pembayaran' => '',
    'id_penitipan' => '',
    'tgl_bayar' => date('Y-m-d\TH:i'),
    'metode' => 'Qris',
    'status_bayar' => 'Menunggu',
];

$daftar_metode = ['Qris', 'Cash', 'Debit', 'Ewallet'];
$daftar_status = ['Menunggu', 'Berhasil', 'Gagal'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('Permintaan tidak valid.');
    }

    $aksi = $_POST['aksi'] ?? '';
    $id = trim((string)($_POST['id_pembayaran'] ?? ''));
    $tx = false;

    try {
        if (!in_array($aksi, ['create', 'update', 'delete'], true) || $id === '' || strlen($id) > 4) {
            throw new RuntimeException('ID atau aksi tidak valid.');
        }

        $edit = $aksi === 'update';

        if ($aksi !== 'delete') {
            foreach ($input as $key => $v) {
                $input[$key] = trim((string)($_POST[$key] ?? ''));
            }
            $pn = $input['id_penitipan'];
            $tglBayar = $input['tgl_bayar'];
            $metode = $input['metode'];
            $statusBayar = $input['status_bayar'];

            $dt = DateTime::createFromFormat('!Y-m-d\TH:i', $tglBayar);
            if (
                $pn === '' || strlen($pn) > 4 ||
                !$dt || $dt->format('Y-m-d\TH:i') !== $tglBayar ||
                !in_array($metode, $daftar_metode, true) ||
                !in_array($statusBayar, $daftar_status, true)
            ) {
                throw new RuntimeException('Lengkapi data pembayaran dengan benar.');
            }
            $tanggal = $dt->format('Y-m-d H:i:s');
        } else {
            $lama = satu($koneksi, 'SELECT id_penitipan FROM tbl_pembayaran_15 WHERE id_pembayaran=?', $id);
            if (!$lama) {
                throw new RuntimeException('Pembayaran tidak ditemukan.');
            }
            $pn = $lama['id_penitipan'];
        }

        $koneksi->begin_transaction();
        $tx = true;

        $induk = satu($koneksi, 'SELECT id_penitipan FROM tbl_penitipan_15 WHERE id_penitipan=? FOR UPDATE', $pn);
        if (!$induk) {
            throw new RuntimeException('Data penitipan tidak valid.');
        }

        $lama = satu($koneksi, 'SELECT * FROM tbl_pembayaran_15 WHERE id_pembayaran=? FOR UPDATE', $id);
        if ($aksi !== 'create' && (!$lama || $lama['id_penitipan'] !== $pn)) {
            throw new RuntimeException('Pembayaran tidak ditemukan atau penitipan tidak boleh diganti.');
        }

        if ($aksi === 'delete') {
            $s = $koneksi->prepare('DELETE FROM tbl_pembayaran_15 WHERE id_pembayaran=?');
            $s->bind_param('s', $id);
        } elseif ($aksi === 'create') {
            $s = $koneksi->prepare(
                'INSERT INTO tbl_pembayaran_15 (id_pembayaran, id_penitipan, tgl_bayar, metode, status_bayar)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $s->bind_param('sssss', $id, $pn, $tanggal, $metode, $statusBayar);
        } else {
            $s = $koneksi->prepare(
                'UPDATE tbl_pembayaran_15
                 SET tgl_bayar=?, metode=?, status_bayar=?
                 WHERE id_pembayaran=?'
            );
            $s->bind_param('ssss', $tanggal, $metode, $statusBayar, $id);
        }

        $s->execute();
        $s->close();
        $koneksi->commit();
        $tx = false;

        header('Location: pembayaran.php?success=' . ($aksi === 'delete' ? '3' : ($edit ? '2' : '1')));
        exit;
    } catch (Throwable $e) {
        if ($tx) {
            $koneksi->rollback();
        }
        if ($e instanceof mysqli_sql_exception) {
            error_log($e->getMessage());
            $message = $e->getCode() == 1062
                ? 'ID pembayaran sudah terdaftar!'
                : ($e->getCode() == 1452
                    ? 'Data penitipan tidak valid.'
                    : ($e->getCode() == 1451
                        ? 'Data tidak dapat dihapus karena digunakan pada tabel lain.'
                        : 'Operasi database gagal. Periksa struktur tabel.'));
        } else {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Operasi gagal.';
        }
    }
}

if (isset($_GET['edit']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $data = satu($koneksi, 'SELECT * FROM tbl_pembayaran_15 WHERE id_pembayaran=?', (string)$_GET['edit']);
    if ($data) {
        $input = $data;
        $input['tgl_bayar'] = date('Y-m-d\TH:i', strtotime($data['tgl_bayar']));
        $edit = true;
    } else {
        $message = 'Data pembayaran tidak ditemukan.';
    }
}

$asal = $edit ? satu($koneksi, 'SELECT * FROM tbl_pembayaran_15 WHERE id_pembayaran=?', $input['id_pembayaran']) : null;

$penitipan = $koneksi->query(
    'SELECT
        p.id_penitipan,
        p.tgl_masuk,
        p.tgl_keluar,
        COALESCE(p.biaya_penitipan, 0) AS biaya_penitipan,
        h.nama_hewan,
        pm.nama_pemilik,
        pt.nama_petugas,
        COALESCE(dl.biaya_layanan, 0) AS biaya_layanan,
        (COALESCE(p.biaya_penitipan, 0) + COALESCE(dl.biaya_layanan, 0)) AS total_tagihan,
        GREATEST(1, DATEDIFF(COALESCE(p.tgl_keluar, CURDATE()), p.tgl_masuk)) AS lama_penitipan
     FROM tbl_penitipan_15 p
     JOIN tbl_hewan_15 h ON h.id_hewan = p.id_hewan
     JOIN tbl_pemilik_15 pm ON pm.id_pemilik = h.id_pemilik
     JOIN tbl_petugas_15 pt ON pt.id_petugas = p.id_petugas
     LEFT JOIN (
         SELECT id_penitipan, SUM(jumlah * tarif) AS biaya_layanan
         FROM tbl_detail_layanan_15
         GROUP BY id_penitipan
     ) dl ON dl.id_penitipan = p.id_penitipan
     ORDER BY p.id_penitipan'
)->fetch_all(MYSQLI_ASSOC);

$result = $koneksi->query(
    'SELECT
        b.id_pembayaran,
        b.id_penitipan,
        b.tgl_bayar,
        b.metode,
        b.status_bayar,
        h.nama_hewan,
        pm.nama_pemilik,
        pt.nama_petugas,
        COALESCE(p.biaya_penitipan, 0) AS biaya_penitipan,
        COALESCE(dl.biaya_layanan, 0) AS biaya_layanan,
        (COALESCE(p.biaya_penitipan, 0) + COALESCE(dl.biaya_layanan, 0)) AS total_tagihan
     FROM tbl_pembayaran_15 b
     JOIN tbl_penitipan_15 p ON p.id_penitipan = b.id_penitipan
     JOIN tbl_hewan_15 h ON h.id_hewan = p.id_hewan
     JOIN tbl_pemilik_15 pm ON pm.id_pemilik = h.id_pemilik
     JOIN tbl_petugas_15 pt ON pt.id_petugas = p.id_petugas
     LEFT JOIN (
         SELECT id_penitipan, SUM(jumlah * tarif) AS biaya_layanan
         FROM tbl_detail_layanan_15
         GROUP BY id_penitipan
     ) dl ON dl.id_penitipan = p.id_penitipan
     ORDER BY b.tgl_bayar DESC, b.id_pembayaran DESC'
);

$theme = preg_replace('/[^a-zA-Z0-9_-]/', '', $theme ?? 'default');
$pesan_sukses = [
    '1' => 'Pembayaran berhasil ditambahkan!',
    '2' => 'Pembayaran berhasil diperbarui!',
    '3' => 'Pembayaran berhasil dihapus!',
];
$success = (string)($_GET['success'] ?? '');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Pembayaran - Petshop</title>
    <link rel="stylesheet" href="style1.css">
</head>
<body class="pet-layout">
    <header class="pet-header">
        <h1>PETSHOP ME.</h1>
        <nav aria-label="Navigasi utama">
            <ul>
                <li><a href="index.php">Home</a></li>
                <li><a href="pemilik.php">Data Pemilik</a></li>
                <li><a href="petugas.php">Data Petugas</a></li>
                <li><a href="hewan.php">Data Hewan</a></li>
                <li><a href="kandang_hewan.php">Data Kandang Hewan</a></li>
                <li><a href="penitipan.php">Data Penitipan</a></li>
                <li><a href="layanan.php">Data Layanan</a></li>
                <li><a href="detail_layanan.php">Data Detail Layanan</a></li>
                <li><a href="pembayaran.php" class="active" aria-current="page">Data Pembayaran</a></li>
            </ul>
        </nav>
    </header>

    <aside class="sidebar pet-sidebar" aria-label="Menu samping">
        <h2>🐾 PETSHOP</h2>
        <a href="index.php">🏠 Dashboard</a>
        <a href="pemilik.php">👤 Data Pemilik</a>
        <a href="petugas.php">🧑‍⚕️ Data Petugas</a>
        <a href="hewan.php">🐶 Data Hewan</a>
        <a href="kandang_hewan.php">🏠 Data Kandang</a>
        <a href="penitipan.php">📋 Data Penitipan</a>
        <a href="layanan.php">✂️ Data Layanan</a>
        <a href="detail_layanan.php">📑 Detail Layanan</a>
        <a href="pembayaran.php" class="active" aria-current="page">💳 Data Pembayaran</a>
    </aside>

    <div class="container pet-content">
        <h2>💳 Data Pembayaran</h2>

        <?php if ($message !== ''): ?>
            <div class="alert error"><?= aman($message); ?></div>
        <?php endif; ?>
        <?php if (isset($pesan_sukses[$success])): ?>
            <div class="alert success"><?= aman($pesan_sukses[$success]); ?></div>
        <?php endif; ?>

        <form class="pet-entry" method="POST" action="pembayaran.php">
            <h3><?= $edit ? '✏️ Edit Pembayaran' : '➕ Tambah Pembayaran'; ?></h3>
            <input type="hidden" name="csrf_token" value="<?= aman($_SESSION['csrf_token']); ?>">
            <input type="hidden" name="aksi" value="<?= $edit ? 'update' : 'create'; ?>">

            <label for="id_pembayaran">ID Pembayaran:</label>
            <input id="id_pembayaran" name="id_pembayaran" maxlength="4" placeholder="1BYR"
                   value="<?= aman($input['id_pembayaran']); ?>" <?= $edit ? 'readonly' : ''; ?> required>

            <label for="id_penitipan">Penitipan Hewan:</label>
            <select id="id_penitipan" name="id_penitipan" <?= $edit ? 'disabled' : ''; ?> required>
                <option value="">-- Pilih Penitipan --</option>
                <?php foreach ($penitipan as $p):
                    $selected = $p['id_penitipan'] === ($asal['id_penitipan'] ?? $input['id_penitipan']);
                ?>
                    <option value="<?= aman($p['id_penitipan']); ?>"
                            data-lama="<?= aman($p['lama_penitipan']); ?>"
                            data-biaya="<?= aman($p['biaya_penitipan']); ?>"
                            data-layanan="<?= aman($p['biaya_layanan']); ?>"
                            data-tagihan="<?= aman($p['total_tagihan']); ?>"
                            data-petugas="<?= aman($p['nama_petugas']); ?>"
                            <?= $selected ? 'selected' : ''; ?>>
                        <?= aman($p['id_penitipan'] . ' - ' . $p['nama_hewan'] . ' (' . $p['nama_pemilik'] . ')'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if ($edit): ?>
                <input type="hidden" name="id_penitipan" value="<?= aman($asal['id_penitipan'] ?? $input['id_penitipan']); ?>">
            <?php endif; ?>

            <label>Petugas Penitipan:</label><input id="petugas_info" readonly>
            <label>Lama Penitipan (hari):</label><input id="lama" readonly>
            <label>Biaya Penitipan:</label><input id="biaya" readonly>
            <label>Biaya Layanan:</label><input id="layanan" readonly>
            <label>Total Tagihan:</label><input id="tagihan" readonly>

            <label for="tgl_bayar">Tanggal & Waktu Bayar:</label>
            <input type="datetime-local" id="tgl_bayar" name="tgl_bayar" value="<?= aman($input['tgl_bayar']); ?>" required>

            <label for="metode">Metode Pembayaran:</label>
            <select id="metode" name="metode" required>
                <?php foreach ($daftar_metode as $m): ?>
                    <option value="<?= aman($m); ?>" <?= $input['metode'] === $m ? 'selected' : ''; ?>><?= aman($m); ?></option>
                <?php endforeach; ?>
            </select>

            <label for="status_bayar">Status Bayar:</label>
            <select id="status_bayar" name="status_bayar" required>
                <?php foreach ($daftar_status as $s): ?>
                    <option value="<?= aman($s); ?>" <?= $input['status_bayar'] === $s ? 'selected' : ''; ?>><?= aman($s); ?></option>
                <?php endforeach; ?>
            </select>

            <button type="submit"><?= $edit ? '💾 Update' : '✅ Tambah'; ?></button>
            <?php if ($edit): ?>
                <a class="btn-cancel" href="pembayaran.php">Batal</a>
            <?php endif; ?>
        </form>

        <h3>📋 Daftar Pembayaran</h3>
        <div class="pet-table-wrap">
            <table class="pet-data-table">
                <thead>
                    <tr>
                        <th>ID Bayar</th>
                        <th>Penitipan</th>
                        <th>Hewan</th>
                        <th>Pemilik</th>
                        <th>Petugas</th>
                        <th>Tanggal & Waktu Bayar</th>
                        <th>Metode</th>
                        <th>Status Bayar</th>
                        <th>Biaya Penitipan</th>
                        <th>Biaya Layanan</th>
                        <th>Total Tagihan</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$result->num_rows): ?>
                        <tr><td colspan="12" style="text-align:center">Belum ada data pembayaran.</td></tr>
                    <?php endif; ?>
                    <?php while ($r = $result->fetch_assoc()): ?>
                        <tr>
                            <td><?= aman($r['id_pembayaran']); ?></td>
                            <td><?= aman($r['id_penitipan']); ?></td>
                            <td><?= aman($r['nama_hewan']); ?></td>
                            <td><?= aman($r['nama_pemilik']); ?></td>
                            <td><?= aman($r['nama_petugas']); ?></td>
                            <td><?= aman(date('d-m-Y H:i', strtotime($r['tgl_bayar']))); ?></td>
                            <td><?= aman($r['metode']); ?></td>
                            <td><?= aman($r['status_bayar']); ?></td>
                            <td><?= aman(rp($r['biaya_penitipan'])); ?></td>
                            <td><?= aman(rp($r['biaya_layanan'])); ?></td>
                            <td><?= aman(rp($r['total_tagihan'])); ?></td>
                            <td>
                                <a class="btn-edit" href="pembayaran.php?edit=<?= urlencode($r['id_pembayaran']); ?>">Edit</a>
                                <form method="POST" action="pembayaran.php" style="display:inline"
                                      onsubmit="return confirm('Yakin ingin menghapus data pembayaran ini?');">
                                    <input type="hidden" name="csrf_token" value="<?= aman($_SESSION['csrf_token']); ?>">
                                    <input type="hidden" name="aksi" value="delete">
                                    <input type="hidden" name="id_pembayaran" value="<?= aman($r['id_pembayaran']); ?>">
                                    <button type="submit" class="btn-delete">Hapus</button>
                                </form>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>

        <a href="index.php" class="btn-back">⬅️ Kembali ke Dashboard</a>
    </div>

    <script>
        const pn = document.getElementById('id_penitipan');
        const rupiah = n => 'Rp ' + Number(n || 0).toLocaleString('id-ID');

        function hitung() {
            const o = pn.selectedOptions[0];
            const d = o?.dataset || {};
            document.getElementById('petugas_info').value = d.petugas || '-';
            document.getElementById('lama').value = d.lama || 0;
            document.getElementById('biaya').value = rupiah(d.biaya);
            document.getElementById('layanan').value = rupiah(d.layanan);
            document.getElementById('tagihan').value = rupiah(d.tagihan);
        }

        pn.addEventListener('change', hitung);
        hitung();
    </script>

    <footer class="pet-footer">
        <p>&copy; 2026 Petshop Me. All rights reserved.</p>
        <p>
            <a href="https://www.instagram.com/salwahanning?igsh=eXQ4OGFvejlybm9q" target="_blank">Instagram</a>
            <a href="https://www.tiktok.com/@random.salwa?_r=1&_t=ZS-979Bhj3TxcC" target="_blank">Tiktok</a>
        </p>
        <p>Contact: <a href="mailto:2559201015@umko.ac.id">2559201015@umko.ac.id</a></p>
    </footer>
</body>
</html>