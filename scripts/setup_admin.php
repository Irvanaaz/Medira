<?php

declare(strict_types=1);

// Hanya dapat dijalankan lewat terminal.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config/database.php';

$email = 'irvanaziz898@gmail.com';

$cek = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$cek->execute([$email]);

if ($cek->fetch()) {
    exit("Email admin sudah terdaftar. Tidak ada data yang diubah.\n");
}

echo "=== BUAT ADMIN MEDIRA ===\n";
echo "Email: {$email}\n\n";

$nama = trim(readline('Nama admin: '));
$nomorHp = trim(readline('Nomor HP: '));

if ($nama === '' || strlen($nama) > 100) {
    exit("Nama wajib diisi dan maksimal 100 byte.\n");
}

if (!preg_match('/^\+?[0-9]{8,15}$/', $nomorHp)) {
    exit("Nomor HP harus 8–15 angka, boleh diawali +.\n");
}

echo "\nPassword yang diketik akan terlihat di terminal.\n";

$password = readline('Password MEDIRA (minimal 12 karakter): ');
$konfirmasi = readline('Ulangi password: ');

if (strlen($password) < 12) {
    exit("Password terlalu pendek. Jalankan kembali skrip ini.\n");
}

if ($password !== $konfirmasi) {
    exit("Konfirmasi password tidak cocok. Jalankan kembali skrip ini.\n");
}

$hash = password_hash($password, PASSWORD_DEFAULT);

try {
    $simpan = $pdo->prepare(
        "INSERT INTO users
            (nama, email, nomor_hp, password_hash, role,
             email_verified_at, aktif)
         VALUES (?, ?, ?, ?, 'admin', NOW(), 1)"
    );

    $simpan->execute([$nama, $email, $nomorHp, $hash]);

    echo "\nAkun admin berhasil dibuat!\n";
    echo "Sekarang hapus file scripts/setup_admin.php.\n";
} catch (PDOException $e) {
    error_log('Gagal membuat admin MEDIRA: ' . $e->getMessage());
    exit("Akun gagal dibuat. Periksa log PHP untuk detailnya.\n");
}