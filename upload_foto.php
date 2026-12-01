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

function kembali(string $pesan, bool $berhasil = false): never
{
    $_SESSION[
        $berhasil ? 'profil_sukses' : 'profil_error'
    ] = $pesan;

    header('Location: profil.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Gunakan formulir unggah foto.');
}

$userId = $_SESSION['user']['id'] ?? null;

if (!$userId) {
    header('Location: login.php');
    exit;
}

$query = $pdo->prepare(
    'SELECT id, aktif, email_verified_at, role
     FROM users WHERE id = ? LIMIT 1'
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

$token = $_POST['csrf_token'] ?? '';

if (
    !is_string($token)
    || empty($_SESSION['csrf_token'])
    || !hash_equals($_SESSION['csrf_token'], $token)
) {
    kembali('Sesi formulir tidak valid. Pilih ulang foto dan coba lagi.');
}

if (
    !extension_loaded('gd')
    || !extension_loaded('fileinfo')
) {
    kembali('Aktifkan ekstensi GD dan Fileinfo, lalu restart server PHP.');
}

$file = $_FILES['foto'] ?? null;

if (
    !is_array($file)
    || !isset($file['error'])
    || !is_int($file['error'])
) {
    kembali('Pilih foto JPG atau PNG terlebih dahulu.');
}

if (
    in_array(
        $file['error'],
        [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE],
        true
    )
) {
    kembali('Foto terlalu besar. Maksimal 2 MB.');
}

if ($file['error'] !== UPLOAD_ERR_OK) {
    kembali('Foto belum berhasil diunggah. Pilih ulang dan coba lagi.');
}

$tmp = $file['tmp_name'] ?? '';

if (!is_string($tmp) || !is_uploaded_file($tmp)) {
    kembali('Berkas unggahan tidak valid.');
}

$ukuran = filesize($tmp);

if ($ukuran === false || $ukuran === 0 || $ukuran > 2 * 1024 * 1024) {
    kembali('Ukuran foto harus lebih dari 0 dan maksimal 2 MB.');
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
$info = @getimagesize($tmp);

if (
    !in_array($mime, ['image/jpeg', 'image/png'], true)
    || $info === false
    || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
) {
    kembali('Berkas harus berupa gambar JPG atau PNG yang valid.');
}

[$lebar, $tinggi] = $info;

if (
    $lebar < 100 || $tinggi < 100
    || $lebar > 4096 || $tinggi > 4096
) {
    kembali('Dimensi foto minimal 100 × 100 dan maksimal 4096 × 4096 piksel.');
}

$folder = __DIR__ . '/uploads/profil';

if (
    !is_dir($folder)
    && !@mkdir($folder, 0755, true)
    && !is_dir($folder)
) {
    kembali('Folder penyimpanan foto belum dapat dibuat.');
}

$namaFile = bin2hex(random_bytes(16)) . '.jpg';
$lokasiRelatif = 'uploads/profil/' . $namaFile;
$lokasiBaru = __DIR__ . '/' . $lokasiRelatif;

$sumber = null;
$hasil = null;
$sudahTersimpan = false;

try {
    $isi = file_get_contents($tmp);

    if ($isi === false) {
        throw new RuntimeException('Gagal membaca unggahan.');
    }

    $sumber = @imagecreatefromstring($isi);

    if ($sumber === false) {
        throw new RuntimeException('Gagal membuka gambar.');
    }

    $hasil = imagecreatetruecolor(400, 400);
    $putih = imagecolorallocate($hasil, 255, 255, 255);

    imagefill($hasil, 0, 0, $putih);

    $sisi = min($lebar, $tinggi);
    $x = (int) floor(($lebar - $sisi) / 2);
    $y = (int) floor(($tinggi - $sisi) / 2);

    if (
        !imagecopyresampled(
            $hasil,
            $sumber,
            0,
            0,
            $x,
            $y,
            400,
            400,
            $sisi,
            $sisi
        )
    ) {
        throw new RuntimeException('Gagal mengolah gambar.');
    }

    if (!imagejpeg($hasil, $lokasiBaru, 85)) {
        throw new RuntimeException('Gagal menyimpan gambar.');
    }

    $pdo->beginTransaction();

    // Kunci akun supaya unggahan bersamaan tidak bertabrakan.
    $query = $pdo->prepare(
        'SELECT foto_profil FROM users WHERE id = ? FOR UPDATE'
    );

    $query->execute([$akun['id']]);
    $dataLama = $query->fetch();

    if (!$dataLama) {
        throw new RuntimeException('Akun tidak ditemukan.');
    }

    $update = $pdo->prepare(
        'UPDATE users SET foto_profil = ? WHERE id = ?'
    );

    $update->execute([$lokasiRelatif, $akun['id']]);

    $pdo->commit();
    $sudahTersimpan = true;

    // Hapus foto sebelumnya hanya jika namanya berasal dari sistem ini.
    $fotoLama = $dataLama['foto_profil'];

    if (
        is_string($fotoLama)
        && preg_match(
            '~^uploads/profil/[a-f0-9]{32}\.jpg$~D',
            $fotoLama
        )
    ) {
        $pathLama = __DIR__ . '/' . $fotoLama;

        if (is_file($pathLama)) {
            @unlink($pathLama);
        }
    }
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if (!$sudahTersimpan && is_file($lokasiBaru)) {
        @unlink($lokasiBaru);
    }

    error_log('Unggah foto MEDIRA: ' . $exception->getMessage());

    kembali('Foto belum dapat disimpan. Periksa format dan coba lagi.');
} finally {
    // Objek gambar dilepas otomatis oleh PHP.
    unset($sumber, $hasil);
}

kembali('Foto profil berhasil diperbarui.', true);