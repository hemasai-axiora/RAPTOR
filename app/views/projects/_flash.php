<?php foreach (['project_success' => 'ok', 'project_error' => 'danger', 'checkin_success' => 'ok', 'checkin_error' => 'danger'] as $pjKey => $pjCls): ?>
    <?php if (!empty($_SESSION[$pjKey])): ?>
        <div class="ts-notice ts-notice-<?php echo $pjCls; ?> alert alert-dismissible fade show" role="alert">
            <i class="fa-solid <?php echo $pjCls === 'ok' ? 'fa-circle-check' : 'fa-circle-exclamation'; ?> me-2"></i>
            <?php echo htmlspecialchars($_SESSION[$pjKey]); unset($_SESSION[$pjKey]); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>
<?php endforeach; ?>
