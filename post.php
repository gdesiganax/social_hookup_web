<?php
require __DIR__ . '/app/bootstrap.php';

// Single post, opened from a like/comment notification. Same location
// visibility rules as the feed and the app.
$user = require_auth();
$postId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$post = $postId > 0 ? get_post_for_viewer($postId, (int) $user['id']) : null;

$pageTitle = 'Post';
$activePage = 'dashboard';
require APP_ROOT . '/app/layout-header.php';
?>

<div class="row justify-content-center">
  <div class="col-lg-8">
    <a class="btn btn-link px-0 mb-3 text-decoration-none" href="<?= e(url('dashboard.php')) ?>"><i class="bi bi-arrow-left me-1"></i>Back to dashboard</a>
    <?php if ($post): ?>
      <?php require APP_ROOT . '/app/post-card.php'; ?>
    <?php else: ?>
      <div class="card p-5 text-center text-muted">
        <i class="bi bi-eye-slash fs-1 d-block mb-2"></i>
        This post is no longer available.
      </div>
    <?php endif; ?>
  </div>
</div>

<?php require APP_ROOT . '/app/layout-footer.php'; ?>
