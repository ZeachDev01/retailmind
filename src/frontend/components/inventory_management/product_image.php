<?php

header('Cache-Control: private, no-store, max-age=0');
header('Vary: Cookie');
require_once __DIR__ . '/../../../backend/includes/auth.php';
require_once __DIR__ . '/../../../backend/includes/product_images.php';

if (!is_logged_in()) {
    http_response_code(401);
    exit;
}
if (!in_array(current_role(), ['cashier', 'inventory_manager', 'admin', 'super_admin'], true)
    || (bool)($_SESSION['is_recovery_account'] ?? false)) {
    http_response_code(403);
    exit;
}
$filename = $_GET['file'] ?? '';
$reference = is_string($filename) ? 'storage/images/' . $filename : '';
$image = product_image_file($reference);
if ($image === null) {
    http_response_code(404);
    exit;
}
[$scope, $params] = store_product_scope('p');
$statement = $pdo->prepare("SELECT p.product_id FROM products p WHERE p.product_image = ?{$scope} LIMIT 1");
$statement->execute(array_merge([$reference], $params));
if (!$statement->fetchColumn()) {
    http_response_code(404);
    exit;
}
App\Core\Session::closeWrite();
$thumbnailSize = match ($_GET['thumbnail'] ?? null) {
    '1' => 96,
    'card' => 192,
    'card-2x' => 384,
    default => 0,
};
$quality = $thumbnailSize > 96 ? 86 : 76;
$stat = @stat($image['path']);
if ($stat === false) {
    http_response_code(404);
    exit;
}
$etag = '"' . hash('sha256', $reference . ':' . $stat['mtime'] . ':' . $stat['size'] . ':' . $thumbnailSize . ':' . $quality) . '"';
header('Cache-Control: private, no-cache');
header('ETag: ' . $etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}
header('Content-Disposition: inline; filename="product-image"');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
if ($thumbnailSize && function_exists('imagewebp')) {
    $size = @getimagesize($image['path']);
    if ($size && max($size[0], $size[1]) > $thumbnailSize && $size[0] * $size[1] <= 16000000) {
        $contents = @file_get_contents($image['path']);
        $source = $contents === false ? false : @imagecreatefromstring($contents);
        if ($source !== false) {
            $ratio = $thumbnailSize / max($size[0], $size[1]);
            $preview = imagescale($source, max(1, (int)round($size[0] * $ratio)), max(1, (int)round($size[1] * $ratio)));
            if ($preview !== false) {
                ob_start();
                $encoded = @imagewebp($preview, null, $quality);
                $bytes = ob_get_clean();
                if ($encoded && $bytes !== '' && strlen($bytes) < $stat['size']) {
                    header('Content-Type: image/webp');
                    header('Content-Length: ' . strlen($bytes));
                    echo $bytes;
                    exit;
                }
            }
        }
    }
}
header('Content-Type: ' . $image['mime']);
header('Content-Length: ' . $stat['size']);
readfile($image['path']);
