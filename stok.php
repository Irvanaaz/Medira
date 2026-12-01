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

function rupiah(mixed $nilai): string
{
    return 'Rp' . number_format((float) $nilai, 0, ',', '.');
}

function fotoValid(?string $foto, string $prefix): ?string
{
    if ($foto === null) {
        return null;
    }

    $pola = '~^'
        . preg_quote($prefix, '~')
        . '/[a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp)$~iD';

    if (!preg_match($pola, $foto)) {
        return null;
    }

    $root = realpath(__DIR__ . '/' . $prefix);
    $file = realpath(__DIR__ . '/' . $foto);

    if (
        !$root
        || !$file
        || !is_file($file)
        || !str_starts_with(
            $file,
            $root . DIRECTORY_SEPARATOR
        )
    ) {
        return null;
    }

    return $foto;
}

function pageUrl(
    int $halaman,
    string $cari,
    int $kategori
): string {
    return 'stok.php?' . http_build_query([
        'cari' => $cari,
        'kategori' => $kategori ?: '',
        'halaman' => $halaman,
    ]);
}

/* Periksa akun. */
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

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$isAdmin = $akun['role'] === 'admin';

$activeMenu = 'stok';
$pageTitle = 'Stok Alat';

/* Pencarian dan filter. */
$cari = trim(
    is_string($_GET['cari'] ?? null)
    ? $_GET['cari']
    : ''
);

$cari = function_exists('mb_substr')
    ? mb_substr($cari, 0, 100)
    : substr($cari, 0, 100);

$kategoriInput = is_string($_GET['kategori'] ?? null)
    ? $_GET['kategori']
    : '';

$kategoriId = preg_match(
    '/^[1-9][0-9]{0,8}$/D',
    $kategoriInput
)
    ? (int) $kategoriInput
    : 0;

$kategori = $pdo->query(
    'SELECT id, nama
     FROM kategori
     WHERE aktif = 1
     ORDER BY nama'
)->fetchAll();

$like = str_replace(
    ['!', '%', '_'],
    ['!!', '!%', '!_'],
    $cari
);

$where = ['a.aktif = 1'];
$params = [];

if ($cari !== '') {
    $where[] = "a.nama LIKE ? ESCAPE '!'";
    $params[] = '%' . $like . '%';
}

if ($kategoriId > 0) {
    $where[] = 'a.kategori_id = ?';
    $params[] = $kategoriId;
}

$condition = implode(' AND ', $where);

/* Pagination. */
$countQuery = $pdo->prepare(
    "SELECT COUNT(*)
     FROM alat a
     WHERE $condition"
);

$countQuery->execute($params);
$total = (int) $countQuery->fetchColumn();

$perPage = 12;
$pages = max(1, (int) ceil($total / $perPage));

$pageInput = is_string($_GET['halaman'] ?? null)
    ? $_GET['halaman']
    : '';

$page = preg_match('/^[1-9][0-9]{0,8}$/D', $pageInput)
    ? (int) $pageInput
    : 1;

$page = min($pages, max(1, $page));
$offset = ($page - 1) * $perPage;

/* Ambil alat, tarif, dan jumlah unit tersedia. */
$sql = "SELECT
            a.id,
            a.nama,
            a.deskripsi,
            a.foto,
            a.tarif_per_hari,
            k.nama AS kategori,
            COUNT(u.id) AS total_unit,
            COALESCE(
                SUM(
                    CASE
                        WHEN u.status = 'tersedia'
                         AND u.kondisi = 'baik'
                        THEN 1
                        ELSE 0
                    END
                ),
                0
            ) AS tersedia
        FROM alat a
        JOIN kategori k ON k.id = a.kategori_id
        LEFT JOIN unit_alat u ON u.alat_id = a.id
        WHERE $condition
        GROUP BY
            a.id,
            a.nama,
            a.deskripsi,
            a.foto,
            a.tarif_per_hari,
            k.nama
        ORDER BY a.nama, a.id
        LIMIT $perPage OFFSET $offset";

$query = $pdo->prepare($sql);
$query->execute($params);
$alat = $query->fetchAll();
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Stok Alat | MEDIRA</title>

    <script src="assets/js/dashboard.js?v=<?= filemtime(__DIR__ . '/assets/js/dashboard.js') ?>"></script>

    <link rel="stylesheet" href="assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/assets/css/dashboard.css') ?>">
    <link rel="stylesheet" href="assets/css/stok.css?v=<?= filemtime(__DIR__ . '/assets/css/stok.css') ?>">
</head>

<body class="page-stok">
    <?php require __DIR__ . '/includes/sidebar.php'; ?>

    <div class="workspace">
        <?php require __DIR__ . '/includes/topbar.php'; ?>

        <main>
            <div class="heading">
                <div>
                    <span class="eyebrow">KATALOG MEDIRA</span>

                    <h1>Stok Alat</h1>

                    <p class="muted">
                        Temukan alat medis, cek ketersediaan,
                        dan lihat tarif peminjamannya.
                    </p>
                </div>

                <div class="heading-actions">
                    <span class="count">
                        <?= number_format($total, 0, ',', '.') ?> jenis alat
                    </span>

                    <?php if ($isAdmin): ?>
                        <a class="button" href="kelola_alat.php">
                            + Kelola Stok
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <form class="filters" method="get" action="stok.php">
                <div>
                    <label for="cari">Cari alat</label>

                    <input id="cari" name="cari" type="search" maxlength="100" placeholder="Contoh: tensimeter"
                        value="<?= e($cari) ?>">
                </div>

                <div>
                    <label for="kategori">Kategori</label>

                    <select id="kategori" name="kategori">
                        <option value="">Semua kategori</option>

                        <?php foreach ($kategori as $item): ?>
                            <option value="<?= (int) $item['id'] ?>" <?= $kategoriId === (int) $item['id']
                                   ? 'selected'
                                   : '' ?>>
                                <?= e($item['nama']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <button class="button" type="submit">
                    Cari alat
                </button>

                <a class="reset" href="stok.php">
                    Reset
                </a>
            </form>

            <div class="results">
                <div>
                    <h2>Katalog alat</h2>

                    <p class="muted">
                        Tarif ditampilkan per unit alat per hari.
                    </p>
                </div>

                <p class="muted">
                    Halaman <?= $page ?> dari <?= $pages ?>
                </p>
            </div>

            <section class="grid" aria-label="Daftar alat medis">
                <?php if (!$alat): ?>
                    <div class="empty-state">
                        <div class="empty-icon" aria-hidden="true">
                            🩺
                        </div>

                        <strong>
                            <?= $cari !== '' || $kategoriId
                                ? 'Alat tidak ditemukan'
                                : 'Belum ada alat' ?>
                        </strong>

                        <p class="muted">
                            <?= $cari !== '' || $kategoriId
                                ? 'Coba kata kunci atau kategori lain.'
                                : 'Katalog akan terisi setelah data alat ditambahkan.' ?>
                        </p>
                    </div>
                <?php else: ?>
                    <?php foreach ($alat as $item): ?>
                        <?php
                        $foto = fotoValid(
                            $item['foto'],
                            'uploads/alat'
                        );

                        $tersedia = (int) $item['tersedia'];
                        $gratis = (float) $item['tarif_per_hari'] === 0.0;
                        ?>

                        <article class="card">
                            <div class="photo">
                                <?php if ($foto): ?>
                                    <img src="<?= e($foto) ?>" alt="Foto <?= e($item['nama']) ?>" loading="lazy" decoding="async">
                                <?php else: ?>
                                    <div class="placeholder">
                                        <span class="placeholder-icon" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6">
                                                <rect x="3" y="6" width="18" height="15" rx="3" />

                                                <path d="M9 6V4h6v2M12 10v7M8.5 13.5h7" />
                                            </svg>
                                        </span>

                                        <span>Foto alat belum tersedia</span>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="content">
                                <span class="category">
                                    <?= e($item['kategori']) ?>
                                </span>

                                <h3><?= e($item['nama']) ?></h3>

                                <p class="description">
                                    <?= e(
                                        $item['deskripsi']
                                        ?: 'Belum ada deskripsi alat.'
                                    ) ?>
                                </p>

                                <div class="price-box">
                                    <span class="price-label">
                                        Tarif peminjaman
                                    </span>

                                    <div class="price-line">
                                        <strong class="price-value">
                                            <?= $gratis
                                                ? 'Gratis'
                                                : rupiah($item['tarif_per_hari']) ?>
                                        </strong>

                                        <span class="price-period">
                                            <?= $gratis
                                                ? 'Tanpa biaya peminjaman'
                                                : '/ unit / hari' ?>
                                        </span>
                                    </div>
                                </div>

                                <div class="stock-row">
                                    <span class="badge <?= $tersedia === 0 ? 'empty' : '' ?>">
                                        <?= $tersedia ?> tersedia
                                    </span>

                                    <span class="unit">
                                        Total <?= (int) $item['total_unit'] ?> unit
                                    </span>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>

            <?php if ($pages > 1): ?>
                <nav class="pagination" aria-label="Halaman katalog">
                    <?php if ($page > 1): ?>
                        <a href="<?= e(pageUrl(
                            $page - 1,
                            $cari,
                            $kategoriId
                        )) ?>">
                            ← Sebelumnya
                        </a>
                    <?php endif; ?>

                    <span>
                        Halaman <?= $page ?> / <?= $pages ?>
                    </span>

                    <?php if ($page < $pages): ?>
                        <a href="<?= e(pageUrl(
                            $page + 1,
                            $cari,
                            $kategoriId
                        )) ?>">
                            Berikutnya →
                        </a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>

            <footer>
                © <?= date('Y') ?> MEDIRA · Sistem Peminjaman Alat Medis
            </footer>
        </main>
    </div>


</body>

</html>