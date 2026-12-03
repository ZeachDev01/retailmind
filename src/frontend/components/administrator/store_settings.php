<?php
require_once __DIR__ . '/../../../backend/includes/auth.php';
require_role(['admin']);
require_once __DIR__ . '/../../../backend/app/Receipts/ReceiptLogo.php';
require_once __DIR__ . '/../../../backend/app/Services/CloudflareTunnelService.php';
require_once __DIR__ . '/../../../backend/app/Services/QrCodeService.php';

$receiptFields = [
    'store_name' => 'Store name',
    'business_identifier' => 'TIN / Business identifier',
    'store_email' => 'Store email',
    'store_phone' => 'Contact number',
    'store_address' => 'Store address',
    'currency_symbol' => 'Currency symbol',
    'timezone' => 'Timezone (IANA)',
    'receipt_footer' => 'Receipt footer',
];
$fieldMeta = [
    'store_name' => [
        'type' => 'text',
        'autocomplete' => 'organization',
        'required' => true,
        'help' => 'Optional when a receipt logo is saved. The logo appears alone on receipts.',
    ],
    'business_identifier' => [
        'type' => 'text',
        'autocomplete' => 'off',
    ],
    'store_email' => [
        'type' => 'email',
        'autocomplete' => 'email',
    ],
    'store_phone' => [
        'type' => 'tel',
        'autocomplete' => 'tel',
    ],
    'store_address' => [
        'type' => 'text',
        'autocomplete' => 'street-address',
        'full' => true,
    ],
    'currency_symbol' => [
        'type' => 'text',
        'autocomplete' => 'off',
        'maxlength' => '8',
    ],
    'timezone' => [
        'type' => 'text',
        'autocomplete' => 'off',
    ],
    'receipt_footer' => [
        'full' => true,
    ],
];
$settings = get_store_settings($pdo);
$receiptLogo = \App\Receipts\ReceiptLogo::source($settings['receipt_logo'] ?? '');

$service = new App\Attention\AttentionSettingsService($pdo, new App\Attention\SystemClock());
$fields = [
    'cash_variance_amount' => [
        'label' => 'Cash variance review threshold (₱)',
        'step' => '0.01',
    ],
    'inventory_overdue_hours' => [
        'label' => 'Stock Issue overdue warning (hours)',
        'step' => '1',
    ],
    'inventory_high_value_amount' => [
        'label' => 'High-value Stock Issue alert (₱)',
        'step' => '0.01',
    ],
    'fiscal_period_days_to_close' => [
        'label' => 'Fiscal Period closing warning (days)',
        'step' => '1',
    ],
];
$message = '';
$messageClass = '';
$failedAction = '';
$fieldErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_local_request();
    csrf_verify();
    try {
        $action = $_POST['action'] ?? '';
        if ($action === 'save_receipts') {
            $updates = [];
            foreach ($receiptFields as $key => $label) {
                if (!is_string($_POST[$key] ?? null)) {
                    throw new InvalidArgumentException('Check the Store and receipt fields and try again.');
                }
                $updates[$key] = trim($_POST[$key]);
            }
            if ($updates['store_name'] === '' && $receiptLogo === '') {
                $fieldErrors['store_name'] = 'Store name is required unless a receipt logo is saved.';
                throw new InvalidArgumentException($fieldErrors['store_name']);
            }
            if ($updates['store_email'] !== '' && filter_var($updates['store_email'], FILTER_VALIDATE_EMAIL) === false) {
                $fieldErrors['store_email'] = 'Enter a valid store email address.';
                throw new InvalidArgumentException($fieldErrors['store_email']);
            }
            if ($updates['timezone'] !== '' && !in_array($updates['timezone'], timezone_identifiers_list(), true)) {
                $fieldErrors['timezone'] = 'Enter a valid IANA timezone such as Asia/Manila or UTC.';
                throw new InvalidArgumentException($fieldErrors['timezone']);
            }
            if ($updates['store_email'] !== trim((string)($settings['store_email'] ?? ''))
                && !empty($settings['store_email_alerts_enabled'])) {
                $updates['store_email_alerts_enabled'] = '0';
            }
            \App\Store\StoreWriteGate::run($pdo, function () use ($pdo, $updates): void {
                save_key_value_settings($pdo, 'store_settings', $updates, (int)$_SESSION['user_id']);
                log_activity($pdo, (int)$_SESSION['user_id'], 'Store settings update', 'Store Settings', null, null, $updates);
            });
            $message = isset($updates['store_email_alerts_enabled'])
                ? 'Store and receipt settings saved. Email alerts turned off because the Store email changed.'
                : 'Store and receipt settings saved.';
        } elseif ($action === 'save_receipt_logo' || $action === 'remove_receipt_logo') {
            if ($action === 'remove_receipt_logo' && trim((string)($settings['store_name'] ?? '')) === '') {
                throw new InvalidArgumentException('Save a Store name before removing the receipt logo.');
            }
            $logo = $action === 'remove_receipt_logo' ? '' : \App\Receipts\ReceiptLogo::fromUpload($_FILES['receipt_logo'] ?? null);
            \App\Store\StoreWriteGate::run($pdo, function () use ($pdo, $logo, $action): void {
                save_key_value_settings($pdo, 'store_settings', ['receipt_logo' => $logo], (int)$_SESSION['user_id']);
                log_activity($pdo, (int)$_SESSION['user_id'], 'Receipt logo update', 'Store Settings', null, null, ['action' => $action]);
            });
            $message = $logo === '' ? 'Receipt logo removed. Existing receipts keep their original logo.' : 'Receipt logo saved. New receipts will use this logo.';
        } elseif ($action === 'save_notifications') {
            $updates = \App\Services\OperationalNotificationPolicy::validate($_POST);
            \App\Store\StoreWriteGate::run($pdo, function () use ($pdo, $updates): void {
                save_key_value_settings($pdo, 'store_settings', $updates, (int)$_SESSION['user_id']);
                log_activity($pdo, (int)$_SESSION['user_id'], 'Store notifications updated', 'Store Settings', null, null, $updates);
            });
            $message = 'Store notifications saved.';
        } elseif ($action === 'save_shift_reminders') {
            $updates = \App\Services\ShiftReminder::validate($_POST);
            \App\Store\StoreWriteGate::run($pdo, function () use ($pdo, $updates): void {
                save_key_value_settings($pdo, 'store_settings', $updates, (int)$_SESSION['user_id']);
                log_activity($pdo, (int)$_SESSION['user_id'], 'Shift reminders updated', 'Store Settings', null, null, $updates);
            });
            $message = 'Shift reminders saved.';
        } elseif ($action === 'save_attention') {
            $updates = [];
            foreach ($fields as $key => $config) {
                $updates[$key] = $_POST[$key] ?? '';
            }
            $service->updateStore(current_role(), $updates, (int)$_SESSION['user_id']);
            log_activity($pdo, (int)$_SESSION['user_id'], 'Store attention thresholds updated', 'Store Settings', null, null, $updates);
            $message = 'Store attention thresholds saved. Platform safety limits are applied automatically.';
        } else {
            throw new InvalidArgumentException('Choose a Store Settings section to save.');
        }
        if ($messageClass === '') $messageClass = 'tag-success';
    } catch (Throwable $exception) {
        $failedAction = is_string($action) ? $action : '';
        $message = \App\Support\OperatorAlert::message($exception, 'The Store Setting could not be saved. Check the values and try again.');
        $messageClass = 'tag-warning';
    }
}

$settings = get_store_settings($pdo);
$receiptLogo = \App\Receipts\ReceiptLogo::source($settings['receipt_logo'] ?? '');
$requested = $service->storeSettings();
$formSettings = $settings;
if ($failedAction === 'save_receipts') {
    foreach ($receiptFields as $key => $label) {
        if (is_string($_POST[$key] ?? null)) $formSettings[$key] = $_POST[$key];
    }
} elseif ($failedAction === 'save_attention') {
    foreach ($fields as $key => $config) {
        if (is_string($_POST[$key] ?? null)) $requested[$key] = $_POST[$key];
    }
}
if ($failedAction === 'save_shift_reminders') {
    foreach (['shift_reminder_enabled', 'shift_reminder_time', 'shift_reminder_email_enabled'] as $key) {
        $formSettings[$key] = is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    }
}
$effective = $service->thresholdsFor('admin');
$tunnelService = new \App\Services\CloudflareTunnelService();
$tunnelStatus = $tunnelService->getStatus();
$qrService = new \App\Services\QrCodeService();
$initialQrSvg = (!empty($tunnelStatus['online']) && !empty($tunnelStatus['url'])) ? $qrService->generateSvg($tunnelStatus['url'], 220) : '';
$activeSection = (string)($_GET['section'] ?? 'store-receipts');
if (!in_array($activeSection, ['store-receipts', 'attention-thresholds', 'shift-reminders', 'notifications', 'remote-access'], true)) $activeSection = 'store-receipts';
$activeStoreConfigurationSection = $activeSection;
$remoteAccessStatus = (string)($tunnelStatus['status'] ?? 'offline');
?>
<!DOCTYPE html>
<html lang="en">
<head><?php retailmind_theme_head(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Store Configuration</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(theme_url('assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(theme_url('assets/css/store-settings.css')) ?>">
</head>
<body class="store-settings-page">
<div class="app-shell">
    <?php include __DIR__ . '/../sidebar.php'; ?>
    <main class="main-content">
        <?php require __DIR__ . '/store_configuration_nav.php'; ?>
        <div class="settings-content">
        <header class="page-heading">
            <div>
                <h1>Store Configuration</h1>
            </div>
        </header>
        <?php if ($message): ?>
            <div class="alert <?= htmlspecialchars($messageClass) ?>" role="<?= $messageClass === 'tag-success' ? 'status' : 'alert' ?>" aria-live="polite"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
        <section class="dashboard-section" data-settings-section="store-receipts" aria-labelledby="heading-store"<?= $activeSection !== 'store-receipts' ? ' hidden' : '' ?>>
            <div class="section-header">
                <div>
                    <h2 id="heading-store">Store &amp; receipts</h2>
                    <p class="section-description">Store identity, regional defaults, and receipt text.</p>
                </div>
            </div>
            <form method="post" data-unsaved-changes="<?= $failedAction === 'save_receipts' ? 'dirty' : '' ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_receipts">
                <div class="form-grid">
                    <?php foreach ($receiptFields as $key => $label):
                        $meta = $fieldMeta[$key] ?? [];
                        $isRequired = !empty($meta['required']) && !($key === 'store_name' && $receiptLogo !== '');
                        $isFull = !empty($meta['full']);
                        $helpId = !empty($meta['help']) && ($key !== 'store_name' || $receiptLogo !== '') ? $key . '_help' : '';
                        $error = $fieldErrors[$key] ?? '';
                        $describedBy = trim($helpId . ($error !== '' ? ' ' . $key . '-error' : ''));
                    ?>
                        <div class="form-group<?= $isFull ? ' full' : '' ?>">
                            <label for="<?= htmlspecialchars($key) ?>">
                                <?= htmlspecialchars($label) ?>
                                <?php if ($isRequired): ?><span class="required-mark" aria-hidden="true">*</span><?php endif; ?>
                            </label>
                            <?php if ($key === 'receipt_footer'): ?>
                                <textarea id="<?= htmlspecialchars($key) ?>"
                                          name="<?= htmlspecialchars($key) ?>"
                                          rows="3" autocomplete="off"
                                          <?= $describedBy !== '' ? ' aria-describedby="' . htmlspecialchars($describedBy) . '"' : '' ?>
                                          <?= !empty($meta['placeholder']) ? ' placeholder="' . htmlspecialchars((string)$meta['placeholder']) . '"' : '' ?>><?= htmlspecialchars((string)($formSettings[$key] ?? '')) ?></textarea>
                            <?php else: ?>
                                <input type="<?= htmlspecialchars((string)($meta['type'] ?? 'text')) ?>"
                                       id="<?= htmlspecialchars($key) ?>"
                                       name="<?= htmlspecialchars($key) ?>"
                                       value="<?= htmlspecialchars((string)($formSettings[$key] ?? '')) ?>"
                                       autocomplete="<?= htmlspecialchars((string)($meta['autocomplete'] ?? 'off')) ?>"
                                       <?= !empty($meta['maxlength']) ? ' maxlength="' . htmlspecialchars((string)$meta['maxlength']) . '"' : '' ?>
                                       <?= !empty($meta['placeholder']) ? ' placeholder="' . htmlspecialchars((string)$meta['placeholder']) . '"' : '' ?>
                                       <?= $describedBy !== '' ? ' aria-describedby="' . htmlspecialchars($describedBy) . '"' : '' ?>
                                       <?= $error !== '' ? ' aria-invalid="true"' : '' ?>
                                       <?= $isRequired ? ' required aria-required="true"' : '' ?>>
                            <?php endif; ?>
                            <?php if ($error !== ''): ?><small class="field-error" id="<?= htmlspecialchars($key) ?>-error"><?= htmlspecialchars($error) ?></small><?php endif; ?>
                            <?php if ($helpId !== ''): ?>
                                <small class="field-help" id="<?= htmlspecialchars($helpId) ?>"><?= htmlspecialchars((string)$meta['help']) ?></small>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="form-actions u-mt-1">
                    <button type="submit" class="btn btn-primary">Save store details</button>
                </div>
            </form>
            <form method="post" enctype="multipart/form-data" class="receipt-logo-form" data-unsaved-changes>
                <?= csrf_field() ?>
                <h3 class="settings-subheading">Receipt logo</h3>
                <div class="form-group">
                    <label for="receipt_logo">Logo file</label>
                    <input type="file" id="receipt_logo" name="receipt_logo" accept="image/jpeg,image/png" aria-describedby="receipt-logo-help">
                    <small class="field-help" id="receipt-logo-help"><strong>384 × 192 px (wide) or 192 × 192 px (square).</strong> JPG or PNG, up to 2 MB. Prints black and white on 58 or 80 mm receipts.</small>
                    <?php if ($receiptLogo !== ''): ?>
                        <img id="receipt-logo-preview" class="receipt-logo-preview" src="<?= htmlspecialchars($receiptLogo, ENT_QUOTES, 'UTF-8') ?>" alt="Saved receipt logo" width="192" height="96" loading="lazy">
                    <?php else: ?>
                        <p class="field-help">No receipt logo saved.</p>
                    <?php endif; ?>
                </div>
                <div class="form-actions">
                    <button type="submit" name="action" value="save_receipt_logo" class="btn btn-primary">Save receipt logo</button>
                    <?php if ($receiptLogo !== ''): ?>
                        <button type="submit" name="action" value="remove_receipt_logo" class="btn btn-secondary">Remove receipt logo</button>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section class="dashboard-section" data-settings-section="attention-thresholds" aria-labelledby="thresholds-heading"<?= $activeSection !== 'attention-thresholds' ? ' hidden' : '' ?>>
            <div class="section-header">
                <div>
                    <h2 id="thresholds-heading">Attention thresholds</h2>
                    <p class="section-description">Values that trigger operator warnings and supervisor review.</p>
                </div>
            </div>
            <form method="post" data-unsaved-changes="<?= $failedAction === 'save_attention' ? 'dirty' : '' ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_attention">
                <div class="form-grid">
                    <?php foreach ($fields as $key => $config): ?>
                        <?php $hasLimit = isset($effective[$key], $requested[$key]) && (float)$effective[$key] !== (float)$requested[$key]; ?>
                        <div class="form-group">
                            <label for="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($config['label']) ?></label>
                            <input id="<?= htmlspecialchars($key) ?>" type="number" min="0" step="<?= htmlspecialchars($config['step']) ?>" name="<?= htmlspecialchars($key) ?>" value="<?= htmlspecialchars((string)($requested[$key] ?? 0)) ?>" autocomplete="off"<?= $hasLimit ? ' aria-describedby="' . htmlspecialchars($key) . '-limit"' : '' ?> required>
                            <?php if ($hasLimit): ?>
                                <small id="<?= htmlspecialchars($key) ?>-limit" class="field-help u-text-muted">Platform-limited value: <?= htmlspecialchars((string)$effective[$key]) ?></small>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="form-actions u-mt-1">
                    <button class="btn btn-primary" type="submit">Save thresholds</button>
                </div>
            </form>
        </section>
        <section class="dashboard-section" data-settings-section="shift-reminders" aria-labelledby="shift-reminders-heading"<?= $activeSection !== 'shift-reminders' ? ' hidden' : '' ?>>
            <div class="section-header"><h2 id="shift-reminders-heading">Shift reminders</h2></div>
            <form method="post" data-unsaved-changes="<?= $failedAction === 'save_shift_reminders' ? 'dirty' : '' ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_shift_reminders">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="shift_reminder_enabled">Enable reminder</label>
                        <select id="shift_reminder_enabled" name="shift_reminder_enabled">
                            <option value="0"<?= ($formSettings['shift_reminder_enabled'] ?? '0') !== '1' ? ' selected' : '' ?>>Off</option>
                            <option value="1"<?= ($formSettings['shift_reminder_enabled'] ?? '0') === '1' ? ' selected' : '' ?>>On</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="shift_reminder_time">Daily reminder time (Philippine time)</label>
                        <input type="time" id="shift_reminder_time" name="shift_reminder_time" value="<?= htmlspecialchars((string)($formSettings['shift_reminder_time'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" aria-describedby="shift-reminder-help">
                        <small class="field-help u-text-muted" id="shift-reminder-help">Reminds signed-in Cashiers to close their shift. Later repeats after 10 minutes.</small>
                    </div>
                </div>
                <div class="form-group u-mt-1">
                    <label for="shift_reminder_email_enabled">Shift email reminders</label>
                    <select id="shift_reminder_email_enabled" name="shift_reminder_email_enabled" aria-describedby="shift-email-help"<?= ($formSettings['shift_reminder_enabled'] ?? '0') !== '1' ? ' disabled' : '' ?>>
                        <option value="0"<?= ($formSettings['shift_reminder_email_enabled'] ?? '0') !== '1' ? ' selected' : '' ?>>Off</option>
                        <option value="1"<?= ($formSettings['shift_reminder_email_enabled'] ?? '0') === '1' ? ' selected' : '' ?>>On</option>
                    </select>
                    <small class="field-help u-text-muted" id="shift-email-help">Requires Enable reminder, operational Email and verified email delivery. Sends 30 minutes after the reminder deadline while the shift is still open.</small>
                </div>
                <div class="form-actions u-mt-1"><button class="btn btn-primary" type="submit">Save reminders</button></div>
            </form>
        </section>
        <section class="dashboard-section" data-settings-section="notifications" aria-labelledby="notifications-heading"<?= $activeSection !== 'notifications' ? ' hidden' : '' ?>>
            <div class="section-header"><div><h2 id="notifications-heading">Operational notifications</h2>
                <p class="section-description">Optional notifications for Store staff. Required actions and account security keep their own delivery rules.</p></div></div>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_notifications">
                <div class="form-grid">
                    <?php foreach ([
                        'notify_low_stock' => [
                            'label' => 'Low stock',
                            'help' => 'In-app alerts go to Store Admins, Inventory Managers, and Cashiers. Daily Stock Brief emails go to Store Admins, Inventory Managers, and Super Admins.',
                        ],
                        'notify_adjustment' => [
                            'label' => 'Inventory adjustments',
                            'help' => 'Stock Issue updates go to Inventory Managers and the reporting Cashier. Required review alerts may still appear when this is off.',
                        ],
                        'notify_inapp' => [
                            'label' => 'In-app',
                            'help' => 'Store-wide control for optional alerts shown to eligible Store Admins and staff. Required actions and account security alerts are unaffected.',
                        ],
                        'notify_email' => [
                            'label' => 'Email',
                            'help' => 'Emails go to eligible recipients. Stock alerts arrive in the Daily Stock Brief; verified Store email delivery is required.',
                        ],
                    ] as $key => $notification): ?>
                    <div class="form-group">
                        <div class="notification-setting-label">
                            <label for="<?= $key ?>"><?= $notification['label'] ?></label>
                            <span class="info-tooltip">
                                <button class="info-tooltip-trigger" type="button" aria-label="About <?= htmlspecialchars($notification['label'], ENT_QUOTES, 'UTF-8') ?>" aria-describedby="<?= $key ?>-help">
                                    <i class="bi bi-info-circle" aria-hidden="true"></i>
                                </button>
                                <span class="tooltip-box" id="<?= $key ?>-help" role="tooltip"><?= htmlspecialchars($notification['help'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                        </div>
                        <select id="<?= $key ?>" name="<?= $key ?>">
                            <?php $value = $settings[$key] ?? \App\Services\OperationalNotificationPolicy::DEFAULTS[$key]; ?>
                            <option value="0"<?= $value !== '1' ? ' selected' : '' ?>>Off</option>
                            <option value="1"<?= $value === '1' ? ' selected' : '' ?>>On</option>
                        </select>
                    </div>
                    <?php endforeach; ?>
                </div>
                <p class="field-help u-text-muted">Email also requires verified Store email delivery in Platform Settings.</p>
                <div class="form-actions u-mt-1"><button class="btn btn-primary" type="submit">Save notifications</button></div>
            </form>
        </section>
        <section class="dashboard-section" data-settings-section="remote-access" id="remote-access-card" aria-labelledby="remote-access-heading"<?= $activeSection !== 'remote-access' ? ' hidden' : '' ?>>
            <div class="section-header">
                <div class="remote-access-header-wrap">
                    <div>
                        <h2 id="remote-access-heading">Remote Access</h2>
                        <p class="section-description">Encrypted external access for staff and supervisors without port forwarding.</p>
                    </div>
                    <div class="remote-badges-group">
                        <span id="remote-mode-badge" class="remote-pill <?= !empty($tunnelStatus['token_configured']) ? 'pill-primary' : 'pill-muted' ?>">
                            <?= ($tunnelStatus['mode'] ?? '') === 'ngrok' ? 'ngrok Free' : (($tunnelStatus['mode'] ?? '') === 'permanent' ? 'Custom Domain' : 'Quick Tunnel') ?>
                        </span>
                        <span id="remote-status-badge" class="remote-status-pill <?= ($tunnelStatus['status'] ?? 'offline') === 'online' ? 'status-online' : (($tunnelStatus['status'] ?? 'offline') === 'starting' ? 'status-starting' : 'status-offline') ?>" role="status">
                            <?= ($tunnelStatus['status'] ?? 'offline') === 'online' ? 'Online' : (($tunnelStatus['status'] ?? 'offline') === 'starting' ? 'Connecting...' : 'Offline') ?>
                        </span>
                    </div>
                </div>
            </div>

            <div class="remote-access-content">
                <!-- Master Toggle Panel -->
                <div class="remote-switch-panel">
                    <div class="remote-switch-info">
                        <div class="remote-icon-badge" aria-hidden="true">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="10"></circle>
                                <line x1="2" y1="12" x2="22" y2="12"></line>
                                <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path>
                            </svg>
                        </div>
                        <div>
                            <label for="remote-access-toggle" class="remote-toggle-title">Remote access tunnel</label>
                            <span id="remote-toggle-status-text" class="remote-toggle-sub">
                                <?= !empty($tunnelStatus['online']) ? 'Active &amp; encrypted' : 'Disabled' ?>
                            </span>
                        </div>
                    </div>
                    <div>
                        <label class="toggle-switch">
                            <input type="checkbox" id="remote-access-toggle" role="switch" <?= !empty($tunnelStatus['online']) ? 'checked' : '' ?> aria-checked="<?= !empty($tunnelStatus['online']) ? 'true' : 'false' ?>" aria-label="Toggle Remote Access Tunnel">
                            <span class="toggle-slider"></span>
                        </label>
                    </div>
                </div>

                <!-- Active URL Output Box -->
                <div id="remote-url-container" class="remote-url-container<?= (!empty($tunnelStatus['online']) && !empty($tunnelStatus['url'])) ? '' : ' u-hidden' ?>">
                    <div class="remote-url-top">
                        <label class="remote-url-label" for="remote-public-url">Public Tunnel URL</label>
                        <span class="remote-url-security-note">All assigned Workspaces &bull; Sign-in required</span>
                    </div>
                    <div class="remote-url-group">
                        <div class="remote-input-wrapper">
                            <svg class="remote-link-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"></path>
                                <path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"></path>
                            </svg>
                            <input type="text" id="remote-public-url" class="remote-url-input" readonly spellcheck="false" value="<?= htmlspecialchars((string)($tunnelStatus['url'] ?? '')) ?>" placeholder="Tunnel is offline">
                        </div>
                        <div class="remote-btn-group">
                            <button type="button" id="copy-remote-url-btn" class="btn btn-secondary" title="Copy URL">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
                                <span id="copy-btn-text">Copy</span>
                            </button>
                            <button type="button" id="show-qr-code-btn" class="btn btn-secondary" title="Display mobile QR code">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>
                                <span>QR</span>
                            </button>
                            <a id="open-remote-url-btn" href="<?= htmlspecialchars((string)($tunnelStatus['url'] ?? '#')) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary" title="Open URL in new tab">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path><polyline points="15 3 21 3 21 9"></polyline><line x1="10" y1="14" x2="21" y2="3"></line></svg>
                                <span>Open</span>
                            </a>
                        </div>
                    </div>
                </div>

                <div id="remote-access-feedback" class="remote-feedback" role="status" aria-live="polite"></div>

                <!-- Dedicated Store PC 24/7 Strip -->
                <div class="remote-service-strip">
                    <div class="remote-service-left">
                        <span class="remote-service-badge">24/7 Service</span>
                        <span class="remote-service-text">Auto-start on Windows boot with crash recovery.</span>
                    </div>
                    <div class="remote-service-actions">
                        <button type="button" class="btn btn-secondary btn-sm" id="copy-service-cmd-btn" data-cmd="powershell -ExecutionPolicy Bypass -File .\src\backend\scripts\tunnel\service_install.ps1" title="Copy PowerShell installation command">
                            <span id="service-cmd-text">Copy PowerShell command</span>
                        </button>
                        <a href="<?= htmlspecialchars(app_url('components/auth/help.php#tunnel-deployment')) ?>" target="_blank" class="remote-guide-link">Guide &rarr;</a>
                    </div>
                </div>
            </div>
        </section>

        </div>
    </main>
</div>

        <!-- Dedicated Mobile QR Code Modal -->
        <div id="qr-code-modal" class="rm-modal-overlay qr-modal-backdrop" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="qr-modal-title" tabindex="-1">
            <div class="qr-modal-dialog">
                <div class="qr-modal-header">
                    <h3 id="qr-modal-title">Mobile Access</h3>
                    <button type="button" id="close-qr-modal-btn" class="modal-close-btn" aria-label="Close dialog">&times;</button>
                </div>
                <div class="qr-modal-body">
                    <p class="qr-modal-description">Scan with your smartphone camera to connect instantly.</p>
                    <div id="qr-code-display" class="qr-code-display" aria-label="Scannable QR code of active remote URL">
                        <?= !empty($initialQrSvg) ? $initialQrSvg : '' ?>
                    </div>
                    <div class="qr-modal-url-wrap">
                        <input type="text" id="modal-remote-url" class="remote-url-input" aria-label="Remote access URL" readonly spellcheck="false" value="<?= htmlspecialchars((string)($tunnelStatus['url'] ?? '')) ?>" placeholder="Tunnel is offline">
                        <button type="button" id="modal-copy-url-btn" class="btn btn-secondary" title="Copy active URL">
                            <span id="modal-copy-btn-text">Copy URL</span>
                        </button>
                    </div>
                    <small class="field-help u-text-center">Authorized Store users with remote access.</small>
                </div>
                <div class="qr-modal-footer">
                    <button type="button" id="close-qr-modal-footer-btn" class="btn btn-secondary">Done</button>
                </div>
            </div>
        </div>
<script src="<?= htmlspecialchars(theme_url('assets/vendor/qrcode/qrcode.min.js')) ?>"></script>
<script>
(function() {
    if (window.innerWidth > 900 && !document.body.classList.contains('sidebar-collapsed')) {
        document.getElementById('sidebarBrandToggle')?.click();
    }
    const reminder = document.getElementById('shift_reminder_enabled');
    const emailReminder = document.getElementById('shift_reminder_email_enabled');
    reminder?.addEventListener('change', () => { emailReminder.disabled = reminder.value !== '1'; });
    document.querySelectorAll('.settings-sidebar a[aria-current="page"]').forEach(function(link) {
        link.addEventListener('click', function(event) { event.preventDefault(); });
    });
})();
</script>
<script>
(function() {
    const toggle = document.getElementById('remote-access-toggle');
    const badge = document.getElementById('remote-status-badge');
    const urlContainer = document.getElementById('remote-url-container');
    const urlInput = document.getElementById('remote-public-url');
    const copyBtn = document.getElementById('copy-remote-url-btn');
    const copyText = document.getElementById('copy-btn-text');
    const showQrBtn = document.getElementById('show-qr-code-btn');
    const modal = document.getElementById('qr-code-modal');
    const modalCloseBtn = document.getElementById('close-qr-modal-btn');
    const modalFooterCloseBtn = document.getElementById('close-qr-modal-footer-btn');
    const modalUrlInput = document.getElementById('modal-remote-url');
    const modalCopyBtn = document.getElementById('modal-copy-url-btn');
    const modalCopyText = document.getElementById('modal-copy-btn-text');
    const qrDisplay = document.getElementById('qr-code-display');
    const feedback = document.getElementById('remote-access-feedback');
    const csrfToken = <?= json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const apiUrl = 'remote_access_api.php';

    let pollTimer = null;
    let pollCount = 0;

    function renderQrCode(url) {
        if (!qrDisplay || !url) return;
        qrDisplay.innerHTML = '';
        if (window.QRCode) {
            new QRCode(qrDisplay, {
                text: url,
                width: 220,
                height: 220,
                correctLevel: QRCode.CorrectLevel.M
            });
        } else {
            // Fallback: request SVG from backend API
            fetch(apiUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({ action: 'qrcode', url: url }),
                credentials: 'same-origin'
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data && data.success && data.qr_svg) {
                    qrDisplay.innerHTML = data.qr_svg;
                }
            })
            .catch(function() {});
        }
    }

    function openQrModal() {
        const url = (urlInput ? urlInput.value.trim() : '');
        if (!url) return;
        if (modalUrlInput) modalUrlInput.value = url;
        if (qrDisplay && (!qrDisplay.innerHTML.trim() || qrDisplay.innerHTML.indexOf('<svg') === -1)) {
            renderQrCode(url);
        }
        if (modal) {
            RetailMindUI.openOverlay(modal);
            if (modalCloseBtn) modalCloseBtn.focus();
        }
    }

    function closeQrModal() {
        if (modal) {
            RetailMindUI.closeOverlay(modal);
        }
    }

    if (showQrBtn) {
        showQrBtn.addEventListener('click', openQrModal);
    }
    if (modalCloseBtn) {
        modalCloseBtn.addEventListener('click', closeQrModal);
    }
    if (modalFooterCloseBtn) {
        modalFooterCloseBtn.addEventListener('click', closeQrModal);
    }
    if (modal) {
        modal.addEventListener('click', function(e) {
            if (e.target === modal) {
                closeQrModal();
            }
        });
    }

    const toggleSub = document.getElementById('remote-toggle-status-text');
    const openBtn = document.getElementById('open-remote-url-btn');
    const serviceCmdBtn = document.getElementById('copy-service-cmd-btn');
    const serviceCmdText = document.getElementById('service-cmd-text');

    function setBadge(state, text) {
        const navState = document.querySelector('.settings-nav-state');
        const navTone = state === 'online' ? 'online' : (state === 'starting' ? 'starting' : 'offline');
        if (navState) {
            navState.className = 'settings-nav-state is-' + navTone;
            navState.textContent = navTone === 'online' ? 'Online' : (navTone === 'starting' ? 'Connecting' : 'Offline');
        }
        if (!badge) return;
        badge.className = 'remote-status-pill';
        if (state === 'online') {
            badge.classList.add('status-online');
            badge.textContent = text || 'Online';
            if (toggleSub) toggleSub.textContent = 'Active & encrypted';
        } else if (state === 'starting') {
            badge.classList.add('status-starting');
            badge.textContent = text || 'Connecting...';
            if (toggleSub) toggleSub.textContent = 'Connecting...';
        } else {
            badge.classList.add('status-offline');
            badge.textContent = text || 'Offline';
            if (toggleSub) toggleSub.textContent = 'Disabled';
        }
    }

    function setFeedback(msg, isError) {
        if (!feedback) return;
        feedback.textContent = msg || '';
        feedback.className = 'remote-feedback' + (isError ? ' is-error' : (msg ? ' is-success' : ''));
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
        pollCount = 0;
    }

    function handleOnlinePayload(data) {
        setBadge('online');
        if (urlInput) urlInput.value = data.url;
        if (modalUrlInput) modalUrlInput.value = data.url;
        if (openBtn) openBtn.href = data.url;
        if (urlContainer) urlContainer.classList.remove('u-hidden');
        if (toggle) {
            toggle.checked = true;
            toggle.disabled = false;
        }
        if (data.qr_svg && qrDisplay) {
            qrDisplay.innerHTML = data.qr_svg;
        } else if (data.url) {
            renderQrCode(data.url);
        }
        setFeedback('Remote access tunnel is active and ready.');
    }

    function pollStatus() {
        stopPolling();
        pollCount = 0;
        pollTimer = setInterval(function() {
            pollCount++;
            if (pollCount > 15) {
                stopPolling();
                setFeedback('Connecting is taking longer than expected. Check the tunnel log.', true);
                return;
            }
            fetch(apiUrl, { credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (!data || !data.success) return;
                    if (data.status === 'online' && data.url) {
                        stopPolling();
                        handleOnlinePayload(data);
                    } else if (data.status === 'offline') {
                        stopPolling();
                        setBadge('offline');
                        if (toggle) {
                            toggle.checked = false;
                            toggle.disabled = false;
                        }
                        if (urlContainer) urlContainer.classList.add('u-hidden');
                        closeQrModal();
                        setFeedback('Tunnel terminated unexpectedly.', true);
                    }
                })
                .catch(function() {
                    // Ignore transient network errors during poll
                });
        }, 1500);
    }

    if (toggle) {
        toggle.addEventListener('change', function() {
            const shouldStart = toggle.checked;
            toggle.disabled = true;
            stopPolling();

            if (shouldStart) {
                setBadge('starting');
                setFeedback('Starting portable tunnel daemon...');
                urlContainer.classList.remove('u-hidden');
                urlInput.value = '';
                urlInput.placeholder = 'Extracting dynamic public URL...';

                fetch(apiUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify({ action: 'start' }),
                    credentials: 'same-origin'
                })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    toggle.disabled = false;
                    if (data && data.success) {
                        if (data.status === 'online' && data.url) {
                            handleOnlinePayload(data);
                        } else {
                            setBadge('starting');
                            pollStatus();
                        }
                    } else {
                        toggle.checked = false;
                        setBadge('offline');
                        urlContainer.classList.add('u-hidden');
                        closeQrModal();
                        setFeedback(data && data.error ? data.error : 'Failed to start tunnel daemon.', true);
                    }
                })
                .catch(function(err) {
                    toggle.disabled = false;
                    toggle.checked = false;
                    setBadge('offline');
                    urlContainer.classList.add('u-hidden');
                    closeQrModal();
                    setFeedback('Network error while connecting to remote access service.', true);
                });
            } else {
                setBadge('starting', 'Stopping...');
                setFeedback('Stopping tunnel daemon...');

                fetch(apiUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify({ action: 'stop' }),
                    credentials: 'same-origin'
                })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    toggle.disabled = false;
                    if (!data || !data.success || data.status !== 'offline') {
                        toggle.checked = true;
                        setBadge(data && data.status === 'online' ? 'online' : 'starting');
                        setFeedback(data && data.error ? data.error : 'The tunnel service has not stopped. Check it on the Store PC.', true);
                        return;
                    }
                    setBadge('offline');
                    urlContainer.classList.add('u-hidden');
                    urlInput.value = '';
                    closeQrModal();
                    setFeedback('Remote access tunnel stopped.');
                })
                .catch(function() {
                    toggle.disabled = false;
                    toggle.checked = true;
                    setBadge('starting');
                    setFeedback('Could not verify whether the tunnel stopped. Check it on the Store PC.', true);
                });
            }
        });
    }

    function bindClipboardCopy(buttonEl, labelEl, sourceInput) {
        if (!buttonEl) return;
        buttonEl.addEventListener('click', function() {
            const url = sourceInput ? sourceInput.value.trim() : '';
            if (!url) return;

            function onCopied() {
                const prev = labelEl ? labelEl.textContent : 'Copy URL';
                if (labelEl) labelEl.textContent = '✓ Copied!';
                buttonEl.classList.add('btn-primary');
                buttonEl.classList.remove('btn-secondary');
                setTimeout(function() {
                    if (labelEl) labelEl.textContent = prev;
                    buttonEl.classList.remove('btn-primary');
                    buttonEl.classList.add('btn-secondary');
                }, 2000);
            }

            function fallbackCopy() {
                if (sourceInput) sourceInput.select();
                try {
                    document.execCommand('copy');
                    onCopied();
                } catch (e) {
                    setFeedback('Unable to copy automatically. Please copy the URL manually.', true);
                }
            }

            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(onCopied).catch(fallbackCopy);
            } else {
                fallbackCopy();
            }
        });
    }

    bindClipboardCopy(copyBtn, copyText, urlInput);
    bindClipboardCopy(modalCopyBtn, modalCopyText, modalUrlInput);

    if (serviceCmdBtn) {
        serviceCmdBtn.addEventListener('click', function() {
            const cmd = serviceCmdBtn.getAttribute('data-cmd');
            if (!cmd) return;
            const originalText = serviceCmdText ? serviceCmdText.textContent : 'Copy PowerShell command';
            function onCmdCopied() {
                if (serviceCmdText) serviceCmdText.textContent = '✓ Copied!';
                serviceCmdBtn.classList.add('btn-primary');
                serviceCmdBtn.classList.remove('btn-secondary');
                setTimeout(function() {
                    if (serviceCmdText) serviceCmdText.textContent = originalText;
                    serviceCmdBtn.classList.remove('btn-primary');
                    serviceCmdBtn.classList.add('btn-secondary');
                }, 2000);
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(cmd).then(onCmdCopied).catch(function() {
                    setFeedback('Failed to copy command to clipboard.', true);
                });
            }
        });
    }
})();
</script>
<script src="<?= htmlspecialchars(theme_url('assets/js/info-tooltip.js') . '?v=' . filemtime(__DIR__ . '/../../assets/js/info-tooltip.js')) ?>"></script>
</body>
</html>
