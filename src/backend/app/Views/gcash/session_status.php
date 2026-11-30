<span class="gcash-status <?= ($live['session_status'] ?? '') === 'open' ? 'gcash-status-completed' : '' ?>" id="gcash-session-status" data-fragment="session-status" role="status">
    <?= $live === null ? 'Unavailable' : (!empty($live['session_id']) ? 'Session #' . (int)$live['session_id'] . ' · Open' : 'No active session') ?>
</span>
