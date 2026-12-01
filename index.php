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

function fotoValid(?string $foto): ?string
{
    if (
        $foto === null
        || !preg_match(
            '~^uploads/alat/[a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp)$~iD',
            $foto
        )
    ) {
        return null;
    }

    $root = realpath(__DIR__ . '/uploads/alat');
    $file = realpath(__DIR__ . '/' . $foto);

    if (
        !$root
        || !$file
        || !is_file($file)
        || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)
    ) {
        return null;
    }

    return $foto;
}

function katalogUrl(
    string $cari,
    int $kategori,
    int $halaman = 1
): string {
    return 'index.php?' . http_build_query([
        'cari' => $cari,
        'kategori' => $kategori ?: '',
        'halaman' => $halaman,
    ]) . '#katalog';
}

/* Akun bersifat opsional. Pengunjung tetap bisa melihat katalog. */
$akun = null;
$userId = $_SESSION['user']['id'] ?? null;

if ($userId) {
    $query = $pdo->prepare(
        'SELECT id, nama, role, aktif, email_verified_at
         FROM users
         WHERE id = ?
         LIMIT 1'
    );

    $query->execute([$userId]);
    $hasil = $query->fetch();

    if (
        $hasil
        && (bool) $hasil['aktif']
        && $hasil['email_verified_at'] !== null
        && in_array($hasil['role'], ['admin', 'peminjam'], true)
    ) {
        $akun = $hasil;
    } else {
        unset($_SESSION['user']);
    }
}

$isAdmin = $akun && $akun['role'] === 'admin';

$namaPendek = $akun
    ? (preg_split('/\s+/u', trim($akun['nama']))[0] ?? 'Akun')
    : '';

/* Pencarian dan kategori. */
$cari = is_string($_GET['cari'] ?? null)
    ? trim($_GET['cari'])
    : '';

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

$namaKategori = 'Semua alat';

foreach ($kategori as $itemKategori) {
    if ((int) $itemKategori['id'] === $kategoriId) {
        $namaKategori = $itemKategori['nama'];
        break;
    }
}

$where = ['a.aktif = 1'];
$params = [];

if ($cari !== '') {
    $like = str_replace(
        ['!', '%', '_'],
        ['!!', '!%', '!_'],
        $cari
    );

    $where[] = "a.nama LIKE ? ESCAPE '!'";
    $params[] = '%' . $like . '%';
}

if ($kategoriId > 0) {
    $where[] = 'a.kategori_id = ?';
    $params[] = $kategoriId;
}

$condition = implode(' AND ', $where);

$query = $pdo->prepare(
    "SELECT COUNT(*)
     FROM alat a
     WHERE $condition"
);

$query->execute($params);
$total = (int) $query->fetchColumn();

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

/* Unit tersedia dihitung dari status dan kondisi sebenarnya. */
$query = $pdo->prepare(
    "SELECT
        a.id,
        a.nama,
        a.deskripsi,
        a.foto,
        a.tarif_per_hari,
        k.nama AS kategori,
        COALESCE(s.tersedia, 0) AS tersedia
     FROM alat a
     JOIN kategori k ON k.id = a.kategori_id
     LEFT JOIN (
         SELECT
             alat_id,
             SUM(
                 CASE
                     WHEN status = 'tersedia' AND kondisi = 'baik'
                     THEN 1
                     ELSE 0
                 END
             ) AS tersedia
         FROM unit_alat
         GROUP BY alat_id
     ) s ON s.alat_id = a.id
     WHERE $condition
     ORDER BY a.nama, a.id
     LIMIT $perPage OFFSET $offset"
);

$query->execute($params);
$alat = $query->fetchAll();

/* Foto pembuka menggunakan foto alat yang sudah diunggah. */
$fotoHero = null;

foreach ($alat as $item) {
    $fotoHero = fotoValid($item['foto']);

    if ($fotoHero) {
        break;
    }
}
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <meta name="description"
        content="Temukan alat medis, lihat ketersediaan dan tarif harian, lalu ajukan peminjaman melalui MEDIRA.">

    <meta name="theme-color" content="#0f766e">

    <title>MEDIRA — Peminjaman Alat Medis</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <style>
        :root {
            --teal: #0f766e;
            --teal-dark: #115e59;
            --ink: #193d36;
            --muted: #73877f;
            --line: #e5ede8;
            --canvas: #f8faf8;

            font-family: "Manrope", "Segoe UI", sans-serif;
            color: var(--ink);
            background: var(--canvas);
            -webkit-font-smoothing: antialiased;
        }

        * {
            box-sizing: border-box;
        }

        html {
            scroll-behavior: smooth;
            scroll-padding-top: 100px;
        }

        body {
            margin: 0;
            font-size: 14px;
        }

        body.modal-open {
            overflow: hidden;
        }

        button,
        input,
        select {
            font: inherit;
        }

        button,
        a {
            -webkit-tap-highlight-color: transparent;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button {
            cursor: pointer;
        }

        img {
            display: block;
            max-width: 100%;
        }

        .container {
            width: min(1200px, calc(100% - 64px));
            margin-inline: auto;
        }

        .site-header {
            position: sticky;
            top: 0;
            z-index: 20;
            border-bottom: 1px solid rgba(229, 237, 232, 0.85);
            background: rgba(248, 250, 248, 0.93);
            backdrop-filter: blur(16px);
        }

        .navbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 24px;
            min-height: 82px;
        }

        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            flex-shrink: 0;
        }

        .brand-mark {
            display: grid;
            place-items: center;
            width: 39px;
            height: 42px;
            border-radius: 12px;
            background: var(--teal);
            color: #fff;
            font-size: 23px;
            font-weight: 800;
        }

        .brand-name {
            color: var(--teal);
            font-size: 22px;
            font-weight: 800;
            letter-spacing: -1px;
        }

        .nav-links {
            display: flex;
            align-items: center;
            gap: 30px;
        }

        .nav-links a {
            color: #71847c;
            font-size: 12px;
            font-weight: 600;
            transition: color 0.2s;
        }

        .nav-links a:hover {
            color: var(--teal);
        }

        .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            min-height: 45px;
            padding: 12px 20px;
            border: 1px solid transparent;
            border-radius: 11px;
            background: var(--teal);
            color: #fff;
            font-size: 12px;
            font-weight: 700;
            line-height: 1.5;
            transition:
                transform 0.2s,
                background 0.2s,
                box-shadow 0.2s;
        }

        .button:hover {
            transform: translateY(-2px);
            background: var(--teal-dark);
            box-shadow: 0 8px 20px rgba(15, 118, 110, 0.12);
        }

        .button svg {
            width: 16px;
            height: 16px;
        }

        .button.secondary {
            border-color: #dce8e0;
            background: #fff;
            color: var(--teal);
        }

        .button.secondary:hover {
            background: #edf6f0;
            box-shadow: none;
        }

        .account-button {
            max-width: 200px;
        }

        .account-button span {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        /* Pembuka. */
        .hero {
            position: relative;
            display: grid;
            grid-template-columns: 1.1fr 0.9fr;
            align-items: center;
            gap: 70px;
            padding-block: 72px 60px;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: var(--teal);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.8px;
            text-transform: uppercase;
        }

        .eyebrow::before {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #6eaa88;
            content: "";
        }

        h1 {
            margin: 20px 0;
            font-size: clamp(35px, 4.3vw, 57px);
            font-weight: 800;
            line-height: 1.16;
            letter-spacing: -2.8px;
        }

        h1 span {
            color: var(--teal);
        }

        .hero-description {
            max-width: 440px;
            margin: 0;
            color: var(--muted);
            font-size: 14px;
            line-height: 1.95;
        }

        .hero-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 14px;
            margin-top: 29px;
        }

        .text-link {
            padding: 10px 0;
            color: #5c776a;
            font-size: 12px;
            font-weight: 700;
        }

        .text-link:hover {
            color: var(--teal);
        }

        .hero-note {
            display: flex;
            align-items: center;
            gap: 9px;
            margin-top: 28px;
            color: #84958c;
            font-size: 11px;
        }

        .hero-note svg {
            width: 17px;
            height: 17px;
            color: #6d9980;
        }

        .hero-visual {
            position: relative;
            min-width: 0;
            padding: 28px;
        }

        .hero-visual::before {
            position: absolute;
            inset: 0;
            z-index: -1;
            border-radius: 42% 58% 52% 48% / 53% 38% 62% 47%;
            background: #e7f0e6;
            content: "";
            transform: rotate(-8deg);
        }

        .showcase {
            position: relative;
            display: grid;
            place-items: center;
            min-height: 340px;
            padding: 30px;
            overflow: hidden;
            border: 1px solid #edf2ed;
            border-radius: 28px;
            background: #fff;
            box-shadow: 0 22px 65px rgba(39, 77, 54, 0.06);
            transform: rotate(-3deg);
            animation: float 7s ease-in-out infinite;
        }

        .showcase img {
            width: 100%;
            height: 275px;
            object-fit: contain;
        }

        .showcase-symbol {
            width: 150px;
            height: 150px;
            color: #79a18b;
        }

        .floating-label {
            position: absolute;
            right: 0;
            bottom: 13px;
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 16px 20px;
            border: 1px solid #e3ebe4;
            border-radius: 15px;
            background: #fff;
            box-shadow: 0 12px 30px rgba(40, 75, 51, 0.07);
        }

        .floating-icon {
            display: grid;
            place-items: center;
            width: 36px;
            height: 36px;
            border-radius: 11px;
            background: #eaf5ed;
            color: var(--teal);
        }

        .floating-icon svg {
            width: 20px;
            height: 20px;
        }

        .floating-label strong {
            display: block;
            font-size: 11px;
        }

        .floating-label small {
            display: block;
            margin-top: 4px;
            color: var(--muted);
            font-size: 10px;
        }

        /* Informasi singkat. */
        .benefits {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 24px;
            padding: 25px 0;
            border-top: 1px solid var(--line);
            border-bottom: 1px solid var(--line);
        }

        .benefit {
            display: flex;
            align-items: center;
            gap: 13px;
        }

        .benefit-icon {
            display: grid;
            place-items: center;
            flex-shrink: 0;
            width: 42px;
            height: 42px;
            border: 1px solid #e5ede5;
            border-radius: 12px;
            background: #fff;
            color: #6a937a;
        }

        .benefit-icon svg {
            width: 20px;
            height: 20px;
        }

        .benefit strong {
            display: block;
            font-size: 12px;
        }

        .benefit p {
            margin: 5px 0 0;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.7;
        }

        /* Katalog. */
        .catalog {
            padding-block: 65px;
        }

        .section-heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 25px;
        }

        h2 {
            margin: 10px 0;
            font-size: 29px;
            letter-spacing: -1.1px;
        }

        .muted {
            margin: 0;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.8;
        }

        .search-form {
            display: flex;
            align-items: center;
            gap: 10px;
            width: min(390px, 100%);
            padding: 6px;
            border: 1px solid #e0e9e2;
            border-radius: 13px;
            background: #fff;
        }

        .search-form:focus-within {
            border-color: #88b4a2;
            box-shadow: 0 0 0 4px rgba(15, 118, 110, 0.05);
        }

        .search-form input {
            width: 100%;
            min-width: 0;
            padding: 10px;
            border: 0;
            outline: 0;
            color: var(--ink);
            background: transparent;
            font-size: 12px;
        }

        .search-form input::placeholder {
            color: #9aa99f;
        }

        .search-form .button {
            min-height: 39px;
            padding: 9px 15px;
        }

        .categories {
            display: flex;
            flex-wrap: wrap;
            gap: 9px;
            margin-bottom: 23px;
        }

        .category-link {
            padding: 10px 15px;
            border: 1px solid #e3ebe4;
            border-radius: 30px;
            background: #fff;
            color: #788c7f;
            font-size: 11px;
            font-weight: 600;
            transition: background 0.2s, color 0.2s;
        }

        .category-link:hover {
            background: #edf5ee;
            color: var(--teal);
        }

        .category-link.active {
            border-color: var(--teal);
            background: var(--teal);
            color: #fff;
        }

        .result-line {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 18px;
            color: #829287;
            font-size: 11px;
        }

        .result-line a {
            color: var(--teal);
            text-decoration: underline;
            text-underline-offset: 3px;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 20px;
        }

        .product-card {
            display: flex;
            flex-direction: column;
            min-width: 0;
            overflow: hidden;
            border: 1px solid #e4ece5;
            border-radius: 18px;
            background: #fff;
            transition: transform 0.25s, box-shadow 0.25s;
        }

        .product-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 16px 35px rgba(35, 69, 44, 0.06);
        }

        .product-photo {
            display: grid;
            place-items: center;
            height: 220px;
            padding: 22px;
            border-bottom: 1px solid #f0f4ef;
            background: #fff;
        }

        .product-photo img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            transition: transform 0.35s ease;
        }

        .product-card:hover .product-photo img {
            transform: scale(1.035);
        }

        .photo-placeholder {
            width: 55px;
            height: 55px;
            color: #a4baaa;
        }

        .product-body {
            display: flex;
            flex: 1;
            flex-direction: column;
            align-items: flex-start;
            padding: 18px;
        }

        .product-category {
            color: #829889;
            font-size: 9px;
            font-weight: 600;
        }

        .product-body h3 {
            margin: 9px 0 13px;
            color: #2f4d3b;
            font-size: 14px;
            font-weight: 700;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .product-price {
            margin-top: auto;
            color: var(--teal);
            font-size: 19px;
            font-weight: 800;
            letter-spacing: -0.6px;
        }

        .product-period {
            margin-top: 4px;
            color: #96a397;
            font-size: 9px;
        }

        .product-stock {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin-top: 13px;
            color: #6b9075;
            font-size: 10px;
        }

        .product-stock::before {
            width: 5px;
            height: 5px;
            border-radius: 50%;
            background: currentColor;
            content: "";
        }

        .product-stock.unavailable {
            color: #9c8e7d;
        }

        .detail-button {
            width: 100%;
            margin-top: 17px;
            padding: 10px;
            border: 1px solid #dfebe1;
            border-radius: 9px;
            background: #f6faf6;
            color: var(--teal);
            font-size: 11px;
            font-weight: 700;
            transition: background 0.2s;
        }

        .detail-button:hover {
            background: #e8f3eb;
        }

        .empty-state {
            grid-column: 1 / -1;
            padding: 65px 24px;
            border: 1px dashed #d9e5db;
            border-radius: 18px;
            background: #fff;
            text-align: center;
        }

        .empty-state h3 {
            margin: 0 0 10px;
            font-size: 17px;
        }

        .empty-state .button {
            margin-top: 20px;
        }

        .pagination {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-top: 30px;
            color: var(--muted);
            font-size: 11px;
        }

        .pagination a {
            padding: 10px 15px;
            border: 1px solid var(--line);
            border-radius: 9px;
            background: #fff;
            color: var(--teal);
        }

        /* Cara meminjam. */
        .how-section {
            padding: 45px;
            border: 1px solid #e3ece2;
            border-radius: 25px;
            background: #eef4eb;
        }

        .steps {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 30px;
            margin-top: 30px;
        }

        .step-number {
            display: grid;
            place-items: center;
            width: 34px;
            height: 34px;
            margin-bottom: 16px;
            border: 1px solid #d9e6d7;
            border-radius: 50%;
            background: #fff;
            color: #61836b;
            font-size: 11px;
            font-weight: 800;
        }

        .step h3 {
            margin: 0 0 10px;
            font-size: 13px;
        }

        .step p {
            margin: 0;
            color: #81907d;
            font-size: 11px;
            line-height: 1.9;
        }

        footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 15px;
            padding-block: 32px;
            color: #8b9b8e;
            font-size: 10px;
        }

        /* Jendela detail. */
        dialog {
            width: min(820px, calc(100% - 32px));
            max-height: calc(100dvh - 40px);
            margin: auto;
            padding: 0;
            overflow: auto;
            border: 1px solid #e2ebe3;
            border-radius: 23px;
            background: #fff;
            color: var(--ink);
            box-shadow: 0 30px 90px rgba(21, 49, 35, 0.2);
        }

        dialog::backdrop {
            background: rgba(22, 43, 32, 0.4);
            backdrop-filter: blur(5px);
        }

        dialog[open] {
            animation: modalEnter 0.22s ease both;
        }

        .modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            padding: 18px 23px;
            border-bottom: 1px solid var(--line);
        }

        .modal-header strong {
            font-size: 12px;
        }

        .close-button {
            display: grid;
            place-items: center;
            width: 33px;
            height: 33px;
            border: 0;
            border-radius: 50%;
            background: #f1f5f0;
            color: #66806d;
        }

        .close-button svg {
            width: 17px;
            height: 17px;
        }

        .modal-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
        }

        .modal-photo {
            display: grid;
            place-items: center;
            min-height: 300px;
            padding: 30px;
        }

        .modal-photo img {
            width: 100%;
            height: 280px;
            object-fit: contain;
        }

        .modal-info {
            min-width: 0;
            padding: 30px 28px 30px 10px;
        }

        .modal-info h2 {
            margin-block: 10px 16px;
            font-size: 25px;
            overflow-wrap: anywhere;
        }

        .modal-price {
            margin-bottom: 5px;
            color: var(--teal);
            font-size: 26px;
            font-weight: 800;
        }

        .modal-description {
            margin-top: 20px;
            color: #748578;
            font-size: 12px;
            line-height: 1.95;
            white-space: pre-line;
            overflow-wrap: anywhere;
        }

        .modal-bottom {
            display: flex;
            justify-content: flex-end;
            padding: 0 25px 23px;
        }

        .modal-photo img[hidden],
        .modal-photo svg[hidden] {
            display: none;
        }

        /* Animasi. */
        .enter {
            animation: enter 0.65s ease both;
        }

        .enter-delay {
            animation-delay: 0.12s;
        }

        @keyframes enter {
            from {
                opacity: 0;
                transform: translateY(18px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @keyframes float {

            0%,
            100% {
                transform: translateY(0) rotate(-3deg);
            }

            50% {
                transform: translateY(-9px) rotate(-2deg);
            }
        }

        @keyframes modalEnter {
            from {
                opacity: 0;
                transform: translateY(12px) scale(0.985);
            }

            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        :focus-visible {
            outline: 3px solid #78c6b2;
            outline-offset: 4px;
        }

        @media (max-width: 1050px) {
            .grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }

            .hero {
                gap: 30px;
            }

            .hero-visual {
                padding: 18px;
            }

            .showcase {
                min-height: 300px;
            }

            .showcase img {
                height: 230px;
            }
        }

        @media (max-width: 800px) {
            .container {
                width: calc(100% - 40px);
            }

            .nav-links {
                gap: 18px;
            }

            .hero {
                gap: 20px;
                padding-top: 45px;
            }

            h1 {
                font-size: 39px;
                letter-spacing: -1.8px;
            }

            .hero-description {
                font-size: 12px;
            }

            .showcase {
                min-height: 250px;
                padding: 20px;
            }

            .showcase img {
                height: 190px;
            }

            .floating-label {
                right: -5px;
                padding: 12px;
            }

            .benefits {
                gap: 15px;
            }

            .benefit {
                align-items: flex-start;
            }

            .benefit-icon {
                width: 35px;
                height: 35px;
            }

            .grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .section-heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .search-form {
                width: 100%;
            }

            .steps {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .navbar {
                min-height: 72px;
                gap: 12px;
            }

            .nav-links {
                display: none;
            }

            .brand-name {
                font-size: 20px;
            }

            .account-button {
                max-width: 155px;
                min-height: 40px;
                padding: 10px 13px;
                font-size: 11px;
            }

            .hero {
                grid-template-columns: 1fr;
                gap: 25px;
                padding-block: 40px;
            }

            h1 {
                max-width: 440px;
                font-size: clamp(35px, 9vw, 46px);
            }

            .hero-description {
                max-width: 420px;
                font-size: 13px;
            }

            .hero-visual {
                width: min(360px, 100%);
                margin: 0 auto;
                padding: 24px;
            }

            .showcase {
                min-height: 245px;
            }

            .showcase img {
                height: 210px;
            }

            .benefits {
                grid-template-columns: 1fr;
                gap: 20px;
            }

            .benefit {
                align-items: center;
            }

            .catalog {
                padding-block: 42px;
            }

            h2 {
                font-size: 25px;
            }

            .grid {
                gap: 12px;
            }

            .product-photo {
                height: 165px;
                padding: 15px;
            }

            .product-body {
                padding: 13px;
            }

            .product-body h3 {
                font-size: 12px;
            }

            .product-price {
                font-size: 17px;
            }

            .product-category {
                font-size: 8px;
            }

            .how-section {
                padding: 26px;
            }

            .steps {
                gap: 25px 20px;
            }

            .modal-grid {
                grid-template-columns: 1fr;
            }

            .modal-photo {
                min-height: 0;
                padding: 20px;
            }

            .modal-photo img {
                height: 210px;
            }

            .modal-info {
                padding: 5px 24px 25px;
            }

            .modal-info h2 {
                font-size: 23px;
            }
        }

        @media (max-width: 360px) {

            .grid,
            .steps {
                grid-template-columns: 1fr;
            }

            .product-photo {
                height: 220px;
            }

            .product-body {
                padding: 18px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            html {
                scroll-behavior: auto;
            }

            *,
            *::before,
            *::after {
                animation: none !important;
                transition: none !important;
            }

            .showcase {
                transform: none;
            }

            .button:hover,
            .product-card:hover,
            .product-card:hover .product-photo img {
                transform: none;
            }
        }
    </style>
</head>

<body>
    <!-- Ikon dipakai ulang tanpa library tambahan. -->
    <svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" aria-hidden="true"
        style="position: absolute; overflow: hidden;">
        <symbol id="icon-medical" viewBox="0 0 24 24">
            <rect x="3" y="6" width="18" height="15" rx="3" />
            <path d="M9 6V4h6v2M12 10v7M8.5 13.5h7" />
        </symbol>

        <symbol id="icon-arrow" viewBox="0 0 24 24">
            <path d="M5 12h14M13 6l6 6-6 6" />
        </symbol>

        <symbol id="icon-check" viewBox="0 0 24 24">
            <path d="m7 12 3 3 7-7" />
            <path d="M12 3 4 6v6c0 4 4 7 8 9 4-2 8-5 8-9V6l-8-3Z" />
        </symbol>

        <symbol id="icon-clock" viewBox="0 0 24 24">
            <circle cx="12" cy="12" r="9" />
            <path d="M12 7v5l3 2" />
        </symbol>

        <symbol id="icon-price" viewBox="0 0 24 24">
            <rect x="3" y="5" width="18" height="14" rx="3" />
            <path d="M3 10h18M7 15h4" />
        </symbol>
    </svg>

    <header class="site-header">
        <div class="container navbar">
            <a class="brand" href="index.php" aria-label="Beranda MEDIRA">
                <span class="brand-mark" aria-hidden="true">M</span>
                <span class="brand-name">MEDIRA</span>
            </a>

            <nav class="nav-links" aria-label="Navigasi utama">
                <a href="index.php">Beranda</a>
                <a href="#katalog">Katalog Alat</a>
                <a href="#cara-meminjam">Cara Meminjam</a>
            </nav>

            <?php if ($akun): ?>
                <a class="button account-button" href="dashboard.php">
                    <span><?= e($namaPendek) ?></span>

                    <svg fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <use href="#icon-arrow" />
                    </svg>
                </a>
            <?php else: ?>
                <a class="button account-button" href="login.php">
                    Masuk

                    <svg fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <use href="#icon-arrow" />
                    </svg>
                </a>
            <?php endif; ?>
        </div>
    </header>

    <main>
        <section class="container hero">
            <div class="enter">
                <span class="eyebrow">Peminjaman alat medis</span>

                <h1>
                    Kebutuhan medis,<br>
                    <span>lebih mudah</span><br>
                    dijangkau.
                </h1>

                <p class="hero-description">
                    Temukan alat medis yang kamu butuhkan.
                    Lihat pilihan alat, ketersediaan, dan tarif
                    hariannya dalam satu tempat.
                </p>

                <div class="hero-actions">
                    <a class="button" href="#katalog">
                        Jelajahi Alat

                        <svg fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <use href="#icon-arrow" />
                        </svg>
                    </a>

                    <a class="text-link" href="#cara-meminjam">
                        Bagaimana cara meminjam?
                    </a>
                </div>

                <div class="hero-note">
                    <svg fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                        <use href="#icon-medical" />
                    </svg>

                    Lihat katalog tanpa perlu masuk akun.
                </div>
            </div>

            <div class="hero-visual enter enter-delay">
                <div class="showcase">
                    <?php if ($fotoHero): ?>
                        <img src="<?= e($fotoHero) ?>" alt="Pilihan alat medis MEDIRA" fetchpriority="high">
                    <?php else: ?>
                        <svg class="showcase-symbol" fill="none" stroke="currentColor" stroke-width="1.1"
                            aria-hidden="true">
                            <use href="#icon-medical" />
                        </svg>
                    <?php endif; ?>
                </div>

                <div class="floating-label">
                    <span class="floating-icon">
                        <svg fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                            <use href="#icon-clock" />
                        </svg>
                    </span>

                    <span>
                        <strong>Pinjam sesuai kebutuhan</strong>
                        <small>Pilih alat dan durasi peminjaman</small>
                    </span>
                </div>
            </div>
        </section>

        <section class="container benefits" aria-label="Informasi layanan">
            <div class="benefit">
                <span class="benefit-icon">
                    <svg fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                        <use href="#icon-medical" />
                    </svg>
                </span>

                <div>
                    <strong>Beragam pilihan alat</strong>
                    <p>Telusuri alat berdasarkan kebutuhanmu.</p>
                </div>
            </div>

            <div class="benefit">
                <span class="benefit-icon">
                    <svg fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                        <use href="#icon-price" />
                    </svg>
                </span>

                <div>
                    <strong>Tarif terlihat jelas</strong>
                    <p>Lihat biaya per unit alat per hari.</p>
                </div>
            </div>

            <div class="benefit">
                <span class="benefit-icon">
                    <svg fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                        <use href="#icon-check" />
                    </svg>
                </span>

                <div>
                    <strong>Ketersediaan terpantau</strong>
                    <p>Cek jumlah unit yang bisa dipinjam.</p>
                </div>
            </div>
        </section>

        <section class="container catalog" id="katalog">
            <div class="section-heading">
                <div>
                    <span class="eyebrow">Pilihan untuk kebutuhanmu</span>
                    <h2>Temukan alat yang tepat.</h2>

                    <p class="muted">
                        Jelajahi katalog dan lihat informasi setiap alat.
                    </p>
                </div>

                <form class="search-form" method="get" action="index.php#katalog" role="search">

                    <input type="hidden" name="kategori" value="<?= $kategoriId ?: '' ?>">

                    <input type="search" name="cari" maxlength="100" value="<?= e($cari) ?>"
                        placeholder="Cari nama alat medis..." aria-label="Cari alat medis">

                    <button class="button" type="submit">Cari</button>
                </form>
            </div>

            <nav class="categories" aria-label="Kategori alat">
                <a class="category-link <?= $kategoriId === 0 ? 'active' : '' ?>" href="<?= e(katalogUrl($cari, 0)) ?>"
                    <?= $kategoriId === 0 ? 'aria-current="page"' : '' ?>>
                    Semua Alat
                </a>

                <?php foreach ($kategori as $itemKategori): ?>
                    <a class="category-link <?= $kategoriId === (int) $itemKategori['id'] ? 'active' : '' ?>" href="<?= e(katalogUrl(
                                 $cari,
                                 (int) $itemKategori['id']
                             )) ?>" <?= $kategoriId === (int) $itemKategori['id']
                                  ? 'aria-current="page"'
                                  : '' ?>>
                        <?= e($itemKategori['nama']) ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="result-line">
                <span>
                    <?= number_format($total, 0, ',', '.') ?> alat
                    · <?= e($namaKategori) ?>

                    <?php if ($cari !== ''): ?>
                        · Pencarian “<?= e($cari) ?>”
                    <?php endif; ?>
                </span>

                <?php if ($cari !== '' || $kategoriId > 0): ?>
                    <a href="index.php#katalog">Hapus filter</a>
                <?php endif; ?>
            </div>

            <div class="grid">
                <?php if (!$alat): ?>
                    <div class="empty-state">
                        <h3>
                            <?= $cari !== '' || $kategoriId
                                ? 'Alat yang dicari belum ditemukan'
                                : 'Katalog belum tersedia' ?>
                        </h3>

                        <p class="muted">
                            <?= $cari !== '' || $kategoriId
                                ? 'Coba gunakan nama alat atau kategori lain.'
                                : 'Alat akan tampil setelah ditambahkan oleh admin.' ?>
                        </p>

                        <?php if ($cari !== '' || $kategoriId): ?>
                            <a class="button secondary" href="index.php#katalog">
                                Lihat semua alat
                            </a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <?php foreach ($alat as $item): ?>
                        <?php
                        $foto = fotoValid($item['foto']);
                        $tersedia = (int) $item['tersedia'];

                        $gratis = (float) $item['tarif_per_hari'] === 0.0;

                        $detail = json_encode(
                            [
                                'nama' => $item['nama'],
                                'kategori' => $item['kategori'],
                                'deskripsi' => $item['deskripsi']
                                    ?: 'Belum ada deskripsi alat.',
                                'foto' => $foto,
                                'harga' => $gratis
                                    ? 'Gratis'
                                    : rupiah($item['tarif_per_hari']),
                                'periode' => $gratis
                                    ? 'Tanpa biaya peminjaman'
                                    : 'per unit / hari',
                                'tersedia' => $tersedia,
                            ],
                            JSON_UNESCAPED_UNICODE
                            | JSON_INVALID_UTF8_SUBSTITUTE
                            | JSON_THROW_ON_ERROR
                        );
                        ?>

                        <article class="product-card">
                            <div class="product-photo">
                                <?php if ($foto): ?>
                                    <img src="<?= e($foto) ?>" alt="<?= e($item['nama']) ?>" loading="lazy" decoding="async">
                                <?php else: ?>
                                    <svg class="photo-placeholder" fill="none" stroke="currentColor" stroke-width="1.2"
                                        aria-label="Foto belum tersedia">
                                        <use href="#icon-medical" />
                                    </svg>
                                <?php endif; ?>
                            </div>

                            <div class="product-body">
                                <span class="product-category">
                                    <?= e($item['kategori']) ?>
                                </span>

                                <h3><?= e($item['nama']) ?></h3>

                                <strong class="product-price">
                                    <?= $gratis
                                        ? 'Gratis'
                                        : rupiah($item['tarif_per_hari']) ?>
                                </strong>

                                <span class="product-period">
                                    <?= $gratis
                                        ? 'Tanpa biaya peminjaman'
                                        : 'per unit / hari' ?>
                                </span>

                                <span class="product-stock <?= $tersedia === 0 ? 'unavailable' : '' ?>">
                                    <?= $tersedia > 0
                                        ? $tersedia . ' unit tersedia'
                                        : 'Stok belum tersedia' ?>
                                </span>

                                <button class="detail-button" type="button" data-detail="<?= e($detail) ?>"
                                    aria-haspopup="dialog" aria-controls="detail-dialog"
                                    aria-label="Lihat detail <?= e($item['nama']) ?>">
                                    Lihat Detail
                                </button>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <?php if ($pages > 1): ?>
                <nav class="pagination" aria-label="Halaman katalog">
                    <?php if ($page > 1): ?>
                        <a href="<?= e(katalogUrl(
                            $cari,
                            $kategoriId,
                            $page - 1
                        )) ?>">
                            ← Sebelumnya
                        </a>
                    <?php endif; ?>

                    <span>Halaman <?= $page ?> dari <?= $pages ?></span>

                    <?php if ($page < $pages): ?>
                        <a href="<?= e(katalogUrl(
                            $cari,
                            $kategoriId,
                            $page + 1
                        )) ?>">
                            Berikutnya →
                        </a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>

        <section class="container how-section" id="cara-meminjam">
            <span class="eyebrow">Alur peminjaman</span>

            <h2>Dari memilih, sampai kembali.</h2>

            <p class="muted">
                Kenali langkah peminjaman sebelum mengajukan alat.
            </p>

            <div class="steps">
                <article class="step">
                    <span class="step-number">01</span>
                    <h3>Pilih alat</h3>
                    <p>
                        Cari alat dan periksa informasi,
                        ketersediaan, serta tarif hariannya.
                    </p>
                </article>

                <article class="step">
                    <span class="step-number">02</span>
                    <h3>Ajukan peminjaman</h3>
                    <p>
                        Masuk akun, tentukan jumlah dan tanggal,
                        lalu kirim pengajuan kepada admin.
                    </p>
                </article>

                <article class="step">
                    <span class="step-number">03</span>
                    <h3>Persetujuan & pembayaran</h3>
                    <p>
                        Setelah pengajuan disetujui, selesaikan
                        pembayaran sesuai tagihan.
                    </p>
                </article>

                <article class="step">
                    <span class="step-number">04</span>
                    <h3>Ambil & kembalikan</h3>
                    <p>
                        Ambil alat sesuai jadwal dan kembalikan
                        sebelum melewati batas peminjaman.
                    </p>
                </article>
            </div>
        </section>
    </main>

    <footer class="container">
        <a class="brand" href="index.php">
            <span class="brand-name">MEDIRA</span>
        </a>

        <span>© <?= date('Y') ?> MEDIRA. Sistem Peminjaman Alat Medis.</span>

        <a href="#katalog">Jelajahi katalog ↑</a>
    </footer>

    <dialog id="detail-dialog" aria-labelledby="detail-name">
        <div class="modal-header">
            <strong>Detail alat</strong>

            <button class="close-button" type="button" id="close-detail" aria-label="Tutup detail">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path d="m6 6 12 12M18 6 6 18" />
                </svg>
            </button>
        </div>

        <div class="modal-grid">
            <div class="modal-photo">
                <img id="detail-photo" alt="" hidden>

                <svg id="detail-placeholder" class="photo-placeholder" fill="none" stroke="currentColor"
                    stroke-width="1.2" aria-hidden="true">
                    <use href="#icon-medical" />
                </svg>
            </div>

            <div class="modal-info">
                <span class="product-category" id="detail-category"></span>
                <h2 id="detail-name"></h2>

                <div class="modal-price" id="detail-price"></div>
                <p class="muted" id="detail-period"></p>

                <span class="product-stock" id="detail-stock"></span>

                <p class="modal-description" id="detail-description"></p>
            </div>
        </div>

        <div class="modal-bottom">
            <button class="button secondary" type="button" id="back-to-catalog">
                Kembali ke katalog
            </button>
        </div>
    </dialog>

    <script>
        const dialog = document.getElementById('detail-dialog');
        const photo = document.getElementById('detail-photo');
        const placeholder = document.getElementById('detail-placeholder');
        const stock = document.getElementById('detail-stock');

        let lastTrigger = null;

        document.querySelectorAll('[data-detail]').forEach((button) => {
            button.addEventListener('click', () => {
                let detail;

                try {
                    detail = JSON.parse(button.dataset.detail);
                } catch (error) {
                    return;
                }

                lastTrigger = button;

                document.getElementById('detail-name').textContent =
                    detail.nama;

                document.getElementById('detail-category').textContent =
                    detail.kategori;

                document.getElementById('detail-price').textContent =
                    detail.harga;

                document.getElementById('detail-period').textContent =
                    detail.periode;

                document.getElementById('detail-description').textContent =
                    detail.deskripsi;

                stock.textContent = detail.tersedia > 0
                    ? `${detail.tersedia} unit tersedia`
                    : 'Stok belum tersedia';

                stock.classList.toggle(
                    'unavailable',
                    detail.tersedia === 0
                );

                if (detail.foto) {
                    photo.src = detail.foto;
                    photo.alt = detail.nama;
                    photo.hidden = false;
                    placeholder.hidden = true;
                } else {
                    photo.removeAttribute('src');
                    photo.alt = '';
                    photo.hidden = true;
                    placeholder.hidden = false;
                }

                dialog.showModal();
                document.body.classList.add('modal-open');
            });
        });

        function closeDetail() {
            dialog.close();
        }

        document.getElementById('close-detail').addEventListener(
            'click',
            closeDetail
        );

        document.getElementById('back-to-catalog').addEventListener(
            'click',
            closeDetail
        );

        dialog.addEventListener('click', (event) => {
            if (event.target !== dialog) {
                return;
            }

            const bounds = dialog.getBoundingClientRect();

            if (
                event.clientX < bounds.left
                || event.clientX > bounds.right
                || event.clientY < bounds.top
                || event.clientY > bounds.bottom
            ) {
                closeDetail();
            }
        });

        dialog.addEventListener('close', () => {
            document.body.classList.remove('modal-open');

            if (lastTrigger) {
                lastTrigger.focus();
            }
        });
    </script>
</body>

</html>