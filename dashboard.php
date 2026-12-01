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

function ambilData(
    PDO $pdo,
    string $sql,
    array $params = []
): array {
    $query = $pdo->prepare($sql);
    $query->execute($params);

    return $query->fetchAll();
}

function hitung(
    PDO $pdo,
    string $sql,
    array $params = []
): int {
    $query = $pdo->prepare($sql);
    $query->execute($params);

    return (int) $query->fetchColumn();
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
    'SELECT id, nama, email, foto_profil, role, aktif, email_verified_at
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

$admin = $akun['role'] === 'admin';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$scope = $admin ? '' : ' AND p.user_id = ?';
$scopeParams = $admin ? [] : [(int) $akun['id']];

/*
 * Membuat file Excel.
 * Isi sel disimpan sebagai teks, bukan formula.
 */
function unduhExcel(array $baris, string $namaFile): void
{
    $xmlEscape = static fn(string $nilai): string =>
        htmlspecialchars(
            $nilai,
            ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );

    $sheet = '<?xml version="1.0" encoding="UTF-8"?>';
    $sheet .= '<worksheet xmlns="http://schemas.openxmlformats.org/';
    $sheet .= 'spreadsheetml/2006/main"><sheetData>';

    foreach ($baris as $nomor => $kolom) {
        $sheet .= '<row r="' . ($nomor + 1) . '">';

        foreach ($kolom as $nilai) {
            $sheet .= '<c t="inlineStr"><is><t xml:space="preserve">';
            $sheet .= $xmlEscape((string) ($nilai ?? ''));
            $sheet .= '</t></is></c>';
        }

        $sheet .= '</row>';
    }

    $sheet .= '</sheetData></worksheet>';

    $temp = tempnam(sys_get_temp_dir(), 'medira_');

    if ($temp === false) {
        throw new RuntimeException(
            'Tidak dapat membuat file sementara.'
        );
    }

    $zip = new ZipArchive();

    try {
        if ($zip->open($temp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException(
                'Tidak dapat membuat arsip Excel.'
            );
        }

        $files = [
            '[Content_Types].xml' =>
                '<?xml version="1.0" encoding="UTF-8"?>
                <Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
                    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
                    <Default Extension="xml" ContentType="application/xml"/>
                    <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
                    <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
                </Types>',

            '_rels/.rels' =>
                '<?xml version="1.0" encoding="UTF-8"?>
                <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
                </Relationships>',

            'xl/workbook.xml' =>
                '<?xml version="1.0" encoding="UTF-8"?>
                <workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"
                    xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
                    <sheets>
                        <sheet name="Laporan MEDIRA" sheetId="1" r:id="rId1"/>
                    </sheets>
                </workbook>',

            'xl/_rels/workbook.xml.rels' =>
                '<?xml version="1.0" encoding="UTF-8"?>
                <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
                </Relationships>',

            'xl/worksheets/sheet1.xml' => $sheet,
        ];

        foreach ($files as $path => $isi) {
            if (!$zip->addFromString($path, $isi)) {
                throw new RuntimeException(
                    'Gagal menulis isi Excel.'
                );
            }
        }

        if (!$zip->close()) {
            throw new RuntimeException(
                'Gagal menyelesaikan Excel.'
            );
        }

        header(
            'Content-Type: application/vnd.openxmlformats-officedocument.'
            . 'spreadsheetml.sheet'
        );

        header(
            'Content-Disposition: attachment; filename="'
            . $namaFile . '"'
        );

        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . filesize($temp));

        readfile($temp);
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }

    exit;
}

function tanggalValid(string $nilai): bool
{
    $tanggal = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $nilai
    );

    return $tanggal !== false
        && $tanggal->format('Y-m-d') === $nilai;
}

$pesanError = '';
$jenis = 'pengajuan';
$mulai = date('Y-m-01');
$akhir = date('Y-m-d');

/*
 * Proses ekspor.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';

    $jenis = is_string($_POST['jenis'] ?? null)
        ? $_POST['jenis']
        : '';

    $mulai = is_string($_POST['mulai'] ?? null)
        ? $_POST['mulai']
        : '';

    $akhir = is_string($_POST['akhir'] ?? null)
        ? $_POST['akhir']
        : '';

    $pilihan = $admin
        ? ['pengajuan', 'pengembalian', 'stok']
        : ['pengajuan', 'pengembalian'];

    if (
        !is_string($token)
        || !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        $pesanError = 'Sesi tidak valid. Muat ulang halaman.';
    } elseif (!in_array($jenis, $pilihan, true)) {
        $pesanError = 'Jenis laporan tidak tersedia.';
    } elseif (
        $jenis !== 'stok'
        && (
            !tanggalValid($mulai)
            || !tanggalValid($akhir)
            || $mulai > $akhir
            || $akhir >= '9999-12-31'
        )
    ) {
        $pesanError = 'Periksa kembali rentang tanggal laporan.';
    } elseif (!class_exists('ZipArchive')) {
        $pesanError = 'Ekspor membutuhkan ekstensi ZIP PHP. '
            . 'Aktifkan extension=zip pada php.ini, '
            . 'lalu restart server PHP.';
    } else {
        try {
            $baris = [
                ['MEDIRA — Laporan ' . ucfirst($jenis)],
                [
                    $jenis === 'stok'
                    ? 'Snapshot stok: ' . date('d/m/Y H:i')
                    : "Periode: {$mulai} sampai {$akhir}",
                ],
                [],
            ];

            if ($jenis === 'stok') {
                $data = ambilData(
                    $pdo,
                    'SELECT a.nama,
                            u.kode_unit,
                            l.nama AS lokasi,
                            u.kondisi,
                            u.status
                     FROM unit_alat u
                     JOIN alat a ON a.id = u.alat_id
                     JOIN lokasi l ON l.id = u.lokasi_id
                     ORDER BY a.nama, u.kode_unit'
                );

                $baris[] = [
                    'Nama alat',
                    'Kode unit',
                    'Lokasi',
                    'Kondisi',
                    'Status',
                ];

                foreach ($data as $item) {
                    $baris[] = array_values($item);
                }
            } else {
                $akhirEksklusif = (new DateTimeImmutable($akhir))
                    ->modify('+1 day')
                    ->format('Y-m-d');

                $params = array_merge(
                    [$mulai, $akhirEksklusif],
                    $scopeParams
                );

                if ($jenis === 'pengajuan') {
                    $data = ambilData(
                        $pdo,
                        "SELECT p.kode_pengajuan,
                                u.nama,
                                p.created_at,
                                p.tanggal_ambil,
                                p.batas_kembali,
                                p.status
                         FROM pengajuan p
                         JOIN users u ON u.id = p.user_id
                         WHERE p.created_at >= ?
                           AND p.created_at < ? {$scope}
                         ORDER BY p.created_at DESC",
                        $params
                    );

                    $baris[] = [
                        'Kode',
                        'Peminjam',
                        'Diajukan',
                        'Rencana ambil',
                        'Batas kembali',
                        'Status',
                    ];
                } else {
                    $data = ambilData(
                        $pdo,
                        "SELECT p.kode_pengajuan,
                                u.nama,
                                k.dikembalikan_at,
                                a.nama AS alat,
                                ua.kode_unit,
                                dk.kondisi_akhir,
                                dk.kelengkapan_akhir,
                                dk.catatan
                         FROM pengembalian k
                         JOIN pengajuan p
                             ON p.id = k.pengajuan_id
                         JOIN users u
                             ON u.id = p.user_id
                         JOIN detail_pengembalian dk
                             ON dk.pengembalian_id = k.id
                         JOIN peminjaman_unit pu
                             ON pu.id = dk.peminjaman_unit_id
                         JOIN unit_alat ua
                             ON ua.id = pu.unit_alat_id
                         JOIN alat a
                             ON a.id = ua.alat_id
                         WHERE k.dikembalikan_at >= ?
                           AND k.dikembalikan_at < ? {$scope}
                         ORDER BY k.dikembalikan_at DESC",
                        $params
                    );

                    $baris[] = [
                        'Kode pengajuan',
                        'Peminjam',
                        'Dikembalikan',
                        'Alat',
                        'Kode unit',
                        'Kondisi akhir',
                        'Kelengkapan',
                        'Catatan',
                    ];
                }

                foreach ($data as $item) {
                    $baris[] = array_values($item);
                }
            }

            unduhExcel(
                $baris,
                'MEDIRA-' . $jenis . '-'
                . date('Ymd-His') . '.xlsx'
            );
        } catch (Throwable $exception) {
            error_log(
                'Ekspor MEDIRA: ' . $exception->getMessage()
            );

            $pesanError = 'Laporan belum dapat diunduh. '
                . 'Periksa log PHP.';
        }
    }
}

/*
 * Ringkasan data.
 */
$menunggu = hitung(
    $pdo,
    "SELECT COUNT(*)
     FROM pengajuan p
     WHERE p.status = 'menunggu' {$scope}",
    $scopeParams
);

$aktif = hitung(
    $pdo,
    "SELECT COUNT(*)
     FROM pengajuan p
     WHERE p.status = 'dipinjam' {$scope}",
    $scopeParams
);

$terlambat = hitung(
    $pdo,
    "SELECT COUNT(*)
     FROM pengajuan p
     WHERE p.status = 'dipinjam'
       AND p.batas_kembali < ? {$scope}
       AND EXISTS (
           SELECT 1
           FROM detail_pengajuan dp
           JOIN peminjaman_unit pu
               ON pu.detail_pengajuan_id = dp.id
           WHERE dp.pengajuan_id = p.id
             AND pu.diserahkan_at IS NOT NULL
             AND pu.dibatalkan_at IS NULL
             AND NOT EXISTS (
                 SELECT 1
                 FROM detail_pengembalian dk
                 WHERE dk.peminjaman_unit_id = pu.id
             )
       )",
    array_merge([date('Y-m-d')], $scopeParams)
);

if ($admin) {
    $kartu = [
        [
            'Unit tersedia',
            hitung(
                $pdo,
                "SELECT COUNT(*)
                 FROM unit_alat
                 WHERE status = 'tersedia'"
            ),
            'Siap dipinjam',
            'teal',
        ],
        [
            'Unit dipinjam',
            hitung(
                $pdo,
                "SELECT COUNT(*)
                 FROM unit_alat
                 WHERE status = 'dipinjam'"
            ),
            'Sedang digunakan',
            'blue',
        ],
        [
            'Pengajuan menunggu',
            $menunggu,
            'Perlu diperiksa',
            'amber',
        ],
        [
            'Peminjaman terlambat',
            $terlambat,
            'Belum seluruhnya kembali',
            'red',
        ],
    ];
} else {
    $kartu = [
        [
            'Pengajuan menunggu',
            $menunggu,
            'Menunggu keputusan admin',
            'amber',
        ],
        [
            'Disetujui',
            hitung(
                $pdo,
                "SELECT COUNT(*)
                 FROM pengajuan p
                 WHERE p.status = 'disetujui' {$scope}",
                $scopeParams
            ),
            'Menunggu penyerahan',
            'teal',
        ],
        [
            'Peminjaman aktif',
            $aktif,
            'Transaksi berjalan',
            'blue',
        ],
        [
            'Peminjaman terlambat',
            $terlambat,
            'Segera kembalikan alat',
            'red',
        ],
    ];
}

$terbaru = ambilData(
    $pdo,
    "SELECT p.kode_pengajuan,
            u.nama,
            p.tanggal_ambil,
            p.batas_kembali,
            p.status
     FROM pengajuan p
     JOIN users u ON u.id = p.user_id
     WHERE 1 = 1 {$scope}
     ORDER BY p.created_at DESC, p.id DESC
     LIMIT 5",
    $scopeParams
);

/*
 * Grafik peminjaman enam bulan terakhir.
 */
$bulanAwal = (new DateTimeImmutable('first day of this month'))
    ->modify('-5 months');

$bulanAkhir = new DateTimeImmutable(
    'first day of next month'
);

$bulanan = ambilData(
    $pdo,
    "SELECT DATE_FORMAT(t.pertama, '%Y-%m') AS bulan,
            COUNT(*) AS jumlah
     FROM (
         SELECT p.id,
                MIN(pu.diserahkan_at) AS pertama
         FROM pengajuan p
         JOIN detail_pengajuan dp
             ON dp.pengajuan_id = p.id
         JOIN peminjaman_unit pu
             ON pu.detail_pengajuan_id = dp.id
         WHERE pu.diserahkan_at IS NOT NULL {$scope}
         GROUP BY p.id
     ) t
     WHERE t.pertama >= ?
       AND t.pertama < ?
     GROUP BY DATE_FORMAT(t.pertama, '%Y-%m')
     ORDER BY bulan",
    array_merge(
        $scopeParams,
        [
            $bulanAwal->format('Y-m-d'),
            $bulanAkhir->format('Y-m-d'),
        ]
    )
);

$petaBulan = array_column($bulanan, 'jumlah', 'bulan');

$namaBulan = [
    1 => 'Jan',
    'Feb',
    'Mar',
    'Apr',
    'Mei',
    'Jun',
    'Jul',
    'Agu',
    'Sep',
    'Okt',
    'Nov',
    'Des',
];

$grafik = [];

for ($i = 0; $i < 6; $i++) {
    $bulan = $bulanAwal->modify("+{$i} months");

    $grafik[] = [
        'label' => $namaBulan[(int) $bulan->format('n')]
            . ' ' . $bulan->format('y'),
        'jumlah' => (int) (
            $petaBulan[$bulan->format('Y-m')] ?? 0
        ),
    ];
}

$maksimum = max([
    1,
    ...array_map(
        'intval',
        array_column($grafik, 'jumlah')
    ),
]);

$populer = ambilData(
    $pdo,
    "SELECT a.nama,
            COUNT(*) AS jumlah
     FROM peminjaman_unit pu
     JOIN detail_pengajuan dp
         ON dp.id = pu.detail_pengajuan_id
     JOIN pengajuan p
         ON p.id = dp.pengajuan_id
     JOIN alat a
         ON a.id = dp.alat_id
     WHERE pu.diserahkan_at IS NOT NULL {$scope}
     GROUP BY a.id, a.nama
     ORDER BY jumlah DESC, a.nama
     LIMIT 5",
    $scopeParams
);

$maksPopuler = max([
    1,
    ...array_map(
        'intval',
        array_column($populer, 'jumlah')
    ),
]);

$statusLabel = [
    'menunggu' => 'Menunggu',
    'disetujui' => 'Disetujui',
    'ditolak' => 'Ditolak',
    'dibatalkan' => 'Dibatalkan',
    'dipinjam' => 'Dipinjam',
    'selesai' => 'Selesai',
];

$inisial = function_exists('mb_substr')
    ? mb_strtoupper(mb_substr($akun['nama'], 0, 1))
    : strtoupper(substr($akun['nama'], 0, 1));

$fotoProfil = null;

if (
    is_string($akun['foto_profil'] ?? null)
    && preg_match(
        '~^uploads/profil/[a-f0-9]{32}\.jpg$~D',
        $akun['foto_profil']
    )
    && is_file(__DIR__ . '/' . $akun['foto_profil'])
) {
    $fotoProfil = $akun['foto_profil'];
}

$jam = (int) date('G');

$sapaan = $jam < 11
    ? 'Selamat pagi'
    : ($jam < 15
        ? 'Selamat siang'
        : ($jam < 18
            ? 'Selamat sore'
            : 'Selamat malam'));

$activeMenu = 'dashboard';
$pageTitle = 'Dashboard';

$ikonKartu = [
    'teal' => '🩺',
    'blue' => '📦',
    'amber' => '📝',
    'red' => '⏳',
];
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Dashboard | MEDIRA</title>

    <!-- Dimuat di head agar lebar sidebar langsung mengikuti pilihan terakhir. -->
    <script src="assets/js/dashboard.js?v=<?= filemtime(__DIR__ . '/assets/js/dashboard.js') ?>"></script>

    <link rel="stylesheet" href="assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/assets/css/dashboard.css') ?>">
</head>

<body>
    <?php require __DIR__ . '/includes/sidebar.php'; ?>

    <div class="workspace">
        <?php require __DIR__ . '/includes/topbar.php'; ?>

        <main>
            <div class="welcome">
                <div>
                    <span class="eyebrow">DASHBOARD MEDIRA</span>

                    <h1>
                        <?= e($sapaan) ?>,
                        <?= e($akun['nama']) ?> 👋
                    </h1>

                    <p class="muted">
                        <?= $admin
                            ? 'Semua aktivitas alat medis, dalam satu pandangan.'
                            : 'Lihat pengajuan dan pantau peminjaman kamu di sini.' ?>
                    </p>
                </div>

                <div class="welcome-actions">
                    <span class="date-chip">
                        📅 <?= date('d / m / Y') ?>
                    </span>

                    <button class="button" type="button" id="open-export">
                        ↓ Ekspor laporan
                    </button>
                </div>
            </div>

            <?php if ($pesanError !== ''): ?>
                <div class="error" role="alert">
                    <?= e($pesanError) ?>
                </div>
            <?php endif; ?>

            <section class="stats" aria-label="Ringkasan data">
                <?php foreach (
                    $kartu as [$label, $angka, $catatan, $warna]
                ): ?>
                    <article class="stat">
                        <div class="stat-top">
                            <span><?= e($label) ?></span>

                            <span class="stat-icon <?= e($warna) ?>" aria-hidden="true">
                                <?= $ikonKartu[$warna] ?? '📊' ?>
                            </span>
                        </div>

                        <div class="number">
                            <?= number_format($angka, 0, ',', '.') ?>
                        </div>

                        <small><?= e($catatan) ?></small>
                    </article>
                <?php endforeach; ?>
            </section>

            <div class="chart-grid">
                <section class="panel">
                    <div class="panel-heading">
                        <div>
                            <h2>Aktivitas peminjaman</h2>

                            <p class="muted">
                                Transaksi mulai dipinjam · 6 bulan terakhir
                            </p>
                        </div>

                        <span class="muted" aria-hidden="true">📈</span>
                    </div>

                    <div class="chart" aria-label="Grafik peminjaman bulanan">
                        <?php foreach ($grafik as $bulan): ?>
                            <div class="chart-column">
                                <div class="bar-space">
                                    <div class="bar" style="--tinggi: <?= round(
                                        $bulan['jumlah'] / $maksimum * 80,
                                        2
                                    ) ?>%" title="<?= e($bulan['label']) ?>: <?= (int) $bulan['jumlah'] ?> transaksi">
                                        <span class="bar-value">
                                            <?= (int) $bulan['jumlah'] ?>
                                        </span>
                                    </div>
                                </div>

                                <span class="bar-label">
                                    <?= e($bulan['label']) ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section class="panel">
                    <div class="panel-heading">
                        <div>
                            <h2>Alat paling sering dipinjam</h2>

                            <p class="muted">
                                Total unit yang diserahkan · seluruh waktu
                            </p>
                        </div>

                        <span class="muted" aria-hidden="true">🩺</span>
                    </div>

                    <?php if (!$populer): ?>
                        <div class="empty">
                            <strong>Belum ada peminjaman</strong>
                            Grafik akan terisi setelah alat diserahkan.
                        </div>
                    <?php else: ?>
                        <div class="popular-list">
                            <?php foreach ($populer as $alat): ?>
                                <div class="popular-item">
                                    <div class="popular-title">
                                        <span><?= e($alat['nama']) ?></span>

                                        <strong>
                                            <?= (int) $alat['jumlah'] ?>
                                        </strong>
                                    </div>

                                    <div class="track">
                                        <div class="fill" style="width: <?= round(
                                            (int) $alat['jumlah']
                                            / $maksPopuler * 100,
                                            2
                                        ) ?>%"></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            </div>

            <section class="panel table-panel">
                <div class="panel-heading">
                    <div>
                        <h2>Pengajuan terbaru</h2>

                        <p class="muted">
                            Lima pengajuan terakhir
                            <?= $admin ? 'yang masuk.' : 'milik kamu.' ?>
                        </p>
                    </div>

                    <a class="panel-link" href="pengajuan.php">
                        Lihat semua →
                    </a>
                </div>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>KODE PENGAJUAN</th>
                                <th>PEMINJAM</th>
                                <th>RENCANA AMBIL</th>
                                <th>BATAS KEMBALI</th>
                                <th>STATUS</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (!$terbaru): ?>
                                <tr>
                                    <td class="empty" colspan="5">
                                        <strong>Belum ada pengajuan</strong>
                                        Pengajuan baru akan tampil di sini.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($terbaru as $item): ?>
                                    <?php
                                    $huruf = function_exists('mb_substr')
                                        ? mb_strtoupper(
                                            mb_substr($item['nama'], 0, 1)
                                        )
                                        : strtoupper(
                                            substr($item['nama'], 0, 1)
                                        );
                                    ?>

                                    <tr>
                                        <td>
                                            <?= e($item['kode_pengajuan']) ?>
                                        </td>

                                        <td>
                                            <span class="person">
                                                <span class="person-initial" aria-hidden="true">
                                                    <?= e($huruf) ?>
                                                </span>

                                                <?= e($item['nama']) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= date(
                                                'd/m/Y',
                                                strtotime($item['tanggal_ambil'])
                                            ) ?>
                                        </td>

                                        <td>
                                            <?= date(
                                                'd/m/Y',
                                                strtotime($item['batas_kembali'])
                                            ) ?>
                                        </td>

                                        <td>
                                            <span class="badge <?= e($item['status']) ?>">
                                                <?= e(
                                                    $statusLabel[$item['status']]
                                                    ?? $item['status']
                                                ) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <footer>
                <span>
                    © <?= date('Y') ?> MEDIRA · Sistem Peminjaman Alat Medis
                </span>

                <span>Dikelola dengan lebih mudah.</span>
            </footer>
        </main>
    </div>

    <dialog id="export-dialog" aria-labelledby="export-title">
        <div class="dialog-header">
            <div>
                <h2 id="export-title">Ekspor laporan</h2>

                <p class="muted">
                    Pilih data dan periode untuk diunduh ke Excel.
                </p>
            </div>

            <button class="close-dialog" type="button" id="close-export" aria-label="Tutup panel laporan">
                ×
            </button>
        </div>

        <form class="export-form" method="post" action="dashboard.php">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

            <div>
                <label for="jenis">Jenis laporan</label>

                <select name="jenis" id="jenis">
                    <option value="pengajuan" <?= $jenis === 'pengajuan' ? 'selected' : '' ?>>
                        Pengajuan
                    </option>

                    <option value="pengembalian" <?= $jenis === 'pengembalian' ? 'selected' : '' ?>>
                        Pengembalian
                    </option>

                    <?php if ($admin): ?>
                        <option value="stok" <?= $jenis === 'stok' ? 'selected' : '' ?>>
                            Stok alat saat ini
                        </option>
                    <?php endif; ?>
                </select>
            </div>

            <div class="date-fields">
                <div>
                    <label for="mulai">Dari tanggal</label>

                    <input type="date" id="mulai" name="mulai" value="<?= e($mulai) ?>">
                </div>

                <div>
                    <label for="akhir">Sampai tanggal</label>

                    <input type="date" id="akhir" name="akhir" value="<?= e($akhir) ?>">
                </div>
            </div>

            <p class="muted">
                Pengajuan mengikuti tanggal dibuat,
                pengembalian mengikuti tanggal kembali.
                Stok menampilkan keadaan saat diunduh.
            </p>

            <div class="form-actions">
                <button class="button secondary" type="button" id="cancel-export">
                    Batal
                </button>

                <button class="button" type="submit">
                    ↓ Unduh Excel
                </button>
            </div>
        </form>
    </dialog>

</body>

</html>