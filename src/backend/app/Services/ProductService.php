<?php
require_once __DIR__ . "/InventorySubmission.php";
// app/Services/ProductService.php

require_once __DIR__ . '/NotificationService.php';
require_once __DIR__ . '/SalesWorkflowService.php';
require_once __DIR__ . '/PhilippineTime.php';
require_once __DIR__ . '/../Store/StoreWriteGate.php';
require_once __DIR__ . '/../Support/Gtin.php';
use App\Store\StoreWriteGate;
use App\Support\Gtin;
require_once __DIR__ . '/FiscalPeriodGuardService.php';
require_once __DIR__ . '/BatchInventoryLedger.php';
require_once __DIR__ . '/../../includes/functions.php';

class ProductService
{
    private const IDENTIFIER_FIELDS = ['barcode', 'pack_barcode', 'case_barcode', 'sku'];

    private PDO $pdo;
    private NotificationService $notificationService;
    private FiscalPeriodGuardService $fiscalPeriodGuard;

    public function __construct(
        PDO $pdo,
        ?NotificationService $notificationService = null
    ) {
        $this->pdo = $pdo;
        $this->notificationService = $notificationService ?? new NotificationService($pdo);
        $this->fiscalPeriodGuard = new FiscalPeriodGuardService($pdo);
    }

    public function findProductBySearchTerm(string $term): ?array
    {
        $term = trim($term);
        if ($term === '') {
            return null;
        }

           [$scopeSql, $scopeParams] = $this->storeProductScope();
           $stmt = $this->pdo->prepare(
            "SELECT p.*, i.quantity_on_hand
             FROM products p
             LEFT JOIN inventory i ON p.product_id = i.product_id
               WHERE (p.barcode = ? OR p.case_barcode = ? OR p.sku = ? OR p.product_name = ?){$scopeSql}
             LIMIT 1"
        );
           $stmt->execute(array_merge([$term, $term, $term, $term], $scopeParams));
        $product = $stmt->fetch();
        if ($product) {
            return $product;
        }

        $stmt = $this->pdo->prepare(
            "SELECT p.*, i.quantity_on_hand
             FROM products p
             LEFT JOIN inventory i ON p.product_id = i.product_id
             WHERE (p.barcode LIKE ? OR p.case_barcode LIKE ? OR p.product_name LIKE ?){$scopeSql}
             ORDER BY p.product_name
             LIMIT 1"
        );
        $likeTerm = '%' . $term . '%';
        $stmt->execute(array_merge([$likeTerm, $likeTerm, $likeTerm], $scopeParams));
        return $stmt->fetch() ?: null;
    }

    public function createProduct(array $data, int $userId, ?callable $preparePhoto = null): int
    {
        if (trim((string)($data['product_name'] ?? '')) === '') throw new RuntimeException('Product name is required.');
        $category = filter_var($data['category_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $categoryQuery = $this->pdo->prepare('SELECT category_id FROM categories WHERE category_id = ?');
        $categoryQuery->execute([$category ?: 0]);
        if (!$category || !$categoryQuery->fetchColumn()) throw new RuntimeException('Category is required. Select an existing category.');
        if (trim((string)($data['base_unit'] ?? '')) === '') throw new RuntimeException('Base unit is required.');
        $cost = \App\Inventory\ProductCost::input($data['cost_price'] ?? null);
        if ($cost === null) throw new RuntimeException('Cost price is required. Enter zero for free goods.');
        $selling = $data['selling_price'] ?? $data['unit_price'] ?? null;
        if (!is_scalar($selling) || !is_numeric($selling) || !is_finite((float)$selling)
            || (float)$selling < 0.01 || (float)$selling > 99999999.99 || (float)$selling < $cost) {
            throw new RuntimeException('Selling price must be positive, within range, and not lower than cost.');
        }
        $this->validateStockSetting($data['units_per_package'] ?? 1, 'Items per Receiving Package', 1);
        if (($data['creation_origin'] ?? '') === 'receiving') {
            foreach (['initial_stock_quantity', 'starting_packs', 'starting_loose'] as $field) {
                if ($this->validateStockSetting($data[$field] ?? 0, 'Receiving starting stock', 0) !== 0) {
                    throw new RuntimeException('Enter delivered quantities in Stock Receiving. Starting stock must be zero.');
                }
            }
        }
        return $this->createProductRecord($data, $userId, $preparePhoto);
    }

    // Imports retain optional historical fields; normal creation requires the essentials above.
    private function createProductRecord(array $data, int $userId, ?callable $preparePhoto = null): int
    {
        if (function_exists('require_capability')) {
            require_capability(App\Authorization\RoleCapabilityPolicy::MUTATE_INVENTORY);
        }
        $submission = new InventorySubmission($this->pdo, $userId, 'createProduct', $data);
        if (($completed = $submission->completed()) !== null) return $completed;
        $barcode = trim((string)($data['barcode'] ?? ''));
        $productName = trim((string)($data['product_name'] ?? ''));
        $brand = trim((string)($data['brand'] ?? ''));
        $declaredSize = self::declaredSize($data['declared_size'] ?? null);
        $categoryId = (($data['category_id'] ?? '') !== '') ? (int)$data['category_id'] : null;
        $enteredCost = \App\Inventory\ProductCost::input($data['cost_price'] ?? null);
        $costPrice = $enteredCost ?? 0;
        $sellingPrice = (float)($data['selling_price'] ?? ($data['unit_price'] ?? 0));
        $reorderLevel = (int)($data['reorder_level'] ?? 10);
        $preferredSupplier = trim((string)($data['preferred_supplier'] ?? ($data['supplier'] ?? '')));
        $supplierLeadTimeDays = max(0, (int)($data['supplier_lead_time_days'] ?? 7));
        $safetyStock = max(0, (int)($data['safety_stock'] ?? 0));
        $minimumOrderQuantity = max(1, (int)($data['minimum_order_quantity'] ?? 1));
        $unitsPerPackage = max(1, (int)($data['units_per_package'] ?? 1));
        $baseUnit = trim((string)($data['base_unit'] ?? 'piece')) ?: 'piece';
        $receivingUnit = trim((string)($data['receiving_unit'] ?? 'package')) ?: 'package';
        $caseBarcode = trim((string)($data['case_barcode'] ?? ''));
        $parentProductId = (int)($data['parent_product_id'] ?? 0);
        $variantLabel = trim((string)($data['variant_label'] ?? ''));
        $rawExpiration = $data['expiration_date'] ?? null;
        $expirationDate = validate_calendar_date($rawExpiration);
        $batchNumber = trim((string)($data['batch_number'] ?? ''));
        $productImage = trim((string)($data['product_image'] ?? ''));
        $status = ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        $initialStock = $this->validateStockSetting($data['initial_stock_quantity'] ?? 0, 'Starting quantity', 0);
        $productExpirationDate = ($initialStock > 0) ? $expirationDate : null;
        $supplierPulloutEligible = in_array($data['supplier_pullout_eligible'] ?? 0, [1, '1', true], true);
        $warningLeadTimeDays = $this->validateWarningLeadTime($data['warning_lead_time_days'] ?? null);
        if ($supplierPulloutEligible || $warningLeadTimeDays !== null || $initialStock > 0) {
            $role = function_exists('current_role') ? current_role() : ($_SESSION['role'] ?? null);
            if ($role !== 'inventory_manager' && ($supplierPulloutEligible || $role !== null)) {
                throw new RuntimeException('Only the active Inventory Manager workspace can mutate stock or warning overrides.');
            }
        }
        if ($productName === '') {
            throw new RuntimeException('Product name is required.');
        }

        if ($barcode === '') {
            $barcode = $this->generateUniqueInternalBarcode();
        }
        if (strlen($barcode) > 50) {
            throw new RuntimeException('Barcode must not exceed 50 characters.');
        }
        if ($caseBarcode !== '') {
            if (strlen($caseBarcode) > 80) throw new RuntimeException('Case barcode must not exceed 80 characters.');
            if ($caseBarcode === $barcode) throw new RuntimeException('Case barcode must be distinct from piece barcode.');
        }

        // Add Product sends a blank SKU to request generation; older callers omit the field.
        $enteredSku = $data['sku'] ?? '';
        if (!is_string($enteredSku) || mb_strlen(trim($enteredSku)) > 50) {
            throw new RuntimeException('Enter a SKU of up to 50 characters.');
        }
        $sku = trim($enteredSku);
        $generateSku = $sku === '' && isset($data['sku']);
        $skuFollowsBarcode = $sku === '' && !isset($data['sku']);
        if ($skuFollowsBarcode) $sku = $barcode;

        $packConfig = $this->validatePackConfiguration(
            $data,
            $sellingPrice,
            $barcode,
            $sku,
            $caseBarcode
        );
        $packSize = $packConfig !== null ? $packConfig['pack_size'] : null;
        $packBarcode = $packConfig !== null ? $packConfig['pack_barcode'] : null;
        $packPrice = $packConfig !== null ? $packConfig['pack_price'] : null;

        $hasStartingPacks = array_key_exists('starting_packs', $data) && $data['starting_packs'] !== null && $data['starting_packs'] !== '';
        $hasStartingLoose = array_key_exists('starting_loose', $data) && $data['starting_loose'] !== null && $data['starting_loose'] !== '';

        if ($packConfig === null) {
            if ($hasStartingPacks && (int)$data['starting_packs'] > 0) {
                throw new RuntimeException('Cannot specify starting packs for a product without a Sales Pack configuration.');
            }
            $startingPacks = 0;
            if (array_key_exists('initial_stock_quantity', $data) && $data['initial_stock_quantity'] !== null && $data['initial_stock_quantity'] !== '') {
                $startingLoose = $this->validateStockSetting($data['initial_stock_quantity'], 'Starting quantity', 0);
            } else {
                $startingLoose = $hasStartingLoose ? $this->validateStockSetting($data['starting_loose'], 'Starting loose pieces', 0) : 0;
            }
        } else {
            if ($hasStartingPacks) {
                $rawPacks = $data['starting_packs'];
                if ((!is_int($rawPacks) && (!is_string($rawPacks) || !ctype_digit(trim($rawPacks)))) || (int)$rawPacks < 0) {
                    throw new RuntimeException('Starting packs must be a whole non-negative number.');
                }
                $startingPacks = (int)$rawPacks;
            } else {
                $startingPacks = 0;
            }

            if ($hasStartingLoose) {
                $rawLoose = $data['starting_loose'];
                if ((!is_int($rawLoose) && (!is_string($rawLoose) || !ctype_digit(trim($rawLoose)))) || (int)$rawLoose < 0) {
                    throw new RuntimeException('Starting loose pieces must be a whole non-negative number.');
                }
                $startingLoose = (int)$rawLoose;
            } else {
                // A blank loose field on a pack product means no loose pieces.
                // The auto-computed total is packs * pack_size here, so falling
                // back to it would count the packs twice.
                $startingLoose = 0;
            }
        }

        $multiplier = $packSize ?? 1;
        if ($startingPacks > 0 && ($startingPacks > 2147483647 / $multiplier)) {
            throw new RuntimeException('Starting stock exceeds the supported stock total.');
        }
        $initialStock = ($startingPacks * $multiplier) + $startingLoose;
        if ($initialStock < 0 || $initialStock > 2147483647) {
            throw new RuntimeException('Starting stock exceeds the supported stock total.');
        }

        $productExpirationDate = ($initialStock > 0) ? $expirationDate : null;
        $warningLeadTimeDays = $this->validateWarningLeadTime($data['warning_lead_time_days'] ?? null);
        if ($supplierPulloutEligible || $warningLeadTimeDays !== null || $initialStock > 0) {
            $role = function_exists('current_role') ? current_role() : ($_SESSION['role'] ?? null);
            if ($role !== 'inventory_manager' && ($supplierPulloutEligible || $role !== null)) {
                throw new RuntimeException('Only the active Inventory Manager workspace can mutate stock or warning overrides.');
            }
        }

        if ($parentProductId > 0) {
            [$scopeSql, $scopeParams] = $this->storeProductScope();
            $parentStmt = $this->pdo->prepare("SELECT product_id FROM products WHERE product_id=? AND status='active'{$scopeSql}");
            $parentStmt->execute(array_merge([$parentProductId], $scopeParams));
            if (!$parentStmt->fetchColumn()) {
                throw new RuntimeException('Selected parent product was not found.');
            }
            if ($variantLabel === '') {
                throw new RuntimeException('Variant label is required when a parent product is selected.');
            }
        } else {
            $parentProductId = 0;
            $variantLabel = '';
        }

        if ($initialStock > 0) {
            $this->fiscalPeriodGuard->assertOpenNow('purchase_history', 'purchase history');
            $this->fiscalPeriodGuard->assertOpenNow('stock_movements', 'stock movement');
        }

        $photoSource = null;
        if ($preparePhoto !== null) [$productImage, $photoSource] = $preparePhoto();

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            StoreWriteGate::begin($this->pdo);
        }
        try {
            // The Store write gate serializes checks across barcode columns and the ensuing insert.
            $barcodes = array_filter([$barcode, $caseBarcode, $packBarcode], static fn($code) => $code !== null && $code !== '');
            foreach ($barcodes as $code) {
                $this->assertBarcodeAvailable($code);
            }
            if ($generateSku) {
                $sku = $this->generateProductSku($productName, $declaredSize, $barcodes);
            } elseif (!$skuFollowsBarcode && $this->identifierOwner($sku) !== false) {
                throw new RuntimeException('This SKU is already used as a SKU or barcode. Enter a different SKU.');
            }
            $stmt = $this->pdo->prepare(
                "INSERT INTO products (
                    sku, barcode, case_barcode, pack_size, pack_barcode, pack_price,
                    parent_product_id, variant_label, product_name, brand, category_id, unit_price, cost_price,
                    quantity_purchased, quantity_sold, reorder_level, supplier, preferred_supplier,
                    supplier_lead_time_days, safety_stock, minimum_order_quantity, units_per_package, base_unit, receiving_unit, expiration_date,
                    warning_lead_time_days, supplier_pullout_eligible, product_image, status, created_by" . ($declaredSize === null ? "" : ", declared_size") . "
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . ($declaredSize === null ? "" : ", ?") . ")"
            );
            $stmt->execute([
                $sku,
                $barcode,
                $caseBarcode !== '' ? $caseBarcode : null,
                $packSize,
                $packBarcode,
                $packPrice,
                $parentProductId > 0 ? $parentProductId : null,
                $variantLabel !== '' ? $variantLabel : null,
                $productName,
                $brand !== '' ? $brand : null,
                $categoryId,
                $sellingPrice,
                $costPrice,
                $initialStock,
                0,
                $reorderLevel,
                $preferredSupplier !== '' ? $preferredSupplier : null,
                $preferredSupplier !== '' ? $preferredSupplier : null,
                $supplierLeadTimeDays,
                $safetyStock,
                $minimumOrderQuantity,
                $unitsPerPackage,
                $baseUnit,
                $receivingUnit,
                $productExpirationDate,
                $warningLeadTimeDays,
                (int)$supplierPulloutEligible,
                $productImage !== '' ? $productImage : null,
                $status,
                $userId,
                ...($declaredSize === null ? [] : [$declaredSize]),
            ]);
            $productId = (int)$this->pdo->lastInsertId();
            $productColumns = \App\Services\BatchAllocationEngine::getTableColumns($this->pdo, 'products');
            if ($photoSource !== null) {
                $this->pdo->prepare('UPDATE products SET product_image_source = ? WHERE product_id = ?')->execute([$photoSource, $productId]);
            }
            if (isset($productColumns['cost_known'])) {
                $this->pdo->prepare('UPDATE products SET cost_known = ? WHERE product_id = ?')->execute([(int)($enteredCost !== null), $productId]);
            }
            if (isset($productColumns['sku_follows_barcode'])) {
                $this->pdo->prepare('UPDATE products SET sku_follows_barcode = ? WHERE product_id = ?')->execute([(int)$skuFollowsBarcode, $productId]);
            }
            if ($caseBarcode !== '') $this->assertBarcodeAvailable($caseBarcode, $productId, ['case_barcode']);
            if ($packBarcode !== null) $this->assertBarcodeAvailable($packBarcode, $productId, ['pack_barcode']);
            $this->pdo->prepare("INSERT INTO inventory (product_id, quantity_on_hand) VALUES (?, ?)")
                ->execute([$productId, $initialStock]);

            $driverService = new \App\Store\ScheduledDemandDriverService();
            $driverService->recordDriver(
                $this->pdo,
                $productId,
                'price',
                date('Y-m-d'),
                date('Y-m-d H:i:s'),
                json_encode([
                    'unit_price' => $sellingPrice,
                    'price' => $sellingPrice,
                    'base_unit' => $baseUnit !== '' ? $baseUnit : 'piece',
                ], JSON_THROW_ON_ERROR)
            );

            if ($initialStock > 0) {
                $purchaseDate = date('Y-m-d H:i:s');
                $totalCost = $costPrice * $initialStock;
                $this->createProductBatch(
                    $productId,
                    $batchNumber !== '' ? $batchNumber : null,
                    $initialStock,
                    $expirationDate,
                    $purchaseDate,
                    $preferredSupplier !== '' ? $preferredSupplier : null,
                    $startingPacks,
                    $startingLoose,
                    $enteredCost
                );
                if ($enteredCost !== null) $this->pdo->prepare(
                    "INSERT INTO purchase_history (product_id, quantity_purchased, cost_price, purchase_date, total_cost, recorded_by)
                     VALUES (?, ?, ?, ?, ?, ?)"
                )->execute([$productId, $initialStock, $costPrice, $purchaseDate, $totalCost, $userId]);
                $this->pdo->prepare(
                    "INSERT INTO stock_movements (product_id, change_qty, reason, moved_by) VALUES (?, ?, 'purchase', ?)"
                )->execute([$productId, $initialStock, $userId]);
            }

            $submission->remember($productId);
            if ($ownsTransaction) {
                $this->pdo->commit();
                $this->notificationService->checkAndNotifyLowStock();
            }
            return $productId;
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function purchaseStock(array $data, int $userId): int
    {
        if (function_exists('require_capability')) {
            require_capability(App\Authorization\RoleCapabilityPolicy::MUTATE_INVENTORY);
        }
        $searchTerm = trim((string)($data['search_term'] ?? ''));
        $purchaseQuantity = $this->validateStockSetting($data['purchase_quantity'] ?? 0, 'Purchase quantity', 1);
        $enteredCost = \App\Inventory\ProductCost::input($data['purchase_cost_price'] ?? null);
        $costPrice = $enteredCost;
        $purchaseDate = (($data['purchase_date'] ?? '') !== '') ? $data['purchase_date'] : date('Y-m-d H:i:s');
        $barcode = trim((string)($data['barcode'] ?? ''));
        $productName = trim((string)($data['product_name'] ?? ''));
        $brand = trim((string)($data['brand'] ?? ''));
        $categoryId = (($data['category_id'] ?? '') !== '') ? (int)$data['category_id'] : null;
        $sellingPrice = (float)($data['selling_price'] ?? 0);
        $reorderLevel = (int)($data['reorder_level'] ?? 10);
        $hasSupplierLeadTime = array_key_exists('supplier_lead_time_days', $data);
        $hasSafetyStock = array_key_exists('safety_stock', $data);
        $hasMinimumOrderQuantity = array_key_exists('minimum_order_quantity', $data);
        $hasUnitsPerPackage = array_key_exists('units_per_package', $data);
        $supplierLeadTimeDays = max(0, (int)($data['supplier_lead_time_days'] ?? 7));
        $safetyStock = max(0, (int)($data['safety_stock'] ?? 0));
        $minimumOrderQuantity = max(1, (int)($data['minimum_order_quantity'] ?? 1));
        $unitsPerPackage = max(1, (int)($data['units_per_package'] ?? 1));
        $baseUnit = trim((string)($data['base_unit'] ?? 'piece')) ?: 'piece';
        $receivingUnit = trim((string)($data['receiving_unit'] ?? 'package')) ?: 'package';
        $caseBarcode = trim((string)($data['case_barcode'] ?? ''));
        $rawExpiration = $data['expiration_date'] ?? null;
        $expirationDate = validate_calendar_date($rawExpiration);
        $batchNumber = trim((string)($data['batch_number'] ?? ''));
        $productImage = trim((string)($data['product_image'] ?? ''));
        $status = ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        $supplier = trim((string)($data['supplier'] ?? ''));

        if ($purchaseQuantity <= 0) {
            throw new RuntimeException('Purchase quantity must be greater than zero.');
        }

        $this->fiscalPeriodGuard->assertOpenForDate($purchaseDate, 'purchase_history', 'purchase history');
        $this->fiscalPeriodGuard->assertOpenNow('stock_movements', 'stock movement');

        StoreWriteGate::begin($this->pdo);
        try {
            $existingProduct = $this->findProductBySearchTerm($searchTerm);
            if ($existingProduct) {
                $balanceStmt = $this->pdo->prepare(
                    'SELECT i.quantity_on_hand, p.quantity_purchased FROM products p
                     JOIN inventory i ON i.product_id = p.product_id WHERE p.product_id = ?' . $this->rowLock()
                );
                $balanceStmt->execute([(int)$existingProduct['product_id']]);
                $balance = $balanceStmt->fetch(PDO::FETCH_ASSOC);
                if (!$balance) {
                    throw new RuntimeException('Inventory record not found for selected product.');
                }
                if ((int)$balance['quantity_on_hand'] + $purchaseQuantity > 2147483647
                    || (int)$balance['quantity_purchased'] + $purchaseQuantity > 2147483647) {
                    throw new RuntimeException('Purchase quantity would exceed the supported stock total.');
                }
                $previousProduct = $existingProduct;
                if ($costPrice === null && \App\Inventory\ProductCost::known($existingProduct)) $costPrice = (float)$existingProduct['cost_price'];
                $updateParts = ['quantity_purchased = quantity_purchased + ?'];
                $params = [$purchaseQuantity];
                if ($costPrice !== null) {
                    $updateParts[] = 'cost_price = ?';
                    $params[] = $costPrice;
                    if (isset(\App\Services\BatchAllocationEngine::getTableColumns($this->pdo, 'products')['cost_known'])) $updateParts[] = 'cost_known = 1';
                }

                if ($brand !== '') {
                    $updateParts[] = 'brand = ?';
                    $params[] = $brand;
                }
                if ($categoryId !== null) {
                    $updateParts[] = 'category_id = ?';
                    $params[] = $categoryId;
                }
                if ($sellingPrice > 0) {
                    if (!empty($existingProduct['pack_size']) && !empty($existingProduct['pack_price'])) {
                        $pSize = (int)$existingProduct['pack_size'];
                        $pPrice = (float)$existingProduct['pack_price'];
                        if ($pPrice >= round($pSize * $sellingPrice, 2)) {
                            throw new RuntimeException(sprintf(
                                'Pack price (₱%s) must be lower than contents count times piece price (%d × ₱%s = ₱%s).',
                                number_format($pPrice, 2),
                                $pSize,
                                number_format($sellingPrice, 2),
                                number_format($pSize * $sellingPrice, 2)
                            ));
                        }
                    }
                    $updateParts[] = 'unit_price = ?';
                    $params[] = $sellingPrice;
                }
                if ($reorderLevel > 0) {
                    $updateParts[] = 'reorder_level = ?';
                    $params[] = $reorderLevel;
                }
                if ($supplier !== '') {
                    $updateParts[] = 'supplier = ?';
                    $params[] = $supplier;
                    $updateParts[] = 'preferred_supplier = ?';
                    $params[] = $supplier;
                }
                if ($hasSupplierLeadTime) {
                    $updateParts[] = 'supplier_lead_time_days = ?';
                    $params[] = $supplierLeadTimeDays;
                }
                if ($hasSafetyStock) {
                    $updateParts[] = 'safety_stock = ?';
                    $params[] = $safetyStock;
                }
                if ($hasMinimumOrderQuantity) {
                    $updateParts[] = 'minimum_order_quantity = ?';
                    $params[] = $minimumOrderQuantity;
                }
                if ($hasUnitsPerPackage) {
                    $updateParts[] = 'units_per_package = ?';
                    $params[] = $unitsPerPackage;
                }
                if ($productImage !== '') {
                    $updateParts[] = 'product_image = ?';
                    $params[] = $productImage;
                    if (isset($existingProduct['product_image_source'])) $updateParts[] = 'product_image_source = NULL';
                }
                $updateParts[] = 'status = ?';
                $params[] = $status;
                if ((string)$existingProduct['barcode'] === '' && (string)$existingProduct['sku'] !== '') {
                    $this->assertBarcodeAvailable($existingProduct['sku'], (int)$existingProduct['product_id'], ['barcode', 'sku']);
                    $updateParts[] = 'barcode = ?';
                    $params[] = $existingProduct['sku'];
                }

                $params[] = $existingProduct['product_id'];
                $this->pdo->prepare('UPDATE products SET ' . implode(', ', $updateParts) . ' WHERE product_id = ?')
                    ->execute($params);

                if ($sellingPrice > 0) {
                    $driverService = new \App\Store\ScheduledDemandDriverService();
                    $driverService->recordDriver(
                        $this->pdo,
                        $existingProduct['product_id'],
                        'price',
                        date('Y-m-d'),
                        date('Y-m-d H:i:s'),
                        json_encode([
                            'unit_price' => $sellingPrice,
                            'price' => $sellingPrice,
                            'base_unit' => $existingProduct['base_unit'] ?? 'piece',
                        ], JSON_THROW_ON_ERROR)
                    );
                }

                $this->pdo->prepare(
                    "UPDATE inventory SET quantity_on_hand = quantity_on_hand + ? WHERE product_id = ?"
                )->execute([$purchaseQuantity, $existingProduct['product_id']]);

                $totalCost = $costPrice * $purchaseQuantity;
                $this->createProductBatch(
                    (int)$existingProduct['product_id'],
                    $batchNumber !== '' ? $batchNumber : null,
                    $purchaseQuantity,
                    $expirationDate,
                    $purchaseDate,
                    $supplier !== '' ? $supplier : null,
                    0, 0, $costPrice
                );
                if ($costPrice !== null) $this->pdo->prepare(
                    "INSERT INTO purchase_history (product_id, quantity_purchased, cost_price, purchase_date, total_cost, recorded_by)
                     VALUES (?, ?, ?, ?, ?, ?)"
                )->execute([$existingProduct['product_id'], $purchaseQuantity, $costPrice, $purchaseDate, $totalCost, $userId]);

                $this->pdo->prepare(
                    "INSERT INTO stock_movements (product_id, change_qty, reason, moved_by) VALUES (?, ?, 'purchase', ?)"
                )->execute([$existingProduct['product_id'], $purchaseQuantity, $userId]);
                $productId = (int)$existingProduct['product_id'];

                $afterStmt = $this->pdo->prepare(
                    "SELECT p.*, i.quantity_on_hand
                     FROM products p
                     JOIN inventory i ON p.product_id = i.product_id
                     WHERE p.product_id = ?"
                );
                $afterStmt->execute([$productId]);
                log_activity(
                    $this->pdo,
                    $userId,
                    'Product modification',
                    'Products',
                    $productId,
                    $previousProduct,
                    $afterStmt->fetch()
                );
            } else {
                if ($productName === '') {
                    throw new RuntimeException('Product name is required for a new product.');
                }

                $productId = $this->createProductRecord([
                    'barcode' => $barcode,
                    'product_name' => $productName,
                    'brand' => $brand,
                    'category_id' => $categoryId,
                    'cost_price' => $costPrice,
                    'selling_price' => $sellingPrice,
                    'reorder_level' => $reorderLevel,
                    'preferred_supplier' => $supplier,
                    'supplier_lead_time_days' => $supplierLeadTimeDays,
                    'safety_stock' => $safetyStock,
                    'minimum_order_quantity' => $minimumOrderQuantity,
                    'units_per_package' => $unitsPerPackage,
                    'expiration_date' => $expirationDate,
                    'batch_number' => $batchNumber,
                    'product_image' => $productImage,
                    'status' => $status,
                    'initial_stock_quantity' => $purchaseQuantity,
                ], $userId);
            }

            $this->pdo->commit();
            $this->notificationService->checkAndNotifyLowStock();
            $this->notificationService->checkAndNotifyExpiringStock();
            return $productId;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function adjustStock(array $data, int $userId): void
    {
        if (function_exists('require_capability')) {
            require_capability(App\Authorization\RoleCapabilityPolicy::MUTATE_INVENTORY);
        }
        $submission = new InventorySubmission($this->pdo, $userId, 'adjustStock', $data);
        if (($completed = $submission->completed()) !== null) return;
        $qtyChange = (int)($data['qty_change'] ?? 0);
        $productId = (int)($data['product_id'] ?? 0);
        $adjustmentReason = trim((string)($data['adjustment_reason'] ?? 'adjustment'));

        if ($productId <= 0) {
            throw new RuntimeException('Invalid product selected.');
        }
        if ($qtyChange === 0) {
            throw new RuntimeException('Quantity change cannot be zero.');
        }
        $roleStmt = $this->pdo->prepare(
            "SELECT 1
             FROM users u
             JOIN roles primary_role ON primary_role.role_id = u.role_id
             LEFT JOIN user_roles ur ON ur.user_id = u.user_id
             LEFT JOIN roles assigned_role ON assigned_role.role_id = ur.role_id
             WHERE u.user_id = ?
               AND (primary_role.role_name = 'inventory_manager' OR assigned_role.role_name = 'inventory_manager')
             LIMIT 1"
        );
        $roleStmt->execute([$userId]);
        if ($roleStmt->fetchColumn() === false) {
            throw new RuntimeException('Direct stock adjustments require Inventory Manager access.');
        }
        if (mb_strlen($adjustmentReason) < 8) {
            throw new RuntimeException('Enter a specific adjustment reason of at least 8 characters.');
        }

        $this->fiscalPeriodGuard->assertOpenNow('inventory_adjustments', 'inventory adjustment');
        $this->fiscalPeriodGuard->assertOpenNow('stock_movements', 'stock movement');

        $started = !$this->pdo->inTransaction();
        if ($started) StoreWriteGate::begin($this->pdo);
        try {
            [$scopeSql, $scopeParams] = $this->storeProductScope();
            $beforeStmt = $this->pdo->prepare(
                "SELECT p.product_id, p.sku, p.product_name, i.quantity_on_hand
                 FROM products p
                 JOIN inventory i ON i.product_id = p.product_id
                  WHERE p.product_id = ?{$scopeSql}" . $this->rowLock()
            );
              $beforeStmt->execute(array_merge([$productId], $scopeParams));
            $before = $beforeStmt->fetch();
            if (!$before) {
                throw new RuntimeException('Inventory record not found for selected product.');
            }

            $ledger = new \App\Services\BatchInventoryLedger($this->pdo, $this->fiscalPeriodGuard);
            $ledger->recordAdjustment($productId, $qtyChange, $adjustmentReason, $userId);

            $after = $before;
            $after['quantity_on_hand'] = (int)$before['quantity_on_hand'] + $qtyChange;
            $after['adjustment_qty'] = $qtyChange;
            $after['reason'] = $adjustmentReason;
            log_activity(
                $this->pdo,
                $userId,
                'Stock adjustment applied',
                'Inventory',
                $productId,
                $before,
                $after
            );

            $submission->remember(true);
            if ($started) {
                $this->pdo->commit();
                $this->notificationService->checkAndNotifyLowStock();
                $this->notificationService->checkAndNotifyExpiringStock();
            }
        } catch (Throwable $e) {
            if ($started && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function assignGeneratedBarcode(int $productId, int $userId): string
    {
        if (function_exists('require_capability')) {
            require_capability(App\Authorization\RoleCapabilityPolicy::MUTATE_INVENTORY);
        }
        if ($productId <= 0) {
            throw new RuntimeException('Invalid product selected.');
        }

        StoreWriteGate::begin($this->pdo);
        try {
            [$scopeSql, $scopeParams] = $this->storeProductScope();
            $stmt = $this->pdo->prepare(
                "SELECT product_id, sku, barcode, product_name FROM products WHERE product_id = ?{$scopeSql}" . $this->rowLock()
            );
            $stmt->execute(array_merge([$productId], $scopeParams));
            $product = $stmt->fetch();
            if (!$product) {
                throw new RuntimeException('Product not found.');
            }

            $currentBarcode = trim((string)($product['barcode'] ?? ''));
            if ($currentBarcode !== '') {
                $this->pdo->commit();
                return $currentBarcode;
            }

            $barcode = $this->generateUniqueInternalBarcode();
            $sku = trim((string)($product['sku'] ?? ''));
            $automaticSku = $sku === '';
            if ($automaticSku) $sku = $barcode;

            $this->pdo->prepare('UPDATE products SET barcode = ?, sku = ? WHERE product_id = ?')
                ->execute([$barcode, $sku, $productId]);
            if ($automaticSku && isset(\App\Services\BatchAllocationEngine::getTableColumns($this->pdo, 'products')['sku_follows_barcode'])) {
                $this->pdo->prepare('UPDATE products SET sku_follows_barcode = 1 WHERE product_id = ?')->execute([$productId]);
            }

            log_activity(
                $this->pdo,
                $userId,
                'Generated internal barcode',
                'Products',
                $productId,
                ['barcode' => $product['barcode'] ?? null, 'sku' => $product['sku'] ?? null],
                ['barcode' => $barcode, 'sku' => $sku]
            );

            $this->pdo->commit();
            return $barcode;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function getProductForBarcodePrinting(int $productId): ?array
    {
        if ($productId <= 0) {
            return null;
        }

        [$scopeSql, $scopeParams] = $this->storeProductScope();
        $stmt = $this->pdo->prepare(
            "SELECT p.product_id, p.sku, p.barcode, p.product_name, p.brand, p.unit_price,
                    p.status, c.category_name
             FROM products p
             LEFT JOIN categories c ON c.category_id = p.category_id
               WHERE p.product_id = ?{$scopeSql}
             LIMIT 1"
        );
           $stmt->execute(array_merge([$productId], $scopeParams));
        return $stmt->fetch() ?: null;
    }

    public function assertBarcodeAvailable(string $barcode, ?int $productId = null, array $replacingFields = []): void
    {
        $owner = $this->identifierOwner($barcode, $productId, $replacingFields, Gtin::upcAlternate($barcode));
        if ($owner !== false) {
            throw new RuntimeException($productId === $owner
                ? 'That barcode matches another barcode or the SKU on this product.'
                : 'That barcode is already assigned to another product.');
        }
    }

    private function identifierOwner(string $code, ?int $productId = null, array $replacingFields = [], ?string $alternate = null): int|false
    {
        $params = [];
        $match = static function (array $fields) use ($code, $alternate, &$params): string {
            $clauses = [];
            foreach ($fields as $field) {
                $params[] = $code;
                if ($field !== 'sku' && $alternate !== null && $alternate !== $code) {
                    $clauses[] = "$field IN (?, ?)";
                    $params[] = $alternate;
                } else {
                    $clauses[] = "$field = ?";
                }
            }
            return implode(' OR ', $clauses);
        };
        $fields = self::IDENTIFIER_FIELDS;
        $where = '(' . $match($fields) . ')';
        if ($productId !== null) {
            $otherFields = array_values(array_diff($fields, $replacingFields));
            array_push($params, $productId, $productId);
            $where = "($where AND product_id <> ?) OR (product_id = ? AND (" . $match($otherFields) . '))';
        }
        $stmt = $this->pdo->prepare("SELECT product_id FROM products WHERE $where LIMIT 1" . $this->rowLock());
        $stmt->execute($params);
        $owner = $stmt->fetchColumn();
        return $owner === false ? false : (int)$owner;
    }

    public function correctProductBarcode(int $productId, array $data, int $userId): array
    {
        if (function_exists('require_capability')) {
            require_capability(App\Authorization\RoleCapabilityPolicy::MUTATE_INVENTORY);
        }
        $role = function_exists('current_role') ? current_role() : ($_SESSION['role'] ?? null);
        if ($role !== 'inventory_manager') {
            throw new RuntimeException('Only the active Inventory Manager workspace can correct product barcodes.');
        }

        $field = $data['barcode_field'] ?? '';
        $code = $data['replacement_barcode'] ?? '';
        $previous = $data['previous_barcode'] ?? null;
        if (!in_array($field, ['barcode', 'pack_barcode', 'case_barcode'], true) || !is_string($code) || !is_string($previous)) {
            throw new RuntimeException('Select a barcode type and enter the replacement barcode.');
        }
        $code = trim($code);
        $limit = $field === 'barcode' ? 50 : 80;
        if ($code === '' || strlen($code) > $limit || preg_match('/[\x00-\x1F\x7F]/', $code)) {
            throw new RuntimeException("Enter a valid replacement barcode of up to $limit characters.");
        }

        return StoreWriteGate::run($this->pdo, function () use ($productId, $field, $code, $previous, $data, $userId): array {
            [$scopeSql, $scopeParams] = $this->storeProductScope();
            $stmt = $this->pdo->prepare("SELECT p.* FROM products p WHERE p.product_id = ?{$scopeSql}" . $this->rowLock());
            $stmt->execute(array_merge([$productId], $scopeParams));
            $product = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$product) {
                throw new RuntimeException('Product not found.');
            }
            if (!array_key_exists('sku_follows_barcode', $product)) {
                throw new RuntimeException('Ask your Administrator to apply Database Updates before correcting barcodes.');
            }
            if ((string)$product[$field] !== $previous) {
                throw new RuntimeException('This barcode changed after you opened the product. Reload and review the current barcode.');
            }
            $sameCode = $this->pdo->prepare("SELECT 1 FROM products WHERE product_id = ? AND $field = ?");
            $sameCode->execute([$productId, $code]);
            if ($sameCode->fetchColumn()) {
                throw new RuntimeException('Enter a different replacement barcode.');
            }
            if ($field === 'pack_barcode' && ((int)$product['pack_size'] < 2 || $product['pack_price'] === null)) {
                throw new RuntimeException('Set up the Sales Pack in Edit product before correcting its barcode.');
            }

            $before = array_intersect_key($product, array_flip([...self::IDENTIFIER_FIELDS, 'sku_follows_barcode']));
            $after = $before;
            $after[$field] = $code;
            $replacing = [$field];
            if ($field === 'barcode') {
                $origin = $product['sku_follows_barcode'];
                if ($origin === null) {
                    $decision = $data['sku_decision'] ?? '';
                    if (!in_array($decision, ['keep', 'replace'], true)) {
                        throw new RuntimeException('The SKU origin is unknown. Choose whether to keep the current SKU or use the replacement barcode as the SKU.');
                    }
                    $origin = (int)($decision === 'replace');
                    $after['sku_follows_barcode'] = $origin;
                }
                if ((int)$origin === 1) {
                    $after['sku'] = $code;
                    $replacing[] = 'sku';
                }
            }
            $this->assertBarcodeAvailable($code, $productId, $replacing);
            $this->pdo->prepare("UPDATE products SET $field = ?, sku = ?, sku_follows_barcode = ? WHERE product_id = ?")
                ->execute([$code, $after['sku'], $after['sku_follows_barcode'], $productId]);

            log_activity($this->pdo, $userId, 'Product barcode corrected', 'Products', $productId, $before, $after);
            $notice = 'Barcode corrected. Reprint affected labels.';
            if ($before['sku'] !== $after['sku']) {
                $notice .= ' Update CSV files that use the old SKU before importing them.';
            } elseif ($field === 'barcode' && $previous !== '') {
                $skuMatch = $this->pdo->prepare('SELECT 1 FROM products WHERE product_id = ? AND sku = ?');
                $skuMatch->execute([$productId, $previous]);
                if ($skuMatch->fetchColumn()) $notice .= ' The previous barcode still identifies this product as its SKU.';
            }
            return ['product' => ['product_id' => $productId] + $after, 'notice' => $notice];
        });
    }

    private function generateProductSku(string $name, ?string $declaredSize, array $barcodes): string
    {
        $barcodes = array_map('mb_strtoupper', $barcodes);
        $name = trim(preg_replace('/[^\pL\pN]+/u', '-', mb_strtoupper($name)), '-');
        $size = trim(preg_replace('/[^\pL\pN.]+/u', '', mb_strtoupper($declaredSize ?? '')), '.');
        if ($size !== '') {
            $sizeInName = implode('-?', array_map(static fn(string $char): string => $char === '.' ? '-' : preg_quote($char, '/'), mb_str_split($size)));
            $name = preg_replace('/(?:^|-)' . $sizeInName . '$/u', '', $name);
        }

        $words = explode('-', $name);
        if (count($words) >= 3 && preg_match('/^\pL+$/u', $words[0]) && preg_match('/^\pL{1,2}$/u', $words[1])) {
            $words[0] = mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1);
            array_splice($words, 1, 1);
        }
        $name = rtrim(mb_substr(implode('-', $words), 0, 32), '-');
        if ($name === '') $name = 'PRODUCT';
        $base = $size === '' ? $name : $name . '-' . mb_substr($size, 0, 12);

        for ($number = 1; ; $number++) {
            $suffix = $number === 1 ? '' : '-' . str_pad((string)$number, 2, '0', STR_PAD_LEFT);
            $sku = mb_substr($base, 0, 50 - strlen($suffix)) . $suffix;
            if (!in_array($sku, $barcodes, true) && $this->identifierOwner($sku) === false) {
                return $sku;
            }
        }
    }

    public function generateUniqueInternalBarcode(): string
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $barcode = 'RM' . date('ymd') . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
            $stmt = $this->pdo->prepare(
                'SELECT product_id FROM products WHERE barcode = ? OR sku = ? OR case_barcode = ? OR pack_barcode = ? LIMIT 1'
            );
            $stmt->execute([$barcode, $barcode, $barcode, $barcode]);
            if (!$stmt->fetch()) {
                return $barcode;
            }
        }

        throw new RuntimeException('Unable to generate a unique barcode. Please try again.');
    }

    private function validatePackConfiguration(
        array $data,
        float $sellingPrice,
        ?string $pieceBarcode = null,
        ?string $sku = null,
        ?string $caseBarcode = null
    ): ?array {
        $hasPackSize = array_key_exists('pack_size', $data) && $data['pack_size'] !== null && $data['pack_size'] !== '';
        $hasPackBarcode = array_key_exists('pack_barcode', $data) && $data['pack_barcode'] !== null && trim((string)$data['pack_barcode']) !== '';
        $hasPackPrice = array_key_exists('pack_price', $data) && $data['pack_price'] !== null && $data['pack_price'] !== '';

        if (!$hasPackSize && !$hasPackBarcode && !$hasPackPrice) {
            return null;
        }

        if (!$hasPackSize || !$hasPackBarcode || !$hasPackPrice) {
            throw new RuntimeException('Complete Sales Pack configuration requires pack contents count, pack barcode, and pack price.');
        }

        $rawSize = $data['pack_size'];
        if ((!is_int($rawSize) && (!is_string($rawSize) || !ctype_digit(trim($rawSize)))) || (int)$rawSize <= 1) {
            throw new RuntimeException('Pack contents count must be a whole number greater than 1.');
        }
        $packSize = (int)$rawSize;
        if ($packSize > 2147483647) {
            throw new RuntimeException('Pack contents count is out of range.');
        }

        $packBarcode = trim((string)$data['pack_barcode']);
        if (strlen($packBarcode) > 80) {
            throw new RuntimeException('Pack barcode must not exceed 80 characters.');
        }
        if ($pieceBarcode !== null && $pieceBarcode !== '' && $packBarcode === $pieceBarcode) {
            throw new RuntimeException('Pack barcode must be distinct from piece barcode.');
        }
        if ($sku !== null && $sku !== '' && $packBarcode === $sku) {
            throw new RuntimeException('Pack barcode must be distinct from SKU.');
        }
        if ($caseBarcode !== null && $caseBarcode !== '' && $packBarcode === $caseBarcode) {
            throw new RuntimeException('Pack barcode must be distinct from case barcode.');
        }
        $rawPrice = $data['pack_price'];
        if ((!is_string($rawPrice) && !is_int($rawPrice) && !is_float($rawPrice)) || !is_numeric($rawPrice)) {
            throw new RuntimeException('Pack price must be a valid positive amount.');
        }
        $packPrice = round((float)$rawPrice, 2);
        if (!is_finite($packPrice) || $packPrice <= 0) {
            throw new RuntimeException('Pack price must be greater than PHP 0.');
        }
        $maxAllowed = round($packSize * $sellingPrice, 2);
        if ($packPrice >= $maxAllowed) {
            throw new RuntimeException(sprintf(
                'Pack price (₱%s) must be lower than contents count times piece price (%d × ₱%s = ₱%s).',
                number_format($packPrice, 2),
                $packSize,
                number_format($sellingPrice, 2),
                number_format($maxAllowed, 2)
            ));
        }

        return [
            'pack_size' => $packSize,
            'pack_barcode' => $packBarcode,
            'pack_price' => $packPrice,
        ];
    }

    public function getProductsForManagement(?int $productId = null): array
    {
        $todayManila = \App\Services\PhilippineTime::today();
        [$scopeSql, $scopeParams] = $this->storeProductScope();
        $batchFilter = $productId === null ? '' : ' AND product_id = ?';
        $productFilter = $productId === null ? '' : ' AND p.product_id = ?';
        $stmt = $this->pdo->prepare(
            "SELECT p.*, i.quantity_on_hand, c.category_name,
                    CASE WHEN i.quantity_on_hand > 0 THEN b.next_expiration_date ELSE NULL END AS next_expiration_date,
                    CASE WHEN i.quantity_on_hand > 0 THEN COALESCE(b.expired_quantity, 0) ELSE 0 END AS expired_quantity,
                    CASE WHEN i.quantity_on_hand > 0 THEN COALESCE(b.physical_sealed_packs, 0) ELSE 0 END AS physical_sealed_packs,
                    CASE WHEN i.quantity_on_hand > 0 THEN COALESCE(b.physical_loose_pieces, i.quantity_on_hand) ELSE 0 END AS physical_loose_pieces,
                    CASE WHEN i.quantity_on_hand > 0 THEN COALESCE(b.saleable_sealed_packs, 0) ELSE 0 END AS saleable_sealed_packs,
                    CASE WHEN i.quantity_on_hand > 0 THEN COALESCE(b.saleable_loose_pieces, i.quantity_on_hand) ELSE 0 END AS saleable_loose_pieces,
                    CASE WHEN i.quantity_on_hand > 0 THEN COALESCE(b.expired_sealed_packs, 0) ELSE 0 END AS expired_sealed_packs,
                    CASE WHEN i.quantity_on_hand > 0 THEN COALESCE(b.expired_loose_pieces, 0) ELSE 0 END AS expired_loose_pieces
             FROM products p
             JOIN inventory i ON p.product_id = i.product_id
             LEFT JOIN categories c ON p.category_id = c.category_id
             LEFT JOIN (
                 SELECT product_id,
                        MIN(CASE WHEN expiration_date >= ? THEN expiration_date END) AS next_expiration_date,
                        SUM(CASE WHEN expiration_date < ? THEN remaining_quantity ELSE 0 END) AS expired_quantity,
                        SUM(sealed_quantity) AS physical_sealed_packs,
                        SUM(loose_quantity) AS physical_loose_pieces,
                        SUM(CASE WHEN expiration_date IS NULL OR expiration_date >= ? THEN sealed_quantity ELSE 0 END) AS saleable_sealed_packs,
                        SUM(CASE WHEN expiration_date IS NULL OR expiration_date >= ? THEN loose_quantity ELSE 0 END) AS saleable_loose_pieces,
                        SUM(CASE WHEN expiration_date < ? THEN sealed_quantity ELSE 0 END) AS expired_sealed_packs,
                        SUM(CASE WHEN expiration_date < ? THEN loose_quantity ELSE 0 END) AS expired_loose_pieces
                 FROM product_batches
                 WHERE remaining_quantity > 0{$batchFilter}
                 GROUP BY product_id
             ) b ON b.product_id = p.product_id
             WHERE 1 = 1{$scopeSql}{$productFilter}
             ORDER BY p.product_name"
        );
        $params = array_fill(0, 6, $todayManila);
        if ($productId !== null) {
            $params[] = $productId;
        }
        $params = array_merge($params, $scopeParams);
        if ($productId !== null) {
            $params[] = $productId;
        }
        $stmt->execute($params);
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $today = new \DateTimeImmutable($todayManila);
        foreach ($products as &$product) {
            $quantity = (int)$product['quantity_on_hand'];
            $threshold = max((int)($product['reorder_level'] ?? 0), (int)($product['safety_stock'] ?? 0));
            $state = $quantity <= 0 ? 'out' : ($quantity <= $threshold ? 'low' : 'available');
            $leadTime = $product['warning_lead_time_days'] ?? '';
            $leadDays = $leadTime === '' ? 30 : (int)$leadTime;
            $next = $product['next_expiration_date'];
            $expiring = $next !== null && $next >= $todayManila
                && new \DateTimeImmutable($next) <= $today->modify(sprintf('%+d days', $leadDays));
            $badge = match (true) {
                ($product['status'] ?? 'active') !== 'active' => 'inactive',
                $state === 'out' => 'out',
                (int)$product['expired_quantity'] > 0 => 'expired',
                $state === 'low' => 'low',
                $expiring => 'expiring',
                default => 'good',
            };
            $product['catalog_stock_state'] = $state;
            $product['catalog_expiring'] = $expiring;
            $product['catalog_badge'] = $badge;
            $product['catalog_badge_text'] = match ($badge) {
                'inactive' => 'Inactive',
                'out' => 'Out of stock',
                'expired' => 'Expired',
                'low' => 'Low stock',
                'expiring' => 'Expiring soon',
                default => 'Available',
            };
        }
        unset($product);
        return $products;
    }

    public function createCategory(array $data, int $userId): int
    {
        $categoryName = trim((string)($data['category_name'] ?? ''));

        if ($categoryName === '') {
            throw new RuntimeException('Category name is required.');
        }

        $existing = $this->pdo->prepare('SELECT category_id FROM categories WHERE category_name = ?');
        $existing->execute([$categoryName]);

        if ($existing->fetch()) {
            throw new RuntimeException('Category already exists.');
        }

        $stmt = $this->pdo->prepare('INSERT INTO categories (category_name) VALUES (?)');
        $stmt->execute([$categoryName]);

        return (int)$this->pdo->lastInsertId();
    }

    public function getCategories(): array
    {
        return $this->pdo->query("SELECT * FROM categories")->fetchAll();
    }

    public function getActiveProducts(): array
    {
        [$scopeSql, $scopeParams] = $this->storeProductScope();
        $stmt = $this->pdo->prepare(
            "SELECT p.product_id, p.sku, p.barcode, p.product_name, i.quantity_on_hand
             FROM products p
             JOIN inventory i ON p.product_id = i.product_id
             WHERE p.status = 'active'{$scopeSql}
             ORDER BY p.product_name"
        );
        $stmt->execute($scopeParams);
        return $stmt->fetchAll();
    }

    public function updateProductCatalogDetails(int $productId, array $data, int $userId, bool $includeCatalogStock = false): array
    {
        if (function_exists('require_capability')) {
            require_capability(App\Authorization\RoleCapabilityPolicy::MUTATE_INVENTORY);
        }

        $role = function_exists('current_role') ? current_role() : ($_SESSION['role'] ?? null);
        if ($role !== 'inventory_manager') {
            throw new RuntimeException('Only the active Inventory Manager workspace can edit product catalog details.');
        }

        if ($productId <= 0) {
            throw new RuntimeException('Invalid product selected.');
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            StoreWriteGate::begin($this->pdo);
        }
        try {
            [$scopeSql, $scopeParams] = $this->storeProductScope();
            $stmt = $this->pdo->prepare("SELECT p.* FROM products p WHERE p.product_id = ?{$scopeSql}" . $this->rowLock());
            $stmt->execute(array_merge([$productId], $scopeParams));
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                throw new RuntimeException('Product not found.');
            }

            $productName = trim((string)($data['product_name'] ?? ''));
            if ($productName === '') {
                throw new RuntimeException('Product name is required.');
            }

            $hasParent = !empty($existing['parent_product_id']) && (int)$existing['parent_product_id'] > 0;
            if ($hasParent) {
                $variantLabel = trim((string)($data['variant_label'] ?? ''));
                if ($variantLabel === '') {
                    throw new RuntimeException('Variant label is required for variant products.');
                }
                if (mb_strlen($variantLabel) > 100) {
                    throw new RuntimeException('Variant label must not exceed 100 characters.');
                }
            } else {
                $variantLabel = $existing['variant_label'];
            }

            $brand = trim((string)($data['brand'] ?? ''));
            $brand = $brand !== '' ? $brand : null;
            $changeSize = array_key_exists('declared_size', $data);
            $declaredSize = self::declaredSize($data['declared_size'] ?? null);

            $categoryId = (($data['category_id'] ?? '') !== '') ? (int)$data['category_id'] : null;
            if ($categoryId !== null && $categoryId > 0) {
                $catStmt = $this->pdo->prepare("SELECT category_id FROM categories WHERE category_id = ?");
                $catStmt->execute([$categoryId]);
                if (!$catStmt->fetch()) {
                    throw new RuntimeException('Selected category was not found.');
                }
            } else {
                $categoryId = null;
            }

            $productImage = array_key_exists('product_image', $data) && $data['product_image'] !== null && $data['product_image'] !== ''
                ? trim((string)$data['product_image'])
                : $existing['product_image'];

            $hasSellingPrice = array_key_exists('selling_price', $data) || array_key_exists('unit_price', $data);
            $enteredCost = \App\Inventory\ProductCost::input($data['cost_price'] ?? null);
            $costPrice = $enteredCost ?? (float)($existing['cost_price'] ?? 0);
            $warning = null;

            if ($hasSellingPrice) {
                $rawPrice = $data['selling_price'] ?? $data['unit_price'];
                $trimmedPrice = is_string($rawPrice) ? trim($rawPrice) : $rawPrice;
                if ($trimmedPrice === null || $trimmedPrice === '' || !is_numeric($trimmedPrice)) {
                    throw new RuntimeException('Selling price must be a valid number greater than 0.');
                }
                $sellingPrice = round((float)$trimmedPrice, 2);
                if (!is_finite($sellingPrice) || $sellingPrice <= 0) {
                    throw new RuntimeException('Selling price must be greater than PHP 0.');
                }
                if ($sellingPrice > 999999999.99) {
                    throw new RuntimeException('Selling price is out of range.');
                }
            } else {
                $sellingPrice = (float)$existing['unit_price'];
            }
            if ($costPrice > 0 && $sellingPrice < $costPrice) {
                $warning = sprintf('Warning: Selling price (₱%s) is below cost price (₱%s).', number_format($sellingPrice, 2), number_format($costPrice, 2));
            }

            $hasStatus = array_key_exists('status', $data);
            if ($hasStatus) {
                $rawStatus = is_string($data['status']) ? trim($data['status']) : $data['status'];
                if ($rawStatus !== 'active' && $rawStatus !== 'inactive') {
                    throw new RuntimeException("Status must be strictly 'active' or 'inactive'.");
                }
                $status = $rawStatus;
            } else {
                $status = $existing['status'] ?? 'active';
            }

            $hasUnitsPerPackage = array_key_exists('units_per_package', $data);
            $unitsPerPackage = $hasUnitsPerPackage
                ? $this->validateStockSetting($data['units_per_package'], 'Units per package', 1)
                : (int)$existing['units_per_package'];

            $hasMinOrderQty = array_key_exists('minimum_order_quantity', $data);
            $minimumOrderQuantity = $hasMinOrderQty
                ? $this->validateStockSetting($data['minimum_order_quantity'], 'Minimum order quantity', 1)
                : (int)$existing['minimum_order_quantity'];

            $hasReorderLevel = array_key_exists('reorder_level', $data);
            $reorderLevel = $hasReorderLevel
                ? $this->validateStockSetting($data['reorder_level'], 'Reorder level', 0)
                : (int)$existing['reorder_level'];

            $hasSafetyStock = array_key_exists('safety_stock', $data);
            $safetyStock = $hasSafetyStock
                ? $this->validateStockSetting($data['safety_stock'], 'Safety stock', 0)
                : (int)$existing['safety_stock'];

            $hasWarningLeadTime = array_key_exists('warning_lead_time_days', $data);
            $warningLeadTimeDays = $hasWarningLeadTime
                ? $this->validateWarningLeadTime($data['warning_lead_time_days'])
                : (isset($existing['warning_lead_time_days']) && $existing['warning_lead_time_days'] !== null && $existing['warning_lead_time_days'] !== '' ? (int)$existing['warning_lead_time_days'] : null);

            $existingPackSize = isset($existing['pack_size']) && $existing['pack_size'] !== null ? (int)$existing['pack_size'] : null;
            $existingPackBarcode = $existing['pack_barcode'] !== null && $existing['pack_barcode'] !== '' ? (string)$existing['pack_barcode'] : null;
            $existingPackPrice = isset($existing['pack_price']) && $existing['pack_price'] !== null ? (float)$existing['pack_price'] : null;

            $hasPackInput = array_key_exists('pack_size', $data) || array_key_exists('pack_barcode', $data) || array_key_exists('pack_price', $data);
            if ($hasPackInput) {
                if (array_key_exists('previous_pack_barcode', $data) && (string)$existingPackBarcode !== $data['previous_pack_barcode']) {
                    throw new RuntimeException('The Sales Pack barcode changed after you opened the product. Reload and review the current barcode.');
                }
                $packConfig = $this->validatePackConfiguration(
                    $data,
                    $sellingPrice,
                    $existing['barcode'],
                    $existing['sku'],
                    $existing['case_barcode']
                );

                // Check if product currently has sealed packs
                $sealedStmt = $this->pdo->prepare(
                    "SELECT COALESCE(SUM(sealed_quantity), 0) FROM product_batches WHERE product_id = ? AND remaining_quantity > 0"
                );
                $sealedStmt->execute([$productId]);
                $sealedPacks = (int)$sealedStmt->fetchColumn();

                if ($sealedPacks > 0) {
                    if ($packConfig === null) {
                        throw new RuntimeException("Cannot remove Sales Pack configuration while {$sealedPacks} sealed pack(s) exist in stock. Reconcile sealed stock to zero first.");
                    }
                    if ($packConfig['pack_size'] !== $existingPackSize) {
                        throw new RuntimeException("Cannot modify pack contents count while {$sealedPacks} sealed pack(s) exist in stock. Reconcile sealed stock to zero first.");
                    }
                }

                $newPackSize = $packConfig !== null ? $packConfig['pack_size'] : null;
                $newPackBarcode = $packConfig !== null ? $packConfig['pack_barcode'] : null;
                $newPackPrice = $packConfig !== null ? $packConfig['pack_price'] : null;
            } else {
                $newPackSize = $existingPackSize;
                $newPackBarcode = $existingPackBarcode;
                $newPackPrice = $existingPackPrice;

                if ($hasSellingPrice && $newPackSize !== null && $newPackPrice !== null && $newPackPrice >= round($newPackSize * $sellingPrice, 2)) {
                    throw new RuntimeException(sprintf(
                        'Pack price (₱%s) must be lower than contents count times piece price (%d × ₱%s = ₱%s).',
                        number_format($newPackPrice, 2),
                        $newPackSize,
                        number_format($sellingPrice, 2),
                        number_format($newPackSize * $sellingPrice, 2)
                    ));
                }
            }

            if ($hasPackInput && $newPackBarcode !== null && $newPackBarcode !== $existingPackBarcode) {
                $this->assertBarcodeAvailable($newPackBarcode, $productId, ['pack_barcode']);
                if ($existingPackBarcode !== null) {
                    $warning = trim(($warning ?? '') . ' Sales Pack barcode changed. Reprint affected labels.');
                }
            }
            if ($newPackSize !== null) {
                // Existing batches without explicit forms preserve loose stock evidence (never infer packs)
                $this->pdo->prepare(
                    "UPDATE product_batches
                     SET loose_quantity = remaining_quantity, sealed_quantity = 0
                     WHERE product_id = ? AND loose_quantity = 0 AND sealed_quantity = 0 AND remaining_quantity > 0"
                )->execute([$productId]);
            }

            $updateStmt = $this->pdo->prepare(
                "UPDATE products
                 SET product_name = ?,
                     variant_label = ?,
                     brand = ?,
                     category_id = ?,
                     product_image = ?,
                     unit_price = ?,
                     cost_price = ?,
                     status = ?,
                     units_per_package = ?,
                     minimum_order_quantity = ?,
                     reorder_level = ?,
                     safety_stock = ?,
                     warning_lead_time_days = ?,
                     pack_size = ?,
                     pack_barcode = ?,
                     pack_price = ?" . ($changeSize ? ",
                     declared_size = ?" : "") . "
                 WHERE product_id = ?"
            );
            if ($productImage !== $existing['product_image'] && isset($existing['product_image_source'])) {
                $this->pdo->prepare('UPDATE products SET product_image_source = NULL WHERE product_id = ?')->execute([$productId]);
            }
            $updateStmt->execute([
                $productName,
                $variantLabel,
                $brand,
                $categoryId,
                $productImage,
                $sellingPrice,
                $costPrice,
                $status,
                $unitsPerPackage,
                $minimumOrderQuantity,
                $reorderLevel,
                $safetyStock,
                $warningLeadTimeDays,
                $newPackSize,
                $newPackBarcode,
                $newPackPrice,
                ...($changeSize ? [$declaredSize] : []),
                $productId,
            ]);

            if ($enteredCost !== null
                && isset(\App\Services\BatchAllocationEngine::getTableColumns($this->pdo, 'products')['cost_known'])) {
                $this->pdo->prepare('UPDATE products SET cost_known = 1 WHERE product_id = ?')->execute([$productId]);
            }

            if ($hasSellingPrice) {
                $driverService = new \App\Store\ScheduledDemandDriverService();
                $driverService->recordDriver(
                    $this->pdo,
                    $productId,
                    'price',
                    date('Y-m-d'),
                    date('Y-m-d H:i:s'),
                    json_encode([
                        'unit_price' => $sellingPrice,
                        'price' => $sellingPrice,
                        'base_unit' => $existing['base_unit'] ?? 'piece',
                    ], JSON_THROW_ON_ERROR)
                );
            }

            $fetchStmt = $this->pdo->prepare(
                "SELECT p.*, c.category_name, i.quantity_on_hand
                 FROM products p
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 LEFT JOIN inventory i ON i.product_id = p.product_id
                 WHERE p.product_id = ?"
            );
            $fetchStmt->execute([$productId]);
            $updated = $fetchStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            if ($updated) {
                $updated['unit_price'] = (float)$updated['unit_price'];
                $updated['cost_price'] = (float)$updated['cost_price'];
                $updated['selling_price'] = (float)$updated['unit_price'];
                $updated['units_per_package'] = (int)$updated['units_per_package'];
                $updated['minimum_order_quantity'] = (int)$updated['minimum_order_quantity'];
                $updated['reorder_level'] = (int)$updated['reorder_level'];
                $updated['safety_stock'] = (int)$updated['safety_stock'];
                $updated['warning_lead_time_days'] = ($updated['warning_lead_time_days'] !== null && $updated['warning_lead_time_days'] !== '')
                    ? (int)$updated['warning_lead_time_days']
                    : null;
                $updated['pack_size'] = isset($updated['pack_size']) && $updated['pack_size'] !== null ? (int)$updated['pack_size'] : null;
                $updated['pack_barcode'] = $updated['pack_barcode'] !== null && $updated['pack_barcode'] !== '' ? (string)$updated['pack_barcode'] : null;
                $updated['pack_price'] = isset($updated['pack_price']) && $updated['pack_price'] !== null ? (float)$updated['pack_price'] : null;
                if ($warning !== null) {
                    $updated['warning'] = $warning;
                }
            }

            if (function_exists('log_activity')) {
                log_activity(
                    $this->pdo,
                    $userId,
                    'Product catalog details updated',
                    'Products',
                    $productId,
                    $existing,
                    $updated
                );
            }

            if ($includeCatalogStock) {
                $updated += $this->getProductsForManagement($productId)[0] ?? [];
            }
            if ($ownsTransaction) {
                $this->pdo->commit();
                App\Dashboard\StoreOperationsDashboardWorkspace::invalidateCache();
                if ($hasReorderLevel && $reorderLevel !== (int)$existing['reorder_level']) {
                    try {
                        $this->notificationService->checkAndNotifyLowStock();
                    } catch (Throwable $e) {
                        error_log('Product reorder-level alert check failed: ' . $e->getMessage());
                    }
                }
            }

            return $updated;
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function validateStockSetting(mixed $value, string $label, int $min): int
    {
        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || !preg_match('/^-?\d+$/D', $trimmed)) {
                throw new RuntimeException("{$label} must be a valid whole number.");
            }
            if (strlen(ltrim($trimmed, '-')) > 10 || (float)$trimmed > 2147483647 || (float)$trimmed < -2147483648) {
                throw new RuntimeException("{$label} is out of range.");
            }
            $int = (int)$trimmed;
        } else {
            throw new RuntimeException("{$label} must be a valid whole number.");
        }

        if ($int > 2147483647 || $int < -2147483648) {
            throw new RuntimeException("{$label} is out of range.");
        }

        if ($int < $min) {
            if ($min === 1) {
                throw new RuntimeException("{$label} must be a whole number of at least 1.");
            }
            throw new RuntimeException("{$label} must be a whole number of 0 or more.");
        }

        return $int;
    }

    private function validateWarningLeadTime(mixed $value): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return $this->validateStockSetting($value, 'Expiry warning lead time', 1);
    }

    private static function declaredSize(mixed $value): ?string
    {
        if ($value === null) return null;
        if (!is_string($value) || mb_strlen(trim($value)) > 100) {
            throw new RuntimeException('Declared Size must be text of up to 100 characters.');
        }
        $value = trim($value);
        return $value !== '' ? $value : null;
    }

    private function storeProductScope(): array
    {
        if (function_exists('store_product_scope')) {
            return store_product_scope('p');
        }

        return ['', []];
    }

    private function createProductBatch(
        int $productId,
        ?string $batchNumber,
        int $quantity,
        ?string $expirationDate,
        string $dateReceived,
        ?string $supplier,
        int $sealedQuantity = 0,
        int $looseQuantity = 0,
        ?float $costPrice = null
    ): void {
        if ($sealedQuantity === 0 && $looseQuantity === 0 && $quantity > 0) {
            $looseQuantity = $quantity;
        }
        $this->pdo->prepare(
            "INSERT INTO product_batches
                (product_id, batch_number, quantity, remaining_quantity, sealed_quantity, loose_quantity, expiration_date, date_received, supplier, cost_price)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $productId,
            $batchNumber,
            $quantity,
            $quantity,
            $sealedQuantity,
            $looseQuantity,
            $expirationDate,
            $dateReceived,
            $supplier,
            $costPrice,
        ]);
        $batchId = (int)$this->pdo->lastInsertId();
        if (isset(\App\Services\BatchAllocationEngine::getTableColumns($this->pdo, 'product_batches')['cost_known'])) {
            $this->pdo->prepare('UPDATE product_batches SET cost_known = ? WHERE batch_id = ?')->execute([(int)($costPrice !== null), $batchId]);
        }
    }

    public function reconcilePhysicalStock(int $productId, int $sealedPacks, int $loosePieces, string $reason, int $userId, string $operationToken = ''): array
    {
        if (function_exists('require_capability')) {
            require_capability(App\Authorization\RoleCapabilityPolicy::MUTATE_INVENTORY);
        }
        $role = function_exists('current_role') ? current_role() : ($_SESSION['role'] ?? null);
        if ($role !== 'inventory_manager') {
            throw new RuntimeException('Only the active Inventory Manager workspace can reconcile stock.');
        }
        $submission = new InventorySubmission($this->pdo, $userId, 'reconcileStock', ['operation_token' => $operationToken, 'product_id' => $productId, 'sealed' => $sealedPacks, 'loose' => $loosePieces, 'reason' => $reason]);
        if (($completed = $submission->completed()) !== null) {
            return array_replace($completed, $this->getProductsForManagement($productId)[0] ?? []);
        }
        if ($productId <= 0) {
            throw new RuntimeException('Invalid product selected.');
        }
        $trimmedReason = trim($reason);
        if (strlen($trimmedReason) < 8) {
            throw new RuntimeException('Specific reconciliation reason of at least 8 characters is required.');
        }
        if ($sealedPacks < 0 || $loosePieces < 0) {
            throw new RuntimeException('Physical counts must be whole non-negative numbers.');
        }

        StoreWriteGate::begin($this->pdo);
        try {
            [$scopeSql, $scopeParams] = $this->storeProductScope();
            $stmt = $this->pdo->prepare(
                "SELECT p.product_id, p.product_name, p.pack_size, p.pack_barcode, p.pack_price, i.quantity_on_hand
                 FROM products p
                 JOIN inventory i ON i.product_id = p.product_id
                 WHERE p.product_id = ?{$scopeSql}" . $this->rowLock()
            );
            $stmt->execute(array_merge([$productId], $scopeParams));
            $product = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$product) {
                throw new RuntimeException('Product or inventory record not found.');
            }

            $packSize = isset($product['pack_size']) && (int)$product['pack_size'] > 1 ? (int)$product['pack_size'] : null;
            if ($sealedPacks > 0 && $packSize === null) {
                throw new RuntimeException('Cannot reconcile sealed packs for a product without a Sales Pack configuration.');
            }

            $multiplier = $packSize ?? 1;
            if ($sealedPacks > 0 && ($sealedPacks > 2147483647 / $multiplier)) {
                throw new RuntimeException('Reconciled physical stock exceeds the supported stock total.');
            }
            $newTotal = ($sealedPacks * $multiplier) + $loosePieces;
            if ($newTotal < 0 || $newTotal > 2147483647) {
                throw new RuntimeException('Reconciled physical stock exceeds the supported stock total.');
            }

            $currentTotal = (int)$product['quantity_on_hand'];
            $delta = $newTotal - $currentTotal;

            $this->pdo->prepare("UPDATE inventory SET quantity_on_hand = ? WHERE product_id = ?")
                ->execute([$newTotal, $productId]);

            if ($delta > 0) {
                $latestBatchStmt = $this->pdo->prepare(
                    "SELECT batch_id FROM product_batches WHERE product_id = ? AND remaining_quantity > 0 ORDER BY batch_id DESC LIMIT 1" . $this->rowLock()
                );
                $latestBatchStmt->execute([$productId]);
                $latestBatchId = $latestBatchStmt->fetchColumn();
                if ($latestBatchId) {
                    $this->pdo->prepare("UPDATE product_batches SET remaining_quantity = remaining_quantity + ?, quantity = quantity + ? WHERE batch_id = ?")
                        ->execute([$delta, $delta, (int)$latestBatchId]);
                } else {
                    $nowManila = (new DateTimeImmutable('now', new DateTimeZone(\App\Services\PhilippineTime::ZONE)))->format('Y-m-d H:i:s');
                    $this->pdo->prepare(
                        "INSERT INTO product_batches (product_id, quantity, remaining_quantity, expiration_date, date_received)
                         VALUES (?, ?, ?, NULL, ?)"
                    )->execute([$productId, $delta, $delta, $nowManila]);
                }
            } elseif ($delta < 0) {
                $deductRemaining = abs($delta);
                $deductBatchStmt = $this->pdo->prepare(
                    "SELECT batch_id, remaining_quantity
                     FROM product_batches
                     WHERE product_id = ? AND remaining_quantity > 0
                     ORDER BY
                         CASE WHEN expiration_date IS NULL THEN 1 ELSE 0 END,
                         expiration_date ASC,
                         date_received ASC,
                         batch_id ASC" . $this->rowLock()
                );
                $deductBatchStmt->execute([$productId]);
                $deductBatches = $deductBatchStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($deductBatches as $batch) {
                    if ($deductRemaining <= 0) {
                        break;
                    }
                    $take = min($deductRemaining, (int)$batch['remaining_quantity']);
                    if ($take > 0) {
                        $this->pdo->prepare(
                            "UPDATE product_batches SET remaining_quantity = remaining_quantity - ? WHERE batch_id = ?"
                        )->execute([$take, (int)$batch['batch_id']]);
                        $deductRemaining -= $take;
                    }
                }
            }

            $this->pdo->prepare(
                'UPDATE product_batches SET sealed_quantity = 0, loose_quantity = 0 WHERE product_id = ? AND remaining_quantity = 0'
            )->execute([$productId]);

            $batchStmt = $this->pdo->prepare(
                "SELECT batch_id, remaining_quantity, sealed_quantity, loose_quantity
                 FROM product_batches
                 WHERE product_id = ? AND remaining_quantity > 0
                 ORDER BY
                     CASE WHEN expiration_date IS NULL THEN 1 ELSE 0 END,
                     expiration_date ASC,
                     batch_id ASC" . $this->rowLock()
            );
            $batchStmt->execute([$productId]);
            $batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($batches)) {
                // The asserted sealed count has to be fully representable by the
                // batches that hold the stock: a pack may only be recorded where a
                // whole pack's Base Units are present. Fragmenting it across
                // batches would invent stock the shelf does not have, so refuse
                // instead of silently dropping the operator's count.
                if ($multiplier > 1) {
                    $capacity = 0;
                    foreach ($batches as $b) {
                        $capacity += intdiv((int)$b['remaining_quantity'], $multiplier);
                    }
                    if ($sealedPacks > $capacity) {
                        throw new RuntimeException('The physical sealed count cannot be allocated across the existing batches without splitting packed stock. Count each batch separately or adjust loose stock first.');
                    }
                }

                // Keep sealed packs in the batches that already hold them, then
                // add or remove packs earliest-expiry-first so provenance and
                // base-unit totals are preserved.
                $allocatedSealed = [];
                $preservedSealed = 0;
                foreach ($batches as $b) {
                    $batchId = (int)$b['batch_id'];
                    $cap = $multiplier > 1 ? intdiv((int)$b['remaining_quantity'], $multiplier) : 0;
                    $sealed = min(max((int)$b['sealed_quantity'], 0), $cap);
                    $allocatedSealed[$batchId] = $sealed;
                    $preservedSealed += $sealed;
                }

                if ($preservedSealed < $sealedPacks) {
                    $needed = $sealedPacks - $preservedSealed;
                    foreach ($batches as $b) {
                        $batchId = (int)$b['batch_id'];
                        $cap = $multiplier > 1 ? intdiv((int)$b['remaining_quantity'], $multiplier) : 0;
                        $add = min($needed, $cap - $allocatedSealed[$batchId]);
                        $allocatedSealed[$batchId] += $add;
                        $needed -= $add;
                        if ($needed <= 0) {
                            break;
                        }
                    }
                } elseif ($preservedSealed > $sealedPacks) {
                    $excess = $preservedSealed - $sealedPacks;
                    for ($i = count($batches) - 1; $i >= 0 && $excess > 0; $i--) {
                        $batchId = (int)$batches[$i]['batch_id'];
                        $remove = min($excess, $allocatedSealed[$batchId]);
                        $allocatedSealed[$batchId] -= $remove;
                        $excess -= $remove;
                    }
                }

                $updateForms = $this->pdo->prepare(
                    "UPDATE product_batches SET sealed_quantity = ?, loose_quantity = ? WHERE batch_id = ?"
                );
                foreach ($batches as $b) {
                    $batchId = (int)$b['batch_id'];
                    $bRem = (int)$b['remaining_quantity'];
                    $allocSealed = $allocatedSealed[$batchId];
                    $allocLoose = $bRem - ($allocSealed * ($multiplier > 1 ? $multiplier : 1));
                    $updateForms->execute([$allocSealed, $allocLoose, $batchId]);
                }
            } elseif ($newTotal > 0) {
                $nowManila = (new DateTimeImmutable('now', new DateTimeZone(\App\Services\PhilippineTime::ZONE)))->format('Y-m-d H:i:s');
                $this->createBatchRecord($productId, 'RECON-' . date('YmdHis'), $newTotal, null, $nowManila, null, $sealedPacks, $loosePieces);
            }

            if ($delta !== 0) {
                $this->fiscalPeriodGuard->assertOpenNow('stock_movements', 'stock movement');
                $this->pdo->prepare(
                    "INSERT INTO stock_movements (product_id, change_qty, reason, moved_by) VALUES (?, ?, ?, ?)"
                )->execute([$productId, $delta, 'Physical reconciliation: ' . $trimmedReason, $userId]);
            }

            log_activity(
                $this->pdo,
                $userId,
                'Physical stock reconciliation',
                'Inventory',
                $productId,
                ['quantity_on_hand' => $currentTotal],
                [
                    'quantity_on_hand' => $newTotal,
                    'sealed_packs' => $sealedPacks,
                    'loose_pieces' => $loosePieces,
                    'delta' => $delta,
                    'reason' => $trimmedReason,
                ]
            );

            $reconciledProduct = $this->getProductsForManagement($productId)[0] ?? [];
            if ($reconciledProduct) {
                $reconciledProduct['quantity_on_hand'] = (int)$reconciledProduct['quantity_on_hand'];
                $reconciledProduct['unit_price'] = (float)$reconciledProduct['unit_price'];
                $reconciledProduct['cost_price'] = (float)$reconciledProduct['cost_price'];
                $reconciledProduct['selling_price'] = (float)$reconciledProduct['unit_price'];
                $reconciledProduct['pack_size'] = isset($reconciledProduct['pack_size']) && $reconciledProduct['pack_size'] !== null ? (int)$reconciledProduct['pack_size'] : null;
                $reconciledProduct['pack_price'] = isset($reconciledProduct['pack_price']) && $reconciledProduct['pack_price'] !== null ? (float)$reconciledProduct['pack_price'] : null;
                $reconciledProduct['physical_sealed_packs'] = (int)($reconciledProduct['physical_sealed_packs'] ?? $sealedPacks);
                $reconciledProduct['physical_loose_pieces'] = (int)($reconciledProduct['physical_loose_pieces'] ?? $loosePieces);
                $reconciledProduct['saleable_sealed_packs'] = (int)($reconciledProduct['saleable_sealed_packs'] ?? 0);
                $reconciledProduct['saleable_loose_pieces'] = (int)($reconciledProduct['saleable_loose_pieces'] ?? 0);
                $reconciledProduct['expired_sealed_packs'] = (int)($reconciledProduct['expired_sealed_packs'] ?? 0);
                $reconciledProduct['expired_loose_pieces'] = (int)($reconciledProduct['expired_loose_pieces'] ?? 0);
                $reconciledProduct['expired_quantity'] = (int)($reconciledProduct['expired_quantity'] ?? 0);
            }

            $result = $reconciledProduct ?: [
                'product_id' => $productId,
                'quantity_on_hand' => $newTotal,
                'physical_sealed_packs' => $sealedPacks,
                'physical_loose_pieces' => $loosePieces,
            ];
            $submission->remember($result);
            $this->pdo->commit();
            try {
                $this->notificationService->checkAndNotifyLowStock();
                $this->notificationService->checkAndNotifyExpiringStock();
            } catch (Throwable $e) { error_log('Reconciliation alerts failed: ' . $e->getMessage()); }
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function rowLock(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }

    private function batchHasFormColumns(): bool
    {
        return isset(SalesWorkflowService::getTableColumns($this->pdo, 'product_batches')['loose_quantity']);
    }
}
