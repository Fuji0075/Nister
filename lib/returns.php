<?php

require_once __DIR__ . '/alerts.php';

function ensure_loan_slip_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS loan_slips (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            slip_code VARCHAR(32) NOT NULL,
            borrower_name VARCHAR(120) NOT NULL,
            return_due_date DATE NOT NULL,
            status ENUM('pending_signature', 'active', 'returned') NOT NULL DEFAULT 'pending_signature',
            created_by INT UNSIGNED NULL,
            confirmed_by INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            confirmed_at DATETIME NULL,
            returned_at DATETIME NULL,
            UNIQUE KEY uniq_loan_slip_code (slip_code),
            INDEX idx_loan_slip_status_due (status, return_due_date),
            CONSTRAINT fk_loan_slip_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_loan_slip_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function ensure_return_slip_tables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS return_slips (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            return_code VARCHAR(32) NOT NULL,
            loan_slip_id INT UNSIGNED NULL,
            borrower_name VARCHAR(120) NOT NULL,
            created_by INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_return_slip_code (return_code),
            INDEX idx_return_slip_borrower_created (borrower_name, created_at),
            CONSTRAINT fk_return_slip_loan_slip FOREIGN KEY (loan_slip_id) REFERENCES loan_slips(id) ON DELETE SET NULL,
            CONSTRAINT fk_return_slip_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS return_slip_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            return_slip_id INT UNSIGNED NOT NULL,
            source_movement_id INT UNSIGNED NOT NULL,
            qty DECIMAL(12,2) NOT NULL,
            disposition ENUM('stock', 'repair') NOT NULL,
            note VARCHAR(255) NOT NULL DEFAULT '',
            INDEX idx_return_slip_items_slip (return_slip_id),
            UNIQUE KEY uniq_return_slip_source (return_slip_id, source_movement_id),
            CONSTRAINT fk_return_slip_item_slip FOREIGN KEY (return_slip_id) REFERENCES return_slips(id) ON DELETE CASCADE,
            CONSTRAINT fk_return_slip_item_movement FOREIGN KEY (source_movement_id) REFERENCES stock_movements(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    migrate_legacy_return_slips($pdo);
}

function migrate_legacy_return_slips(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS return_slip_migrations (
            migration_key VARCHAR(64) PRIMARY KEY,
            migrated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->beginTransaction();
    try {
        $claim = $pdo->prepare("
            INSERT IGNORE INTO return_slip_migrations (migration_key)
            VALUES ('legacy_return_documents_v1')
        ");
        $claim->execute();
        if ($claim->rowCount() !== 1) {
            $pdo->commit();
            return;
        }

        $legacyReturns = $pdo->query("
            SELECT returned.id AS return_movement_id, returned.qty, returned.note, returned.movement_date,
                   source.id AS source_movement_id, source.loan_slip_id,
                   COALESCE(NULLIF(source.borrower_name, ''), ls.borrower_name, 'ไม่ระบุผู้ยืม') AS borrower_name
            FROM stock_movements returned
            INNER JOIN stock_movements source
                ON source.id = CAST(SUBSTRING(returned.reference_no, 5) AS UNSIGNED)
               AND source.movement_type = 'OUT'
            LEFT JOIN loan_slips ls ON ls.id = source.loan_slip_id
            WHERE returned.movement_type = 'IN'
              AND returned.reference_no REGEXP '^RET-[0-9]+$'
            ORDER BY returned.id ASC
        ")->fetchAll();
        $insertSlip = $pdo->prepare("
            INSERT INTO return_slips (return_code, loan_slip_id, borrower_name, created_at)
            VALUES (:return_code, :loan_slip_id, :borrower_name, :created_at)
        ");
        $insertItem = $pdo->prepare("
            INSERT INTO return_slip_items (return_slip_id, source_movement_id, qty, disposition, note)
            VALUES (:return_slip_id, :source_movement_id, :qty, :disposition, :note)
        ");
        foreach ($legacyReturns as $legacyReturn) {
            $returnCode = 'RT-OLD-' . (int) $legacyReturn['return_movement_id'];
            $insertSlip->execute([
                'return_code' => $returnCode,
                'loan_slip_id' => $legacyReturn['loan_slip_id'] !== null ? (int) $legacyReturn['loan_slip_id'] : null,
                'borrower_name' => (string) $legacyReturn['borrower_name'],
                'created_at' => (string) $legacyReturn['movement_date'],
            ]);
            $insertItem->execute([
                'return_slip_id' => (int) $pdo->lastInsertId(),
                'source_movement_id' => (int) $legacyReturn['source_movement_id'],
                'qty' => (float) $legacyReturn['qty'],
                'disposition' => 'stock',
                'note' => (string) ($legacyReturn['note'] ?? ''),
            ]);
        }

        $repairTableExists = (bool) $pdo->query("SHOW TABLES LIKE 'repair_items'")->fetchColumn();
        if ($repairTableExists) {
            $legacyRepairs = $pdo->query("
                SELECT ri.id, ri.source_movement_id, ri.loan_slip_id, ri.qty, ri.note, ri.created_at,
                       COALESCE(NULLIF(source.borrower_name, ''), ls.borrower_name, 'ไม่ระบุผู้ยืม') AS borrower_name
                FROM repair_items ri
                INNER JOIN stock_movements source ON source.id = ri.source_movement_id
                LEFT JOIN loan_slips ls ON ls.id = ri.loan_slip_id
                ORDER BY ri.id ASC
            ")->fetchAll();
            foreach ($legacyRepairs as $legacyRepair) {
                $insertSlip->execute([
                    'return_code' => 'RT-OLDR-' . (int) $legacyRepair['id'],
                    'loan_slip_id' => $legacyRepair['loan_slip_id'] !== null ? (int) $legacyRepair['loan_slip_id'] : null,
                    'borrower_name' => (string) $legacyRepair['borrower_name'],
                    'created_at' => (string) $legacyRepair['created_at'],
                ]);
                $insertItem->execute([
                    'return_slip_id' => (int) $pdo->lastInsertId(),
                    'source_movement_id' => (int) $legacyRepair['source_movement_id'],
                    'qty' => (float) $legacyRepair['qty'],
                    'disposition' => 'repair',
                    'note' => (string) ($legacyRepair['note'] ?? ''),
                ]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function ensure_repair_items_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS repair_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            product_id INT UNSIGNED NOT NULL,
            source_movement_id INT UNSIGNED NOT NULL,
            loan_slip_id INT UNSIGNED NULL,
            qty DECIMAL(12,2) NOT NULL,
            lot_no VARCHAR(80) NULL,
            expiry_date DATE NULL,
            status ENUM('pending_repair', 'returned_to_stock') NOT NULL DEFAULT 'pending_repair',
            note VARCHAR(255) NULL,
            created_by INT UNSIGNED NULL,
            completed_by INT UNSIGNED NULL,
            stock_in_movement_id INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME NULL,
            INDEX idx_repair_status (status, created_at),
            INDEX idx_repair_slip (loan_slip_id),
            CONSTRAINT fk_repair_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT,
            CONSTRAINT fk_repair_source_movement FOREIGN KEY (source_movement_id) REFERENCES stock_movements(id) ON DELETE RESTRICT,
            CONSTRAINT fk_repair_loan_slip FOREIGN KEY (loan_slip_id) REFERENCES loan_slips(id) ON DELETE SET NULL,
            CONSTRAINT fk_repair_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_repair_completed_by FOREIGN KEY (completed_by) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_repair_stock_movement FOREIGN KEY (stock_in_movement_id) REFERENCES stock_movements(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    if (!column_exists($pdo, 'repair_items', 'expiry_date')) {
        $pdo->exec("ALTER TABLE repair_items ADD COLUMN expiry_date DATE NULL AFTER lot_no");
    }
}

function ensure_return_reminder_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS return_reminder_log (
            movement_id INT UNSIGNED NOT NULL,
            sent_on DATE NOT NULL,
            channel ENUM('line', 'email') NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (movement_id, sent_on, channel),
            CONSTRAINT fk_return_reminder_movement
                FOREIGN KEY (movement_id) REFERENCES stock_movements(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function fetch_open_returns(PDO $pdo): array
{
    return $pdo->query("
        SELECT
            sm.id,
            sm.product_id,
            sm.qty,
            sm.qty_input,
            sm.unit_name,
            sm.unit_factor,
            sm.movement_date,
            sm.reference_no,
            sm.borrower_name,
            sm.return_due_date,
            sm.returned_qty,
            sm.lot_no,
            sm.expiry_date,
            sm.loan_slip_id,
            p.name AS product_name,
            p.image_path,
            p.sku,
            p.unit AS base_unit,
            u.full_name AS recorded_by,
            COALESCE(ls.status, 'active') AS loan_status,
            ls.slip_code,
            (sm.qty - sm.returned_qty) AS qty_remaining
        FROM stock_movements sm
        INNER JOIN products p ON p.id = sm.product_id
        LEFT JOIN users u ON u.id = sm.created_by
        LEFT JOIN loan_slips ls ON ls.id = sm.loan_slip_id
        WHERE sm.movement_type = 'OUT'
          AND sm.is_returnable = 1
          AND sm.qty > sm.returned_qty
          AND (sm.loan_slip_id IS NULL OR ls.status = 'active')
        ORDER BY sm.return_due_date ASC, sm.movement_date ASC, sm.id ASC
    ")->fetchAll();
}

function stock_return_group_key(array $movement): string
{
    if ($movement['loan_slip_id'] !== null) {
        return 'slip:' . (int) $movement['loan_slip_id'];
    }

    $referenceNo = trim((string) ($movement['reference_no'] ?? ''));
    if ($referenceNo !== '') {
        $identity = implode("\0", [
            $referenceNo,
            (string) ($movement['borrower_name'] ?? ''),
            (string) ($movement['return_due_date'] ?? ''),
        ]);
        return 'legacy:' . hash('sha256', $identity);
    }

    return 'movement:' . (int) ($movement['id'] ?? 0);
}

function record_stock_return_batch(PDO $pdo, array $items, int $userId, string $groupKey): array
{
    if (!$items || $groupKey === '') {
        throw new InvalidArgumentException('กรุณาเลือกรายการคืนอย่างน้อย 1 รายการ');
    }

    $normalizedItems = [];
    $seenMovementIds = [];
    $hasRepair = false;
    foreach ($items as $item) {
        if (!is_array($item)) {
            throw new InvalidArgumentException('ข้อมูลรายการคืนไม่ถูกต้อง');
        }
        $movementId = filter_var($item['movement_id'] ?? null, FILTER_VALIDATE_INT);
        $qty = $item['qty'] ?? null;
        $dispositionRaw = $item['disposition'] ?? null;
        $noteRaw = $item['note'] ?? '';
        if ($movementId === false || $movementId <= 0 || isset($seenMovementIds[$movementId])) {
            throw new InvalidArgumentException('พบรายการคืนซ้ำหรือไม่ถูกต้อง');
        }
        if (!is_numeric($qty) || !is_finite((float) $qty)) {
            throw new InvalidArgumentException('กรุณาระบุจำนวนคืนให้ถูกต้อง');
        }
        if (!is_scalar($dispositionRaw) || !in_array((string) $dispositionRaw, ['stock', 'repair'], true)) {
            throw new InvalidArgumentException('กรุณาเลือกสถานะของอุปกรณ์ทุกรายการ');
        }
        if (!is_scalar($noteRaw)) {
            throw new InvalidArgumentException('หมายเหตุไม่ถูกต้อง');
        }
        $disposition = (string) $dispositionRaw;
        $note = trim((string) $noteRaw);
        $noteLength = function_exists('mb_strlen') ? mb_strlen($note, 'UTF-8') : strlen($note);
        if ($noteLength > 255) {
            throw new InvalidArgumentException('หมายเหตุต้องไม่เกิน 255 ตัวอักษร');
        }

        $seenMovementIds[$movementId] = true;
        $hasRepair = $hasRepair || $disposition === 'repair';
        $normalizedItems[] = [
            'movement_id' => $movementId,
            'qty' => (float) $qty,
            'disposition' => $disposition,
            'note' => $note,
        ];
    }

    ensure_loan_slip_table($pdo);
    ensure_return_slip_tables($pdo);
    if ($hasRepair) {
        ensure_repair_items_table($pdo);
    }

    $pdo->beginTransaction();
    try {
        $groupStmt = $pdo->prepare("
            SELECT id, loan_slip_id, reference_no, borrower_name, return_due_date
            FROM stock_movements
            WHERE id = :id AND movement_type = 'OUT'
            FOR UPDATE
        ");
        $results = [];
        $returnSlipId = 0;
        $returnSlipCode = 'RT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        foreach ($normalizedItems as $item) {
            $groupStmt->execute(['id' => $item['movement_id']]);
            $movement = $groupStmt->fetch();
            if (!$movement || !hash_equals($groupKey, stock_return_group_key($movement))) {
                throw new RuntimeException('รายการที่เลือกไม่ได้อยู่ในใบงานเดียวกัน หรือมีการเปลี่ยนแปลงแล้ว');
            }

            if ($returnSlipId === 0) {
                $returnSlipStmt = $pdo->prepare("
                    INSERT INTO return_slips (return_code, loan_slip_id, borrower_name, created_by)
                    VALUES (:return_code, :loan_slip_id, :borrower_name, :created_by)
                ");
                $returnSlipStmt->execute([
                    'return_code' => $returnSlipCode,
                    'loan_slip_id' => $movement['loan_slip_id'] !== null ? (int) $movement['loan_slip_id'] : null,
                    'borrower_name' => (string) $movement['borrower_name'],
                    'created_by' => $userId > 0 ? $userId : null,
                ]);
                $returnSlipId = (int) $pdo->lastInsertId();
            }

            $details = record_stock_return(
                $pdo,
                $item['movement_id'],
                $item['qty'],
                $userId,
                $item['disposition'] === 'repair',
                $item['note'],
                false
            );
            $returnItemStmt = $pdo->prepare("
                INSERT INTO return_slip_items (return_slip_id, source_movement_id, qty, disposition, note)
                VALUES (:return_slip_id, :source_movement_id, :qty, :disposition, :note)
            ");
            $returnItemStmt->execute([
                'return_slip_id' => $returnSlipId,
                'source_movement_id' => $item['movement_id'],
                'qty' => round($item['qty'], 2),
                'disposition' => $item['disposition'],
                'note' => $item['note'],
            ]);
            $results[] = [
                'movement_id' => $item['movement_id'],
                'disposition' => $item['disposition'],
                'return_slip_code' => $returnSlipCode,
                ...$details,
            ];
        }
        $pdo->commit();
        return $results;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function record_stock_return(
    PDO $pdo,
    int $movementId,
    float $qtyBase,
    int $userId,
    bool $sendToRepair = false,
    string $returnNote = '',
    bool $manageTransaction = true
): array
{
    if ($movementId <= 0 || !is_finite($qtyBase) || $qtyBase <= 0 || $qtyBase > 9999999999.99) {
        throw new InvalidArgumentException('รายการคืนหรือจำนวนไม่ถูกต้อง');
    }

    $qtyBase = round($qtyBase, 2);
    if ($qtyBase <= 0) {
        throw new InvalidArgumentException('จำนวนคืนต้องมากกว่า 0');
    }
    $returnNote = trim($returnNote);
    $returnNoteLength = function_exists('mb_strlen') ? mb_strlen($returnNote, 'UTF-8') : strlen($returnNote);
    if ($returnNoteLength > 255) {
        throw new InvalidArgumentException('หมายเหตุต้องไม่เกิน 255 ตัวอักษร');
    }

    if ($manageTransaction) {
        ensure_loan_slip_table($pdo);
        if ($sendToRepair) {
            ensure_repair_items_table($pdo);
        }
    }

    if ($manageTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare("
            SELECT sm.id, sm.product_id, sm.qty, sm.returned_qty, sm.is_returnable, sm.loan_slip_id,
                   sm.borrower_name, sm.reference_no, sm.lot_no, sm.expiry_date,
                   p.name AS product_name, p.unit AS base_unit, ls.status AS loan_status
            FROM stock_movements sm
            INNER JOIN products p ON p.id = sm.product_id
            LEFT JOIN loan_slips ls ON ls.id = sm.loan_slip_id
            WHERE sm.id = :id AND sm.movement_type = 'OUT'
            FOR UPDATE
        ");
        $stmt->execute(['id' => $movementId]);
        $movement = $stmt->fetch();
        if (!$movement || (int) $movement['is_returnable'] !== 1) {
            throw new RuntimeException('ไม่พบรายการยืมคืนที่ต้องการ');
        }
        if ($movement['loan_slip_id'] !== null && $movement['loan_status'] !== 'active') {
            throw new RuntimeException('ต้องยืนยันใบยืมก่อนบันทึกการคืน');
        }

        $remaining = round((float) $movement['qty'] - (float) $movement['returned_qty'], 2);
        if ($remaining <= 0) {
            throw new RuntimeException('รายการนี้คืนครบแล้ว');
        }
        if ($qtyBase > $remaining) {
            throw new RuntimeException('จำนวนคืนเกินยอดค้าง ' . number_format($remaining, 2));
        }

        $newReturnedQty = round((float) $movement['returned_qty'] + $qtyBase, 2);
        if ($sendToRepair) {
            $repairStmt = $pdo->prepare("
                INSERT INTO repair_items (
                    product_id, source_movement_id, loan_slip_id, qty, lot_no, expiry_date, note, created_by
                )
                VALUES (
                    :product_id, :source_movement_id, :loan_slip_id, :qty, :lot_no, :expiry_date, :note, :created_by
                )
            ");
            $repairStmt->execute([
                'product_id' => (int) $movement['product_id'],
                'source_movement_id' => $movementId,
                'loan_slip_id' => $movement['loan_slip_id'] !== null ? (int) $movement['loan_slip_id'] : null,
                'qty' => $qtyBase,
                'lot_no' => $movement['lot_no'],
                'expiry_date' => $movement['expiry_date'],
                'note' => $returnNote !== '' ? $returnNote : 'รับจากใบยืมเพื่อส่งซ่อม',
                'created_by' => $userId > 0 ? $userId : null,
            ]);
        } else {
            $movementNote = 'คืนจากใบยืม #' . $movementId . ' - ' . (string) $movement['borrower_name'];
            if ($returnNote !== '') {
                $movementNote .= ' | ' . $returnNote;
            }
            $insert = $pdo->prepare("
                INSERT INTO stock_movements (
                    product_id, movement_type, qty, qty_input, unit_name, unit_factor,
                    movement_date, reference_no, note, lot_no, expiry_date, loan_slip_id, created_by
                )
                VALUES (
                    :product_id, 'IN', :qty, :qty_input, :unit_name, 1,
                    :movement_date, :reference_no, :note, :lot_no, :expiry_date, :loan_slip_id, :created_by
                )
            ");
            $insert->execute([
                'product_id' => (int) $movement['product_id'],
                'qty' => $qtyBase,
                'qty_input' => $qtyBase,
                'unit_name' => $movement['base_unit'],
                'movement_date' => date('Y-m-d H:i:s'),
                'reference_no' => 'RET-' . $movementId,
                'note' => $movementNote,
                'lot_no' => $movement['lot_no'],
                'expiry_date' => $movement['expiry_date'],
                'loan_slip_id' => $movement['loan_slip_id'] !== null ? (int) $movement['loan_slip_id'] : null,
                'created_by' => $userId > 0 ? $userId : null,
            ]);
        }

        $update = $pdo->prepare('UPDATE stock_movements SET returned_qty = :returned_qty WHERE id = :id');
        $update->execute([
            'returned_qty' => $newReturnedQty,
            'id' => $movementId,
        ]);

        if ($movement['loan_slip_id'] !== null && $newReturnedQty >= (float) $movement['qty']) {
            $remainingStmt = $pdo->prepare("
                SELECT COALESCE(SUM(qty - returned_qty), 0)
                FROM stock_movements
                WHERE loan_slip_id = :loan_slip_id
                  AND movement_type = 'OUT'
            ");
            $remainingStmt->execute(['loan_slip_id' => (int) $movement['loan_slip_id']]);
            if ((float) $remainingStmt->fetchColumn() <= 0) {
                $closeSlip = $pdo->prepare("
                    UPDATE loan_slips
                    SET status = 'returned', returned_at = NOW()
                    WHERE id = :id AND status = 'active'
                ");
                $closeSlip->execute(['id' => (int) $movement['loan_slip_id']]);
            }
        }
        if ($manageTransaction) {
            $pdo->commit();
        }

        return [
            'product_id' => (int) $movement['product_id'],
            'product_name' => (string) $movement['product_name'],
            'borrower_name' => (string) $movement['borrower_name'],
            'qty_returned' => $qtyBase,
            'qty_remaining' => round($remaining - $qtyBase, 2),
            'sent_to_repair' => $sendToRepair,
            'note' => $returnNote,
        ];
    } catch (Throwable $e) {
        if ($manageTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function complete_repair_item(PDO $pdo, int $repairId, int $userId): array
{
    if ($repairId <= 0) {
        throw new InvalidArgumentException('รายการซ่อมไม่ถูกต้อง');
    }
    ensure_repair_items_table($pdo);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            SELECT ri.id, ri.product_id, ri.loan_slip_id, ri.qty, ri.lot_no, ri.expiry_date,
                   p.name AS product_name, p.unit AS base_unit
            FROM repair_items ri
            INNER JOIN products p ON p.id = ri.product_id
            WHERE ri.id = :id AND ri.status = 'pending_repair'
            FOR UPDATE
        ");
        $stmt->execute(['id' => $repairId]);
        $repair = $stmt->fetch();
        if (!$repair) {
            throw new RuntimeException('ไม่พบรายการซ่อมที่ยังดำเนินการอยู่');
        }

        $movementStmt = $pdo->prepare("
            INSERT INTO stock_movements (
                product_id, movement_type, qty, qty_input, unit_name, unit_factor,
                movement_date, reference_no, note, lot_no, expiry_date, loan_slip_id, created_by
            )
            VALUES (
                :product_id, 'IN', :qty, :qty_input, :unit_name, 1,
                :movement_date, :reference_no, :note, :lot_no, :expiry_date, :loan_slip_id, :created_by
            )
        ");
        $movementStmt->execute([
            'product_id' => (int) $repair['product_id'],
            'qty' => (float) $repair['qty'],
            'qty_input' => (float) $repair['qty'],
            'unit_name' => $repair['base_unit'],
            'movement_date' => date('Y-m-d H:i:s'),
            'reference_no' => 'RPR-' . $repairId,
            'note' => 'รับเข้าสต็อกพร้อมใช้หลังซ่อมเสร็จ',
            'lot_no' => $repair['lot_no'],
            'expiry_date' => $repair['expiry_date'],
            'loan_slip_id' => $repair['loan_slip_id'] !== null ? (int) $repair['loan_slip_id'] : null,
            'created_by' => $userId > 0 ? $userId : null,
        ]);
        $stockMovementId = (int) $pdo->lastInsertId();

        $updateStmt = $pdo->prepare("
            UPDATE repair_items
            SET status = 'returned_to_stock',
                completed_by = :completed_by,
                stock_in_movement_id = :stock_in_movement_id,
                completed_at = NOW()
            WHERE id = :id AND status = 'pending_repair'
        ");
        $updateStmt->execute([
            'completed_by' => $userId > 0 ? $userId : null,
            'stock_in_movement_id' => $stockMovementId,
            'id' => $repairId,
        ]);
        if ($updateStmt->rowCount() !== 1) {
            throw new RuntimeException('รายการซ่อมถูกปิดไปแล้ว');
        }
        $pdo->commit();

        return [
            'product_id' => (int) $repair['product_id'],
            'product_name' => (string) $repair['product_name'],
            'qty' => (float) $repair['qty'],
            'stock_movement_id' => $stockMovementId,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function send_due_return_reminders(PDO $pdo): int
{
    ensure_return_reminder_table($pdo);
    $settings = get_alert_settings($pdo);
    if ((int) ($settings['return_reminders_enabled'] ?? 0) !== 1) {
        return 0;
    }

    $channels = [];
    if (trim((string) ($settings['line_webhook_url'] ?? '')) !== '' || trim((string) ($settings['line_token'] ?? '')) !== '') {
        $channels[] = 'line';
    }
    if (trim((string) ($settings['email_to'] ?? '')) !== '') {
        $channels[] = 'email';
    }
    if (!$channels) {
        throw new RuntimeException('เปิดแจ้งเตือนคืนของแล้ว แต่ยังไม่ได้ตั้งค่า LINE หรืออีเมล');
    }

    $sentCount = 0;
    foreach ($channels as $channel) {
        $stmt = $pdo->prepare("
            SELECT sm.id, sm.qty, sm.returned_qty, sm.borrower_name, sm.return_due_date,
                   sm.reference_no, p.name AS product_name, p.unit AS base_unit
            FROM stock_movements sm
            INNER JOIN products p ON p.id = sm.product_id
            LEFT JOIN loan_slips ls ON ls.id = sm.loan_slip_id
            WHERE sm.movement_type = 'OUT'
              AND sm.is_returnable = 1
              AND sm.qty > sm.returned_qty
              AND (sm.loan_slip_id IS NULL OR ls.status = 'active')
              AND sm.return_due_date <= DATE_ADD(CURDATE(), INTERVAL 1 DAY)
              AND NOT EXISTS (
                  SELECT 1
                  FROM return_reminder_log rl
                  WHERE rl.movement_id = sm.id
                    AND rl.sent_on = CURDATE()
                    AND rl.channel = :channel
              )
            ORDER BY sm.return_due_date ASC, sm.id ASC
        ");
        $stmt->execute(['channel' => $channel]);
        $items = $stmt->fetchAll();
        if (!$items) {
            continue;
        }

        $lines = ['รายการยืมอุปกรณ์ที่ใกล้ถึงกำหนดคืนหรือเกินกำหนด'];
        foreach ($items as $item) {
            $dueDate = (string) $item['return_due_date'];
            $status = $dueDate < date('Y-m-d')
                ? 'เกินกำหนด'
                : ($dueDate === date('Y-m-d') ? 'ครบกำหนดวันนี้' : 'ครบกำหนดพรุ่งนี้');
            $borrowerName = preg_replace('/[\r\n\t]+/', ' ', (string) $item['borrower_name']);
            $productName = preg_replace('/[\r\n\t]+/', ' ', (string) $item['product_name']);
            $lines[] = sprintf(
                '- %s: %s ค้าง %s %s | คืนภายใน %s (%s)%s',
                $borrowerName,
                $productName,
                number_format((float) $item['qty'] - (float) $item['returned_qty'], 2),
                (string) $item['base_unit'],
                date('d/m/Y', strtotime($dueDate)),
                $status,
                $item['reference_no'] ? ' | อ้างอิง ' . (string) $item['reference_no'] : ''
            );
        }
        $message = implode("\n", $lines);

        $sent = $channel === 'line'
            ? send_line_alert($settings, $message)
            : send_email_alert($settings, 'แจ้งเตือนกำหนดคืนอุปกรณ์', $message);
        if (!$sent) {
            throw new RuntimeException('ส่งแจ้งเตือนคืนของผ่าน ' . strtoupper($channel) . ' ไม่สำเร็จ');
        }

        $log = $pdo->prepare('INSERT INTO return_reminder_log (movement_id, sent_on, channel) VALUES (:movement_id, CURDATE(), :channel)');
        foreach ($items as $item) {
            $log->execute([
                'movement_id' => (int) $item['id'],
                'channel' => $channel,
            ]);
        }
        $sentCount += count($items);
    }

    return $sentCount;
}
