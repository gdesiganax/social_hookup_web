<?php
$authUser = current_user();
$headerUnread = 0;
$headerNotifications = [];
if ($authUser && notifications_ready()) {
    $headerUnread = notifications_unread_count((int) $authUser['id']);
    $headerNotifications = notifications_for_user((int) $authUser['id'], 6);
}
$pageTitle = $pageTitle ?? config_value('app.name', 'HookUp');
$activePage = $activePage ?? '';
$bodyClass = $bodyClass ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <title><?= e($pageTitle) ?> - <?= e(config_value('app.name', 'HookUp')) ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:opsz@14..32&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= e(public_path('assets/css/app.css?v=20261014a')) ?>">
</head>
<body class="<?= e($bodyClass) ?>">
<nav class="navbar navbar-expand-lg app-navbar sticky-top">
  <div class="container">
    <a class="navbar-brand app-brand" href="<?= e(url('index.php')) ?>">
      <span class="app-brand-mark"><i class="bi bi-hearts"></i></span>
      <span><?= e(config_value('app.name', 'HookUp')) ?></span>
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-controls="mainNav" aria-expanded="false" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="mainNav">
      <?php if ($authUser): ?>
        <ul class="navbar-nav app-nav-links me-auto mb-2 mb-lg-0">
          <li class="nav-item"><a class="nav-link <?= $activePage === 'home' ? 'active-page' : '' ?>" href="<?= e(url('index.php')) ?>"><i class="bi bi-compass"></i><span>Home</span></a></li>
          <li class="nav-item"><a class="nav-link <?= $activePage === 'dashboard' ? 'active-page' : '' ?>" href="<?= e(url('dashboard.php')) ?>"><i class="bi bi-columns-gap"></i><span>Dashboard</span></a></li>
          <li class="nav-item"><a class="nav-link <?= $activePage === 'matches' ? 'active-page' : '' ?>" href="<?= e(url('matches.php')) ?>"><i class="bi bi-people-fill"></i><span>Matches</span></a></li>
          <li class="nav-item"><a class="nav-link <?= $activePage === 'messages' ? 'active-page' : '' ?>" href="<?= e(url('messages.php')) ?>"><i class="bi bi-chat-heart"></i><span>Messages</span></a></li>
          <li class="nav-item"><a class="nav-link <?= $activePage === 'profile' ? 'active-page' : '' ?>" href="<?= e(url('profile.php')) ?>"><i class="bi bi-person-badge"></i><span>Profile</span></a></li>
          <li class="nav-item"><a class="nav-link <?= $activePage === 'wallet' ? 'active-page' : '' ?>" href="<?= e(url('wallet.php')) ?>"><i class="bi bi-wallet2"></i><span>Wallet</span></a></li>
          <li class="nav-item"><a class="nav-link <?= $activePage === 'transport' ? 'active-page' : '' ?>" href="<?= e(url('transport.php')) ?>"><i class="bi bi-car-front"></i><span>Transport</span></a></li>
          <?php if (($authUser['role'] ?? '') === 'admin'): ?>
            <li class="nav-item dropdown">
              <a class="nav-link dropdown-toggle <?= strpos($activePage, 'admin') === 0 ? 'active-page' : '' ?>" href="#" role="button" data-bs-toggle="dropdown">
                <i class="bi bi-shield-lock"></i><span>Admin</span>
              </a>
              <ul class="dropdown-menu">
                <li><a class="dropdown-item" href="<?= e(url('admin/index.php')) ?>">Dashboard</a></li>
                <li><a class="dropdown-item" href="<?= e(url('admin/users.php')) ?>">Manage Users</a></li>
                <li><a class="dropdown-item" href="<?= e(url('admin/transactions.php')) ?>">Transactions</a></li>
                <li><a class="dropdown-item" href="<?= e(url('admin/payment-requests.php')) ?>">Payment Requests</a></li>
                <li><a class="dropdown-item" href="<?= e(url('admin/transport-payments.php')) ?>">Transport Payments</a></li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="<?= e(url('admin/settings.php')) ?>">Settings</a></li>
              </ul>
            </li>
          <?php endif; ?>
        </ul>
        <div class="app-user-area">
          <div class="dropdown notification-bell" data-notification-bell data-summary-url="<?= e(url('actions/notification_summary.php')) ?>" data-read-url="<?= e(url('actions/notifications_read.php')) ?>">
            <a class="btn btn-light rounded-pill position-relative notification-bell-btn <?= $activePage === 'notifications' ? 'active' : '' ?>" href="<?= e(url('notifications.php')) ?>" role="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Notifications">
              <i class="bi bi-bell<?= $headerUnread > 0 ? '-fill' : '' ?>" data-bell-icon></i>
              <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger <?= $headerUnread > 0 ? '' : 'd-none' ?>" data-unread-badge><?= $headerUnread > 99 ? '99+' : (int) $headerUnread ?></span>
            </a>
            <div class="dropdown-menu dropdown-menu-end notification-menu p-0">
              <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
                <strong>Notifications</strong>
                <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none <?= $headerUnread > 0 ? '' : 'd-none' ?>" data-mark-all-read>Mark all read</button>
              </div>
              <div data-notification-items>
                <?php foreach ($headerNotifications as $item): ?>
                  <a class="dropdown-item notification-menu-item <?= $item['is_read'] ? '' : 'is-unread' ?>" href="<?= e(url('actions/open_notification.php?id=' . (int) $item['id'])) ?>">
                    <span class="notification-icon small"><i class="bi <?= e(notification_icon($item)) ?>"></i></span>
                    <span class="notification-text"><strong><?= e($item['title']) ?></strong><span class="d-block text-truncate"><?= e($item['body']) ?></span><small class="text-muted"><?= e(time_ago($item['created_at'])) ?> ago</small></span>
                  </a>
                <?php endforeach; ?>
                <?php if (!$headerNotifications): ?>
                  <div class="text-center text-muted small py-4">No notifications yet.</div>
                <?php endif; ?>
              </div>
              <a class="d-block text-center py-2 border-top small text-decoration-none" href="<?= e(url('notifications.php')) ?>">View all notifications</a>
            </div>
          </div>
          <a href="<?= e(url('profile.php')) ?>" class="app-user-chip">
            <?= profile_avatar($authUser, 'profile-avatar', ['alt' => 'My avatar']) ?>
            <span class="fw-semibold d-none d-lg-block"><?= e($authUser['display_name'] ?: $authUser['email']) ?></span>
          </a>
          <form method="post" action="<?= e(url('logout.php')) ?>" class="m-0">
            <?= csrf_field() ?>
            <button class="btn btn-outline-secondary btn-sm rounded-pill app-logout-btn" title="Logout"><i class="bi bi-box-arrow-right"></i><span>Logout</span></button>
          </form>
        </div>
      <?php else: ?>
        <div class="ms-auto d-flex gap-2 app-guest-actions">
          <a class="btn btn-outline-primary rounded-pill" href="<?= e(url('login.php')) ?>"><i class="bi bi-box-arrow-in-right me-1"></i>Sign in</a>
          <a class="btn btn-primary rounded-pill" href="<?= e(url('register.php')) ?>"><i class="bi bi-person-plus me-1"></i>Create account</a>
        </div>
      <?php endif; ?>
    </div>
  </div>
</nav>

<main class="container py-4">
<?php foreach (pull_flashes() as $type => $messages): ?>
  <?php foreach ($messages as $message): ?>
    <div class="alert alert-<?= e($type) ?> alert-dismissible fade show" role="alert">
      <?= e($message) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endforeach; ?>
<?php endforeach; ?>
