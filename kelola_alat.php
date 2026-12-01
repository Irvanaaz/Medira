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

function textLength(string $value): int
{
    return function_exists('mb_strlen')
        ? mb_strlen($value, 'UTF-8')
        : strlen($value);
}

function postText(string $key): string
{
    return is_string($_POST[$key] ?? null)
        ? trim($_POST[$key])
        : '';
}

function rupiah(mixed $nilai): string
{
    return 'Rp' . number_format((float) $nilai, 0, ',', '.');
}

/*
 * Harga menggunakan rupiah bulat.
 * Maksimal Rp9.999.999.999 sesuai kapasitas DECIMAL(12,2).
 */
function validasiTarif(string $nilai): string
{
    if (!preg_match('/^[0-9]{1,10}$/D', $nilai)) {
        throw new InvalidArgumentException(
            'Tarif harus berupa angka rupiah tanpa titik atau koma. '
            . 'Contoh: 15000.'
        );
    }

    $angka = ltrim($nilai, '0');

    return ($angka === '' ? '0' : $angka) . '.00';
}

function kodeAwalan(string $nama): string
{
    $nama = trim($nama);

    if (function_exists('iconv')) {
        $hasil = @iconv(
            'UTF-8',
            'ASCII//TRANSLIT//IGNORE',
            $nama
        );

        if ($hasil !== false) {
            $nama = $hasil;
        }
    }

    $huruf = strtoupper(
        preg_replace('/[^A-Za-z]/', '', $nama) ?? ''
    );

    if (strlen($huruf) < 3) {
        throw new InvalidArgumentException(
            'Nama alat harus memiliki minimal tiga huruf.'
        );
    }

    return substr($huruf, 0, 3);
}

function simpanFoto(array $file): ?string
{
    $uploadError = $file['error'] ?? UPLOAD_ERR_NO_FILE;

    if ($uploadError === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (
        in_array(
            $uploadError,
            [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE],
            true
        )
    ) {
        throw new InvalidArgumentException(
            'Foto melebihi batas unggah server. Maksimal 20 MB.'
        );
    }

    if (
        $uploadError !== UPLOAD_ERR_OK
        || !is_string($file['tmp_name'] ?? null)
        || !is_uploaded_file($file['tmp_name'])
    ) {
        throw new InvalidArgumentException(
            'Foto belum berhasil diunggah. Coba pilih ulang.'
        );
    }

    if (
        !extension_loaded('gd')
        || !extension_loaded('fileinfo')
    ) {
        throw new InvalidArgumentException(
            'Aktifkan extension=gd dan extension=fileinfo pada php.ini.'
        );
    }

    $temporary = $file['tmp_name'];
    $size = filesize($temporary);
    $info = @getimagesize($temporary);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporary);

    if (!$size || $size > 20 * 1024 * 1024) {
        throw new InvalidArgumentException(
            'Foto terlalu besar. Maksimal 20 MB.'
        );
    }

    if (
        !$info
        || !in_array(
            $mime,
            ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
            true
        )
        || !in_array(
            $info[2],
            [
                IMAGETYPE_JPEG,
                IMAGETYPE_PNG,
                IMAGETYPE_WEBP,
                IMAGETYPE_GIF,
            ],
            true
        )
    ) {
        throw new InvalidArgumentException(
            'Pilih foto JPG, PNG, WebP, atau GIF yang valid.'
        );
    }

    $lebar = (int) $info[0];
    $tinggi = (int) $info[1];

    if (
        $lebar < 1
        || $tinggi < 1
        || $lebar * $tinggi > 40000000
    ) {
        throw new InvalidArgumentException(
            'Resolusi foto melebihi kemampuan server.'
        );
    }

    $folder = __DIR__ . '/uploads/alat';

    if (
        !is_dir($folder)
        && !@mkdir($folder, 0755, true)
        && !is_dir($folder)
    ) {
        throw new RuntimeException(
            'Folder penyimpanan foto tidak dapat dibuat.'
        );
    }

    $bytes = file_get_contents($temporary);

    $gambar = $bytes !== false
        ? @imagecreatefromstring($bytes)
        : false;

    if (!$gambar) {
        throw new InvalidArgumentException(
            'Foto tidak dapat diproses. Coba foto lain.'
        );
    }

    $kanvas = imagecreatetruecolor(800, 800);

    if (!$kanvas) {
        throw new RuntimeException(
            'Foto tidak dapat diproses oleh server.'
        );
    }

    $putih = imagecolorallocate($kanvas, 255, 255, 255);
    imagefill($kanvas, 0, 0, $putih);

    $skala = min(800 / $lebar, 800 / $tinggi);
    $lebarBaru = max(1, (int) round($lebar * $skala));
    $tinggiBaru = max(1, (int) round($tinggi * $skala));

    $x = (int) floor((800 - $lebarBaru) / 2);
    $y = (int) floor((800 - $tinggiBaru) / 2);

    if (
        !imagecopyresampled(
            $kanvas,
            $gambar,
            $x,
            $y,
            0,
            0,
            $lebarBaru,
            $tinggiBaru,
            $lebar,
            $tinggi
        )
    ) {
        throw new RuntimeException(
            'Foto tidak dapat disesuaikan.'
        );
    }

    $lokasi = 'uploads/alat/'
        . bin2hex(random_bytes(16))
        . '.jpg';

    if (!imagejpeg($kanvas, __DIR__ . '/' . $lokasi, 85)) {
        @unlink(__DIR__ . '/' . $lokasi);

        throw new RuntimeException(
            'Foto tidak dapat disimpan.'
        );
    }

    return $lokasi;
}

/* Periksa akun admin. */
$userId = $_SESSION['user']['id'] ?? null;

if (!$userId) {
    header('Location: login.php');
    exit;
}

$query = $pdo->prepare(
    'SELECT id, nama, role, aktif, email_verified_at
     FROM users
     WHERE id = ?
     LIMIT 1'
);

$query->execute([$userId]);
$user = $query->fetch();

if (
    !$user
    || !(bool) $user['aktif']
    || $user['email_verified_at'] === null
    || $user['role'] !== 'admin'
) {
    http_response_code(403);
    exit('Halaman ini hanya untuk admin aktif.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
$success = $_SESSION['stok_success'] ?? '';

unset($_SESSION['stok_success']);

/* Proses form. */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['aksi'] ?? '';
    $token = $_POST['csrf_token'] ?? '';

    $fotoBaru = null;
    $sudahCommit = false;
    $lockDidapat = false;

    try {
        if (
            !is_string($token)
            || !hash_equals($_SESSION['csrf_token'], $token)
        ) {
            throw new InvalidArgumentException(
                'Sesi tidak valid. Muat ulang halaman.'
            );
        }

        /* Tambah atau edit jenis alat dan tarifnya. */
        if ($action === 'save') {
            $alatId = validId($_POST['id'] ?? '');
            $nama = postText('nama');
            $kategoriId = validId($_POST['kategori'] ?? '');
            $deskripsi = postText('deskripsi');
            $tarif = validasiTarif(postText('tarif_per_hari'));

            if (
                $nama === ''
                || textLength($nama) > 150
                || !$kategoriId
                || textLength($deskripsi) > 5000
            ) {
                throw new InvalidArgumentException(
                    'Periksa nama, kategori, dan deskripsi.'
                );
            }

            $query = $pdo->prepare(
                'SELECT id
                 FROM kategori
                 WHERE id = ? AND aktif = 1'
            );

            $query->execute([$kategoriId]);

            if (!$query->fetch()) {
                throw new InvalidArgumentException(
                    'Kategori tidak tersedia.'
                );
            }

            $fotoBaru = simpanFoto($_FILES['foto'] ?? []);

            $pdo->beginTransaction();

            if ($alatId) {
                $query = $pdo->prepare(
                    'SELECT id
                     FROM alat
                     WHERE id = ? AND aktif = 1
                     FOR UPDATE'
                );

                $query->execute([$alatId]);

                if (!$query->fetch()) {
                    throw new InvalidArgumentException(
                        'Alat tidak ditemukan atau telah diarsipkan.'
                    );
                }

                if ($fotoBaru !== null) {
                    $query = $pdo->prepare(
                        'UPDATE alat
                         SET nama = ?,
                             kategori_id = ?,
                             deskripsi = ?,
                             tarif_per_hari = ?,
                             foto = ?
                         WHERE id = ?'
                    );

                    $query->execute([
                        $nama,
                        $kategoriId,
                        $deskripsi,
                        $tarif,
                        $fotoBaru,
                        $alatId,
                    ]);
                } else {
                    $query = $pdo->prepare(
                        'UPDATE alat
                         SET nama = ?,
                             kategori_id = ?,
                             deskripsi = ?,
                             tarif_per_hari = ?
                         WHERE id = ?'
                    );

                    $query->execute([
                        $nama,
                        $kategoriId,
                        $deskripsi,
                        $tarif,
                        $alatId,
                    ]);
                }
            } else {
                $query = $pdo->prepare(
                    'INSERT INTO alat
                        (
                            nama,
                            kategori_id,
                            deskripsi,
                            tarif_per_hari,
                            foto
                        )
                     VALUES (?, ?, ?, ?, ?)'
                );

                $query->execute([
                    $nama,
                    $kategoriId,
                    $deskripsi,
                    $tarif,
                    $fotoBaru,
                ]);

                $alatId = (int) $pdo->lastInsertId();
            }

            $pdo->commit();
            $sudahCommit = true;

            $_SESSION['stok_success'] =
                'Data alat dan tarif peminjaman berhasil disimpan.';

            header('Location: kelola_alat.php?edit=' . $alatId);
            exit;
        }

        /* Arsipkan alat. */
        if ($action === 'archive') {
            $alatId = validId($_POST['id'] ?? '');

            if (!$alatId) {
                throw new InvalidArgumentException(
                    'Alat tidak valid.'
                );
            }

            $pdo->beginTransaction();

            $query = $pdo->prepare(
                'SELECT id
                 FROM alat
                 WHERE id = ? AND aktif = 1
                 FOR UPDATE'
            );

            $query->execute([$alatId]);

            if (!$query->fetch()) {
                throw new InvalidArgumentException(
                    'Alat tidak ditemukan.'
                );
            }

            $query = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM unit_alat
                 WHERE alat_id = ?
                   AND status IN ('dipesan', 'dipinjam')"
            );

            $query->execute([$alatId]);

            if ((int) $query->fetchColumn() > 0) {
                throw new InvalidArgumentException(
                    'Alat masih dipesan atau dipinjam.'
                );
            }

            $query = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM detail_pengajuan d
                 JOIN pengajuan p ON p.id = d.pengajuan_id
                 WHERE d.alat_id = ?
                   AND p.status IN (
                       'menunggu',
                       'disetujui',
                       'dipinjam'
                   )"
            );

            $query->execute([$alatId]);

            if ((int) $query->fetchColumn() > 0) {
                throw new InvalidArgumentException(
                    'Alat masih memiliki pengajuan aktif.'
                );
            }

            $query = $pdo->prepare(
                'UPDATE alat SET aktif = 0 WHERE id = ?'
            );

            $query->execute([$alatId]);

            $query = $pdo->prepare(
                "UPDATE unit_alat
                 SET status = 'nonaktif'
                 WHERE alat_id = ?"
            );

            $query->execute([$alatId]);

            $pdo->commit();
            $sudahCommit = true;

            $_SESSION['stok_success'] =
                'Alat berhasil diarsipkan. Data dan tarif tetap tersimpan.';

            header('Location: kelola_alat.php');
            exit;
        }

        /* Aktifkan kembali alat dari arsip. */
        if ($action === 'restore') {
            $alatId = validId($_POST['id'] ?? '');

            if (!$alatId) {
                throw new InvalidArgumentException(
                    'Alat tidak valid.'
                );
            }

            $pdo->beginTransaction();

            $query = $pdo->prepare(
                'SELECT id
                 FROM alat
                 WHERE id = ? AND aktif = 0
                 FOR UPDATE'
            );

            $query->execute([$alatId]);

            if (!$query->fetch()) {
                throw new InvalidArgumentException(
                    'Alat tidak ditemukan atau sudah aktif.'
                );
            }

            $query = $pdo->prepare(
                'UPDATE alat SET aktif = 1 WHERE id = ?'
            );

            $query->execute([$alatId]);

            $pdo->commit();
            $sudahCommit = true;

            $_SESSION['stok_success'] =
                'Alat berhasil diaktifkan. Periksa setiap unit '
                . 'sebelum menjadikannya tersedia.';

            header('Location: kelola_alat.php?edit=' . $alatId);
            exit;
        }

        /* Tambah unit otomatis atau edit unit. */
        if ($action === 'unit') {
            $alatId = validId($_POST['alat_id'] ?? '');
            $unitId = validId($_POST['unit_id'] ?? '');
            $lokasiId = validId($_POST['lokasi'] ?? '');

            $kondisi = $_POST['kondisi'] ?? '';
            $status = $_POST['status'] ?? '';

            if (
                !$alatId
                || !$lokasiId
                || !in_array(
                    $kondisi,
                    ['baik', 'rusak_ringan', 'rusak_berat'],
                    true
                )
                || !in_array(
                    $status,
                    ['tersedia', 'perawatan', 'nonaktif'],
                    true
                )
                || (
                    $status === 'tersedia'
                    && $kondisi !== 'baik'
                )
            ) {
                throw new InvalidArgumentException(
                    'Periksa lokasi, kondisi, dan status. '
                    . 'Unit tersedia harus berkondisi baik.'
                );
            }

            $jumlah = 1;

            if (!$unitId) {
                $jumlahInput = $_POST['jumlah'] ?? '';

                if (
                    !is_string($jumlahInput)
                    || !preg_match(
                        '/^[1-9][0-9]{0,2}$/D',
                        $jumlahInput
                    )
                    || (int) $jumlahInput > 100
                ) {
                    throw new InvalidArgumentException(
                        'Jumlah unit harus antara 1 sampai 100.'
                    );
                }

                $jumlah = (int) $jumlahInput;

                $query = $pdo->query(
                    "SELECT GET_LOCK('medira_generate_unit', 10)"
                );

                if ((int) $query->fetchColumn() !== 1) {
                    throw new RuntimeException(
                        'Sistem sedang sibuk.'
                    );
                }

                $lockDidapat = true;
            }

            $pdo->beginTransaction();

            $query = $pdo->prepare(
                'SELECT id, nama
                 FROM alat
                 WHERE id = ? AND aktif = 1
                 FOR UPDATE'
            );

            $query->execute([$alatId]);
            $alat = $query->fetch();

            if (!$alat) {
                throw new InvalidArgumentException(
                    'Alat tidak tersedia.'
                );
            }

            $query = $pdo->prepare(
                'SELECT id
                 FROM lokasi
                 WHERE id = ? AND aktif = 1'
            );

            $query->execute([$lokasiId]);

            if (!$query->fetch()) {
                throw new InvalidArgumentException(
                    'Lokasi tidak tersedia.'
                );
            }

            if ($unitId) {
                $query = $pdo->prepare(
                    'SELECT id, status
                     FROM unit_alat
                     WHERE id = ? AND alat_id = ?
                     FOR UPDATE'
                );

                $query->execute([$unitId, $alatId]);
                $unitLama = $query->fetch();

                if (!$unitLama) {
                    throw new InvalidArgumentException(
                        'Unit tidak ditemukan.'
                    );
                }

                if (
                    in_array(
                        $unitLama['status'],
                        ['dipesan', 'dipinjam'],
                        true
                    )
                ) {
                    throw new InvalidArgumentException(
                        'Unit dipesan atau dipinjam tidak dapat diubah.'
                    );
                }

                $query = $pdo->prepare(
                    'UPDATE unit_alat
                     SET lokasi_id = ?,
                         kondisi = ?,
                         status = ?
                     WHERE id = ? AND alat_id = ?'
                );

                $query->execute([
                    $lokasiId,
                    $kondisi,
                    $status,
                    $unitId,
                    $alatId,
                ]);

                $pesan = 'Unit berhasil diperbarui. '
                    . 'Kode unit tetap sama.';
            } else {
                $awalan = kodeAwalan($alat['nama']);

                $query = $pdo->prepare(
                    'SELECT MAX(
                        CAST(SUBSTRING(kode_unit, 5) AS UNSIGNED)
                     )
                     FROM unit_alat
                     WHERE kode_unit REGEXP ?'
                );

                $query->execute([
                    '^' . $awalan . '-[0-9]+$',
                ]);

                $nomorTerakhir = (int) (
                    $query->fetchColumn() ?: 0
                );

                if ($nomorTerakhir > 999999999 - $jumlah) {
                    throw new RuntimeException(
                        'Batas nomor unit sudah tercapai.'
                    );
                }

                $query = $pdo->prepare(
                    'INSERT INTO unit_alat
                        (
                            alat_id,
                            kode_unit,
                            lokasi_id,
                            kondisi,
                            status
                        )
                     VALUES (?, ?, ?, ?, ?)'
                );

                $kodeDibuat = [];

                for ($i = 1; $i <= $jumlah; $i++) {
                    $kode = $awalan . '-' . str_pad(
                        (string) ($nomorTerakhir + $i),
                        3,
                        '0',
                        STR_PAD_LEFT
                    );

                    $query->execute([
                        $alatId,
                        $kode,
                        $lokasiId,
                        $kondisi,
                        $status,
                    ]);

                    $kodeDibuat[] = $kode;
                }

                $pesan = $jumlah . ' unit berhasil ditambahkan. '
                    . 'Kode: ' . implode(', ', $kodeDibuat) . '.';
            }

            $pdo->commit();
            $sudahCommit = true;

            $_SESSION['stok_success'] = $pesan;

            if ($lockDidapat) {
                $pdo->query(
                    "SELECT RELEASE_LOCK('medira_generate_unit')"
                );

                $lockDidapat = false;
            }

            header('Location: kelola_alat.php?edit=' . $alatId);
            exit;
        }

        throw new InvalidArgumentException(
            'Permintaan tidak dikenali.'
        );
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if (
            $fotoBaru
            && !$sudahCommit
            && is_file(__DIR__ . '/' . $fotoBaru)
        ) {
            @unlink(__DIR__ . '/' . $fotoBaru);
        }

        if ($exception instanceof InvalidArgumentException) {
            $error = $exception->getMessage();
        } elseif (
            $exception instanceof PDOException
            && $exception->getCode() === '23000'
        ) {
            $error = 'Kode unit sudah digunakan atau data terkait '
                . 'tidak valid. Muat ulang lalu coba lagi.';
        } else {
            error_log(
                'MEDIRA stok: ' . $exception->getMessage()
            );

            $error = 'Data belum dapat disimpan. '
                . 'Periksa log server jika masalah berlanjut.';
        }
    } finally {
        if ($lockDidapat) {
            try {
                $pdo->query(
                    "SELECT RELEASE_LOCK('medira_generate_unit')"
                );
            } catch (Throwable $exception) {
                error_log(
                    'Gagal melepas kunci unit: '
                    . $exception->getMessage()
                );
            }
        }
    }
}

/* Ambil data alat dan unit. */
$editId = validId(
    $_GET['edit']
    ?? $_POST['id']
    ?? $_POST['alat_id']
    ?? ''
);

$editing = null;
$units = [];

if ($editId) {
    $query = $pdo->prepare(
        'SELECT *
         FROM alat
         WHERE id = ? AND aktif = 1'
    );

    $query->execute([$editId]);
    $editing = $query->fetch();

    if ($editing) {
        $query = $pdo->prepare(
            'SELECT u.*, l.nama AS lokasi
             FROM unit_alat u
             JOIN lokasi l ON l.id = u.lokasi_id
             WHERE u.alat_id = ?
             ORDER BY u.kode_unit'
        );

        $query->execute([$editId]);
        $units = $query->fetchAll();
    }
}

$unitEditId = validId($_GET['unit'] ?? '');
$unitEdit = null;

foreach ($units as $unit) {
    if (
        (int) $unit['id'] === $unitEditId
        && !in_array(
            $unit['status'],
            ['dipesan', 'dipinjam'],
            true
        )
    ) {
        $unitEdit = $unit;
        break;
    }
}

$categories = $pdo->query(
    'SELECT id, nama
     FROM kategori
     WHERE aktif = 1
     ORDER BY nama'
)->fetchAll();

$locations = $pdo->query(
    'SELECT id, nama
     FROM lokasi
     WHERE aktif = 1
     ORDER BY nama'
)->fetchAll();

$tools = $pdo->query(
    'SELECT a.id,
            a.nama,
            a.tarif_per_hari,
            k.nama AS kategori,
            COUNT(u.id) AS jumlah
     FROM alat a
     JOIN kategori k ON k.id = a.kategori_id
     LEFT JOIN unit_alat u ON u.alat_id = a.id
     WHERE a.aktif = 1
     GROUP BY a.id, a.nama, a.tarif_per_hari, k.nama
     ORDER BY a.nama'
)->fetchAll();

$arsipAlat = $pdo->query(
    'SELECT a.id,
            a.nama,
            a.tarif_per_hari,
            k.nama AS kategori,
            COUNT(u.id) AS jumlah
     FROM alat a
     JOIN kategori k ON k.id = a.kategori_id
     LEFT JOIN unit_alat u ON u.alat_id = a.id
     WHERE a.aktif = 0
     GROUP BY a.id, a.nama, a.tarif_per_hari, k.nama
     ORDER BY a.nama'
)->fetchAll();

/* Isi form dari data tersimpan. */
$formNama = $editing['nama'] ?? '';
$formKategori = (string) ($editing['kategori_id'] ?? '');
$formDeskripsi = $editing['deskripsi'] ?? '';

$formTarif = isset($editing['tarif_per_hari'])
    ? rtrim(
        rtrim((string) $editing['tarif_per_hari'], '0'),
        '.'
    )
    : '0';

/* Pertahankan input ketika form alat gagal disimpan. */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['aksi'] ?? '') === 'save'
    && $error !== ''
) {
    $formNama = postText('nama');
    $formKategori = postText('kategori');
    $formDeskripsi = postText('deskripsi');
    $formTarif = postText('tarif_per_hari');
}

$kondisiPilihan = [
    'baik' => 'Baik',
    'rusak_ringan' => 'Rusak ringan',
    'rusak_berat' => 'Rusak berat',
];

$statusPilihan = [
    'tersedia' => 'Tersedia',
    'perawatan' => 'Perawatan',
    'nonaktif' => 'Nonaktif',
    'dipesan' => 'Dipesan',
    'dipinjam' => 'Dipinjam',
];
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Kelola Stok | MEDIRA</title>

    <style>
        :root {
            font-family: "Segoe UI", system-ui, sans-serif;
            color: #1e293b;
            background: #f4f7f8;
            -webkit-font-smoothing: antialiased;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-size: 14px;
            line-height: 1.6;
        }

        main {
            max-width: 1280px;
            margin: auto;
            padding: 32px 24px 48px;
        }

        h1,
        h2 {
            color: #183832;
            letter-spacing: -0.5px;
        }

        h1 {
            margin: 0 0 5px;
            font-size: 28px;
        }

        h2 {
            margin: 0 0 18px;
            font-size: 18px;
        }

        a {
            color: #0f766e;
        }

        .top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 18px;
            margin-bottom: 26px;
        }

        .eyebrow {
            margin: 0 0 6px;
            color: #0f766e;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1.8px;
        }

        .back {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 11px 16px;
            border: 1px solid #dce7e3;
            border-radius: 11px;
            background: #fff;
            text-decoration: none;
            font-weight: 600;
            white-space: nowrap;
        }

        .back:hover {
            background: #edf7f3;
        }

        .grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
            gap: 22px;
            align-items: start;
        }

        .panel {
            min-width: 0;
            margin-bottom: 22px;
            padding: 25px;
            border: 1px solid #e5ece9;
            border-radius: 18px;
            background: #fff;
            box-shadow: 0 6px 24px rgba(23, 61, 49, 0.025);
        }

        .field {
            margin-bottom: 18px;
        }

        label {
            display: block;
            margin-bottom: 7px;
            color: #334b44;
            font-weight: 600;
        }

        input:not([type="hidden"]),
        select,
        textarea {
            width: 100%;
            min-height: 44px;
            padding: 11px 13px;
            border: 1px solid #d9e3df;
            border-radius: 10px;
            background: #fff;
            color: #243e35;
            font: inherit;
            transition:
                border-color 0.18s ease,
                box-shadow 0.18s ease;
        }

        input:not([type="hidden"]):focus,
        select:focus,
        textarea:focus {
            outline: none;
            border-color: #0d9488;
            box-shadow: 0 0 0 4px rgba(13, 148, 136, 0.09);
        }

        textarea {
            min-height: 120px;
            resize: vertical;
        }

        input[type="file"] {
            padding: 8px;
            font-size: 12px;
        }

        input[type="file"]::file-selector-button {
            margin-right: 10px;
            padding: 8px 10px;
            border: 0;
            border-radius: 7px;
            background: #eaf5ef;
            color: #0f766e;
            cursor: pointer;
        }

        .price-input {
            display: flex;
            align-items: center;
            overflow: hidden;
            border: 1px solid #d9e3df;
            border-radius: 10px;
            background: #f6faf8;
        }

        .price-input:focus-within {
            border-color: #0d9488;
            box-shadow: 0 0 0 4px rgba(13, 148, 136, 0.09);
        }

        .price-input span {
            padding: 0 13px;
            color: #0f766e;
            font-weight: 700;
        }

        .price-input input {
            min-width: 0;
            border: 0;
            border-radius: 0;
        }

        .price-input input:focus {
            box-shadow: none;
        }

        .price-note {
            margin: 8px 0 0;
            color: #0f766e;
            font-size: 12px;
        }

        .muted {
            margin-top: 7px;
            color: #708090;
            font-size: 12px;
        }

        button,
        .btn {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 7px;
            min-height: 42px;
            padding: 10px 15px;
            border: 0;
            border-radius: 10px;
            background: #0f766e;
            color: #fff;
            font: inherit;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: background 0.18s ease;
        }

        button:hover,
        .btn:hover {
            background: #115e59;
        }

        .secondary {
            background: #edf6f1;
            color: #0f766e;
        }

        .secondary:hover {
            background: #deeee4;
        }

        .danger {
            background: #fff1f2;
            color: #b91c1c;
        }

        .danger:hover {
            background: #ffe4e6;
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
        }

        .alert {
            margin: 0 0 22px;
            padding: 15px 18px;
            border: 1px solid #fecaca;
            border-radius: 12px;
            background: #fff1f2;
            color: #991b1b;
            overflow-wrap: anywhere;
        }

        .ok {
            border-color: #b7e7cd;
            background: #eefbf3;
            color: #166534;
        }

        .info {
            margin: 15px 0 20px;
            padding: 14px 16px;
            border: 1px solid #cbe9dd;
            border-radius: 11px;
            background: #f0faf5;
            color: #285e4c;
            font-size: 13px;
        }

        .wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        th,
        td {
            padding: 13px 11px;
            border-bottom: 1px solid #edf1ef;
            vertical-align: middle;
        }

        th {
            background: #f8faf9;
            color: #708090;
            font-size: 11px;
            font-weight: 600;
            white-space: nowrap;
        }

        td {
            font-size: 13px;
        }

        tbody tr:last-child td {
            border-bottom: 0;
        }

        .price {
            color: #0f766e;
            font-weight: 700;
            white-space: nowrap;
        }

        .price small {
            display: block;
            color: #708090;
            font-size: 11px;
            font-weight: 400;
        }

        .badge {
            display: inline-block;
            padding: 4px 9px;
            border-radius: 7px;
            background: #f0f4f2;
            color: #52665c;
            font-size: 11px;
            white-space: nowrap;
        }

        .badge.tersedia,
        .badge.baik {
            background: #e8f6ed;
            color: #26734c;
        }

        .badge.dipesan,
        .badge.dipinjam {
            background: #edf4ff;
            color: #3565a0;
        }

        .badge.perawatan,
        .badge.rusak_ringan {
            background: #fff6e6;
            color: #946815;
        }

        .badge.rusak_berat {
            background: #fff0f1;
            color: #b34f5b;
        }

        .unit-code {
            color: #245747;
            font-family: Consolas, monospace;
            font-weight: 700;
            white-space: nowrap;
        }

        .section-divider {
            margin: 28px 0;
            border: 0;
            border-top: 1px solid #e9efec;
        }

        details {
            margin-top: 8px;
        }

        summary {
            color: #9a414d;
            font-weight: 600;
            cursor: pointer;
        }

        :focus-visible {
            outline: 3px solid #2dd4bf;
            outline-offset: 3px;
        }

        @media (max-width: 1000px) {
            .main-grid {
                grid-template-columns: 1fr;
                gap: 0;
            }
        }

        @media (max-width: 640px) {
            main {
                padding: 22px 14px 32px;
            }

            h1 {
                font-size: 24px;
            }

            .top {
                flex-direction: column;
                align-items: flex-start;
            }

            .grid {
                grid-template-columns: 1fr;
                gap: 0;
            }

            .panel {
                padding: 19px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            * {
                transition: none !important;
            }
        }
    </style>
</head>

<body>
    <main>
        <div class="top">
            <div>
                <p class="eyebrow">INVENTARIS MEDIRA</p>

                <h1>Kelola Stok Alat</h1>

                <p class="muted">
                    Kelola alat, tarif harian, dan unit inventaris.
                </p>
            </div>

            <a class="back" href="stok.php">
                ← Kembali ke katalog
            </a>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert" role="alert">
                <?= e($error) ?>
            </div>
        <?php elseif ($success !== ''): ?>
            <div class="alert ok" role="status">
                <?= e($success) ?>
            </div>
        <?php endif; ?>

        <div class="grid main-grid">
            <section class="panel">
                <h2>
                    <?= $editing ? 'Ubah alat' : 'Tambah alat' ?>
                </h2>

                <form method="post" enctype="multipart/form-data">
                    <input type="hidden" name="aksi" value="save">

                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                    <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">

                    <div class="field">
                        <label for="nama">Nama alat</label>

                        <input id="nama" name="nama" maxlength="150" value="<?= e($formNama) ?>" required>
                    </div>

                    <div class="field">
                        <label for="kategori">Kategori</label>

                        <select id="kategori" name="kategori" required>
                            <option value="">Pilih kategori</option>

                            <?php foreach ($categories as $category): ?>
                                <option value="<?= (int) $category['id'] ?>" <?= $formKategori === (string) $category['id']
                                       ? 'selected'
                                       : '' ?>>
                                    <?= e($category['nama']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="tarif_per_hari">
                            Tarif peminjaman per hari
                        </label>

                        <div class="price-input">
                            <span aria-hidden="true">Rp</span>

                            <input type="text" id="tarif_per_hari" name="tarif_per_hari" inputmode="numeric"
                                pattern="[0-9]{1,10}" maxlength="10" value="<?= e($formTarif) ?>"
                                placeholder="Contoh: 15000" aria-describedby="tarif-help tarif-preview" required>
                        </div>

                        <p class="price-note" id="tarif-preview" aria-live="polite"></p>

                        <p class="muted" id="tarif-help">
                            Isi angka tanpa titik atau koma.
                            Berlaku untuk setiap unit alat ini per hari.
                            Isi 0 jika gratis.
                        </p>
                    </div>

                    <div class="field">
                        <label for="deskripsi">Deskripsi</label>

                        <textarea id="deskripsi" name="deskripsi" maxlength="5000"><?= e($formDeskripsi) ?></textarea>
                    </div>

                    <div class="field">
                        <label for="foto">Foto alat</label>

                        <input id="foto" name="foto" type="file" accept="image/jpeg,image/png,image/webp,image/gif">

                        <p class="muted">
                            Foto disesuaikan otomatis. Mendukung JPG,
                            PNG, WebP, dan GIF hingga 20 MB.
                            Kosongkan untuk mempertahankan foto lama.
                        </p>
                    </div>

                    <div class="actions">
                        <button type="submit">
                            Simpan alat
                        </button>

                        <?php if ($editing): ?>
                            <a class="btn secondary" href="kelola_alat.php">
                                Tambah alat baru
                            </a>
                        <?php endif; ?>
                    </div>
                </form>
            </section>

            <section class="panel">
                <h2>Daftar alat</h2>

                <?php if (!$tools): ?>
                    <p class="muted">
                        Belum ada alat. Tambahkan melalui form.
                    </p>
                <?php else: ?>
                    <div class="wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Nama</th>
                                    <th>Kategori</th>
                                    <th>Tarif</th>
                                    <th>Unit</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($tools as $tool): ?>
                                    <tr>
                                        <td>
                                            <?= e($tool['nama']) ?>
                                        </td>

                                        <td>
                                            <?= e($tool['kategori']) ?>
                                        </td>

                                        <td class="price">
                                            <?= rupiah($tool['tarif_per_hari']) ?>
                                            <small>/ unit / hari</small>
                                        </td>

                                        <td>
                                            <?= (int) $tool['jumlah'] ?>
                                        </td>

                                        <td>
                                            <a href="kelola_alat.php?edit=<?= (int) $tool['id'] ?>">
                                                Kelola
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <?php if ($editing): ?>
            <section class="panel">
                <h2>Unit: <?= e($editing['nama']) ?></h2>

                <p class="muted">
                    Kode dibuat otomatis. Unit yang sedang dipesan
                    atau dipinjam tidak dapat diubah di halaman ini.
                </p>

                <div class="info">
                    Tarif alat:
                    <strong>
                        <?= rupiah($editing['tarif_per_hari']) ?>
                        / unit / hari
                    </strong>.
                    Berlaku sama untuk seluruh unit jenis alat ini.
                </div>

                <div class="wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Kode</th>
                                <th>Lokasi</th>
                                <th>Kondisi</th>
                                <th>Status</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($units as $unit): ?>
                                <tr>
                                    <td class="unit-code">
                                        <?= e($unit['kode_unit']) ?>
                                    </td>

                                    <td>
                                        <?= e($unit['lokasi']) ?>
                                    </td>

                                    <td>
                                        <span class="badge <?= e($unit['kondisi']) ?>">
                                            <?= e(
                                                $kondisiPilihan[$unit['kondisi']]
                                                ?? $unit['kondisi']
                                            ) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="badge <?= e($unit['status']) ?>">
                                            <?= e(
                                                $statusPilihan[$unit['status']]
                                                ?? $unit['status']
                                            ) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?php if (
                                            !in_array(
                                                $unit['status'],
                                                ['dipesan', 'dipinjam'],
                                                true
                                            )
                                        ): ?>
                                            <a
                                                href="kelola_alat.php?edit=<?= (int) $editing['id'] ?>&amp;unit=<?= (int) $unit['id'] ?>#form-unit">
                                                Ubah
                                            </a>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (!$units): ?>
                                <tr>
                                    <td colspan="5" class="muted">
                                        Belum ada unit. Tambahkan di bawah.
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <h2 id="form-unit" style="margin-top: 28px;">
                    <?= $unitEdit ? 'Ubah unit' : 'Tambah unit' ?>
                </h2>

                <?php if ($unitEdit): ?>
                    <div class="info">
                        Kode unit:
                        <strong><?= e($unitEdit['kode_unit']) ?></strong>.
                        Kode ini tetap sama saat data unit diubah.
                    </div>
                <?php else: ?>
                    <div class="info">
                        Kode dibuat otomatis dari tiga huruf pertama
                        nama alat. Contoh: Stetoskop → STE-001.
                    </div>
                <?php endif; ?>

                <form method="post">
                    <input type="hidden" name="aksi" value="unit">

                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                    <input type="hidden" name="alat_id" value="<?= (int) $editing['id'] ?>">

                    <input type="hidden" name="unit_id" value="<?= (int) ($unitEdit['id'] ?? 0) ?>">

                    <div class="grid">
                        <?php if (!$unitEdit): ?>
                            <div class="field">
                                <label for="jumlah">Jumlah unit</label>

                                <input type="number" id="jumlah" name="jumlah" value="1" min="1" max="100" step="1" required>

                                <p class="muted">
                                    Maksimal 100 unit sekali tambah.
                                </p>
                            </div>
                        <?php endif; ?>

                        <div class="field">
                            <label for="lokasi">Lokasi</label>

                            <select id="lokasi" name="lokasi" required>
                                <option value="">Pilih lokasi</option>

                                <?php foreach ($locations as $location): ?>
                                    <option value="<?= (int) $location['id'] ?>" <?= $unitEdit
                                           && (int) $unitEdit['lokasi_id']
                                           === (int) $location['id']
                                           ? 'selected'
                                           : '' ?>>
                                        <?= e($location['nama']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="field">
                            <label for="kondisi">Kondisi</label>

                            <select id="kondisi" name="kondisi" required>
                                <?php foreach ($kondisiPilihan as $value => $label): ?>
                                    <option value="<?= e($value) ?>" <?= ($unitEdit['kondisi'] ?? 'baik') === $value
                                          ? 'selected'
                                          : '' ?>>
                                        <?= e($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="field">
                            <label for="status">Status</label>

                            <select id="status" name="status" required>
                                <?php foreach (
                                    [
                                        'tersedia' => 'Tersedia',
                                        'perawatan' => 'Perawatan',
                                        'nonaktif' => 'Nonaktif',
                                    ] as $value => $label
                                ): ?>
                                    <option value="<?= e($value) ?>" <?= ($unitEdit['status'] ?? 'tersedia') === $value
                                          ? 'selected'
                                          : '' ?>>
                                        <?= e($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="actions">
                        <button type="submit">
                            <?= $unitEdit ? 'Simpan perubahan' : 'Tambah unit' ?>
                        </button>

                        <?php if ($unitEdit): ?>
                            <a class="btn secondary" href="kelola_alat.php?edit=<?= (int) $editing['id'] ?>#form-unit">
                                Batal ubah
                            </a>
                        <?php endif; ?>
                    </div>
                </form>

                <hr class="section-divider">

                <details>
                    <summary>Arsipkan alat</summary>

                    <p class="muted">
                        Alat dan unit dinonaktifkan.
                        Riwayat transaksi serta tarif tetap tersimpan.
                    </p>

                    <form method="post">
                        <input type="hidden" name="aksi" value="archive">

                        <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">

                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                        <button class="danger" type="submit">
                            Arsipkan alat ini
                        </button>
                    </form>
                </details>
            </section>
        <?php endif; ?>

        <section class="panel">
            <h2>Arsip alat</h2>

            <p class="muted">
                Alat yang diarsipkan tidak tampil di katalog.
                Kamu dapat mengaktifkannya kembali di sini.
            </p>

            <?php if (!$arsipAlat): ?>
                <p class="muted">
                    Belum ada alat yang diarsipkan.
                </p>
            <?php else: ?>
                <div class="wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Nama alat</th>
                                <th>Kategori</th>
                                <th>Tarif</th>
                                <th>Jumlah unit</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($arsipAlat as $alatArsip): ?>
                                <tr>
                                    <td>
                                        <?= e($alatArsip['nama']) ?>
                                    </td>

                                    <td>
                                        <?= e($alatArsip['kategori']) ?>
                                    </td>

                                    <td class="price">
                                        <?= rupiah($alatArsip['tarif_per_hari']) ?>
                                        <small>/ unit / hari</small>
                                    </td>

                                    <td>
                                        <?= (int) $alatArsip['jumlah'] ?>
                                    </td>

                                    <td>
                                        <form method="post">
                                            <input type="hidden" name="aksi" value="restore">

                                            <input type="hidden" name="id" value="<?= (int) $alatArsip['id'] ?>">

                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                                            <button type="submit">
                                                Aktifkan kembali
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <script>
        const tarifInput = document.getElementById('tarif_per_hari');
        const tarifPreview = document.getElementById('tarif-preview');

        const formatRupiah = new Intl.NumberFormat('id-ID', {
            style: 'currency',
            currency: 'IDR',
            maximumFractionDigits: 0
        });

        function tampilkanTarif() {
            const nilai = tarifInput.value.trim();

            if (!/^[0-9]{1,10}$/.test(nilai)) {
                tarifPreview.textContent = '';
                return;
            }

            const tarif = Number(nilai);

            tarifPreview.textContent = tarif === 0
                ? 'Gratis — tanpa biaya peminjaman.'
                : `${formatRupiah.format(tarif)} / unit / hari`;
        }

        tarifInput.addEventListener('input', tampilkanTarif);
        tampilkanTarif();
    </script>
</body>

</html>