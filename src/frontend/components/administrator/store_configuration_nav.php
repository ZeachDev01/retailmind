<?php
$storeConfigurationLinks = [
    ['store-receipts', 'Store & receipts', 'shop', 'components/administrator/store_settings.php'],
    ['checkout-stations', 'Checkout Stations', 'self_service_kiosk', 'components/administrator/registers.php'],
    ['attention-thresholds', 'Attention thresholds', 'high_priority', 'components/administrator/store_settings.php?section=attention-thresholds'],
    ['shift-reminders', 'Shift reminders', 'planner', 'components/administrator/store_settings.php?section=shift-reminders'],
    ['notifications', 'Notifications', 'notification', 'components/administrator/store_settings.php?section=notifications'],
    ['remote-access', 'Remote Access', 'deployment', 'components/administrator/store_settings.php?section=remote-access'],
    ['operational-audit', 'Operational Audit', 'inspection', 'components/system_administrator/audit_logs.php'],
    ['database-backup', 'Database Backup', 'data_backup', 'components/administrator/database_backup.php'],
];
$remoteAccessStatus = (string)($remoteAccessStatus ?? 'offline');
?>
<nav class="settings-sidebar" aria-label="Store configuration sections">
    <?php foreach ($storeConfigurationLinks as [$section, $label, $icon, $path]): ?>
        <a href="<?= htmlspecialchars(app_url($path)) ?>"<?= $activeStoreConfigurationSection === $section ? ' class="active" aria-current="page"' : '' ?>>
            <img src="<?= htmlspecialchars(theme_url('assets/img/navigation/' . $icon . '.svg')) ?>" alt="" aria-hidden="true" width="22" height="22">
            <span class="settings-nav-copy">
                <span class="settings-nav-label"><?= htmlspecialchars($label) ?></span>
                <?php if ($section === 'remote-access'): ?>
                    <span class="settings-nav-state is-<?= $remoteAccessStatus === 'online' ? 'online' : ($remoteAccessStatus === 'starting' ? 'starting' : 'offline') ?>"><?= $remoteAccessStatus === 'online' ? 'Online' : ($remoteAccessStatus === 'starting' ? 'Connecting' : 'Offline') ?></span>
                <?php endif; ?>
            </span>
        </a>
    <?php endforeach; ?>
</nav>
