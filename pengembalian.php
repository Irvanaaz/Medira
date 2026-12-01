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

function validId(mixed $value): int
{
    return is_string($value)
        && preg_match('/^[1-9][0-9]{0,8}$/D', $value)
        ? (int) $value
        : 0;
}

function panjang(string $value): int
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

$activeMenu = 'pengembalian';
$pageTitle = 'Pengembalian';

$error = '';
$success = $_SESSION['pengembalian_success'] ?? '';

unset($_SESSION['pengembalian_success']);

/*
 * Catat pengembalian satu unit.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$isAdmin) {
            throw new InvalidArgumentException(
                'Hanya admin yang dapat mencatat pengembalian.'
            );
        }

        $token = $_POST['csrf_token'] ?? '';

        if (
            !is_string($token)
            || !hash_equals($_SESSION['csrf_token'], $token)
        ) {
            throw new InvalidArgumentException(
                'Sesi tidak valid. Muat ulang halaman.'
            );
        }

        $pengajuanId = validId(
            $_POST['pengajuan_id'] ?? ''
        );

        $peminjamanUnitId = validId(
            $_POST['peminjaman_unit_id'] ?? ''
        );

        $kondisi = $_POST['kondisi'] ?? '';

        $kelengkapan = trim(
            is_string($_POST['kelengkapan'] ?? null)
            ? $_POST['kelengkapan']
            : ''
        );

        $catatan = trim(
            is_string($_POST['catatan'] ?? null)
            ? $_POST['catatan']
            : ''
        );

        if (
            !$pengajuanId
            || !$peminjamanUnitId
            || !in_array(
                $kondisi,
                ['baik', 'rusak_ringan', 'rusak_berat'],
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Periksa alat dan kondisi pengembalian.'
            );
        }

        if (
            panjang($kelengkapan) > 1000
            || panjang($catatan) > 2000
        ) {
            throw new InvalidArgumentException(
                'Keterangan kelengkapan maksimal 1000 karakter '
                . 'dan catatan maksimal 2000 karakter.'
            );
        }

        $pdo->beginTransaction();

        /*
         * Kunci pengajuan.
         */
        $query = $pdo->prepare(
            'SELECT id, status
             FROM pengajuan
             WHERE id = ?
             FOR UPDATE'
        );

        $query->execute([$pengajuanId]);
        $pengajuan = $query->fetch();

        if (
            !$pengajuan
            || $pengajuan['status'] !== 'dipinjam'
        ) {
            throw new InvalidArgumentException(
                'Peminjaman tidak aktif atau sudah selesai.'
            );
        }

        $query = $pdo->prepare(
            'SELECT pu.id,
                    pu.unit_alat_id,
                    pu.diserahkan_at,
                    pu.dibatalkan_at,
                    ua.status AS status_unit
             FROM peminjaman_unit pu
             JOIN detail_pengajuan dp
                 ON dp.id = pu.detail_pengajuan_id
             JOIN unit_alat ua
                 ON ua.id = pu.unit_alat_id
             WHERE pu.id = ?
               AND dp.pengajuan_id = ?
             FOR UPDATE'
        );

        $query->execute([
            $peminjamanUnitId,
            $pengajuanId,
        ]);

        $unit = $query->fetch();

        if (
            !$unit
            || $unit['diserahkan_at'] === null
            || $unit['dibatalkan_at'] !== null
            || $unit['status_unit'] !== 'dipinjam'
        ) {
            throw new InvalidArgumentException(
                'Unit ini tidak sedang dipinjam.'
            );
        }

        $query = $pdo->prepare(
            'SELECT id
             FROM detail_pengembalian
             WHERE peminjaman_unit_id = ?'
        );

        $query->execute([$peminjamanUnitId]);

        if ($query->fetch()) {
            throw new InvalidArgumentException(
                'Unit sudah tercatat dikembalikan.'
            );
        }

        $waktuKembali = date('Y-m-d H:i:s');

        $query = $pdo->prepare(
            'INSERT INTO pengembalian
                (
                    pengajuan_id,
                    diterima_oleh,
                    dikembalikan_at,
                    catatan
                )
             VALUES (?, ?, ?, ?)'
        );

        $query->execute([
            $pengajuanId,
            $akun['id'],
            $waktuKembali,
            $catatan,
        ]);

        $pengembalianId = (int) $pdo->lastInsertId();

        $query = $pdo->prepare(
            'INSERT INTO detail_pengembalian
                (
                    pengembalian_id,
                    peminjaman_unit_id,
                    kondisi_akhir,
                    kelengkapan_akhir,
                    catatan
                )
             VALUES (?, ?, ?, ?, ?)'
        );

        $query->execute([
            $pengembalianId,
            $peminjamanUnitId,
            $kondisi,
            $kelengkapan,
            $catatan,
        ]);

        $statusBaru = $kondisi === 'baik'
            ? 'tersedia'
            : 'perawatan';

        /*
         * Kode unit tetap sama.
         */
        $query = $pdo->prepare(
            'UPDATE unit_alat
             SET kondisi = ?, status = ?
             WHERE id = ?'
        );

        $query->execute([
            $kondisi,
            $statusBaru,
            $unit['unit_alat_id'],
        ]);

        /*
         * Periksa sisa unit yang belum selesai.
         */
        $query = $pdo->prepare(
            'SELECT COUNT(*)
             FROM peminjaman_unit pu
             JOIN detail_pengajuan dp
                 ON dp.id = pu.detail_pengajuan_id
             LEFT JOIN detail_pengembalian dk
                 ON dk.peminjaman_unit_id = pu.id
             WHERE dp.pengajuan_id = ?
               AND pu.dibatalkan_at IS NULL
               AND (
                   pu.diserahkan_at IS NULL
                   OR dk.id IS NULL
               )'
        );

        $query->execute([$pengajuanId]);
        $sisa = (int) $query->fetchColumn();

        if ($sisa === 0) {
            $query = $pdo->prepare(
                "UPDATE pengajuan
                 SET status = 'selesai'
                 WHERE id = ?"
            );

            $query->execute([$pengajuanId]);
        }

        $pdo->commit();

        $_SESSION['pengembalian_success'] =
            'Pengembalian berhasil dicatat. '
            . ($sisa === 0
                ? 'Seluruh unit sudah kembali; peminjaman selesai.'
                : 'Peminjaman tetap aktif karena masih ada unit yang belum selesai.');

        header('Location: pengembalian.php');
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
            'Pengembalian MEDIRA: ' . $exception->getMessage()
        );

        $error = 'Pengembalian belum dapat disimpan. '
            . 'Muat ulang halaman dan coba lagi.';
    }
}

/*
 * Admin melihat seluruh data.
 * Peminjam hanya melihat miliknya sendiri.
 */
$scope = $isAdmin ? '' : ' AND p.user_id = ?';
$params = $isAdmin ? [] : [$akun['id']];

$query = $pdo->prepare(
    "SELECT pu.id AS peminjaman_unit_id,
            p.id AS pengajuan_id,
            p.kode_pengajuan,
            p.batas_kembali,
            u.nama AS peminjam,
            a.nama AS nama_alat,
            ua.kode_unit,
            pu.kondisi_awal,
            pu.kelengkapan_awal
     FROM peminjaman_unit pu
     JOIN detail_pengajuan dp
         ON dp.id = pu.detail_pengajuan_id
     JOIN pengajuan p
         ON p.id = dp.pengajuan_id
     JOIN users u
         ON u.id = p.user_id
     JOIN unit_alat ua
         ON ua.id = pu.unit_alat_id
     JOIN alat a
         ON a.id = ua.alat_id
     LEFT JOIN detail_pengembalian dk
         ON dk.peminjaman_unit_id = pu.id
     WHERE p.status = 'dipinjam'
       AND pu.diserahkan_at IS NOT NULL
       AND pu.dibatalkan_at IS NULL
       AND dk.id IS NULL
       $scope
     ORDER BY p.batas_kembali, p.id, ua.kode_unit"
);

$query->execute($params);
$unitDipinjam = $query->fetchAll();

/*
 * Riwayat pengembalian.
 */
$query = $pdo->prepare(
    "SELECT k.dikembalikan_at,
            p.kode_pengajuan,
            u.nama AS peminjam,
            petugas.nama AS petugas,
            a.nama AS nama_alat,
            ua.kode_unit,
            dk.kondisi_akhir,
            dk.kelengkapan_akhir,
            dk.catatan
     FROM detail_pengembalian dk
     JOIN pengembalian k
         ON k.id = dk.pengembalian_id
     JOIN pengajuan p
         ON p.id = k.pengajuan_id
     JOIN users u
         ON u.id = p.user_id
     JOIN users petugas
         ON petugas.id = k.diterima_oleh
     JOIN peminjaman_unit pu
         ON pu.id = dk.peminjaman_unit_id
     JOIN unit_alat ua
         ON ua.id = pu.unit_alat_id
     JOIN alat a
         ON a.id = ua.alat_id
     WHERE 1 = 1 $scope
     ORDER BY k.dikembalikan_at DESC, dk.id DESC
     LIMIT 50"
);

$query->execute($params);
$riwayat = $query->fetchAll();

$labelKondisi = [
    'baik' => 'Baik',
    'rusak_ringan' => 'Rusak ringan',
    'rusak_berat' => 'Rusak berat',
];
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Pengembalian | MEDIRA</title>

    <script src="assets/js/dashboard.js?v=<?= filemtime(__DIR__ . '/assets/js/dashboard.js') ?>"></script>

    <link rel="stylesheet" href="assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/assets/css/dashboard.css') ?>">
    <link rel="stylesheet"
        href="assets/css/pengembalian.css?v=<?= filemtime(__DIR__ . '/assets/css/pengembalian.css') ?>">
</head>

<body class="page-pengembalian">
    <?php require __DIR__ . '/includes/sidebar.php'; ?>

    <div class="workspace">
        <?php require __DIR__ . '/includes/topbar.php'; ?>

        <main>
            <span class="eyebrow">PENGEMBALIAN MEDIRA</span>

            <h1>Pengembalian Alat</h1>

            <p class="muted">
                <?= $isAdmin
                    ? 'Periksa kondisi alat dan catat pengembaliannya.'
                    : 'Pantau alat yang belum kembali dan riwayat pengembalian kamu.' ?>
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

            <section class="panel">
                <div class="panel-heading">
                    <h2>Unit belum dikembalikan</h2>

                    <p class="muted">
                        <?= count($unitDipinjam) ?> unit sedang dipinjam.
                    </p>
                </div>

                <?php if (!$unitDipinjam): ?>
                    <div class="empty">
                        Belum ada unit yang menunggu pengembalian.
                    </div>
                <?php else: ?>
                    <?php foreach ($unitDipinjam as $item): ?>
                        <?php
                        $terlambat = $item['batas_kembali']
                            < date('Y-m-d');
                        ?>

                        <article class="unit-item">
                            <div class="unit-heading">
                                <div>
                                    <p class="unit-name">
                                        <?= e($item['nama_alat']) ?>
                                    </p>

                                    <span class="code">
                                        <?= e($item['kode_unit']) ?>
                                    </span>
                                </div>

                                <span class="badge <?= $terlambat ? 'late' : '' ?>">
                                    <?= $terlambat ? 'Terlambat' : 'Dipinjam' ?>
                                </span>
                            </div>

                            <div class="meta">
                                Pengajuan:
                                <?= e($item['kode_pengajuan']) ?><br>

                                <?php if ($isAdmin): ?>
                                    Peminjam:
                                    <?= e($item['peminjam']) ?><br>
                                <?php endif; ?>

                                Batas kembali:
                                <?= date(
                                    'd/m/Y',
                                    strtotime($item['batas_kembali'])
                                ) ?><br>

                                Kondisi awal:
                                <?= e(
                                    $labelKondisi[$item['kondisi_awal']]
                                    ?? 'Belum dicatat'
                                ) ?><br>

                                Kelengkapan awal:
                                <?= e(
                                    $item['kelengkapan_awal']
                                    ?: 'Belum dicatat'
                                ) ?>
                            </div>

                            <?php if ($isAdmin): ?>
                                <details>
                                    <summary>
                                        Catat pengembalian
                                    </summary>

                                    <form class="return-form" method="post" action="pengembalian.php">
                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                                        <input type="hidden" name="pengajuan_id" value="<?= (int) $item['pengajuan_id'] ?>">

                                        <input type="hidden" name="peminjaman_unit_id"
                                            value="<?= (int) $item['peminjaman_unit_id'] ?>">

                                        <div class="field-grid">
                                            <div class="field">
                                                <label for="kondisi-<?= (int) $item['peminjaman_unit_id'] ?>">
                                                    Kondisi saat kembali
                                                </label>

                                                <select id="kondisi-<?= (int) $item['peminjaman_unit_id'] ?>" name="kondisi"
                                                    required>
                                                    <option value="">
                                                        Pilih hasil pemeriksaan
                                                    </option>

                                                    <option value="baik">
                                                        Baik
                                                    </option>

                                                    <option value="rusak_ringan">
                                                        Rusak ringan
                                                    </option>

                                                    <option value="rusak_berat">
                                                        Rusak berat
                                                    </option>
                                                </select>
                                            </div>

                                            <div class="field">
                                                <label for="kelengkapan-<?= (int) $item['peminjaman_unit_id'] ?>">
                                                    Kelengkapan saat kembali
                                                </label>

                                                <textarea id="kelengkapan-<?= (int) $item['peminjaman_unit_id'] ?>"
                                                    name="kelengkapan" maxlength="1000"
                                                    placeholder="Contoh: alat dan tas kembali lengkap"></textarea>
                                            </div>
                                        </div>

                                        <div class="field">
                                            <label for="catatan-<?= (int) $item['peminjaman_unit_id'] ?>">
                                                Catatan pemeriksaan
                                            </label>

                                            <textarea id="catatan-<?= (int) $item['peminjaman_unit_id'] ?>" name="catatan"
                                                maxlength="2000" placeholder="Catatan kondisi atau kerusakan jika ada"></textarea>
                                        </div>

                                        <p class="muted" style="margin-bottom: 15px;">
                                            Pilih kondisi baik hanya jika unit
                                            layak tersedia kembali.
                                            Unit rusak akan masuk perawatan.
                                        </p>

                                        <button class="button" type="submit">
                                            Simpan pengembalian
                                        </button>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>

            <section class="panel">
                <div class="panel-heading">
                    <h2>Riwayat pengembalian</h2>

                    <p class="muted">
                        Maksimal 50 pengembalian unit terbaru.
                    </p>
                </div>

                <?php if (!$riwayat): ?>
                    <div class="empty">
                        Belum ada riwayat pengembalian.
                    </div>
                <?php else: ?>
                    <div class="wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>TANGGAL KEMBALI</th>
                                    <th>ALAT / KODE UNIT</th>
                                    <th>PEMINJAM</th>
                                    <th>KONDISI</th>
                                    <th>PEMERIKSAAN</th>
                                    <th>PETUGAS</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($riwayat as $item): ?>
                                    <tr>
                                        <td>
                                            <?= date(
                                                'd/m/Y H:i',
                                                strtotime($item['dikembalikan_at'])
                                            ) ?>

                                            <small>
                                                <?= e($item['kode_pengajuan']) ?>
                                            </small>
                                        </td>

                                        <td>
                                            <?= e($item['nama_alat']) ?>

                                            <small>
                                                <?= e($item['kode_unit']) ?>
                                            </small>
                                        </td>

                                        <td>
                                            <?= e($item['peminjam']) ?>
                                        </td>

                                        <td>
                                            <span class="condition-badge <?= e($item['kondisi_akhir']) ?>">
                                                <?= e(
                                                    $labelKondisi[$item['kondisi_akhir']]
                                                    ?? $item['kondisi_akhir']
                                                ) ?>
                                            </span>
                                        </td>

                                        <td class="note">
                                            <?= e(
                                                $item['kelengkapan_akhir']
                                                ?: 'Tanpa keterangan kelengkapan'
                                            ) ?>

                                            <?php if ($item['catatan']): ?>
                                                <small>
                                                    <?= e($item['catatan']) ?>
                                                </small>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <?= e($item['petugas']) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <footer>
                © <?= date('Y') ?> MEDIRA · Sistem Peminjaman Alat Medis
            </footer>
        </main>
    </div>


</body>

</html>