<?php foreach ($products as $product): ?>
<?php
    $productId = (int)$product['product_id'];
    $productImage = product_image_url($product['product_image'] ?? null);
    $quantity = (int)($product['quantity_on_hand'] ?? 0);
    $threshold = max((int)($product['reorder_level'] ?? 0), (int)($product['safety_stock'] ?? 0));
    $stockState = $quantity <= 0 ? 'out' : ($quantity <= $threshold ? 'low' : 'available');
    $isLowStock = isset($lowStockProductIds[$productId]);
    $expiredQty = (int)($product['expired_quantity'] ?? 0);
    $undatedQty = (int)($product['undated_quantity'] ?? 0);
    $isExpired = $expiredQty > 0 || isset($expiredProductIds[$productId]);
    $isExpiring = !$isExpired && isset($expiringProductIds[$productId]);
    $hasMissingExp = !empty($product['has_missing_expiration']);
    $hasUnbatched = !empty($product['has_unbatched_stock']);
    $unbatchedQty = (int)($product['unbatched_quantity'] ?? 0);
    $nextExp = $product['next_expiration'] ? htmlspecialchars($product['next_expiration']) : '—';
    $statusClass = $isExpired ? 'expired' : ($isExpiring ? 'expiring' : $stockState);
    $statusLabel = $isExpired ? 'Expired' : ($isExpiring ? 'Expiring soon' : ($stockState === 'out' ? 'Out of stock' : ($stockState === 'low' ? 'Low stock' : 'Available')));
    $productCategory = trim((string)($product['category_name'] ?? ''));
    $productCategory = $productCategory === '' ? 'Uncategorized' : $productCategory;
?>
<tr data-overview-product-row data-category="<?= htmlspecialchars($productCategory) ?>" data-search="<?= htmlspecialchars(implode(' ', [$product['product_name'], $product['brand'] ?? '', $product['sku'] ?? '', $product['barcode'] ?? ''])) ?>" data-stock-state="<?= $stockState ?>" data-low="<?= $isLowStock ? '1' : '0' ?>" data-expiring="<?= $isExpiring ? '1' : '0' ?>" data-expired="<?= $isExpired ? '1' : '0' ?>" data-missing-exp="<?= $hasMissingExp ? '1' : '0' ?>" data-unbatched="<?= $hasUnbatched ? '1' : '0' ?>">
    <td class="overview-select-cell"><label class="inventory-table-pick"><input type="checkbox" class="overview-row-select" aria-label="Select <?= htmlspecialchars($product['product_name']) ?>"></label></td>
    <td data-sort-value="<?= htmlspecialchars($product['product_name']) ?>"><div class="overview-product-name"><span class="overview-product-thumb"><?php if ($productImage !== ''): ?><img src="<?= htmlspecialchars($productImage . '&thumbnail=1') ?>" alt="" width="40" height="40" loading="lazy"><?php endif; ?><i class="bi bi-box-seam" aria-hidden="true"></i></span><span><strong><?= htmlspecialchars($product['product_name']) ?></strong><small><?= htmlspecialchars($product['brand'] ?: 'No brand') ?></small></span></div></td>
    <td><span class="overview-stock-status overview-stock-status--<?= $statusClass ?>"><?= htmlspecialchars($statusLabel) ?></span></td>
    <td data-sort-value="<?= htmlspecialchars(($product['sku'] ?? '') . ' ' . ($product['barcode'] ?? '')) ?>"><strong><?= htmlspecialchars($product['sku'] ?? '-') ?></strong><small><?= htmlspecialchars($product['barcode'] ?: 'Not assigned') ?></small></td>
    <td><?= htmlspecialchars($productCategory) ?></td>
    <td data-sort-value="<?= (float)($product['cost_price'] ?? 0) ?>">₱<?= number_format((float)($product['cost_price'] ?? 0), 2) ?></td>
    <td data-sort-value="<?= (float)($product['unit_price'] ?? 0) ?>">₱<?= number_format((float)($product['unit_price'] ?? 0), 2) ?></td>
    <td data-sort-value="<?= (float)($product['cost_price'] ?? 0) - (float)($product['unit_price'] ?? 0) ?>">₱<?= number_format((float)($product['cost_price'] ?? 0) - (float)($product['unit_price'] ?? 0), 2) ?></td>
    <td data-sort-value="<?= $quantity ?>">
        <strong><?= number_format($quantity) ?></strong>
        <?php if ($expiredQty > 0): ?>
            <small class="text-muted d-block">Saleable: <?= number_format(max(0, $quantity - $expiredQty)) ?></small>
        <?php endif; ?>
        <small>Reorder at <?= number_format((int)($product['reorder_level'] ?? 0)) ?></small>
        <?php if ($hasUnbatched): ?>
            <span class="overview-stock-flag overview-stock-flag--unbatched" title="Reconciliation exception: Recorded stock exceeds batch balances"><i class="bi bi-exclamation-diamond-fill" aria-hidden="true"></i> Unbatched: <?= number_format($unbatchedQty) ?></span>
        <?php endif; ?>
    </td>
    <td data-sort-value="<?= $expiredQty ?>">
        <?php if ($expiredQty > 0): ?>
            <strong class="text-danger"><?= number_format($expiredQty) ?></strong>
        <?php else: ?>
            <span class="text-muted">0</span>
        <?php endif; ?>
    </td>
    <td class="overview-col-undated" style="display:none;">
        <?php if ($undatedQty > 0): ?>
            <strong class="text-warning"><?= number_format($undatedQty) ?></strong>
        <?php else: ?>
            <span class="text-muted">0</span>
        <?php endif; ?>
    </td>
    <td data-sort-value="<?= htmlspecialchars($product['next_expiration'] ?? '') ?>"><span class="overview-next-exp"><?= $nextExp ?></span></td>
    <td>
        <button type="button" class="btn btn-sm btn-quiet btn-view-batches" data-product-id="<?= $productId ?>" data-product-name="<?= htmlspecialchars($product['product_name']) ?>" data-unbatched="<?= $hasUnbatched ? '1' : '0' ?>" data-unbatched-qty="<?= $unbatchedQty ?>" title="View Batches">
            <i class="bi bi-boxes" aria-hidden="true"></i> View Batches
        </button>
    </td>
</tr>
<?php endforeach; ?>
