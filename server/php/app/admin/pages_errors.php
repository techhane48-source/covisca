<?php
declare(strict_types=1);

/* covisca — Admin: Hata İzleme (/admin/hatalar) */

function admin_errors_page(PDO $db): void {
    $admin = admin_layout_start($db, null, 'Hata İzleme');
    $perm = 'system.view';
    // (admin_require router'da yapıldı)

    $rows = monitor_recent($db, 80);
    $fatal = array_values(array_filter($rows, static fn($r) => in_array($r['level'], ['fatal', 'exception'], true)));

    echo '<h2 style="margin:0 0 4px">Hata İzleme</h2>';
    echo '<p class="muted" style="margin:0 0 16px">Web isteklerinde yakalanan hatalar. Aynı hata tekrarları sayaca (×n) birleştirilir. Zamanlar UTC.</p>';

    echo '<div class="card" style="margin-bottom:14px"><strong>Son 80 kayıt</strong> · ölümcül/exception: ' . count($fatal) . '</div>';

    if (!$rows) {
        echo '<div class="card"><em>Kayıtlı hata yok. Sessiz ve temiz. 🙂</em></div>';
        admin_layout_end();
        return;
    }

    echo '<div class="card" style="overflow:auto"><table style="width:100%;border-collapse:collapse;font-size:13px">';
    echo '<tr style="text-align:left;border-bottom:1px solid var(--border, #ddd)"><th style="padding:8px 6px">Seviye</th><th>×n</th><th>Son görülme</th><th>Mesaj</th><th>Yer</th><th>URL / kullanıcı</th></tr>';
    foreach ($rows as $r) {
        $color = $r['level'] === 'fatal' || $r['level'] === 'exception' ? '#b00020' : ($r['level'] === 'warning' ? '#a05a00' : '#666');
        echo '<tr style="border-bottom:1px solid #eee;vertical-align:top">';
        echo '<td style="padding:7px 6px;color:' . $color . ';font-weight:600">' . admin_e((string)$r['level']) . '</td>';
        echo '<td>×' . (int)$r['hits'] . '</td>';
        echo '<td style="white-space:nowrap">' . admin_e((string)$r['last_seen']) . '</td>';
        echo '<td style="max-width:420px">' . admin_e((string)$r['message']) . '</td>';
        echo '<td style="max-width:200px;white-space:nowrap">' . admin_e(basename((string)$r['file'])) . ':' . (int)$r['line'] . '</td>';
        echo '<td style="max-width:260px;word-break:break-all">' . admin_e((string)$r['url']) . ($r['user_id'] ? ' <span class="badge">u#' . (int)$r['user_id'] . '</span>' : '') . '</td>';
        echo '</tr>';
    }
    echo '</table></div>';
    admin_layout_end();
}
