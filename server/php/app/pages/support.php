<?php
declare(strict_types=1);

/*
 * covisca — müşteri destek ekranı (Aşama 3).
 *   app_support_page(): /panel/destek — talep oluşturma, listeleme, yanıtlama.
 * Yanıt geldiğinde ticket status 'answered' olur; müşteri yeniden yanıtlayabilir.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/experience.php';
require_once __DIR__ . '/../../lib/founder.php';

/** /panel/destek */
function app_support_page(PDO $db): void {
    $uid = app_require_user();
    $email = app_user_email($db, $uid);
    $error = '';
    $selected = (int)($_GET['ticket'] ?? 0);

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            $error = 'Oturum doğrulaması başarısız.';
        } else {
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'create') {
                $r = support_ticket_create($db, $uid, (string)($_POST['subject'] ?? ''), (string)($_POST['body'] ?? ''), (string)($_POST['priority'] ?? 'normal'));
                if (!empty($r['ok'])) {
                    flash_set('ok', 'Talebiniz oluşturuldu. Ekibimiz e-posta yoluyla da yanıtlayabilir.');
                    header('Location: /panel/destek?ticket=' . (int)$r['id']);
                    exit;
                }
                $error = (string)($r['error'] ?? 'Talep oluşturulamadı.');
            } elseif ($action === 'reply') {
                $r = support_ticket_reply_user($db, (int)$_POST['ticket_id'], $uid, (string)($_POST['body'] ?? ''));
                if (!empty($r['ok'])) {
                    flash_set('ok', 'Yanıtınız gönderildi.');
                    header('Location: /panel/destek?ticket=' . (int)$_POST['ticket_id']);
                    exit;
                }
                $error = (string)($r['error'] ?? 'Yanıt gönderilemedi.');
                $selected = (int)($_POST['ticket_id'] ?? 0);
            } elseif ($action === 'feedback') {
                $r = feedback_add($db, $uid, (string)($_POST['message'] ?? ''), 'panel');
                if (!empty($r['ok'])) {
                    flash_set('ok', 'Geri bildiriminiz kaydedildi. Teşekkürler!');
                    header('Location: /panel/destek');
                    exit;
                }
                $error = (string)($r['error'] ?? 'Geri bildirim kaydedilemedi.');
            }
        }
    }

    app_layout_start('Destek', '/panel/destek', ['email' => $email]);
    app_page_head('Destek', 'Talep oluşturun ve yanıtları takip edin');
    flash_render();
    if ($error !== '') echo '<div class="alert bad">' . view_e($error) . '</div>';
    ?>
    <div class="card">
      <h3>Yeni talep</h3>
      <form method="post" action="/panel/destek">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <div style="display:grid;grid-template-columns:2fr 1fr;gap:10px">
          <div class="field" style="margin:0"><label>Konu</label><input class="input" name="subject" maxlength="120" required></div>
          <div class="field" style="margin:0"><label>Öncelik</label>
            <select class="input" name="priority"><option value="normal">Normal</option><option value="low">Düşük</option><option value="high">Yüksek</option><option value="urgent">Acil</option></select>
          </div>
        </div>
        <div class="field" style="margin-top:10px"><label>Mesaj</label><textarea class="input" name="body" rows="4" maxlength="5000" required></textarea></div>
        <button class="btn" type="submit">Talep oluştur</button>
      </form>
    </div>

    <div class="card" style="margin-top:14px">
      <h3>Taleplerim</h3>
      <?php $tickets = support_tickets_for_user($db, $uid); ?>
      <?php if (!$tickets): ?><p class="small muted">Henüz destek talebiniz yok.</p><?php endif; ?>
      <?php if ($tickets): ?>
      <table><thead><tr><th>#</th><th>Konu</th><th>Durum</th><th>Öncelik</th><th>Güncelleme</th></tr></thead><tbody>
        <?php foreach ($tickets as $t): ?>
          <tr><td><a href="/panel/destek?ticket=<?= (int)$t['id'] ?>">#<?= (int)$t['id'] ?></a></td>
              <td class="small"><?= view_e((string)$t['subject']) ?></td>
              <td><?= view_e((string)$t['status']) ?></td>
              <td class="small"><?= view_e((string)$t['priority']) ?></td>
              <td class="small muted"><?= view_e((string)($t['last_at'] ?? $t['created_at'])) ?></td></tr>
        <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    </div>

    <div class="card" style="margin-top:14px">
      <h3>Ürün geri bildirimi</h3>
      <form method="post" action="/panel/destek">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="feedback">
        <div class="field"><label>Fikriniz / öneriniz</label><textarea class="input" name="message" rows="3" maxlength="2000" required></textarea></div>
        <button class="btn ghost" type="submit">Geri bildirim gönder</button>
      </form>
    </div>

    <?php if ($selected > 0):
        $st = $db->prepare('SELECT * FROM support_tickets WHERE id = ? AND user_id = ? LIMIT 1');
        $st->execute([$selected, $uid]);
        $ticket = $st->fetch(PDO::FETCH_ASSOC);
        if ($ticket !== false): ?>
      <div class="card" style="margin-top:14px">
        <h3>Talep #<?= (int)$ticket['id'] ?> — <?= view_e((string)$ticket['subject']) ?></h3>
        <p class="small muted">Durum: <?= view_e((string)$ticket['status']) ?></p>
        <?php foreach (support_messages_for($db, $selected) as $m): ?>
          <div style="border-left:3px solid <?= $m['author_type'] === 'admin' ? '#229bff' : '#d6e0ee' ?>;padding:6px 10px;margin-bottom:8px">
            <div class="small muted"><?= $m['author_type'] === 'admin' ? 'covisca ekibi' : 'siz' ?> · <?= view_e((string)$m['created_at']) ?> UTC</div>
            <div style="white-space:pre-wrap"><?= view_e((string)$m['body']) ?></div>
          </div>
        <?php endforeach; ?>
        <?php if ((string)$ticket['status'] !== 'closed'): ?>
          <form method="post" action="/panel/destek" style="margin-top:10px">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reply">
            <input type="hidden" name="ticket_id" value="<?= $selected ?>">
            <div class="field"><label>Yanıt</label><textarea class="input" name="body" rows="3" maxlength="5000" required></textarea></div>
            <button class="btn" type="submit">Gönder</button>
          </form>
        <?php else: ?>
          <p class="small muted">Bu talep kapatıldı.</p>
        <?php endif; ?>
      </div>
    <?php endif; endif; ?>
<?php
    app_layout_end();
}
