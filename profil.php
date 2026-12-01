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
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function simpanFoto(PDO $pdo, int $userId): void
{
    if (!extension_loaded('gd') || !extension_loaded('fileinfo')) {
        throw new InvalidArgumentException(
            'Aktifkan extension=gd dan extension=fileinfo di php.ini, lalu restart server PHP.'
        );
    }
    $file = $_FILES['foto'] ?? null;
    if (!is_array($file) || !is_int($file['error'] ?? null)) {
        throw new InvalidArgumentException('Pilih foto JPG atau PNG maksimal 2 MB.');
    }
    if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new InvalidArgumentException('Foto terlalu besar. Maksimal 2 MB.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Unggahan belum berhasil. Pilih ulang foto.');
    }
    $tmp = $file['tmp_name'] ?? '';
    if (!is_string($tmp) || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Berkas unggahan tidak valid.');
    }
    $size = filesize($tmp);
    if ($size === false || $size < 1 || $size > 2097152) {
        throw new InvalidArgumentException('Ukuran foto maksimal 2 MB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $info = @getimagesize($tmp);
    if (
        !in_array($mime, ['image/jpeg', 'image/png'], true)
        || $info === false
        || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
    ) {
        throw new InvalidArgumentException('Berkas harus berupa foto JPG atau PNG yang valid.');
    }
    [$width, $height] = $info;
    if ($width < 100 || $height < 100 || $width > 4096 || $height > 4096) {
        throw new InvalidArgumentException('Ukuran gambar minimal 100 × 100 dan maksimal 4096 × 4096 piksel.');
    }
    $folder = __DIR__ . '/uploads/profil';
    if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
        throw new RuntimeException('Folder foto tidak dapat dibuat.');
    }
    $relative = 'uploads/profil/' . bin2hex(random_bytes(16)) . '.jpg';
    $path = __DIR__ . '/' . $relative;
    $committed = false;
    try {
        $bytes = file_get_contents($tmp);
        if ($bytes === false) {
            throw new RuntimeException('Foto tidak dapat dibaca.');
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new InvalidArgumentException('Gambar tidak dapat diproses. Pilih foto lain.');
        }
        $target = imagecreatetruecolor(400, 400);
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        $side = min($width, $height);
        if (
            !imagecopyresampled(
                $target,
                $source,
                0,
                0,
                (int) floor(($width - $side) / 2),
                (int) floor(($height - $side) / 2),
                400,
                400,
                $side,
                $side
            ) || !imagejpeg($target, $path, 85)
        ) {
            throw new RuntimeException('Gagal menyimpan gambar.');
        }
        unset($source, $target);
        $pdo->beginTransaction();
        $query = $pdo->prepare('SELECT foto_profil FROM users WHERE id = ? FOR UPDATE');
        $query->execute([$userId]);
        $old = $query->fetch();
        if (!$old) {
            throw new RuntimeException('Akun tidak ditemukan.');
        }
        $query = $pdo->prepare('UPDATE users SET foto_profil = ? WHERE id = ?');
        $query->execute([$relative, $userId]);
        $pdo->commit();
        $committed = true;
        if (
            is_string($old['foto_profil'])
            && preg_match('~^uploads/profil/[a-f0-9]{32}\.jpg$~D', $old['foto_profil'])
        ) {
            $oldPath = __DIR__ . '/' . $old['foto_profil'];
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (!$committed && is_file($path)) {
            @unlink($path);
        }
        throw $exception;
    }
}
$userId = $_SESSION['user']['id'] ?? null;
if (!$userId) {
    header('Location: login.php');
    exit;
}
$query = $pdo->prepare(
    'SELECT id, nama, email, nomor_hp, foto_profil, role, aktif,
        email_verified_at, password_hash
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
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$error = $_SESSION['profil_error'] ?? '';
unset($_SESSION['profil_error']);
$sukses = $_SESSION['profil_sukses'] ?? '';
unset($_SESSION['profil_sukses']);
$nama = $akun['nama'];
$nomorHp = $akun['nomor_hp'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $aksi = $_POST['aksi'] ?? '';
    if (
        !is_string($token)
        || !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        $error = empty($_POST) && !empty($_SERVER['CONTENT_LENGTH'])
            ? 'Unggahan terlalu besar. Pilih foto maksimal 2 MB.'
            : 'Sesi formulir tidak valid. Muat ulang halaman.';
    } elseif ($aksi === 'foto') {
        try {
            simpanFoto($pdo, (int) $akun['id']);
            $_SESSION['profil_sukses'] = 'Foto profil berhasil diperbarui.';
            header('Location: profil.php');
            exit;
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Unggah foto MEDIRA: ' . $exception->getMessage());
            $error = 'Foto belum dapat disimpan. Periksa log PHP.';
        }
    } elseif ($aksi === 'profil') {
        $nama = is_string($_POST['nama'] ?? null)
            ? trim($_POST['nama'])
            : '';
        $nomorHp = is_string($_POST['nomor_hp'] ?? null)
            ? trim($_POST['nomor_hp'])
            : '';
        $panjangNama = function_exists('mb_strlen')
            ? mb_strlen($nama)
            : strlen($nama);
        if ($nama === '' || $panjangNama > 100) {
            $error = 'Nama wajib diisi dan maksimal 100 karakter.';
        } elseif (!preg_match('/^\+?[0-9]{8,15}$/', $nomorHp)) {
            $error = 'Nomor HP harus 8–15 angka, boleh diawali tanda +.';
        } else {
            try {
                $update = $pdo->prepare(
                    'UPDATE users SET nama = ?, nomor_hp = ? WHERE id = ?'
                );
                $update->execute([$nama, $nomorHp, $akun['id']]);
                $_SESSION['user']['nama'] = $nama;
                $_SESSION['profil_sukses'] = 'Profil berhasil diperbarui.';
                header('Location: profil.php');
                exit;
            } catch (PDOException $exception) {
                error_log('Update profil MEDIRA: ' . $exception->getMessage());
                $error = 'Profil belum dapat disimpan. Coba lagi nanti.';
            }
        }
    } elseif ($aksi === 'password') {
        $lama = $_POST['password_lama'] ?? '';
        $baru = $_POST['password_baru'] ?? '';
        $konfirmasi = $_POST['konfirmasi_password'] ?? '';
        // Pembatasan sederhana per sesi untuk pengembangan lokal.
        $sekarang = time();
        $percobaan = $_SESSION['password_attempts'] ?? [];
        $percobaan = array_values(array_filter(
            $percobaan,
            static fn($waktu) => $waktu > $sekarang - 300
        ));
        $_SESSION['password_attempts'] = $percobaan;
        if (
            !is_string($lama)
            || !is_string($baru)
            || !is_string($konfirmasi)
        ) {
            $error = 'Isi formulir password dengan benar.';
        } elseif (count($percobaan) >= 5) {
            $error = 'Terlalu banyak percobaan. Coba lagi dalam 5 menit.';
        } elseif (!password_verify($lama, $akun['password_hash'])) {
            $_SESSION['password_attempts'][] = $sekarang;
            $error = 'Password saat ini tidak sesuai.';
        } elseif (strlen($baru) < 12 || strlen($baru) > 72) {
            $error = 'Password baru harus sepanjang 12–72 byte.';
        } elseif ($baru !== $konfirmasi) {
            $error = 'Konfirmasi password baru tidak cocok.';
        } elseif (password_verify($baru, $akun['password_hash'])) {
            $error = 'Gunakan password baru yang berbeda dari sebelumnya.';
        } else {
            try {
                $hash = password_hash($baru, PASSWORD_DEFAULT);
                // Ganti password dan batalkan tautan reset yang belum digunakan.
                $pdo->beginTransaction();
                $update = $pdo->prepare(
                    'UPDATE users SET password_hash = ?
                     WHERE id = ? AND password_hash = ?'
                );
                $update->execute([
                    $hash,
                    $akun['id'],
                    $akun['password_hash'],
                ]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('Password berubah bersamaan.');
                }
                $tokenReset = $pdo->prepare(
                    "UPDATE auth_tokens SET used_at = NOW()
                     WHERE user_id = ?
                       AND jenis = 'reset_password'
                       AND used_at IS NULL"
                );
                $tokenReset->execute([$akun['id']]);
                $pdo->commit();
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['profil_sukses'] = 'Password berhasil diperbarui.';
                unset($_SESSION['password_attempts']);
                header('Location: profil.php');
                exit;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Ganti password MEDIRA: ' . $exception->getMessage());
                $error = 'Password belum dapat diubah. Muat ulang dan coba lagi.';
            }
        }
    } else {
        $error = 'Permintaan tidak dikenali.';
    }
}
$fotoProfil = '';
if (
    is_string($akun['foto_profil'] ?? null)
    && preg_match('~^uploads/profil/[a-f0-9]{32}\.jpg$~D', $akun['foto_profil'])
    && is_file(__DIR__ . '/' . $akun['foto_profil'])
) {
    $fotoProfil = $akun['foto_profil'];
}
$admin = $akun['role'] === 'admin';
$inisial = function_exists('mb_substr')
    ? mb_strtoupper(mb_substr($akun['nama'], 0, 1))
    : strtoupper(substr($akun['nama'], 0, 1));
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengaturan Profil | MEDIRA</title>
    <style>
        :root {
            font-family: "Segoe UI", system-ui, sans-serif;
            color: #1e293b;
            background: #f5f7fb;
            -webkit-font-smoothing: antialiased;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
        }

        button,
        input {
            font: inherit;
        }

        button,
        summary {
            cursor: pointer;
        }

        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: 230px;
            padding: 30px 18px;
            border-right: 1px solid #e5eaf0;
            background: white;
        }

        .brand {
            padding: 0 14px;
            color: #0f766e;
            font-size: 25px;
            font-weight: 800;
            letter-spacing: -1px;
        }

        .brand small {
            display: block;
            margin-top: 5px;
            color: #64748b;
            font-size: 10px;
            font-weight: 400;
            letter-spacing: 0;
        }

        .menu-title {
            margin: 36px 14px 12px;
            color: #94a3b8;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.5px;
        }

        nav {
            display: grid;
            gap: 7px;
        }

        .nav-item {
            padding: 13px 14px;
            border-radius: 10px;
            color: #64748b;
            text-decoration: none;
            font-size: 13px;
        }

        .nav-item:hover {
            background: #e9f6f3;
            color: #0f766e;
        }

        .workspace {
            margin-left: 230px;
        }

        .topbar {
            min-height: 80px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            padding: 16px 34px;
            border-bottom: 1px solid #e5eaf0;
            background: white;
        }

        .breadcrumb {
            color: #64748b;
            font-size: 12px;
        }

        .breadcrumb strong {
            color: #334155;
        }

        .account-menu {
            position: relative;
        }

        .account-menu summary {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 5px 8px;
            border-radius: 10px;
            list-style: none;
        }

        summary::-webkit-details-marker {
            display: none;
        }

        .account-menu summary:hover {
            background: #f8fafc;
        }

        .avatar {
            display: grid;
            place-items: center;
            width: 37px;
            height: 37px;
            border-radius: 50%;
            background: #e9f6f3;
            color: #0f766e;
            font-weight: 700;
        }

        .user-name {
            font-size: 13px;
            font-weight: 600;
        }

        .user-role {
            display: block;
            margin-top: 2px;
            color: #64748b;
            font-size: 11px;
        }

        .dropdown {
            position: absolute;
            top: calc(100% + 10px);
            right: 0;
            z-index: 20;
            width: 205px;
            padding: 7px;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            background: white;
            box-shadow: 0 14px 35px #0f172a15;
        }

        .dropdown a,
        .dropdown button {
            display: block;
            width: 100%;
            padding: 11px 12px;
            border: 0;
            border-radius: 7px;
            background: transparent;
            color: #334155;
            text-align: left;
            text-decoration: none;
            font-size: 13px;
        }

        .dropdown a:hover {
            background: #f0fdfa;
        }

        .dropdown form {
            margin-top: 5px;
            padding-top: 5px;
            border-top: 1px solid #eef2f6;
        }

        .dropdown button {
            color: #b91c1c;
        }

        .dropdown button:hover {
            background: #fff1f2;
        }

        main {
            max-width: 1200px;
            margin: auto;
            padding: 32px 34px;
        }

        h1 {
            margin: 0 0 8px;
            font-size: 27px;
            letter-spacing: -.9px;
        }

        .muted {
            margin: 0;
            color: #64748b;
            font-size: 13px;
            line-height: 1.7;
        }

        .grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            align-items: start;
            gap: 22px;
            margin-top: 26px;
        }

        .panel {
            min-width: 0;
            border: 1px solid #e5eaf0;
            border-radius: 14px;
            background: white;
            overflow: hidden;
        }

        .panel-heading {
            padding: 23px;
            border-bottom: 1px solid #f1f5f9;
        }

        h2 {
            margin: 0 0 6px;
            font-size: 16px;
        }

        .panel-body {
            padding: 23px;
        }

        .identity {
            display: flex;
            align-items: center;
            gap: 14px;
            margin-bottom: 25px;
            padding-bottom: 22px;
            border-bottom: 1px solid #f1f5f9;
        }

        .identity .avatar {
            width: 54px;
            height: 54px;
            flex-shrink: 0;
            border-radius: 15px;
            font-size: 22px;
        }

        .identity-name {
            font-size: 15px;
            font-weight: 650;
        }

        .badge {
            display: inline-block;
            margin-top: 6px;
            padding: 4px 9px;
            border-radius: 20px;
            background: #e9f6f3;
            color: #0f766e;
            font-size: 11px;
            font-weight: 600;
        }

        .field {
            margin-bottom: 20px;
        }

        label {
            display: block;
            margin-bottom: 8px;
            color: #334155;
            font-size: 13px;
            font-weight: 600;
        }

        input {
            width: 100%;
            min-height: 46px;
            padding: 11px 13px;
            border: 1px solid #cbd5e1;
            border-radius: 9px;
            background: white;
            color: #1e293b;
            font-size: 14px;
        }

        input[readonly] {
            background: #f8fafc;
            color: #64748b;
        }

        input:focus {
            outline: none;
            border-color: #0d9488;
            box-shadow: 0 0 0 4px #0d94881a;
        }

        .help {
            display: block;
            margin-top: 7px;
            color: #64748b;
            font-size: 11px;
            line-height: 1.6;
        }

        .button {
            min-height: 43px;
            padding: 11px 17px;
            border: 0;
            border-radius: 9px;
            background: #0f766e;
            color: white;
            font-size: 13px;
            font-weight: 600;
        }

        .button:hover {
            background: #115e59;
        }

        .message {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin-top: 22px;
            padding: 15px 18px;
            border: 1px solid;
            border-radius: 11px;
            font-size: 13px;
            line-height: 1.7;
            animation: alertEnter .25s ease-out;
        }

        .message strong {
            display: block;
            margin-bottom: 2px;
        }

        .message-icon {
            display: grid;
            place-items: center;
            flex-shrink: 0;
            width: 24px;
            height: 24px;
            border: 1px solid currentColor;
            border-radius: 50%;
            font-weight: 700;
        }

        .success {
            border-color: #a7f3d0;
            background: #f0fdf7;
            color: #166534;
        }

        .error {
            border-color: #fecaca;
            background: #fff5f5;
            color: #991b1b;
        }

        .show-password {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 22px;
            color: #64748b;
            font-size: 12px;
            font-weight: 400;
            cursor: pointer;
        }

        .show-password input {
            width: 16px;
            height: 16px;
            min-height: 0;
            accent-color: #0f766e;
        }

        footer {
            margin-top: 27px;
            color: #94a3b8;
            font-size: 11px;
        }

        :focus-visible {
            outline: 3px solid #2dd4bf;
            outline-offset: 3px;
        }

        @keyframes alertEnter {
            from {
                opacity: 0;
                transform: translateY(-6px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @media (max-width: 1050px) {
            .grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 760px) {
            .sidebar {
                position: static;
                width: 100%;
                padding: 20px;
                border-right: 0;
                border-bottom: 1px solid #e5eaf0;
            }

            .brand {
                padding: 0;
            }

            .menu-title {
                margin: 20px 0 10px;
            }

            nav {
                display: flex;
                overflow-x: auto;
                padding: 4px;
            }

            .nav-item {
                flex-shrink: 0;
            }

            .workspace {
                margin-left: 0;
            }

            .topbar {
                padding: 14px 18px;
            }

            main {
                padding: 26px 18px;
            }

            h1 {
                font-size: 24px;
            }
        }

        @media (max-width: 430px) {
            .breadcrumb {
                display: none;
            }

            .topbar {
                justify-content: flex-end;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .message {
                animation: none;
            }
        }

        .photo-form {
            margin-bottom: 25px;
            padding-bottom: 25px;
            border-bottom: 1px solid #f1f5f9;
        }

        .photo-preview {
            display: grid;
            place-items: center;
            width: 100px;
            height: 100px;
            margin-bottom: 20px;
            overflow: hidden;
            border: 4px solid #ffffff;
            border-radius: 50%;
            background: #e9f6f3;
            color: #0f766e;
            box-shadow: 0 0 0 1px #dce8e5;
            font-size: 34px;
            font-weight: 700;
        }

        .photo-preview img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .avatar {
            overflow: hidden;
        }

        .avatar img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        [hidden] {
            display: none !important;
        }
    </style>
</head>

<body>
    <aside class="sidebar">
        <div class="brand">
            MEDIRA
            <small>Sistem Peminjaman Alat Medis</small>
        </div>
        <div class="menu-title">MENU UTAMA</div>
        <nav aria-label="Navigasi utama">
            <a class="nav-item" href="dashboard.php">Dashboard</a>
            <a class="nav-item" href="stok.php">Stok Alat</a>
            <a class="nav-item" href="pengajuan.php">Pengajuan</a>
            <a class="nav-item" href="pengembalian.php">Pengembalian</a>
        </nav>
    </aside>
    <div class="workspace">
        <header class="topbar">
            <div class="breadcrumb">
                MEDIRA &nbsp; / &nbsp; <strong>Pengaturan</strong>
            </div>
            <details class="account-menu" id="account-menu">
                <summary>
                    <span class="avatar" aria-hidden="true">
                        <?php if ($fotoProfil !== ''): ?>
                            <img src="<?= e($fotoProfil) ?>" alt="">
                        <?php else: ?>
                            <?= e($inisial) ?>
                        <?php endif; ?>
                    </span>
                    <span>
                        <span class="user-name"><?= e($akun['nama']) ?></span>
                        <span class="user-role">
                            <?= $admin ? 'Administrator' : 'Peminjam' ?>
                        </span>
                    </span>
                    <span aria-hidden="true">⌄</span>
                </summary>
                <div class="dropdown">
                    <a href="profil.php" aria-current="page">Pengaturan</a>
                    <form method="post" action="login.php">
                        <input type="hidden" name="aksi" value="logout">
                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                        <button type="submit">Keluar dari akun</button>
                    </form>
                </div>
            </details>
        </header>
        <main>
            <h1>Pengaturan profil</h1>
            <p class="muted">
                Perbarui informasi pribadi dan kelola password akun kamu.
            </p>
            <?php if ($error !== ''): ?>
                <div class="message error" role="alert">
                    <span class="message-icon" aria-hidden="true">!</span>
                    <div>
                        <strong>Perubahan belum tersimpan</strong>
                        <?= e($error) ?>
                    </div>
                </div>
            <?php elseif ($sukses !== ''): ?>
                <div class="message success" role="status">
                    <span class="message-icon" aria-hidden="true">✓</span>
                    <div>
                        <strong>Perubahan tersimpan</strong>
                        <?= e($sukses) ?>
                    </div>
                </div>
            <?php endif; ?>
            <div class="grid">
                <section class="panel">
                    <div class="panel-heading">
                        <h2>Informasi pribadi</h2>
                        <p class="muted">
                            Pastikan informasi kontak kamu masih aktif.
                        </p>
                    </div>
                    <div class="panel-body">
                        <form action="profil.php" method="post" enctype="multipart/form-data" class="photo-form">
                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="aksi" value="foto">
                            <input type="hidden" name="MAX_FILE_SIZE" value="2097152">
                            <div class="photo-preview">
                                <img id="foto-preview" alt="Pratinjau foto profil" <?php if ($fotoProfil !== ''): ?>
                                        src="<?= e($fotoProfil) ?>" <?php else: ?> hidden <?php endif; ?>>
                                <span id="foto-inisial" <?= $fotoProfil !== '' ? 'hidden' : '' ?>>
                                    <?= e($inisial) ?>
                                </span>
                            </div>
                            <label for="foto">Foto profil</label>
                            <input type="file" id="foto" name="foto" accept="image/jpeg,image/png"
                                aria-describedby="foto-help" required>
                            <small class="help" id="foto-help">
                                JPG atau PNG, maksimal 2 MB.
                                Foto akan dipotong persegi dari bagian tengah.
                            </small>
                            <p id="foto-error" role="alert" class="help"></p>
                            <button class="button" type="submit">
                                Simpan foto
                            </button>
                        </form>
                        <div class="identity">
                            <div class="avatar" aria-hidden="true">
                                <?php if ($fotoProfil !== ''): ?>
                                    <img src="<?= e($fotoProfil) ?>" alt="">
                                <?php else: ?>
                                    <?= e($inisial) ?>
                                <?php endif; ?>
                            </div>
                            <div>
                                <div class="identity-name">
                                    <?= e($akun['nama']) ?>
                                </div>
                                <span class="badge">
                                    <?= $admin ? 'Administrator' : 'Peminjam' ?>
                                </span>
                            </div>
                        </div>
                        <form method="post" action="profil.php">
                            <input type="hidden" name="aksi" value="profil">
                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                            <div class="field">
                                <label for="nama">Nama lengkap</label>
                                <input id="nama" name="nama" type="text" value="<?= e($nama) ?>" autocomplete="name"
                                    maxlength="100" required>
                            </div>
                            <div class="field">
                                <label for="email">Email akun</label>
                                <input id="email" type="email" value="<?= e($akun['email']) ?>"
                                    aria-describedby="email-help" readonly>
                                <small class="help" id="email-help">
                                    Perubahan email belum tersedia.
                                </small>
                            </div>
                            <div class="field">
                                <label for="nomor_hp">Nomor HP</label>
                                <input id="nomor_hp" name="nomor_hp" type="tel" value="<?= e($nomorHp) ?>"
                                    autocomplete="tel" maxlength="16" pattern="[+]?[0-9]{8,15}"
                                    placeholder="Contoh: 081234567890" aria-describedby="phone-help" required>
                                <small class="help" id="phone-help">
                                    Gunakan 8–15 angka tanpa spasi.
                                    Boleh diawali tanda +.
                                </small>
                            </div>
                            <button class="button" type="submit">
                                Simpan perubahan
                            </button>
                        </form>
                    </div>
                </section>
                <section class="panel">
                    <div class="panel-heading">
                        <h2>Ganti password</h2>
                        <p class="muted">
                            Gunakan password khusus untuk akun MEDIRA.
                        </p>
                    </div>
                    <div class="panel-body">
                        <form method="post" action="profil.php">
                            <input type="hidden" name="aksi" value="password">
                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                            <div class="field">
                                <label for="password_lama">Password saat ini</label>
                                <input id="password_lama" name="password_lama" type="password"
                                    autocomplete="current-password" required>
                            </div>
                            <div class="field">
                                <label for="password_baru">Password baru</label>
                                <input id="password_baru" name="password_baru" type="password"
                                    autocomplete="new-password" minlength="12" aria-describedby="password-help"
                                    required>
                                <small class="help" id="password-help">
                                    Minimal 12 karakter. Maksimal 72 byte;
                                    huruf beraksen dan emoji dapat memakai
                                    lebih dari satu byte.
                                </small>
                            </div>
                            <div class="field">
                                <label for="konfirmasi_password">
                                    Konfirmasi password baru
                                </label>
                                <input id="konfirmasi_password" name="konfirmasi_password" type="password"
                                    autocomplete="new-password" minlength="12" required>
                            </div>
                            <label class="show-password" id="show-control" hidden>
                                <input type="checkbox" id="show-password">
                                Tampilkan password
                            </label>
                            <button class="button" type="submit">
                                Perbarui password
                            </button>
                        </form>
                    </div>
                </section>
            </div>
            <footer>
                &copy; <?= date('Y') ?> MEDIRA · Sistem Peminjaman Alat Medis
            </footer>
        </main>
    </div>
    <script>
        const menu = document.getElementById('account-menu');
        document.addEventListener('click', (event) => {
            if (!menu.contains(event.target)) {
                menu.open = false;
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && menu.open) {
                menu.open = false;
                menu.querySelector('summary').focus();
            }
        });
        const showControl = document.getElementById('show-control');
        const showPassword = document.getElementById('show-password');
        showControl.hidden = false;
        showPassword.addEventListener('change', () => {
            [
                'password_lama',
                'password_baru',
                'konfirmasi_password'
            ].forEach((id) => {
                document.getElementById(id).type =
                    showPassword.checked ? 'text' : 'password';
            });
        });
        const inputFoto = document.getElementById('foto');
        const previewFoto = document.getElementById('foto-preview');
        const inisialFoto = document.getElementById('foto-inisial');
        const errorFoto = document.getElementById('foto-error');
        const fotoAwal = previewFoto.getAttribute('src');
        let previewUrl = null;
        inputFoto.addEventListener('change', () => {
            if (previewUrl) {
                URL.revokeObjectURL(previewUrl);
                previewUrl = null;
            }
            errorFoto.textContent = '';
            if (fotoAwal) {
                previewFoto.src = fotoAwal;
            } else {
                previewFoto.removeAttribute('src');
            }
            previewFoto.hidden = !fotoAwal;
            inisialFoto.hidden = Boolean(fotoAwal);
            const file = inputFoto.files[0];
            if (!file) return;
            if (
                !['image/jpeg', 'image/png'].includes(file.type)
                || file.size > 2 * 1024 * 1024
            ) {
                errorFoto.textContent = 'Pilih JPG atau PNG maksimal 2 MB.';
                inputFoto.value = '';
                return;
            }
            previewUrl = URL.createObjectURL(file);
            previewFoto.src = previewUrl;
            previewFoto.hidden = false;
            inisialFoto.hidden = true;
        });
    </script>
</body>

</html>