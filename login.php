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

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $aksi = $_POST['aksi'] ?? '';

    if (
        !is_string($token)
        || !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        $error = 'Sesi formulir tidak valid. Muat ulang halaman.';
    } elseif ($aksi === 'logout') {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();

            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        session_destroy();

        header('Location: login.php?keluar=1');
        exit;
    } elseif ($aksi === 'login' && empty($_SESSION['user'])) {
        $emailInput = $_POST['email'] ?? '';
        $password = $_POST['password'] ?? '';

        $email = is_string($emailInput) ? trim($emailInput) : '';

        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($email) > 191
            || !is_string($password)
            || $password === ''
        ) {
            $error = 'Isi email dan password dengan benar.';
        } else {
            // Pembatasan sederhana per sesi untuk pengujian lokal.
            $sekarang = time();
            $percobaan = $_SESSION['login_attempts'] ?? [];

            $percobaan = array_values(array_filter(
                $percobaan,
                static fn($waktu) => $waktu > $sekarang - 300
            ));

            $_SESSION['login_attempts'] = $percobaan;

            if (count($percobaan) >= 5) {
                $error = 'Terlalu banyak percobaan. Coba lagi dalam 5 menit.';
            } else {
                try {
                    $query = $pdo->prepare(
                        'SELECT id, nama, email, password_hash,
                                role, aktif, email_verified_at
                         FROM users
                         WHERE email = ?
                         LIMIT 1'
                    );

                    $query->execute([$email]);
                    $user = $query->fetch();

                    if (
                        !$user
                        || !password_verify($password, $user['password_hash'])
                    ) {
                        $_SESSION['login_attempts'][] = $sekarang;
                        $error = 'Email atau password salah.';
                    } elseif (!(bool) $user['aktif']) {
                        $error = 'Akun dinonaktifkan. Hubungi admin.';
                    } elseif ($user['email_verified_at'] === null) {
                        $error = 'Silakan verifikasi email sebelum masuk.';
                    } elseif (
                        !in_array(
                            $user['role'],
                            ['admin', 'peminjam'],
                            true
                        )
                    ) {
                        $error = 'Akun tidak dapat digunakan untuk masuk.';
                    } else {
                        session_regenerate_id(true);

                        $_SESSION['user'] = [
                            'id' => (int) $user['id'],
                            'nama' => $user['nama'],
                            'email' => $user['email'],
                            'role' => $user['role'],
                        ];

                        unset($_SESSION['login_attempts']);

                        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                        header('Location: login.php');
                        exit;
                    }
                } catch (PDOException $exception) {
                    error_log(
                        'Login MEDIRA gagal: ' . $exception->getMessage()
                    );

                    $error = 'Login belum dapat diproses. Coba lagi nanti.';
                }
            }
        }
    }
}

$akun = $_SESSION['user'] ?? null;
$sudahKeluar = ($_GET['keluar'] ?? '') === '1';
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk | MEDIRA</title>

    <style>
        :root {
            font-family: "Segoe UI", system-ui, sans-serif;
            color: #1e293b;
            background: #f4f7fa;
            font-synthesis: none;
            -webkit-font-smoothing: antialiased;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            min-height: 100svh;
            display: grid;
            place-items: center;
            padding: 24px;
            background:
                radial-gradient(ellipse at top left,
                    rgba(13, 148, 136, 0.10),
                    transparent 55%),
                #f4f7fa;
        }

        .card {
            width: 100%;
            max-width: 440px;
            padding: 40px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 20px;
            box-shadow:
                0 4px 12px rgba(15, 23, 42, 0.02),
                0 24px 64px rgba(15, 23, 42, 0.06);
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 28px;
        }

        .brand-icon {
            display: grid;
            place-items: center;
            width: 44px;
            height: 44px;
            flex-shrink: 0;
            border-radius: 12px;
            background: #e6f5f2;
            color: #0f766e;
        }

        .brand-icon svg {
            width: 26px;
            height: 26px;
        }

        .brand-name {
            color: #0f766e;
            font-size: 23px;
            font-weight: 750;
            letter-spacing: -0.7px;
        }

        .brand-caption {
            margin-top: 2px;
            color: #64748b;
            font-size: 11px;
        }

        h1 {
            margin: 0 0 8px;
            font-size: 25px;
            font-weight: 700;
            letter-spacing: -0.7px;
        }

        .subtitle {
            margin: 0 0 24px;
            color: #64748b;
            font-size: 14px;
            line-height: 1.7;
        }

        label {
            display: block;
            margin: 20px 0 8px;
            color: #334155;
            font-size: 14px;
            font-weight: 600;
        }

        input:not([type="hidden"]) {
            width: 100%;
            min-height: 48px;
            padding: 12px 14px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            background: #ffffff;
            color: #0f172a;
            font: inherit;
            font-size: 15px;
            transition:
                border-color 0.2s ease,
                box-shadow 0.2s ease;
        }

        input::placeholder {
            color: #94a3b8;
        }

        input:not([type="hidden"]):hover {
            border-color: #94a3b8;
        }

        input:not([type="hidden"]):focus {
            outline: none;
            border-color: #0d9488;
            box-shadow: 0 0 0 4px rgba(13, 148, 136, 0.12);
        }

        .password-field {
            position: relative;
        }

        .password-field input {
            padding-right: 82px;
        }

        button {
            font: inherit;
            cursor: pointer;
        }

        .toggle-password {
            position: absolute;
            top: 0;
            right: 6px;
            height: 48px;
            padding: 0 8px;
            border: none;
            border-radius: 6px;
            background: transparent;
            color: #0f766e;
            font-size: 12px;
            font-weight: 600;
        }

        .toggle-password:hover {
            color: #134e4a;
        }

        .primary-button {
            width: 100%;
            min-height: 48px;
            margin-top: 26px;
            padding: 12px 18px;
            border: none;
            border-radius: 10px;
            background: #0f766e;
            color: #ffffff;
            font-size: 15px;
            font-weight: 600;
            transition:
                background 0.2s ease,
                transform 0.2s ease,
                box-shadow 0.2s ease;
        }

        .primary-button:hover {
            background: #115e59;
            box-shadow: 0 6px 16px rgba(15, 118, 110, 0.18);
        }

        .primary-button:active {
            transform: translateY(1px);
        }

        button:focus-visible {
            outline: 3px solid #5eead4;
            outline-offset: 3px;
        }

        .message {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin: 18px 0;
            padding: 14px;
            border: 1px solid;
            border-radius: 12px;
            font-size: 13px;
            line-height: 1.6;
            animation: alertEnter 0.3s ease-out both;
        }

        .message-icon {
            display: grid;
            place-items: center;
            width: 24px;
            height: 24px;
            flex-shrink: 0;
            border-radius: 50%;
            font-weight: 700;
        }

        .message strong {
            display: block;
            margin-bottom: 2px;
            font-weight: 650;
        }

        .error {
            border-color: #fecaca;
            background: #fff5f5;
            color: #991b1b;
        }

        .error .message-icon {
            background: #fee2e2;
            color: #b91c1c;
        }

        .success {
            border-color: #a7f3d0;
            background: #f0fdf7;
            color: #166534;
        }

        .success .message-icon {
            background: #d1fae5;
            color: #047857;
        }

        .account {
            margin-top: 20px;
            padding: 18px;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            background: #f8fafc;
        }

        .account-row+.account-row {
            margin-top: 14px;
        }

        .account-label {
            display: block;
            margin-bottom: 4px;
            color: #64748b;
            font-size: 12px;
        }

        .account-value {
            font-size: 14px;
            font-weight: 600;
            overflow-wrap: anywhere;
        }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 20px;
            background: #e6f5f2;
            color: #0f766e;
            font-size: 12px;
            font-weight: 600;
        }

        .footer {
            margin: 26px 0 0;
            color: #64748b;
            text-align: center;
            font-size: 12px;
            line-height: 1.6;
        }

        @keyframes alertEnter {
            from {
                opacity: 0;
                transform: translateY(-8px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @media (max-width: 480px) {
            .card {
                padding: 28px 24px;
            }
        }

        @media (prefers-reduced-motion: reduce) {

            *,
            *::before {
                animation: none !important;
                transition: none !important;
            }
        }
    </style>
</head>

<body>
    <main class="card">
        <div class="brand">
            <div class="brand-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"
                    stroke-linejoin="round">
                    <rect x="3" y="6" width="18" height="15" rx="3" />
                    <path d="M9 6V4h6v2" />
                    <path d="M12 10v7M8.5 13.5h7" />
                </svg>
            </div>

            <div>
                <div class="brand-name">MEDIRA</div>
                <div class="brand-caption">
                    Sistem Peminjaman Alat Medis
                </div>
            </div>
        </div>

        <?php if ($akun !== null): ?>
            <h1>Selamat datang.</h1>
            <p class="subtitle">Akun kamu sudah berhasil masuk.</p>

            <div class="message success" role="status">
                <span class="message-icon" aria-hidden="true">✓</span>
                <div>
                    <strong>Login berhasil</strong>
                    Identitas dan peran akun berhasil dikenali.
                </div>
            </div>

            <?php if ($error !== ''): ?>
                <div class="message error" role="alert">
                    <span class="message-icon" aria-hidden="true">!</span>
                    <div>
                        <strong>Permintaan gagal</strong>
                        <?= e($error) ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="account">
                <div class="account-row">
                    <span class="account-label">Nama</span>
                    <div class="account-value">
                        <?= e($akun['nama']) ?>
                    </div>
                </div>

                <div class="account-row">
                    <span class="account-label">Email</span>
                    <div class="account-value">
                        <?= e($akun['email']) ?>
                    </div>
                </div>

                <div class="account-row">
                    <span class="account-label">Peran akun</span>
                    <span class="badge">
                        <?= e(ucfirst($akun['role'])) ?>
                    </span>
                </div>
            </div>

            <form method="post" action="login.php">
                <input type="hidden" name="aksi" value="logout">

                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                <button class="primary-button" type="submit">
                    Keluar
                </button>
            </form>

        <?php else: ?>
            <h1>Masuk ke akun kamu</h1>
            <p class="subtitle">
                Kelola peminjaman alat medis dengan lebih mudah.
            </p>

            <?php if ($error !== ''): ?>
                <div class="message error" role="alert">
                    <span class="message-icon" aria-hidden="true">!</span>
                    <div>
                        <strong>Belum berhasil masuk</strong>
                        <?= e($error) ?>
                    </div>
                </div>
            <?php elseif ($sudahKeluar): ?>
                <div class="message success" role="status">
                    <span class="message-icon" aria-hidden="true">✓</span>
                    <div>
                        <strong>Berhasil keluar</strong>
                        Sesi kamu sudah diakhiri.
                    </div>
                </div>
            <?php endif; ?>

            <form method="post" action="login.php">
                <input type="hidden" name="aksi" value="login">

                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                <label for="email">Email</label>
                <input type="email" id="email" name="email" value="<?= e($email) ?>" placeholder="nama@email.com"
                    autocomplete="username" maxlength="191" required>

                <label for="password">Password</label>
                <div class="password-field">
                    <input type="password" id="password" name="password" placeholder="Masukkan password"
                        autocomplete="current-password" required>

                    <button type="button" class="toggle-password" id="toggle-password" aria-controls="password"
                        aria-label="Tampilkan password" aria-pressed="false" hidden>
                        Lihat
                    </button>
                </div>

                <button class="primary-button" type="submit">
                    Masuk
                </button>
            </form>
        <?php endif; ?>

        <p class="footer">
            &copy; <?= date('Y') ?> MEDIRA
        </p>
    </main>

    <script>
        const toggle = document.getElementById('toggle-password');
        const password = document.getElementById('password');

        if (toggle && password) {
            toggle.hidden = false;

            toggle.addEventListener('click', () => {
                const tampilkan = password.type === 'password';

                password.type = tampilkan ? 'text' : 'password';
                toggle.textContent = tampilkan ? 'Tutup' : 'Lihat';

                toggle.setAttribute(
                    'aria-pressed',
                    String(tampilkan)
                );

                toggle.setAttribute(
                    'aria-label',
                    tampilkan
                        ? 'Sembunyikan password'
                        : 'Tampilkan password'
                );
            });
        }
    </script>
</body>

</html>