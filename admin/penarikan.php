<?php
session_start();
require_once '../koneksi.php';
require_once '../includes/auth.php';
require_once '../includes/wallet_helper.php';

requireLogin();
requireRole('admin');

$activeAdminPage = 'penarikan';
$pesan = '';
$jenisPesan = '';

// =========================================================================
// 1. ACTION: KONFIRMASI TRANSFER DANA SELESAI
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'konfirmasi_transfer') {
    $id = (int) ($_POST['id'] ?? 0);
    $catatanAdmin = trim($_POST['catatan_admin'] ?? 'Transfer penarikan berhasil diproses.');

    if ($id <= 0) {
        $pesan = "ID penarikan tidak valid.";
        $jenisPesan = "error";
    } else {
        // Upload bukti transfer jika ada
        $buktiTransferName = null;
        if (isset($_FILES['bukti_transfer']) && $_FILES['bukti_transfer']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['bukti_transfer']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp']) && $_FILES['bukti_transfer']['size'] <= 4 * 1024 * 1024) {
                $uploadDir = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'bukti_transfer' . DIRECTORY_SEPARATOR;
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }
                $buktiTransferName = 'tf_' . $id . '_' . time() . '.' . $ext;
                move_uploaded_file($_FILES['bukti_transfer']['tmp_name'], $uploadDir . $buktiTransferName);
            }
        }

        try {
            if ($buktiTransferName) {
                $stmt = $pdo->prepare("
                    UPDATE penarikan_dana
                    SET status = 'Selesai', bukti_transfer = ?, catatan_admin = ?, updated_at = NOW()
                    WHERE id = ? AND status IN ('Menunggu', 'Diproses')
                ");
                $stmt->execute([$buktiTransferName, $catatanAdmin, $id]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE penarikan_dana
                    SET status = 'Selesai', catatan_admin = ?, updated_at = NOW()
                    WHERE id = ? AND status IN ('Menunggu', 'Diproses')
                ");
                $stmt->execute([$catatanAdmin, $id]);
            }

            header("Location: penarikan.php?notif=transfer_selesai");
            exit;
        } catch (PDOException $e) {
            $pesan = "Gagal memproses konfirmasi transfer: " . $e->getMessage();
            $jenisPesan = "error";
        }
    }
}

// =========================================================================
// 2. ACTION: TOLAK PENARIKAN (REFUND SALDO KE DRIVER)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'tolak_penarikan') {
    $id = (int) ($_POST['id'] ?? 0);
    $alasanTolak = trim($_POST['alasan_tolak'] ?? 'Data rekening tujuan tidak sesuai / tidak valid.');

    if ($id <= 0) {
        $pesan = "ID penarikan tidak valid.";
        $jenisPesan = "error";
    } else {
        try {
            $pdo->beginTransaction();

            // Ambil data penarikan
            $stmtCek = $pdo->prepare("SELECT * FROM penarikan_dana WHERE id = ? AND status IN ('Menunggu', 'Diproses')");
            $stmtCek->execute([$id]);
            $penarikan = $stmtCek->fetch(PDO::FETCH_ASSOC);

            if (!$penarikan) {
                throw new Exception("Pengajuan penarikan tidak ditemukan atau sudah diproses sebelumnya.");
            }

            $driverDbId = (int) $penarikan['driver_id'];
            $nominal    = (int) $penarikan['nominal'];

            // Kembalikan saldo driver
            $stmtDriver = $pdo->prepare("SELECT saldo FROM drivers WHERE id = ? FOR UPDATE");
            $stmtDriver->execute([$driverDbId]);
            $saldoSaatIni = (int) $stmtDriver->fetchColumn();
            $saldoAkhir   = $saldoSaatIni + $nominal;

            $stmtRefund = $pdo->prepare("UPDATE drivers SET saldo = saldo + ? WHERE id = ?");
            $stmtRefund->execute([$nominal, $driverDbId]);

            // Catat mutasi pengembalian saldo (refund)
            $keterangan = "Pengembalian dana penarikan #" . $id . " ditolak: " . $alasanTolak;
            $stmtMutasi = $pdo->prepare("
                INSERT INTO dompet_transaksi (driver_id, pesanan_id, tipe, nominal, saldo_akhir, keterangan)
                VALUES (?, NULL, 'masuk', ?, ?, ?)
            ");
            $stmtMutasi->execute([$driverDbId, $nominal, $saldoAkhir, $keterangan]);

            // Ubah status penarikan jadi Ditolak
            $stmtUp = $pdo->prepare("
                UPDATE penarikan_dana
                SET status = 'Ditolak', catatan_admin = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmtUp->execute([$alasanTolak, $id]);

            $pdo->commit();
            header("Location: penarikan.php?notif=penarikan_ditolak");
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pesan = "Gagal menolak penarikan: " . $e->getMessage();
            $jenisPesan = "error";
        }
    }
}

// =========================================================================
// 3. STATISTIK KEUANGAN & PENARIKAN DANA
// =========================================================================
$totalMenungguTransfer = (int) $pdo->query("SELECT COUNT(*) FROM penarikan_dana WHERE status = 'Menunggu'")->fetchColumn();
$nominalMenungguTransfer = (int) $pdo->query("SELECT COALESCE(SUM(nominal), 0) FROM penarikan_dana WHERE status = 'Menunggu'")->fetchColumn();
$nominalBerhasilDitransfer = (int) $pdo->query("SELECT COALESCE(SUM(nominal), 0) FROM penarikan_dana WHERE status = 'Selesai'")->fetchColumn();
$totalSaldoDriverMengendap = (int) $pdo->query("SELECT COALESCE(SUM(saldo), 0) FROM drivers")->fetchColumn();

// Navbar counters
$totalDrivers    = (int) $pdo->query("SELECT COUNT(*) FROM drivers")->fetchColumn();
$totalPesananAll = (int) $pdo->query("SELECT COUNT(*) FROM pesanan")->fetchColumn();
$totalUsers      = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user'")->fetchColumn();

// =========================================================================
// 4. FILTER & QUERY DATA PENARIKAN
// =========================================================================
$filterStatus = $_GET['status'] ?? 'all';
$searchQuery  = trim($_GET['q'] ?? '');

$sql = "
    SELECT
        p.*,
        d.nama_driver,
        d.saldo AS saldo_terkini_driver,
        d.no_hp AS no_hp_driver,
        u.email AS email_driver
    FROM penarikan_dana p
    JOIN drivers d ON p.driver_id = d.id
    JOIN users u ON d.user_id = u.id
    WHERE 1=1
";
$params = [];

if (in_array($filterStatus, ['Menunggu', 'Diproses', 'Selesai', 'Ditolak'])) {
    $sql .= " AND p.status = ?";
    $params[] = $filterStatus;
}

if ($searchQuery !== '') {
    $sql .= " AND (d.nama_driver LIKE ? OR p.bank_tujuan LIKE ? OR p.nomor_rekening LIKE ? OR p.atas_nama LIKE ?)";
    $like = '%' . $searchQuery . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$sql .= " ORDER BY (p.status = 'Menunggu') DESC, p.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$daftarPenarikan = $stmt->fetchAll(PDO::FETCH_ASSOC);

$notif = $_GET['notif'] ?? '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kelola Penarikan Dana Driver - Polindra Suruh</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800&family=Archivo+Black&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin.css') ?>">
</head>
<body class="page-admin">

<div class="dashboard-container">

    <!-- NAVBAR ADMIN -->
    <?php include '../includes/admin_navbar.php'; ?>

    <!-- ALERT NOTIFIKASI -->
    <?php if ($notif === 'transfer_selesai'): ?>
        <div class="alert alert-success"><strong>Transfer Berhasil Dikonfirmasi!</strong> Status penarikan telah diselesaikan dan bukti transfer tersimpan.</div>
    <?php elseif ($notif === 'penarikan_ditolak'): ?>
        <div class="alert alert-warning"><strong>Penarikan Ditolak & Saldo Direfund!</strong> Saldo telah otomatis dikembalikan ke dompet driver beserta alasannya.</div>
    <?php elseif ($pesan !== ''): ?>
        <div class="alert alert-<?= $jenisPesan === 'error' ? 'danger' : 'success' ?>">
            <?= htmlspecialchars($pesan) ?>
        </div>
    <?php endif; ?>

    <!-- STATISTIK KEUANGAN & PENARIKAN -->
    <div class="stats-grid">
        <div class="stat-card">
            
            <div class="stat-content">
                <div class="stat-label">Menunggu Transfer</div>
                <div class="stat-value"><?= $totalMenungguTransfer ?> Pengajuan</div>
                <small>Rp <?= number_format($nominalMenungguTransfer, 0, ',', '.') ?></small>
            </div>
        </div>

        <div class="stat-card">
            
            <div class="stat-content">
                <div class="stat-label">Total Telah Ditransfer</div>
                <div class="stat-value" style="font-size: 18px;">Rp <?= number_format($nominalBerhasilDitransfer, 0, ',', '.') ?></div>
                <small class="adm-sub">Dana order QRIS tersalurkan</small>
            </div>
        </div>

        <div class="stat-card">
            
            <div class="stat-content">
                <div class="stat-label">Saldo Mengendap Driver</div>
                <div class="stat-value" style="font-size: 18px;">Rp <?= number_format($totalSaldoDriverMengendap, 0, ',', '.') ?></div>
                <small class="adm-sub">Total di seluruh dompet driver</small>
            </div>
        </div>

        <div class="stat-card">
            
            <div class="stat-content">
                <div class="stat-label">Total Driver Mitra</div>
                <div class="stat-value"><?= $totalDrivers ?> Driver</div>
                <small class="adm-sub">Terdaftar di Polindra Suruh</small>
            </div>
        </div>
    </div>

    <!-- FILTER BAR -->
    <div class="filter-panel">
        <form method="GET" action="penarikan.php" class="adm-toolbar" style="justify-content: space-between;">
            <div class="adm-toolbar">
                <input
                    type="text"
                    name="q"
                    placeholder="Cari driver, rekening, bank..."
                    value="<?= htmlspecialchars($searchQuery) ?>"
                   
                >

                <select name="status" onchange="this.form.submit()">
                    <option value="all" <?= $filterStatus === 'all' ? 'selected' : '' ?>>Semua Status</option>
                    <option value="Menunggu" <?= $filterStatus === 'Menunggu' ? 'selected' : '' ?>>Menunggu Transfer</option>
                    <option value="Selesai" <?= $filterStatus === 'Selesai' ? 'selected' : '' ?>>Selesai (Ditransfer)</option>
                    <option value="Ditolak" <?= $filterStatus === 'Ditolak' ? 'selected' : '' ?>>Ditolak (Direfund)</option>
                </select>

                <button type="submit" class="btn btn-secondary">Cari</button>

                <?php if ($searchQuery !== '' || $filterStatus !== 'all'): ?>
                    <a href="penarikan.php" class="adm-link">Reset Filter</a>
                <?php endif; ?>
            </div>

            <div class="adm-time">
                Menampilkan <strong><?= count($daftarPenarikan) ?></strong> data pengajuan
            </div>
        </form>
    </div>

    <!-- TABEL DATA PENARIKAN DANA -->
    <div class="card">
        <div class="dash-card-header" style="padding: 18px 22px; margin-bottom: 0;">
            <h3 class="dash-card-title">Daftar Pengajuan Penarikan Saldo Driver</h3>
            <span class="adm-sub">Hasil orderan via QRIS Pusat Polindra Suruh</span>
        </div>

        <?php if (empty($daftarPenarikan)): ?>
            <div class="adm-empty">
                <div class="adm-link-green" style="color: var(--dark);">Belum Ada Pengajuan Penarikan</div>
                <p class="adm-sub">Tidak ada riwayat penarikan dana sesuai filter yang dipilih.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>ID & TANGGAL</th>
                            <th>NAMA DRIVER</th>
                            <th>NOMINAL PENARIKAN</th>
                            <th>REKENING / E-WALLET TUJUAN</th>
                            <th>STATUS</th>
                            <th>BUKTI & CATATAN</th>
                            <th class="adm-right">AKSI ADMIN</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($daftarPenarikan as $row): ?>
                            <tr>
                                <td>
                                    <strong>#WD-<?= $row['id'] ?></strong><br>
                                    <small class="adm-sub"><?= date('d M Y, H:i', strtotime($row['created_at'])) ?></small>
                                </td>

                                <td>
                                    <strong><?= htmlspecialchars($row['nama_driver']) ?></strong><br>
                                    <small class="adm-sub">WA: <?= htmlspecialchars($row['no_hp_driver'] ?? '-') ?></small><br>
                                    <small class="adm-link-green">Saldo Saat Ini: Rp <?= number_format($row['saldo_terkini_driver'], 0, ',', '.') ?></small>
                                </td>

                                <td>
                                    <span class="adm-bold-lg">
                                        Rp <?= number_format($row['nominal'], 0, ',', '.') ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="adm-mono-badge">
                                        <?= htmlspecialchars($row['bank_tujuan']) ?>
                                    </span><br>
                                    <strong><?= htmlspecialchars($row['nomor_rekening']) ?></strong><br>
                                    <small class="adm-sub">a.n <b><?= htmlspecialchars($row['atas_nama']) ?></b></small>
                                </td>

                                <td>
                                    <?php if ($row['status'] === 'Menunggu'): ?>
                                        <span class="status-pill status-pill-menunggu">Menunggu Transfer</span>
                                    <?php elseif ($row['status'] === 'Selesai'): ?>
                                        <span class="status-pill status-pill-selesai">Berhasil Ditransfer</span>
                                    <?php else: ?>
                                        <span class="status-pill status-pill-ditolak">Ditolak (Direfund)</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php if (!empty($row['catatan_admin'])): ?>
                                        <div class="adm-note">
                                            <em>"<?= htmlspecialchars($row['catatan_admin']) ?>"</em>
                                        </div>
                                    <?php else: ?>
                                        <span class="adm-muted">-</span>
                                    <?php endif; ?>

                                    <?php if (!empty($row['bukti_transfer']) && file_exists(__DIR__ . '/../uploads/bukti_transfer/' . $row['bukti_transfer'])): ?>
                                        <button
                                            type="button"
                                            onclick="openBuktiTransfer('../uploads/bukti_transfer/<?= htmlspecialchars($row['bukti_transfer']) ?>')"
                                            class="btn btn-secondary btn-sm"
                                        >
                                            Bukti Transfer
                                        </button>
                                    <?php endif; ?>
                                </td>

                                <td class="adm-right" style="white-space: nowrap;">
                                    <?php if ($row['status'] === 'Menunggu'): ?>
                                        <button
                                            type="button"
                                            class="btn btn-sm btn-success"
                                           
                                            onclick="bukaModalKonfirmasi(<?= $row['id'] ?>, '<?= htmlspecialchars(addslashes($row['nama_driver'])) ?>', <?= $row['nominal'] ?>, '<?= htmlspecialchars(addslashes($row['bank_tujuan'])) ?>', '<?= htmlspecialchars(addslashes($row['nomor_rekening'])) ?>', '<?= htmlspecialchars(addslashes($row['atas_nama'])) ?>')"
                                        >
                                            Konfirmasi Transfer
                                        </button>

                                        <button
                                            type="button"
                                            class="btn btn-sm btn-danger"
                                           
                                            onclick="bukaModalTolak(<?= $row['id'] ?>, '<?= htmlspecialchars(addslashes($row['nama_driver'])) ?>', <?= $row['nominal'] ?>)"
                                        >
                                            Tolak & Refund
                                        </button>
                                    <?php else: ?>
                                        <span class="adm-muted">Selesai diproses</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

</div>

<!-- =========================================================
     MODAL 1: KONFIRMASI TRANSFER DANA SELESAI
     ========================================================= -->
<div id="modalKonfirmasi" class="admin-modal-backdrop" onclick="tutupModal('modalKonfirmasi')">
    <div class="admin-modal-box" onclick="event.stopPropagation()">
        <div class="admin-modal-header">
            <h3>Konfirmasi Transfer Dana Driver</h3>
            <button type="button" class="admin-modal-close" onclick="tutupModal('modalKonfirmasi')">&times;</button>
        </div>

        <form method="POST" action="penarikan.php" enctype="multipart/form-data">
            <input type="hidden" name="action" value="konfirmasi_transfer">
            <input type="hidden" name="id" id="konfirmasiId" value="">

            <div class="adm-box">
                <div>Driver: <strong id="konfirmasiNamaDriver">-</strong></div>
                <div>Nominal Transfer: <strong class="adm-bold-lg" id="konfirmasiNominal">-</strong></div>
                <div>Bank / E-Wallet: <strong id="konfirmasiBank">-</strong></div>
                <div>Nomor Rekening: <strong id="konfirmasiRekening">-</strong></div>
                <div>Atas Nama: <strong id="konfirmasiAtasNama">-</strong></div>
            </div>

            <div class="form-group">
                <label class="form-label">UNGGAH BUKTI TRANSFER (OPSIONAL)</label>
                <input
                    type="file"
                    name="bukti_transfer"
                    accept="image/png, image/jpeg, image/jpg, image/webp"
                    class="form-control">
                <small class="form-hint">Format JPG, PNG, WEBP. Maks 4 MB.</small>
            </div>

            <div class="form-group">
                <label class="form-label">CATATAN ADMIN (OPSIONAL)</label>
                <input
                    type="text"
                    name="catatan_admin"
                    value="Transfer telah berhasil dikirim ke rekening/e-wallet Anda."
                    class="form-control">
            </div>

            <div class="adm-form-end">
                <button type="button" class="btn btn-secondary" onclick="tutupModal('modalKonfirmasi')">Batal</button>
                <button type="submit" class="btn btn-success">Simpan & Tandai Selesai</button>
            </div>
        </form>
    </div>
</div>

<!-- =========================================================
     MODAL 2: TOLAK PENARIKAN (REFUND OTOMATIS)
     ========================================================= -->
<div id="modalTolak" class="admin-modal-backdrop" onclick="tutupModal('modalTolak')">
    <div class="admin-modal-box" onclick="event.stopPropagation()">
        <div class="admin-modal-header">
            <h3 style="color: var(--danger-dark);">Tolak Pengajuan Penarikan</h3>
            <button type="button" class="admin-modal-close" onclick="tutupModal('modalTolak')">&times;</button>
        </div>

        <form method="POST" action="penarikan.php">
            <input type="hidden" name="action" value="tolak_penarikan">
            <input type="hidden" name="id" id="tolakId" value="">

            <div class="adm-box adm-box-danger">
                <div class="adm-bold-lg">Saldo akan otomatis direfund ke dompet driver!</div>
                <div>Driver: <strong id="tolakNamaDriver">-</strong></div>
                <div>Nominal yang dikembalikan: <strong id="tolakNominal">-</strong></div>
            </div>

            <div class="form-group">
                <label class="form-label">ALASAN PENOLAKAN</label>
                <textarea
                    name="alasan_tolak"
                    rows="3"
                    class="form-control"
                    placeholder="Contoh: Nomor rekening salah / tidak terdaftar atas nama tersebut. Silakan ajukan ulang dengan nomor rekening yang valid."
                    required
                ></textarea>
                <small class="form-hint">Alasan ini akan tampil di riwayat dompet driver.</small>
            </div>

            <div class="adm-form-end">
                <button type="button" class="btn btn-secondary" onclick="tutupModal('modalTolak')">Batal</button>
                <button type="submit" class="btn btn-danger" onclick="return confirm('Yakin ingin menolak pengajuan ini? Saldo akan direfund kembali ke driver.')">Tolak & Refund Saldo</button>
            </div>
        </form>
    </div>
</div>

<!-- =========================================================
     MODAL 3: LIGHTBOX PREVIEW BUKTI TRANSFER
     ========================================================= -->
<div id="modalBuktiTf" class="admin-modal-backdrop" onclick="tutupModal('modalBuktiTf')">
    <div class="admin-modal-box" style="max-width: 600px;" onclick="event.stopPropagation()">
        <div class="admin-modal-header">
            <h3>Bukti Transfer Admin ke Driver</h3>
            <button type="button" class="admin-modal-close" onclick="tutupModal('modalBuktiTf')">&times;</button>
        </div>
        <div class="form-group" style="text-align: center;">
            <img id="imgBuktiTf" src="" alt="Bukti Transfer" style="max-width: 100%; max-height: 70vh; border-radius: 10px; border: 2.5px solid var(--dark);">
        </div>
        <div>
            <a id="linkBuktiTfDownload" href="" target="_blank" class="btn btn-primary btn-sm">Buka Gambar Penuh</a>
            <button type="button" class="btn btn-secondary btn-sm" onclick="tutupModal('modalBuktiTf')">Tutup</button>
        </div>
    </div>
</div>

<script>
function bukaModalKonfirmasi(id, nama, nominal, bank, rekening, atasNama) {
    document.getElementById('konfirmasiId').value = id;
    document.getElementById('konfirmasiNamaDriver').innerText = nama;
    document.getElementById('konfirmasiNominal').innerText = 'Rp ' + Number(nominal).toLocaleString('id-ID');
    document.getElementById('konfirmasiBank').innerText = bank;
    document.getElementById('konfirmasiRekening').innerText = rekening;
    document.getElementById('konfirmasiAtasNama').innerText = atasNama;
    document.getElementById('modalKonfirmasi').classList.add('active');
}

function bukaModalTolak(id, nama, nominal) {
    document.getElementById('tolakId').value = id;
    document.getElementById('tolakNamaDriver').innerText = nama;
    document.getElementById('tolakNominal').innerText = 'Rp ' + Number(nominal).toLocaleString('id-ID');
    document.getElementById('modalTolak').classList.add('active');
}

function openBuktiTransfer(src) {
    document.getElementById('imgBuktiTf').src = src;
    document.getElementById('linkBuktiTfDownload').href = src;
    document.getElementById('modalBuktiTf').classList.add('active');
}

function tutupModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('active');
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        tutupModal('modalKonfirmasi');
        tutupModal('modalTolak');
        tutupModal('modalBuktiTf');
    }
});
</script>

</body>
</html>