<?php
/* Menu aktif ditentukan oleh halaman yang memanggil sidebar. */
$menus = [
    'dashboard' => ['dashboard.php', 'Dashboard', '📊'],
    'stok' => ['stok.php', 'Stok Alat', '🩺'],
    'pengajuan' => ['pengajuan.php', 'Pengajuan', '📝'],
    'pengembalian' => ['pengembalian.php', 'Pengembalian', '📦'],
];
$activeMenu = $activeMenu ?? '';
?>
<aside class="sidebar" id="sidebar">
    <a class="brand" href="index.php" aria-label="MEDIRA Dashboard">
        <span class="brand-mark" aria-hidden="true">M</span>
        <span class="brand-copy">MEDIRA<small>Sistem Peminjaman Alat Medis</small></span>
    </a>
    <div class="menu-title">RUANG KERJA</div>
    <nav class="navigation" aria-label="Navigasi utama">
        <?php foreach ($menus as $key => [$url, $label, $icon]): ?>
            <a class="nav-item<?= $activeMenu === $key ? ' active' : '' ?>" href="<?= e($url) ?>" title="<?= e($label) ?>"
                aria-label="<?= e($label) ?>" <?= $activeMenu === $key ? 'aria-current="page"' : '' ?>>
                <span class="nav-icon" aria-hidden="true"><?= e($icon) ?></span>
                <span class="nav-label"><?= e($label) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <div class="resize-handle" id="resize-handle" role="separator" tabindex="0"
        aria-label="Atur lebar sidebar. Geser atau gunakan tombol panah kiri dan kanan." aria-orientation="vertical"
        aria-controls="sidebar" aria-valuemin="76" aria-valuemax="260" aria-valuenow="244"
        title="Tarik ke kiri atau kanan"></div>
</aside>