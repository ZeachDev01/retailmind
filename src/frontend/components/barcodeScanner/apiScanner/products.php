<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../../../backend/includes/auth.php';
require_once __DIR__ . '/../../../../backend/app/Services/PhilippineTime.php';
use App\Services\PhilippineTime;
use App\Support\Gtin;
require_role(['admin','super_admin','inventory_manager','cashier']);
App\Core\Session::closeWrite();

$q = trim((string)($_GET['q'] ?? ''));
$code = trim((string)($_GET['code'] ?? ''));
$id = (int)($_GET['id'] ?? 0);
$category = (int)($_GET['category'] ?? 0);
$limit = max(1, min(30, (int)($_GET['limit'] ?? 12)));
$stockIssueSearch = (($_GET['scope'] ?? '') === 'stock_issues') && in_array(current_role(), ['cashier', 'inventory_manager'], true);
$stockQuantity = $stockIssueSearch ? 'i.quantity_on_hand' : 'LEAST(i.quantity_on_hand,COALESCE(b.sellable_quantity,i.quantity_on_hand))';
$managementSearch = (($_GET['scope'] ?? '') === 'all') && in_array(current_role(), ['admin', 'super_admin', 'inventory_manager'], true);

$todayManila = PhilippineTime::today();

$select = "SELECT p.product_id,p.sku,p.barcode,p.case_barcode,p.parent_product_id,p.variant_label,p.product_name,p.unit_price,
                  p.pack_size, p.pack_barcode, p.pack_price,
                  COALESCE(p.reorder_level,0) reorder_level,COALESCE(p.safety_stock,0) safety_stock,
                  {$stockQuantity} quantity_on_hand,
                  CASE WHEN i.quantity_on_hand > 0 THEN b.next_expiration_date ELSE NULL END AS next_expiration_date
           FROM products p JOIN inventory i ON i.product_id=p.product_id
           LEFT JOIN (
             SELECT product_id,
                    SUM(CASE WHEN expiration_date IS NULL OR expiration_date>=? THEN remaining_quantity ELSE 0 END) sellable_quantity,
                    MIN(CASE WHEN expiration_date>=? THEN expiration_date END) next_expiration_date
             FROM product_batches WHERE remaining_quantity>0 GROUP BY product_id
           ) b ON b.product_id=p.product_id
           WHERE 1=1";
if (!$managementSearch) {
    $select .= " AND p.status='active' AND i.quantity_on_hand>0";
    if (!$stockIssueSearch) $select .= ' AND COALESCE(b.sellable_quantity,i.quantity_on_hand)>0';
}
$params = [$todayManila, $todayManila];
if ($id > 0) {
    $select .= ' AND p.product_id=?';
    $params[] = $id;
} elseif ($code !== '') {
    $alternate = Gtin::upcAlternate($code);
    $select .= ' AND (p.sku=? OR p.barcode IN (?,?) OR p.case_barcode IN (?,?) OR p.pack_barcode IN (?,?))';
    array_push($params, $code, $code, $alternate, $code, $alternate, $code, $alternate);
} elseif ($category > 0) {
    $select .= ' AND p.category_id=?';
    $params[] = $category;
} elseif ($q !== '') {
    $select .= ' AND (p.product_name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ? OR p.case_barcode LIKE ? OR p.pack_barcode LIKE ?
        OR p.barcode = ? OR p.case_barcode = ? OR p.pack_barcode = ?)';
    $like = '%' . $q . '%';
    $alternate = Gtin::upcAlternate($q);
    array_push($params, $like, $like, $like, $like, $like, $alternate, $alternate, $alternate);
} else {
    echo json_encode(['success'=>true,'products'=>[]]);
    exit;
}
$select .= " ORDER BY CASE WHEN p.barcode=? OR p.sku=? OR p.case_barcode=? OR p.pack_barcode=? THEN 0 ELSE 1 END,p.product_name LIMIT {$limit}";
$rank = $code !== '' ? $code : $q;
array_push($params, $rank, $rank, $rank, $rank);
$stmt = $pdo->prepare($select);
$stmt->execute($params);
$products = array_map(static function(array $p): array {
    return [
        'product_id'=>(int)$p['product_id'],'sku'=>$p['sku'],'barcode'=>$p['barcode'],'case_barcode'=>$p['case_barcode'],
        'name'=>$p['product_name'] . (!empty($p['variant_label']) ? ' - ' . $p['variant_label'] : ''),'product_name'=>$p['product_name'],'variant_label'=>$p['variant_label'],'price'=>(float)$p['unit_price'],'unit_price'=>(float)$p['unit_price'],
        'quantity_on_hand'=>(int)$p['quantity_on_hand'],'reorder_level'=>(int)$p['reorder_level'],
        'safety_stock'=>(int)$p['safety_stock'],'next_expiration_date'=>$p['next_expiration_date'],
        'pack_size'=>!empty($p['pack_size']) ? (int)$p['pack_size'] : null,
        'pack_barcode'=>$p['pack_barcode'] ?? null,
        'pack_price'=>!empty($p['pack_price']) ? (float)$p['pack_price'] : null,
    ];
}, $stmt->fetchAll(PDO::FETCH_ASSOC));
echo json_encode(['success'=>true,'products'=>$products,'product'=>$products[0]??null]);
