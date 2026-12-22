<?php foreach (['attm_error' => 'danger', 'attm_success' => 'success'] as $key => $kind): if (empty($_SESSION[$key])) { continue; } ?>
    <div class="alert alert-<?php echo $kind; ?> alert-dismissible fade show border-0 shadow-sm mb-3" role="alert">
        <i class="fa-solid <?php echo $kind === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation'; ?> me-2"></i><?php echo htmlspecialchars($_SESSION[$key]); unset($_SESSION[$key]); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endforeach; ?>
