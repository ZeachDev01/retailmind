<?php

require_once __DIR__ . '/../Support/Gtin.php';

use App\Support\Gtin;
// app/Services/ProductCodeLookupService.php
//
// Shared, authenticated, read-only exact code lookup used by the barcode
// scan fields (ticket #78/#79). It resolves one active product in the single
// Store from an exact SKU, unit barcode, or case barcode, and reports which
// code kind matched so callers can pick the right quantity mode.

class ProductCodeLookupService
{
    public const OUTCOME_MATCH = 'match';
    public const OUTCOME_UNKNOWN = 'unknown';
    public const OUTCOME_AMBIGUOUS = 'ambiguous';

    public const KIND_SKU = 'sku';
    public const KIND_UNIT_BARCODE = 'unit_barcode';
    public const KIND_PACK_BARCODE = 'pack_barcode';
    public const KIND_CASE_BARCODE = 'case_barcode';

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Resolves an exact product code.
     *
     * Never limits the result set, never filters on stock (zero-stock and
     * inventory-less products stay reachable), and never picks one product
     * when the code identifies more than one.
     *
     * @return array{
     *     outcome: string,
     *     code: string,
     *     matched_code_kind: ?string,
     *     product: ?array,
     *     candidates: array<int, array>
     * }
     */
    public function lookup(string $code, bool $receiving = false): array
    {
        return $this->resolve($code, $receiving);
    }

    /** Only an authorized Add Product request can disclose inactive matches. */
    public function lookupForAddProduct(string $code, string $barcodeKind): array
    {
        return $this->resolve($code, false, $barcodeKind);
    }

    private function resolve(string $code, bool $receiving, ?string $barcodeKind = null): array
    {
        $code = trim($code);
        if ($code === '') {
            return $this->result(self::OUTCOME_UNKNOWN, '', null, []);
        }

        [$scopeSql, $scopeParams] = $this->productScope();
        $statusSql = $receiving || $barcodeKind !== null ? '' : "AND p.status = 'active'";
        $alternate = Gtin::upcAlternate($code);
        $params = [$code, $code, $alternate, $code, $alternate, $code, $alternate];
        // The match flags reuse the same comparison as the WHERE clause so the
        // reported kind always agrees with whatever the engine matched on.
        $statement = $this->pdo->prepare(
            "SELECT p.product_id, p.status, p.sku, p.barcode, p.case_barcode, p.pack_barcode, p.pack_size, p.pack_price, p.product_name,
                    COALESCE(i.quantity_on_hand, 0) AS quantity_on_hand,
                    CASE WHEN p.sku = ? THEN 1 ELSE 0 END AS match_sku,
                    CASE WHEN p.barcode IN (?, ?) THEN 1 ELSE 0 END AS match_unit_barcode,
                    CASE WHEN p.case_barcode IN (?, ?) THEN 1 ELSE 0 END AS match_case_barcode,
                    CASE WHEN p.pack_barcode IN (?, ?) THEN 1 ELSE 0 END AS match_pack_barcode
             FROM products p
             LEFT JOIN inventory i ON i.product_id = p.product_id
             WHERE 1=1 {$statusSql}{$scopeSql}
               AND (p.sku = ? OR p.barcode IN (?, ?) OR p.case_barcode IN (?, ?) OR p.pack_barcode IN (?, ?))"
        );
        $statement->execute(array_merge($params, $scopeParams, $params));
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            return $this->result(self::OUTCOME_UNKNOWN, $code, null, []);
        }

        if ($alternate !== $code && ($receiving || $barcodeKind !== null)) {
            $rows = $this->excludeInactiveBarcodeAliases($rows);
        }

        // Inactive identifiers block duplicate creation without disclosing the record.
        if ($receiving && array_filter($rows, static fn(array $row): bool => $row['status'] !== 'active')) {
            return $this->result('inactive', $code, null, []);
        }

        $products = [];
        foreach ($rows as $row) {
            $productId = (int)$row['product_id'];
            $products[$productId] ??= [
                'product_id' => $productId,
                'sku' => (string)$row['sku'],
                'barcode' => (string)$row['barcode'],
                'case_barcode' => $row['case_barcode'] === null ? null : (string)$row['case_barcode'],
                'pack_barcode' => $row['pack_barcode'] === null ? null : (string)$row['pack_barcode'],
                'pack_size' => isset($row['pack_size']) && $row['pack_size'] !== null ? (int)$row['pack_size'] : null,
                'pack_price' => isset($row['pack_price']) && $row['pack_price'] !== null ? (float)$row['pack_price'] : null,
                'product_name' => (string)$row['product_name'],
                'quantity_on_hand' => (int)$row['quantity_on_hand'],
                'kinds' => [],
            ];
            if ($barcodeKind !== null) {
                $products[$productId]['status'] = (string)$row['status'];
            }
            $products[$productId]['kinds'] = array_values(array_unique(array_merge(
                $products[$productId]['kinds'],
                $this->matchedKinds($row)
            )));
        }

        if (count($products) > 1) {
            $candidates = array_map(
                static fn(array $product): array => [
                    'product_id' => $product['product_id'],
                    'sku' => $product['sku'],
                    'product_name' => $product['product_name'],
                ],
                array_values($products)
            );
            usort(
                $candidates,
                static fn(array $left, array $right): int => [$left['product_name'], $left['sku']]
                    <=> [$right['product_name'], $right['sku']]
            );

            return $this->result(self::OUTCOME_AMBIGUOUS, $code, null, $candidates);
        }

        $product = array_shift($products);
        $kinds = $product['kinds'];
        unset($product['kinds']);

        if ($barcodeKind !== null && in_array($barcodeKind, $kinds, true)) {
            $kinds = [$barcodeKind];
        } elseif ($receiving || $barcodeKind !== null) {
            $barcodeKinds = array_values(array_diff($kinds, [self::KIND_SKU]));
            if (count($barcodeKinds) > 1) {
                return $this->result(self::OUTCOME_AMBIGUOUS, $code, null, [[
                    'product_id' => $product['product_id'],
                    'sku' => $product['sku'],
                    'product_name' => $product['product_name'],
                ]]);
            }
            $kinds = $barcodeKinds ?: $kinds;
        }

        return $this->result(
            self::OUTCOME_MATCH,
            $code,
            $this->primaryKind($kinds),
            [],
            $product
        );
    }

    private function excludeInactiveBarcodeAliases(array $rows): array
    {
        $fields = ['barcode' => 'match_unit_barcode', 'case_barcode' => 'match_case_barcode', 'pack_barcode' => 'match_pack_barcode'];
        $active = array_filter($rows, static fn(array $row): bool => $row['status'] === 'active');
        // An inactive duplicate in another UPC format must not hide the active item or change the packaging kind.
        return array_filter($rows, static function (array $row) use ($active, $fields): bool {
            if ($row['status'] === 'active' || $row['match_sku'] || array_sum(array_intersect_key($row, array_flip($fields))) !== 1) return true;

            foreach ($active as $candidate) {
                foreach ($fields as $field => $flag) {
                    if ($row[$flag] && $candidate[$flag] && $row[$field] !== $candidate[$field]) return false;
                }
            }
            return true;
        });
    }

    /** @return array<int, string> */
    private function matchedKinds(array $row): array
    {
        $kinds = [];
        if ((int)($row['match_sku'] ?? 0) === 1) {
            $kinds[] = self::KIND_SKU;
        }
        if ((int)($row['match_unit_barcode'] ?? 0) === 1) {
            $kinds[] = self::KIND_UNIT_BARCODE;
        }
        if ((int)($row['match_pack_barcode'] ?? 0) === 1) {
            $kinds[] = self::KIND_PACK_BARCODE;
        }
        if ((int)($row['match_case_barcode'] ?? 0) === 1) {
            $kinds[] = self::KIND_CASE_BARCODE;
        }
        return $kinds;
    }

    /**
     * One code can legitimately equal more than one identifier on the same
     * product, so the reported kind is chosen deterministically.
     *
     * @param array<int, string> $kinds
     */
    private function primaryKind(array $kinds): ?string
    {
        foreach ([self::KIND_SKU, self::KIND_UNIT_BARCODE, self::KIND_PACK_BARCODE, self::KIND_CASE_BARCODE] as $kind) {
            if (in_array($kind, $kinds, true)) {
                return $kind;
            }
        }
        return null;
    }

    /** @return array<string, mixed> */
    private function result(
        string $outcome,
        string $code,
        ?string $matchedKind,
        array $candidates,
        ?array $product = null
    ): array {
        return [
            'outcome' => $outcome,
            'code' => $code,
            'matched_code_kind' => $matchedKind,
            'product' => $product,
            'candidates' => $candidates,
        ];
    }

    private function productScope(): array
    {
        if (function_exists('store_product_scope')) {
            return store_product_scope('p');
        }

        return ['', []];
    }
}
