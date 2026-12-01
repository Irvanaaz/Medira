<?php
$topbarNama = (string) ($akun['nama'] ?? 'Akun');
$topbarInisial = function_exists('mb_substr')
    ? mb_strtoupper(mb_substr($topbarNama, 0, 1))
    : strtoupper(substr($topbarNama, 0, 1));
$topbarFoto = null;
$calonFoto = $akun['foto_profil'] ?? null;
if (
    is_string($calonFoto)
    && preg_match('~^uploads/profil/[a-f0-9]{32}\.jpg$~D', $calonFoto)
    && is_file(dirname(__DIR__) . '/' . $calonFoto)
) {
    $topbarFoto = $calonFoto;
}
?>
<header class="topbar">
    <div class="breadcrumb">
        Ruang kerja &nbsp; / &nbsp; <strong><?= e($pageTitle ?? 'Dashboard') ?></strong>
    </div>

    <details class="account-menu" id="account-menu">
        <summary>
            <span class="avatar" aria-hidden="true">
                <?php if ($topbarFoto): ?>
                    <img src="<?= e($topbarFoto) ?>" alt="">
                <?php else: ?>
                    <?= e($topbarInisial) ?>
                <?php endif; ?>
            </span>

            <span>
                <span class="user-name">
                    <?= e($akun['nama']) ?>
                </span>

                <span class="user-role">
                    <?= $akun['role'] === 'admin' ? 'Administrator' : 'Peminjam' ?>
                </span>
            </span>

            <span aria-hidden="true"></span>
        </summary>

        <div class="dropdown">
            <a href="profil.php">Pengaturan</a>

            <form method="post" action="login.php">
                <input type="hidden" name="aksi" value="logout">

                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                <button type="submit">
                    Keluar dari akun
                </button>
            </form>
        </div>
    </details>
</header>