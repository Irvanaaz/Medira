<?php

declare(strict_types=1);

ini_set('session.use_strict_mode', '1');

session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS'])
        && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
]);

session_start();

require_once __DIR__ . '/config/database.php';

header('Cache-Control: no-store');
date_default_timezone_set('Asia/Jakarta');

function e(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function tanggalValid(string $value): bool
{
    $tanggal = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $value
    );

    return $tanggal !== false
        && $tanggal->format('Y-m-d') === $value;
}

function panjangTeks(string $value): int
{
    return function_exists('mb_strlen')
        ? mb_strlen($value, 'UTF-8')
        : strlen($value);
}

/*
 * Periksa akun.
 */
$userId = $_SESSION['user']['id'] ?? null;

if (!$userId) {
    header('Location: login.php');
    exit;
}

$query = $pdo->prepare(
    'SELECT id, nama, role, aktif, email_verified_at, foto_profil
     FROM users
     WHERE id = ?
     LIMIT 1'
);

$query->execute([$userId]);
$akun = $query->fetch();

if (
    !$akun
    || !(bool) $akun['aktif']
    || $akun['email_verified_at'] === null
    || !in_array($akun['role'], ['admin', 'peminjam'], true)
) {
    unset($_SESSION['user']);

    header('Location: login.php');
    exit;
}

$isAdmin = $akun['role'] === 'admin';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$activeMenu = 'pengajuan';
$pageTitle = 'Pengajuan';

$error = '';
$success = $_SESSION['pengajuan_success'] ?? '';

unset($_SESSION['pengajuan_success']);

$tanggalAmbil = '';
$batasKembali = '';
$tujuan = '';
$jumlahInput = [];

/*
 * Aturan peminjaman.
 */
$pengaturan = $pdo->query(
    "SELECT nama_pengaturan, nilai
     FROM pengaturan
     WHERE nama_pengaturan IN (
         'maksimal_hari_pinjam',
         'maksimal_unit_per_pengajuan'
     )"
)->fetchAll();

$aturan = [];

foreach ($pengaturan as $item) {
    $aturan[$item['nama_pengaturan']] = $item['nilai'];
}

$maksHari = (int) (
    $aturan['maksimal_hari_pinjam'] ?? 7
);

$maksUnit = (int) (
    $aturan['maksimal_unit_per_pengajuan'] ?? 3
);

if ($maksHari < 1 || $maksHari > 365) {
    $maksHari = 7;
}

if ($maksUnit < 1 || $maksUnit > 100) {
    $maksUnit = 3;
}

/*
 * Simpan pengajuan baru.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';

    $tanggalAmbil = is_string($_POST['tanggal_ambil'] ?? null)
        ? $_POST['tanggal_ambil']
        : '';

    $batasKembali = is_string($_POST['batas_kembali'] ?? null)
        ? $_POST['batas_kembali']
        : '';

    $tujuan = trim(
        is_string($_POST['tujuan'] ?? null)
        ? $_POST['tujuan']
        : ''
    );

    $jumlahInput = is_array($_POST['jumlah'] ?? null)
        ? $_POST['jumlah']
        : [];

    try {
        if ($isAdmin) {
            throw new InvalidArgumentException(
                'Pengajuan baru dibuat melalui akun peminjam.'
            );
        }

        if (
            !is_string($token)
            || !hash_equals($_SESSION['csrf_token'], $token)
        ) {
            throw new InvalidArgumentException(
                'Sesi formulir tidak valid. Muat ulang halaman.'
            );
        }

        if (
            !tanggalValid($tanggalAmbil)
            || !tanggalValid($batasKembali)
        ) {
            throw new InvalidArgumentException(
                'Pilih tanggal pengambilan dan pengembalian.'
            );
        }

        $hariIni = new DateTimeImmutable('today');
        $tanggalMulai = new DateTimeImmutable($tanggalAmbil);
        $tanggalAkhir = new DateTimeImmutable($batasKembali);

        if ($tanggalMulai < $hariIni) {
            throw new InvalidArgumentException(
                'Tanggal pengambilan tidak boleh sebelum hari ini.'
            );
        }

        if ($tanggalAkhir < $tanggalMulai) {
            throw new InvalidArgumentException(
                'Batas pengembalian tidak boleh sebelum tanggal pengambilan.'
            );
        }

        $selisihHari = (int) $tanggalMulai
            ->diff($tanggalAkhir)
            ->format('%a');

        if ($selisihHari > $maksHari) {
            throw new InvalidArgumentException(
                'Durasi pinjam maksimal ' . $maksHari . ' hari.'
            );
        }

        if ($tujuan === '' || panjangTeks($tujuan) > 1000) {
            throw new InvalidArgumentException(
                'Isi tujuan peminjaman, maksimal 1000 karakter.'
            );
        }

        $pilihan = [];
        $totalUnit = 0;

        foreach ($jumlahInput as $alatId => $nilai) {
            if (
                !is_scalar($alatId)
                || !is_string($nilai)
            ) {
                throw new InvalidArgumentException(
                    'Data jumlah alat tidak valid.'
                );
            }

            $alatId = (string) $alatId;
            $nilai = trim($nilai);

            if ($nilai === '' || $nilai === '0') {
                continue;
            }

            if (
                !preg_match('/^[1-9][0-9]{0,8}$/D', $alatId)
                || !preg_match('/^[1-9][0-9]{0,2}$/D', $nilai)
            ) {
                throw new InvalidArgumentException(
                    'Jumlah alat harus berupa angka yang valid.'
                );
            }

            $jumlah = (int) $nilai;

            if ($jumlah > $maksUnit) {
                throw new InvalidArgumentException(
                    'Jumlah alat melebihi batas pengajuan.'
                );
            }

            $pilihan[(int) $alatId] = $jumlah;
            $totalUnit += $jumlah;
        }

        if (!$pilihan) {
            throw new InvalidArgumentException(
                'Pilih minimal satu alat yang ingin dipinjam.'
            );
        }

        if ($totalUnit > $maksUnit) {
            throw new InvalidArgumentException(
                'Maksimal ' . $maksUnit
                . ' unit dalam satu pengajuan.'
            );
        }

        $pdo->beginTransaction();

        $cekAlat = $pdo->prepare(
            "SELECT a.id,
                    a.nama,
                    COUNT(u.id) AS tersedia
             FROM alat a
             LEFT JOIN unit_alat u
                 ON u.alat_id = a.id
                AND u.status = 'tersedia'
                AND u.kondisi = 'baik'
             WHERE a.id = ?
               AND a.aktif = 1
             GROUP BY a.id, a.nama"
        );

        foreach ($pilihan as $alatId => $jumlah) {
            $cekAlat->execute([$alatId]);
            $dataAlat = $cekAlat->fetch();

            if (!$dataAlat) {
                throw new InvalidArgumentException(
                    'Salah satu alat tidak tersedia.'
                );
            }

            if ((int) $dataAlat['tersedia'] < $jumlah) {
                throw new InvalidArgumentException(
                    'Jumlah tersedia untuk '
                    . $dataAlat['nama']
                    . ' tidak mencukupi. Muat ulang halaman.'
                );
            }
        }

        $kode = 'PGJ-'
            . date('Ymd')
            . '-'
            . strtoupper(bin2hex(random_bytes(5)));

        $simpanPengajuan = $pdo->prepare(
            "INSERT INTO pengajuan
                (
                    kode_pengajuan,
                    user_id,
                    tanggal_ambil,
                    batas_kembali,
                    tujuan,
                    status
                )
             VALUES (?, ?, ?, ?, ?, 'menunggu')"
        );

        $simpanPengajuan->execute([
            $kode,
            $akun['id'],
            $tanggalAmbil,
            $batasKembali,
            $tujuan,
        ]);

        $pengajuanId = (int) $pdo->lastInsertId();

        $simpanDetail = $pdo->prepare(
            'INSERT INTO detail_pengajuan
                (pengajuan_id, alat_id, jumlah)
             VALUES (?, ?, ?)'
        );

        foreach ($pilihan as $alatId => $jumlah) {
            $simpanDetail->execute([
                $pengajuanId,
                $alatId,
                $jumlah,
            ]);
        }

        $pdo->commit();

        $_SESSION['pengajuan_success'] =
            'Pengajuan ' . $kode . ' berhasil dikirim. '
            . 'Silakan tunggu keputusan admin.';

        header('Location: pengajuan.php');
        exit;
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'Pengajuan MEDIRA: ' . $exception->getMessage()
        );

        $error = 'Pengajuan belum dapat disimpan. '
            . 'Coba lagi dan periksa log server jika masalah berlanjut.';
    }
}

/*
 * Alat tersedia untuk peminjam.
 */
$daftarAlat = [];

if (!$isAdmin) {
    $daftarAlat = $pdo->query(
        "SELECT a.id,
                a.nama,
                k.nama AS kategori,
                COUNT(u.id) AS tersedia
         FROM alat a
         JOIN kategori k ON k.id = a.kategori_id
         LEFT JOIN unit_alat u
             ON u.alat_id = a.id
            AND u.status = 'tersedia'
            AND u.kondisi = 'baik'
         WHERE a.aktif = 1
         GROUP BY a.id, a.nama, k.nama
         HAVING COUNT(u.id) > 0
         ORDER BY a.nama"
    )->fetchAll();
}

/*
 * Admin melihat semua pengajuan.
 * Peminjam hanya melihat pengajuannya sendiri.
 */
$sqlDaftar = "SELECT p.id,
                     p.kode_pengajuan,
                     p.tanggal_ambil,
                     p.batas_kembali,
                     p.tujuan,
                     p.status,
                     p.catatan_admin,
                     p.created_at,
                     u.nama AS peminjam
              FROM pengajuan p
              JOIN users u ON u.id = p.user_id";

$params = [];

if (!$isAdmin) {
    $sqlDaftar .= ' WHERE p.user_id = ?';
    $params[] = $akun['id'];
}

$sqlDaftar .= ' ORDER BY p.created_at DESC, p.id DESC LIMIT 50';

$query = $pdo->prepare($sqlDaftar);
$query->execute($params);
$daftarPengajuan = $query->fetchAll();

$detailPerPengajuan = [];

if ($daftarPengajuan) {
    $ids = array_map(
        static fn(array $item): int => (int) $item['id'],
        $daftarPengajuan
    );

    $placeholders = implode(
        ',',
        array_fill(0, count($ids), '?')
    );

    $query = $pdo->prepare(
        "SELECT d.pengajuan_id,
                d.jumlah,
                a.nama
         FROM detail_pengajuan d
         JOIN alat a ON a.id = d.alat_id
         WHERE d.pengajuan_id IN ($placeholders)
         ORDER BY a.nama"
    );

    $query->execute($ids);

    foreach ($query->fetchAll() as $detail) {
        $detailPerPengajuan[(int) $detail['pengajuan_id']][] = $detail;
    }
}

$statusLabel = [
    'menunggu' => 'Menunggu',
    'disetujui' => 'Disetujui',
    'ditolak' => 'Ditolak',
    'dibatalkan' => 'Dibatalkan',
    'dipinjam' => 'Dipinjam',
    'selesai' => 'Selesai',
];
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Pengajuan | MEDIRA</title>

    <script src="assets/js/dashboard.js?v=<?= filemtime(__DIR__ . '/assets/js/dashboard.js') ?>"></script>

    <link rel="stylesheet" href="assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/assets/css/dashboard.css') ?>">
    <link rel="stylesheet" href="assets/css/pengajuan.css?v=<?= filemtime(__DIR__ . '/assets/css/pengajuan.css') ?>">
</head>

<body class="page-pengajuan">
    <?php require __DIR__ . '/includes/sidebar.php'; ?>

    <div class="workspace">
        <?php require __DIR__ . '/includes/topbar.php'; ?>

        <main>
            <span class="eyebrow">PEMINJAMAN MEDIRA</span>

            <h1>
                <?= $isAdmin
                    ? 'Pengajuan Peminjaman'
                    : 'Pengajuan Saya' ?>
            </h1>

            <p class="muted">
                <?= $isAdmin
                    ? 'Pantau kebutuhan alat medis dan pengajuan yang masuk.'
                    : 'Pilih alat yang dibutuhkan dan pantau status pengajuan kamu.' ?>
            </p>

            <?php if ($error !== ''): ?>
                <div class="alert error" role="alert">
                    <?= e($error) ?>
                </div>
            <?php elseif ($success !== ''): ?>
                <div class="alert success" role="status">
                    <?= e($success) ?>
                </div>
            <?php endif; ?>

            <?php if ($isAdmin): ?>
                <div class="notice">
                    📝 Pengajuan berstatus Menunggu belum
                    mengurangi stok atau mengalokasikan unit alat.
                </div>
            <?php else: ?>
                <section class="panel">
                    <div class="panel-header">
                        <h2>Ajukan peminjaman</h2>

                        <p class="muted">
                            Pilih alat dan isi kebutuhan peminjaman.
                        </p>
                    </div>

                    <?php if (!$daftarAlat): ?>
                        <div class="empty">
                            Belum ada unit alat yang tersedia
                            untuk diajukan.
                        </div>
                    <?php else: ?>
                        <div class="panel-body">
                            <form method="post" action="pengajuan.php">
                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                                <div class="field-title">
                                    Alat yang ingin dipinjam
                                </div>

                                <p class="muted">
                                    Isi jumlah pada alat yang ingin dipinjam.
                                    Maksimal <?= $maksUnit ?> unit per pengajuan.
                                </p>

                                <div class="alat-list">
                                    <?php foreach ($daftarAlat as $item): ?>
                                        <?php
                                        $itemId = (int) $item['id'];

                                        $nilaiJumlah = is_string(
                                            $jumlahInput[$itemId] ?? null
                                        )
                                            ? $jumlahInput[$itemId]
                                            : '';
                                        ?>

                                        <div class="alat-row">
                                            <div>
                                                <div class="alat-name">
                                                    <?= e($item['nama']) ?>
                                                </div>

                                                <div class="alat-info">
                                                    <?= e($item['kategori']) ?>
                                                    ·
                                                    <?= (int) $item['tersedia'] ?>
                                                    unit tersedia
                                                </div>
                                            </div>

                                            <div class="quantity">
                                                <label for="alat-<?= $itemId ?>">
                                                    Jumlah
                                                </label>

                                                <input type="number" id="alat-<?= $itemId ?>" name="jumlah[<?= $itemId ?>]"
                                                    value="<?= e($nilaiJumlah) ?>" min="0" max="<?= min(
                                                          (int) $item['tersedia'],
                                                          $maksUnit
                                                      ) ?>" step="1" placeholder="0">
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="selection-total" id="selection-total" aria-live="polite"></div>

                                <div class="field-grid">
                                    <div class="field">
                                        <label for="tanggal_ambil">
                                            Rencana pengambilan
                                        </label>

                                        <input type="date" id="tanggal_ambil" name="tanggal_ambil"
                                            value="<?= e($tanggalAmbil) ?>" min="<?= date('Y-m-d') ?>" required>
                                    </div>

                                    <div class="field">
                                        <label for="batas_kembali">
                                            Rencana pengembalian
                                        </label>

                                        <input type="date" id="batas_kembali" name="batas_kembali"
                                            value="<?= e($batasKembali) ?>" min="<?= date('Y-m-d') ?>" required>
                                    </div>
                                </div>

                                <div class="field">
                                    <label for="tujuan">
                                        Tujuan peminjaman
                                    </label>

                                    <textarea id="tujuan" name="tujuan" maxlength="1000"
                                        placeholder="Tuliskan tujuan penggunaan alat" required><?= e($tujuan) ?></textarea>
                                </div>

                                <p class="muted" style="margin-bottom: 16px;">
                                    Maksimal durasi pinjam:
                                    <?= $maksHari ?> hari dari tanggal pengambilan.
                                </p>

                                <button class="button" type="submit">
                                    Kirim pengajuan
                                </button>
                            </form>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section class="panel">
                <div class="panel-header">
                    <h2>
                        <?= $isAdmin
                            ? 'Daftar pengajuan'
                            : 'Riwayat pengajuan' ?>
                    </h2>

                    <p class="muted">
                        Menampilkan maksimal 50 pengajuan terbaru.
                    </p>
                </div>

                <?php if (!$daftarPengajuan): ?>
                    <div class="empty">
                        Belum ada pengajuan peminjaman.
                    </div>
                <?php else: ?>
                    <?php foreach ($daftarPengajuan as $item): ?>
                        <article class="submission">
                            <div class="submission-top">
                                <span class="code">
                                    <?= e($item['kode_pengajuan']) ?>
                                </span>

                                <span class="badge <?= e($item['status']) ?>">
                                    <?= e(
                                        $statusLabel[$item['status']]
                                        ?? $item['status']
                                    ) ?>
                                </span>
                            </div>

                            <div class="submission-meta">
                                <?php if ($isAdmin): ?>
                                    Peminjam:
                                    <strong>
                                        <?= e($item['peminjam']) ?>
                                    </strong>
                                    <br>
                                <?php endif; ?>

                                Pengambilan:
                                <?= date(
                                    'd/m/Y',
                                    strtotime($item['tanggal_ambil'])
                                ) ?>
                                ·
                                Batas kembali:
                                <?= date(
                                    'd/m/Y',
                                    strtotime($item['batas_kembali'])
                                ) ?>
                            </div>

                            <ul>
                                <?php foreach (
                                    $detailPerPengajuan[(int) $item['id']] ?? []
                                    as $detail
                                ): ?>
                                    <li>
                                        <?= e($detail['nama']) ?>
                                        — <?= (int) $detail['jumlah'] ?> unit
                                    </li>
                                <?php endforeach; ?>
                            </ul>

                            <p class="purpose">
                                <strong>Tujuan:</strong>
                                <?= e($item['tujuan']) ?>
                            </p>

                            <?php if (!empty($item['catatan_admin'])): ?>
                                <p class="purpose">
                                    <strong>Catatan admin:</strong>
                                    <?= e($item['catatan_admin']) ?>
                                </p>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>

            <footer>
                © <?= date('Y') ?> MEDIRA · Sistem Peminjaman Alat Medis
            </footer>
        </main>
    </div>

    <script>
        (() => {
            const amounts = document.querySelectorAll(
                '.quantity input'
            );

            const totalLabel = document.getElementById(
                'selection-total'
            );

            function updateSelection() {
                let total = 0;

                amounts.forEach((input) => {
                    const value = Number(input.value);

                    const valid = Number.isFinite(value)
                        && value > 0;

                    if (valid) {
                        total += value;
                    }

                    input.closest('.alat-row')
                        .classList.toggle('selected', valid);
                });

                if (totalLabel) {
                    totalLabel.textContent = total + ' unit dipilih';
                }
            }

            amounts.forEach((input) => {
                input.addEventListener('input', updateSelection);
            });

            updateSelection();
        })();
    </script>
</body>

</html>