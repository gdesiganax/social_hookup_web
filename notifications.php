<?php
require __DIR__ . '/app/bootstrap.php';

$user = require_auth();
$ready = notifications_ready();
$pageSize = 30;
$beforeId = filter_input(INPUT_GET, 'before_id', FILTER_VALIDATE_INT) ?: 0;
$filter = ($_GET['filter'] ?? '') === 'unread' ? 'unread' : 'all';

$items = $ready ? notifications_for_user((int) $user['id'], $pageSize + 1, $beforeId) : [];
if ($filter === 'unread') {
    $items = array_values(array_filter($items, function (array $row) {
        return !$row['is_read'];
    }));
}
$hasMore = count($items) > $pageSize;
$items = array_slice($items, 0, $pageSize);
$unreadCount = $ready ? notifications_unread_count((int) $user['id']) : 0;

$pageTitle = 'Notifications';
$activePage = 'notifications';
require APP_ROOT . '/app/layout-header.php';
?>

<div class="row justify-content-center">
  <div class="col-lg-8">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
      <div>
        <h1 class="h3 fw-bold mb-1"><i class="bi bi-bell me-2"></i>Notifications</h1>
        <p class="text-muted mb-0" data-unread-summary><?= $unreadCount > 0 ? e((string) $unreadCount) . ' unread' : 'You are all caught up' ?></p>
      </div>
      <div class="d-flex gap-2">
        <div class="btn-group" role="group" aria-label="Filter">
          <a class="btn btn-sm <?= $filter === 'all' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= e(url('notifications.php')) ?>">All</a>
          <a class="btn btn-sm <?= $filter === 'unread' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= e(url('notifications.php?filter=unread')) ?>">Unread</a>
        </div>
        <?php if ($unreadCount > 0): ?>
          <form method="post" action="<?= e(url('actions/notifications_read.php')) ?>" class="m-0">
            <?= csrf_field() ?>
            <button class="btn btn-sm btn-outline-secondary rounded-pill"><i class="bi bi-check2-all me-1"></i>Mark all read</button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <?php if (!$ready): ?>
      <div class="alert alert-warning">Notifications are not available yet.</div>
    <?php endif; ?>

    <div class="card notification-list">
      <?php foreach ($items as $item): ?>
        <div class="notification-row <?= $item['is_read'] ? '' : 'is-unread' ?>" id="notification-<?= (int) $item['id'] ?>">
          <a class="notification-link" href="<?= e(url('actions/open_notification.php?id=' . (int) $item['id'])) ?>">
            <?php if ($item['actor_id']): ?>
              <?= profile_avatar(['display_name' => $item['actor_name'], 'avatar_url' => $item['actor_avatar_url']], '', ['size' => 44, 'alt' => (string) $item['actor_name']]) ?>
            <?php else: ?>
              <span class="notification-icon"><i class="bi <?= e(notification_icon($item)) ?>"></i></span>
            <?php endif; ?>
            <span class="notification-text">
              <strong><?= e($item['title']) ?></strong>
              <span class="d-block"><?= e($item['body']) ?></span>
              <small class="text-muted" title="<?= e(local_datetime($item['created_at'])) ?> (<?= e(date_default_timezone_get()) ?>)"><?= e(time_ago($item['created_at'])) ?> ago</small>
            </span>
          </a>
          <?php if (!$item['is_read']): ?>
            <form method="post" action="<?= e(url('actions/notifications_read.php')) ?>" class="m-0" data-mark-read-form>
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
              <input type="hidden" name="return" value="notifications.php<?= $filter === 'unread' ? '?filter=unread' : '' ?>">
              <button class="btn btn-sm btn-link text-decoration-none" title="Mark as read"><i class="bi bi-check2"></i><span class="visually-hidden">Mark as read</span></button>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if (!$items): ?>
        <div class="text-center text-muted py-5">
          <i class="bi bi-bell-slash fs-1 d-block mb-2"></i>
          <?= $filter === 'unread' ? 'No unread notifications.' : 'No notifications yet.' ?>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($hasMore): ?>
      <div class="text-center mt-3">
        <a class="btn btn-outline-primary rounded-pill" href="<?= e(url('notifications.php?before_id=' . (int) end($items)['id'] . ($filter === 'unread' ? '&filter=unread' : ''))) ?>">Older notifications</a>
      </div>
    <?php endif; ?>
    <p class="text-muted small text-center mt-3">Read status is shared with the mobile app.</p>
  </div>
</div>

<?php require APP_ROOT . '/app/layout-footer.php'; ?>
