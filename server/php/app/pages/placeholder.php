<?php
declare(strict_types=1);

/*
 * covisca — henüz yazılmamış modüller için yer tutucu ekran.
 */

require_once __DIR__ . '/../layout.php';

function app_placeholder_page(string $title, string $route, string $description, array $bullets = [], string $email = ''): void {
    app_layout_start($title, $route, ['email' => $email]);
    app_page_head($title, 'Bu modül sıradaki fazlarda gelecek.');
    ?>
    <div class="card">
      <div class="empty">
        <h3><?= view_e($title) ?></h3>
        <p class="small" style="max-width:560px;margin:6px auto 0"><?= view_e($description) ?></p>
        <?php if ($bullets): ?>
          <ul class="small muted" style="display:inline-block;text-align:left;margin:16px 0 0;line-height:1.9">
            <?php foreach ($bullets as $b): ?><li><?= view_e($b) ?></li><?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <p style="margin-top:18px"><a class="btn btn-ghost btn-sm" href="/panel">Dashboard'a dön</a></p>
      </div>
    </div>
    <?php
    app_layout_end();
}
