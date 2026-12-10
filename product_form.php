<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/alerts.php';

function product_upload_dir(): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'products';
}

function ensure_product_upload_dir(): string
{
    $dir = product_upload_dir();

    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('ไม่สามารถสร้างโฟลเดอร์อัปโหลดได้');
    }

    $indexFile = $dir . DIRECTORY_SEPARATOR . 'index.html';
    if (!is_file($indexFile)) {
        file_put_contents($indexFile, '');
    }

    return $dir;
}

function delete_product_image(?string $relativePath): void
{
    if (!$relativePath) {
        return;
    }

    $normalized = str_replace('\\', '/', $relativePath);
    if (strpos($normalized, '../') !== false) {
        return;
    }

    $fullPath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized);

    if (is_file($fullPath)) {
        @unlink($fullPath);
    }
}

function store_product_image(array $file): string
{
    $allowedMime = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];
    $maxBytes = 2 * 1024 * 1024;

    if (is_array($file['error'] ?? null)) {
        throw new RuntimeException('ข้อมูลไฟล์อัปโหลดไม่ถูกต้อง');
    }

    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('อัปโหลดรูปภาพไม่สำเร็จ');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        throw new RuntimeException('รูปภาพต้องมีขนาดไม่เกิน 2 MB');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('แหล่งที่มาของไฟล์อัปโหลดไม่ถูกต้อง');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmpName);
    if (!isset($allowedMime[$mime])) {
        throw new RuntimeException('ชนิดไฟล์รูปภาพไม่ถูกต้อง รองรับเฉพาะ JPG, PNG, WEBP หรือ GIF');
    }

    $uploadDir = ensure_product_upload_dir();
    $fileName = 'product_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $allowedMime[$mime];
    $targetPath = $uploadDir . DIRECTORY_SEPARATOR . $fileName;

    if (!move_uploaded_file($tmpName, $targetPath)) {
        throw new RuntimeException('ไม่สามารถบันทึกไฟล์รูปภาพที่อัปโหลดได้');
    }

    return 'uploads/products/' . $fileName;
}

function normalize_unit_rows(string $baseUnit, array $extraNames, array $extraFactors): array
{
    $baseUnit = trim($baseUnit);
    if ($baseUnit === '') {
        throw new RuntimeException('กรุณาระบุหน่วยหลัก');
    }
    if (preg_match('/^\d+\s*ชิ้น$/u', $baseUnit)) {
        throw new RuntimeException('ระบุหน่วยเป็น “ชิ้น” เท่านั้น แล้วใส่ตัวเลขในช่องจำนวนคงเหลือ');
    }

    $rows = [[
        'unit_name' => $baseUnit,
        'factor_to_base' => 1.0,
        'is_base' => 1,
    ]];
    $seen = [strtolower($baseUnit) => true];

    $count = max(count($extraNames), count($extraFactors));
    for ($i = 0; $i < $count; $i++) {
        $name = trim((string) ($extraNames[$i] ?? ''));
        $factorRaw = trim((string) ($extraFactors[$i] ?? ''));

        if ($name === '' && $factorRaw === '') {
            continue;
        }

        if ($name === '' || $factorRaw === '') {
            throw new RuntimeException('หน่วยเพิ่มเติมแต่ละรายการต้องระบุทั้งชื่อหน่วยและตัวคูณ');
        }
        if (preg_match('/^\d+\s*ชิ้น$/u', $name)) {
            throw new RuntimeException('ระบุหน่วยเพิ่มเติมเป็น “ชิ้น” เท่านั้น แล้วใส่ตัวเลขในช่องจำนวน');
        }

        $factor = (float) $factorRaw;
        if ($factor <= 0) {
            throw new RuntimeException('ตัวคูณของหน่วยเพิ่มเติมต้องมากกว่า 0');
        }

        $key = strtolower($name);
        if (isset($seen[$key])) {
            throw new RuntimeException('ชื่อหน่วยซ้ำ: ' . $name);
        }
        $seen[$key] = true;

        $rows[] = [
            'unit_name' => $name,
            'factor_to_base' => round($factor, 4),
            'is_base' => 0,
        ];
    }

    return $rows;
}

function upsert_product_units(PDO $pdo, int $productId, array $unitRows): void
{
    $deleteStmt = $pdo->prepare('DELETE FROM product_units WHERE product_id = :product_id');
    $deleteStmt->execute(['product_id' => $productId]);

    $insertStmt = $pdo->prepare('
        INSERT INTO product_units (product_id, unit_name, factor_to_base, is_base)
        VALUES (:product_id, :unit_name, :factor_to_base, :is_base)
    ');

    foreach ($unitRows as $row) {
        $insertStmt->execute([
            'product_id' => $productId,
            'unit_name' => $row['unit_name'],
            'factor_to_base' => $row['factor_to_base'],
            'is_base' => $row['is_base'],
        ]);
    }
}

function generate_product_sku(PDO $pdo, string $productName, ?int $categoryId, int $excludeProductId = 0): string
{
    $categoryName = '';
    if ($categoryId !== null && $categoryId > 0) {
        $categoryStmt = $pdo->prepare('SELECT name FROM categories WHERE id = :category_id LIMIT 1');
        $categoryStmt->execute(['category_id' => $categoryId]);
        $categoryName = (string) ($categoryStmt->fetchColumn() ?: '');
    }

    $categoryCodes = [
        'เครื่องมือช่าง' => 'TOOL',
        '6เหลี่ยม,ประแจL' => 'HEX',
        'จอแสดงผล' => 'DISP',
        'สายและอุปกรณ์เชื่อมต่อ' => 'CABLE',
        'อะไหล่' => 'PART',
        'ขาตั้งและขายึด' => 'MOUNT',
        'ประแจ' => 'WRENCH',
    ];
    $categoryCode = strtoupper($categoryName) === 'DEWALT' ? 'DEW' : ($categoryCodes[$categoryName] ?? '');
    if ($categoryCode === '') {
        if (preg_match('/[A-Z]{2,}/', strtoupper($categoryName), $categoryMatch)) {
            $categoryCode = substr($categoryMatch[0], 0, 5);
        } else {
            $categoryCode = $categoryId !== null && $categoryId > 0
                ? 'CAT' . str_pad((string) $categoryId, 3, '0', STR_PAD_LEFT)
                : 'UNCAT';
        }
    }

    $upperName = strtoupper($productName);
    $typeRules = [
        ['/starter\s*kit|ชุดเริ่มต้น|ชุดอุปกรณ์/iu', 'KIT'],
        ['/wood.*drill.*bit|ดอกสว่าน.*ไม้/iu', 'WBIT'],
        ['/masonry.*drill.*bit|ดอกสว่าน.*ปูน/iu', 'MBIT'],
        ['/impact\s+driver|ไดรเวอร์กระแทก/iu', 'IMPACT'],
        ['/screwdriver|ไขควง/iu', 'SCREW'],
        ['/hammer\s+drill|สว่านกระแทก/iu', 'DRILL'],
        ['/drill\s*bit|ดอกสว่าน/iu', 'BIT'],
        ['/drill|สว่าน/iu', 'DRILL'],
        ['/charger|แท่นชาร์จ|เครื่องชาร์จ/iu', 'CHARGER'],
        ['/battery|แบตเตอรี่|แบต/iu', 'BATTERY'],
        ['/wrench|ประแจ/iu', 'WRENCH'],
        ['/hex|หกเหลี่ยม/iu', 'HEX'],
        ['/hammer|ค้อน/iu', 'HAMMER'],
        ['/display|จอแสดงผล/iu', 'DISPLAY'],
        ['/controller|เครื่องเล่น/iu', 'CTRL'],
        ['/cable|สาย/iu', 'CABLE'],
        ['/mount|ขาตั้ง|ขายึด/iu', 'MOUNT'],
    ];
    $nameCode = '';
    foreach ($typeRules as [$pattern, $code]) {
        if (preg_match($pattern, $upperName)) {
            $nameCode = $code;
            break;
        }
    }

    if ($nameCode === '') {
        preg_match_all('/[A-Z0-9]+/', $upperName, $tokens);
        $ignoredTokens = ['DEWALT', 'THE', 'WITH', 'AND', 'FOR', 'FROM', 'MAX', 'XR', 'LITHIUM', 'ION', 'ONLY'];
        foreach ($tokens[0] as $token) {
            if (strlen($token) >= 2 && !in_array($token, $ignoredTokens, true)) {
                $nameCode = substr($token, 0, 12);
                break;
            }
        }
    }
    if ($nameCode === '') {
        $nameCode = 'N' . strtoupper(substr(hash('crc32b', $productName), 0, 4));
    }

    $variantCode = '';
    if (preg_match('/(?<![A-Z0-9])([A-Z]{2,6}\d[A-Z0-9]*(?:-[A-Z0-9]+)*)(?![A-Z0-9])/', $upperName, $modelMatch)) {
        $variantCode = substr($modelMatch[1], 0, 14);
    } elseif (preg_match('/(?<![A-Z0-9])(\d+(?:\.\d+)?\s*(?:V|AH|MM|CM|IN|PCS))(?![A-Z0-9])/i', $productName, $specMatch)) {
        $variantCode = strtoupper(preg_replace('/\s+/', '', $specMatch[1]) ?? '');
    }

    $baseCode = implode('-', array_filter([$categoryCode, $nameCode, $variantCode]));
    $baseCode = rtrim(substr($baseCode, 0, 42), '-');
    $skuStmt = $pdo->prepare('
        SELECT sku, barcode
        FROM products
        WHERE (sku LIKE :sku_prefix OR barcode LIKE :barcode_prefix)' .
        ($excludeProductId > 0 ? ' AND id <> :exclude_id' : '')
    );
    $skuParams = [
        'sku_prefix' => $baseCode . '-%',
        'barcode_prefix' => $baseCode . '-%',
    ];
    if ($excludeProductId > 0) {
        $skuParams['exclude_id'] = $excludeProductId;
    }
    $skuStmt->execute($skuParams);

    $sequence = 0;
    $sequencePattern = '/^' . preg_quote($baseCode, '/') . '-(\d+)$/D';
    foreach ($skuStmt->fetchAll() as $existingRow) {
        foreach (['sku', 'barcode'] as $field) {
            if (preg_match($sequencePattern, (string) ($existingRow[$field] ?? ''), $match)) {
                $sequence = max($sequence, (int) $match[1]);
            }
        }
    }

    return $baseCode . '-' . str_pad((string) ($sequence + 1), 3, '0', STR_PAD_LEFT);
}

require_internal_user();
$pdo = db();
ensure_product_image_column($pdo);
ensure_product_barcode_column($pdo);
ensure_product_default_lot_column($pdo);
ensure_product_units_table($pdo);
ensure_digital_signage_categories($pdo);
ensure_stock_movement_extensions($pdo);
ensure_admin_logs_table($pdo);
ensure_alert_tables($pdo);
$user = current_user();

if (is_scalar($_GET['sku_suggest'] ?? null) && (string) $_GET['sku_suggest'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $nameValue = $_GET['name'] ?? '';
    $categoryValue = $_GET['category_id'] ?? '';
    $currentIdValue = $_GET['current_id'] ?? 0;

    if (!is_scalar($nameValue) || trim((string) $nameValue) === '') {
        http_response_code(400);
        echo json_encode(['error' => 'กรุณากรอกชื่อสินค้าเพื่อสร้าง SKU'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if (!is_scalar($categoryValue) || !is_scalar($currentIdValue)) {
        http_response_code(400);
        echo json_encode(['error' => 'ข้อมูลสำหรับสร้าง SKU ไม่ถูกต้อง'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    try {
        $categoryId = (int) $categoryValue;
        $sku = generate_product_sku(
            $pdo,
            trim((string) $nameValue),
            $categoryId > 0 ? $categoryId : null,
            max(0, (int) $currentIdValue)
        );
        echo json_encode(['sku' => $sku], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        error_log('SKU suggestion failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'ไม่สามารถสร้าง SKU อัตโนมัติได้'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

$id = (int) ($_GET['id'] ?? 0);
$isEdit = $id > 0;
$skuAuto = !$isEdit;
$originalSku = '';
$originalBarcode = '';
$error = null;

$product = [
    'id' => 0,
    'sku' => '',
    'barcode' => '',
    'default_lot_no' => '',
    'name' => '',
    'image_path' => '',
    'category_id' => '',
    'unit' => 'ชิ้น',
    'cost_price' => '0.00',
    'selling_price' => '0.00',
    'reorder_level' => '0.00',
    'opening_stock' => '1.00',
    'opening_movement_at' => date('Y-m-d\\TH:i'),
    'opening_expiry_date' => '',
];
$extraUnits = [['unit_name' => '', 'factor_to_base' => '']];

if ($isEdit) {
    $stmt = $pdo->prepare('SELECT * FROM products WHERE id = :id AND is_active = 1 LIMIT 1');
    $stmt->execute(['id' => $id]);
    $found = $stmt->fetch();

    if (!$found) {
        set_flash('error', 'ไม่พบสินค้า');
        redirect('products.php');
    }

    $originalSku = (string) $found['sku'];
    $originalBarcode = (string) ($found['barcode'] ?: $found['sku']);
    $product = array_merge($product, [
        'id' => (int) $found['id'],
        'sku' => $found['sku'],
        'barcode' => (string) ($found['barcode'] ?: $found['sku']),
        'default_lot_no' => (string) ($found['default_lot_no'] ?? ''),
        'name' => $found['name'],
        'image_path' => (string) ($found['image_path'] ?? ''),
        'category_id' => $found['category_id'] !== null ? (string) $found['category_id'] : '',
        'unit' => $found['unit'],
        'cost_price' => $found['cost_price'],
        'selling_price' => $found['selling_price'],
        'reorder_level' => $found['reorder_level'],
    ]);

    $unitStmt = $pdo->prepare('SELECT unit_name, factor_to_base, is_base FROM product_units WHERE product_id = :product_id ORDER BY is_base DESC, factor_to_base ASC');
    $unitStmt->execute(['product_id' => $id]);
    $unitRows = $unitStmt->fetchAll();
    if ($unitRows) {
        $extraUnits = [];
        foreach ($unitRows as $unitRow) {
            if ((int) $unitRow['is_base'] === 1) {
                $product['unit'] = $unitRow['unit_name'];
                continue;
            }
            $extraUnits[] = [
                'unit_name' => $unitRow['unit_name'],
                'factor_to_base' => $unitRow['factor_to_base'],
            ];
        }
        if (!$extraUnits) {
            $extraUnits = [['unit_name' => '', 'factor_to_base' => '']];
        }
    }
}

if (request_method_is_post()) {
    verify_csrf_or_die();

    $product['id'] = (int) ($_POST['id'] ?? 0);
    $product['sku'] = trim((string) ($_POST['sku'] ?? ''));
    $skuAutoValue = $_POST['sku_auto'] ?? '0';
    $skuAuto = is_scalar($skuAutoValue) && (string) $skuAutoValue === '1';
    $product['barcode'] = trim((string) ($_POST['barcode'] ?? ''));
    $product['default_lot_no'] = trim((string) ($_POST['default_lot_no'] ?? ''));
    $product['name'] = trim((string) ($_POST['name'] ?? ''));
    $product['category_id'] = trim((string) ($_POST['category_id'] ?? ''));
    $product['unit'] = trim((string) ($_POST['unit'] ?? ''));
    $product['cost_price'] = (string) to_decimal($_POST['cost_price'] ?? 0);
    $product['selling_price'] = (string) to_decimal($_POST['selling_price'] ?? 0);
    $product['reorder_level'] = (string) to_decimal($_POST['reorder_level'] ?? 0);
    $product['opening_stock'] = (string) to_decimal($_POST['opening_stock'] ?? 0);
    $product['opening_movement_at'] = trim((string) ($_POST['opening_movement_at'] ?? ''));
    $product['opening_expiry_date'] = trim((string) ($_POST['opening_expiry_date'] ?? ''));

    $extraNames = $_POST['extra_unit_name'] ?? [];
    $extraFactors = $_POST['extra_unit_factor'] ?? [];
    $extraUnits = [];
    $rowCount = max(count((array) $extraNames), count((array) $extraFactors));
    for ($i = 0; $i < $rowCount; $i++) {
        $extraUnits[] = [
            'unit_name' => trim((string) ($extraNames[$i] ?? '')),
            'factor_to_base' => trim((string) ($extraFactors[$i] ?? '')),
        ];
    }
    if (!$extraUnits) {
        $extraUnits = [['unit_name' => '', 'factor_to_base' => '']];
    }

    $oldImagePath = (string) ($product['image_path'] ?? '');
    $removeImage = isset($_POST['remove_image']) && $_POST['remove_image'] === '1';
    $uploadedImagePath = null;
    $imagePathForSave = $oldImagePath !== '' ? $oldImagePath : null;

    try {
        if ($product['name'] === '' || $product['unit'] === '') {
            throw new RuntimeException('กรุณากรอกข้อมูลที่จำเป็นให้ครบ');
        }

        $categoryId = $product['category_id'] === '' ? null : (int) $product['category_id'];
        if ($skuAuto || $product['sku'] === '') {
            $product['sku'] = generate_product_sku($pdo, $product['name'], $categoryId, (int) $product['id']);
            if ($product['barcode'] === '' || (
                $product['id'] > 0
                && $originalSku !== ''
                && $originalBarcode === $originalSku
                && $product['barcode'] === $originalBarcode
            )) {
                $product['barcode'] = $product['sku'];
            }
        }
        if ($product['sku'] === '') {
            throw new RuntimeException('ไม่สามารถสร้าง SKU ได้ กรุณาตรวจสอบชื่อสินค้าและหมวดหมู่');
        }
        if ($product['barcode'] === '') {
            $product['barcode'] = $product['sku'];
        }
        if (strlen($product['default_lot_no']) > 80) {
            throw new RuntimeException('เลขล็อตเริ่มต้นต้องไม่เกิน 80 ตัวอักษร');
        }

        if ((float) $product['cost_price'] < 0 || (float) $product['selling_price'] < 0 || (float) $product['reorder_level'] < 0 || (float) $product['opening_stock'] < 0) {
            throw new RuntimeException('ค่าตัวเลขต้องมากกว่าหรือเท่ากับ 0');
        }

        $unitRows = normalize_unit_rows($product['unit'], (array) $extraNames, (array) $extraFactors);

        $openingMovementAt = null;
        $openingExpiryDate = null;
        if (!$isEdit && (float) $product['opening_stock'] > 0) {
            if ($product['opening_movement_at'] === '') {
                throw new RuntimeException('กรุณาเลือกวันเวลาเข้ายอดยกมา');
            }

            $parsedOpeningMovement = strtotime($product['opening_movement_at']);
            if ($parsedOpeningMovement === false) {
                throw new RuntimeException('รูปแบบวันเวลาเข้ายอดยกมาไม่ถูกต้อง');
            }
            $openingMovementAt = date('Y-m-d H:i:s', $parsedOpeningMovement);

            if ($product['opening_expiry_date'] !== '') {
                $parsedOpeningExpiry = strtotime($product['opening_expiry_date']);
                if ($parsedOpeningExpiry === false) {
                    throw new RuntimeException('รูปแบบวันหมดอายุยอดยกมาไม่ถูกต้อง');
                }
                $openingExpiryDate = date('Y-m-d', $parsedOpeningExpiry);
            }
        }

        if ($removeImage) {
            $imagePathForSave = null;
        }

        if (isset($_FILES['product_image']) && (int) ($_FILES['product_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $uploadedImagePath = store_product_image($_FILES['product_image']);
            $imagePathForSave = $uploadedImagePath;
        }

        $pdo->beginTransaction();

        if ($product['id'] > 0) {
            $stmt = $pdo->prepare('
                UPDATE products
                SET sku = :sku,
                    barcode = :barcode,
                    default_lot_no = :default_lot_no,
                    name = :name,
                    image_path = :image_path,
                    category_id = :category_id,
                    unit = :unit,
                    cost_price = :cost_price,
                    selling_price = :selling_price,
                    reorder_level = :reorder_level
                WHERE id = :id
            ');
            $stmt->execute([
                'id' => $product['id'],
                'sku' => $product['sku'],
                'barcode' => $product['barcode'],
                'default_lot_no' => $product['default_lot_no'] !== '' ? $product['default_lot_no'] : null,
                'name' => $product['name'],
                'image_path' => $imagePathForSave,
                'category_id' => $categoryId,
                'unit' => $product['unit'],
                'cost_price' => $product['cost_price'],
                'selling_price' => $product['selling_price'],
                'reorder_level' => $product['reorder_level'],
            ]);

            upsert_product_units($pdo, (int) $product['id'], $unitRows);

            $pdo->commit();

            if ($oldImagePath !== '' && $oldImagePath !== $imagePathForSave) {
                delete_product_image($oldImagePath);
            }

            log_admin_action('product.update', 'product', (int) $product['id'], [
                'sku' => $product['sku'],
                'barcode' => $product['barcode'],
                'default_lot_no' => $product['default_lot_no'] !== '' ? $product['default_lot_no'] : null,
                'name' => $product['name'],
                'has_image' => $imagePathForSave !== null,
                'units' => $unitRows,
            ]);
            trigger_low_stock_alerts($pdo);
            set_flash('success', 'แก้ไขสินค้าเรียบร้อย');
        } else {
            $stmt = $pdo->prepare('
                INSERT INTO products (sku, barcode, default_lot_no, name, image_path, category_id, unit, cost_price, selling_price, reorder_level)
                VALUES (:sku, :barcode, :default_lot_no, :name, :image_path, :category_id, :unit, :cost_price, :selling_price, :reorder_level)
            ');
            $stmt->execute([
                'sku' => $product['sku'],
                'barcode' => $product['barcode'],
                'default_lot_no' => $product['default_lot_no'] !== '' ? $product['default_lot_no'] : null,
                'name' => $product['name'],
                'image_path' => $imagePathForSave,
                'category_id' => $categoryId,
                'unit' => $product['unit'],
                'cost_price' => $product['cost_price'],
                'selling_price' => $product['selling_price'],
                'reorder_level' => $product['reorder_level'],
            ]);

            $newProductId = (int) $pdo->lastInsertId();
            upsert_product_units($pdo, $newProductId, $unitRows);

            if ((float) $product['opening_stock'] > 0) {
                $moveStmt = $pdo->prepare('
                    INSERT INTO stock_movements (
                        product_id, movement_type, qty, qty_input, unit_name, unit_factor,
                        movement_date, reference_no, note, lot_no, expiry_date, created_by
                    )
                    VALUES (
                        :product_id, :movement_type, :qty, :qty_input, :unit_name, :unit_factor,
                        :movement_date, :reference_no, :note, :lot_no, :expiry_date, :created_by
                    )
                ');
                $moveStmt->execute([
                    'product_id' => $newProductId,
                    'movement_type' => 'IN',
                    'qty' => $product['opening_stock'],
                    'qty_input' => $product['opening_stock'],
                    'unit_name' => $product['unit'],
                    'unit_factor' => 1,
                    'movement_date' => $openingMovementAt ?? date('Y-m-d H:i:s'),
                    'reference_no' => 'OPENING',
                    'note' => 'ยอดยกมาต้นงวด',
                    'lot_no' => $product['default_lot_no'] !== '' ? $product['default_lot_no'] : null,
                    'expiry_date' => $openingExpiryDate,
                    'created_by' => $user['id'],
                ]);
            }

            $pdo->commit();

            log_admin_action('product.create', 'product', $newProductId, [
                'sku' => $product['sku'],
                'barcode' => $product['barcode'],
                'default_lot_no' => $product['default_lot_no'] !== '' ? $product['default_lot_no'] : null,
                'name' => $product['name'],
                'has_image' => $imagePathForSave !== null,
                'units' => $unitRows,
            ]);
            trigger_low_stock_alerts($pdo);
            set_flash('success', 'เพิ่มสินค้าเรียบร้อย');
        }

        redirect('products.php');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($uploadedImagePath !== null) {
            delete_product_image($uploadedImagePath);
        }

        if ($e instanceof PDOException && ($e->errorInfo[0] ?? '') === '23000') {
            $error = 'พบ SKU หรือบาร์โค้ดซ้ำในระบบ';
        } else {
            $error = $e->getMessage();
        }
    }

    $product['image_path'] = $oldImagePath;
    $isEdit = $product['id'] > 0;
}

$categories = $pdo->query('SELECT id, name FROM categories ORDER BY name ASC')->fetchAll();

$pageTitle = $isEdit ? 'แก้ไขสินค้า' : 'เพิ่มสินค้า';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel narrow">
    <div class="panel-head">
        <h1><?= $isEdit ? 'แก้ไขสินค้า' : 'เพิ่มสินค้า' ?></h1>
        <a class="btn btn-ghost btn-small" href="products.php">กลับหน้าสินค้า</a>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-error"><?= h($error) ?></div>
    <?php endif; ?>

    <form method="post" class="stack" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">

        <label>SKU
            <input
                type="text"
                id="product-sku"
                name="sku"
                maxlength="50"
                value="<?= h((string) $product['sku']) ?>"
                placeholder="เว้นว่างเพื่อสร้างให้อัตโนมัติ"
            >
        </label>
        <input type="hidden" id="sku-auto" name="sku_auto" value="<?= $skuAuto ? '1' : '0' ?>">
        <div class="stack">
            <button type="button" id="generate-sku-btn" class="btn btn-ghost btn-small">สร้าง SKU อัตโนมัติ</button>
            <div id="sku-status" class="hint" aria-live="polite">
                <?= $skuAuto ? 'ระบบจะสร้างจากหมวดหมู่ ประเภท/รุ่น และเลขลำดับ โดยตรวจไม่ให้ซ้ำ' : 'คง SKU เดิมไว้ หากต้องการเปลี่ยนให้กดสร้างอัตโนมัติหรือแก้ไขเอง' ?>
            </div>
        </div>

        <label>บาร์โค้ด
            <input type="text" name="barcode" maxlength="80" value="<?= h((string) $product['barcode']) ?>" placeholder="เว้นว่างเพื่อใช้ค่าเดียวกับ SKU">
        </label>

        <label>เลขล็อตเริ่มต้น
            <input type="text" name="default_lot_no" maxlength="80" value="<?= h((string) $product['default_lot_no']) ?>" placeholder="เช่น LOT-2026-001 (ใช้เติมอัตโนมัติในหน้ารับเข้า/จ่ายออก)">
        </label>

        <label>ชื่อสินค้า
            <input type="text" id="product-name" name="name" required maxlength="150" value="<?= h((string) $product['name']) ?>">
        </label>

        <label>รูปสินค้า
            <input type="file" name="product_image" accept=".jpg,.jpeg,.png,.webp,.gif">
        </label>
        <div class="hint">ขนาดไม่เกิน 2 MB รองรับ JPG, PNG, WEBP, GIF</div>

        <?php if (!empty($product['image_path'])): ?>
            <div class="product-preview">
                <img class="product-preview-img" src="<?= h((string) $product['image_path']) ?>" alt="<?= h((string) $product['name']) ?>">
            </div>
            <label class="checkbox-inline">
                <input type="checkbox" name="remove_image" value="1">
                ลบรูปปัจจุบัน
            </label>
        <?php endif; ?>

        <label>หมวดหมู่
            <select id="product-category" name="category_id">
                <option value="">- ไม่ระบุ -</option>
                <?php foreach ($categories as $category): ?>
                    <option value="<?= (int) $category['id'] ?>" <?= (string) $category['id'] === (string) $product['category_id'] ? 'selected' : '' ?>>
                        <?= h($category['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>หน่วยหลัก
            <input type="text" name="unit" list="common-unit-names" maxlength="30" required value="<?= h((string) $product['unit']) ?>" placeholder="เลือกหรือพิมพ์หน่วย เช่น ชิ้น">
        </label>
        <datalist id="common-unit-names">
            <option value="ชิ้น">
            <option value="อัน">
            <option value="ชุด">
            <option value="กล่อง">
            <option value="แพ็ค">
            <option value="เมตร">
            <option value="ม้วน">
        </datalist>
        <div class="hint">เลือกหน่วยที่ใช้ตัดสต็อกเป็นหลัก เช่น ประแจนับเป็น “อัน” หรือชุดเครื่องมือนับเป็น “ชุด”</div>

        <?php if (!$isEdit): ?>
            <label>จำนวนคงเหลือเริ่มต้น (หน่วยหลัก)
                <input type="number" name="opening_stock" min="0" step="0.01" inputmode="decimal" value="<?= h((string) $product['opening_stock']) ?>">
            </label>
            <div class="hint">จำนวนแยกจากหน่วยหลัก ใส่เฉพาะตัวเลข เช่น หน่วย “ชิ้น” จำนวน 1; ตั้งต้นไว้ 1 และเปลี่ยนเป็น 0 ได้หากยังไม่มีสินค้า</div>
        <?php endif; ?>

        <div>
            <label>หน่วยเพิ่มเติม (แปลงเป็นหน่วยหลัก)</label>
            <div id="extra-units-container" class="stack">
                <?php foreach ($extraUnits as $row): ?>
                    <div class="row gap-sm unit-row">
                        <input type="text" name="extra_unit_name[]" list="common-unit-names" placeholder="เลือกหรือพิมพ์หน่วย (เช่น กล่อง)" value="<?= h((string) $row['unit_name']) ?>">
                        <input type="number" step="0.0001" min="0.0001" name="extra_unit_factor[]" placeholder="1 หน่วย = ? หน่วยหลัก" value="<?= h((string) $row['factor_to_base']) ?>">
                        <button type="button" class="btn btn-ghost btn-small remove-unit-btn">ลบ</button>
                    </div>
                <?php endforeach; ?>
            </div>
            <button type="button" id="add-unit-btn" class="btn btn-ghost btn-small">+ เพิ่มหน่วย</button>
            <div class="hint">ถ้าซื้อหรือเบิกเป็นแพ็ค/กล่อง ให้เพิ่มหน่วยนั้นและใส่จำนวนหน่วยหลักต่อ 1 แพ็ค/กล่อง เช่น 1 กล่อง = 12 ชิ้น หากใช้หน่วยเดียว ให้เว้นส่วนนี้ไว้</div>
        </div>

        <label>ราคาทุน
            <input type="number" name="cost_price" min="0" step="0.01" value="<?= h((string) $product['cost_price']) ?>">
        </label>

        <label>ราคาขาย
            <input type="number" name="selling_price" min="0" step="0.01" value="<?= h((string) $product['selling_price']) ?>">
        </label>

        <label>จุดสั่งซื้อ (หน่วยหลัก)
            <input type="number" name="reorder_level" min="0" step="0.01" inputmode="decimal" value="<?= h((string) $product['reorder_level']) ?>">
        </label>
        <div class="hint">ตั้งจำนวนขั้นต่ำเป็นหน่วยหลัก เช่น หน่วยหลัก “อัน” และจุดสั่งซื้อ 5 ระบบจะแจ้งเตือนเมื่อเหลือ 5 อันหรือน้อยกว่า หากใส่ 0 ระบบจะแจ้งเตือนเมื่อสินค้าไม่มีคงเหลือ</div>

        <?php if (!$isEdit): ?>
            <label>วันเวลาเข้ายอดยกมา
                <input type="datetime-local" name="opening_movement_at" value="<?= h((string) $product['opening_movement_at']) ?>">
            </label>

            <label>วันหมดอายุของยอดยกมา (ถ้ามี)
                <input type="date" name="opening_expiry_date" value="<?= h((string) $product['opening_expiry_date']) ?>">
            </label>
            <div class="hint">ฟิลด์วันเวลา/วันหมดอายุจะถูกใช้ตอนเพิ่มสินค้าใหม่ที่มียอดยกมาต้นงวดมากกว่า 0</div>
        <?php endif; ?>

        <button type="submit" class="btn"><?= $isEdit ? 'บันทึกการแก้ไข' : 'เพิ่มสินค้า' ?></button>
    </form>
</section>
<script>
(() => {
    const skuInput = document.getElementById('product-sku');
    const skuAutoInput = document.getElementById('sku-auto');
    const productNameInput = document.getElementById('product-name');
    const categorySelect = document.getElementById('product-category');
    const generateSkuButton = document.getElementById('generate-sku-btn');
    const skuStatus = document.getElementById('sku-status');
    if (!skuInput || !skuAutoInput || !productNameInput || !categorySelect || !generateSkuButton || !skuStatus) {
        return;
    }

    let autoMode = skuAutoInput.value === '1';
    let requestId = 0;
    let debounceTimer = 0;
    const currentProductId = <?= (int) $product['id'] ?>;

    const requestSuggestion = () => {
        window.clearTimeout(debounceTimer);
        const currentRequestId = ++requestId;
        if (!autoMode) {
            return;
        }

        const productName = productNameInput.value.trim();
        if (!productName) {
            skuInput.value = '';
            skuStatus.textContent = 'กรอกชื่อสินค้าเพื่อดู SKU อัตโนมัติ';
            return;
        }

        skuStatus.textContent = 'กำลังสร้าง SKU...';
        debounceTimer = window.setTimeout(async () => {
            const url = new URL(window.location.href);
            url.searchParams.set('sku_suggest', '1');
            url.searchParams.set('name', productName);
            url.searchParams.set('category_id', categorySelect.value);
            url.searchParams.set('current_id', String(currentProductId));

            try {
                const response = await fetch(url.toString(), {
                    headers: { Accept: 'application/json' },
                    cache: 'no-store'
                });
                const result = await response.json();
                if (currentRequestId !== requestId) {
                    return;
                }
                if (!response.ok || typeof result.sku !== 'string' || result.sku === '') {
                    throw new Error(result.error || 'ไม่สามารถสร้าง SKU อัตโนมัติได้');
                }

                skuInput.value = result.sku;
                skuStatus.textContent = `SKU อัตโนมัติ: ${result.sku} (แก้ไขเองได้)`;
            } catch (error) {
                if (currentRequestId !== requestId) {
                    return;
                }
                skuStatus.textContent = error instanceof Error ? error.message : 'ไม่สามารถสร้าง SKU อัตโนมัติได้';
            }
        }, 300);
    };

    skuInput.addEventListener('input', () => {
        if (skuInput.value.trim() === '') {
            autoMode = true;
            skuAutoInput.value = '1';
            requestSuggestion();
            return;
        }

        autoMode = false;
        skuAutoInput.value = '0';
        window.clearTimeout(debounceTimer);
        requestId++;
        skuStatus.textContent = 'ใช้ SKU ที่กำหนดเอง';
    });

    generateSkuButton.addEventListener('click', () => {
        autoMode = true;
        skuAutoInput.value = '1';
        skuInput.value = '';
        requestSuggestion();
    });

    productNameInput.addEventListener('input', requestSuggestion);
    categorySelect.addEventListener('change', requestSuggestion);
    if (autoMode) {
        requestSuggestion();
    }
})();
</script>
<script>
(() => {
    const container = document.getElementById('extra-units-container');
    const addBtn = document.getElementById('add-unit-btn');
    if (!container || !addBtn) {
        return;
    }

    const bindRemove = (button) => {
        button.addEventListener('click', () => {
            const rows = container.querySelectorAll('.unit-row');
            if (rows.length <= 1) {
                const nameInput = rows[0].querySelector('input[name="extra_unit_name[]"]');
                const factorInput = rows[0].querySelector('input[name="extra_unit_factor[]"]');
                if (nameInput) {
                    nameInput.value = '';
                }
                if (factorInput) {
                    factorInput.value = '';
                }
                return;
            }
            button.closest('.unit-row')?.remove();
        });
    };

    container.querySelectorAll('.remove-unit-btn').forEach(bindRemove);

    addBtn.addEventListener('click', () => {
        const row = document.createElement('div');
        row.className = 'row gap-sm unit-row';
        row.innerHTML = `
            <input type="text" name="extra_unit_name[]" list="common-unit-names" placeholder="เลือกหรือพิมพ์หน่วย (เช่น กล่อง)">
            <input type="number" step="0.0001" min="0.0001" name="extra_unit_factor[]" placeholder="1 หน่วย = ? หน่วยหลัก">
            <button type="button" class="btn btn-ghost btn-small remove-unit-btn">ลบ</button>
        `;
        container.appendChild(row);
        const removeBtn = row.querySelector('.remove-unit-btn');
        if (removeBtn) {
            bindRemove(removeBtn);
        }
    });
})();
</script>
<?php require_once __DIR__ . '/templates/footer.php';
