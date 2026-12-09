<?php
// Keep existing Windows tasks harmless after upgrading to manual backups.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
echo "Automatic backups have been retired. Use Database Backup to create a manual backup.\n";
