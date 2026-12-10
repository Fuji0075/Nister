<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';

require_internal_user();
$pdo = db();
ensure_product_barcode_column($pdo);

$products = $pdo->query('
    SELECT id, sku, barcode, name
    FROM products
    WHERE is_active = 1
    ORDER BY name ASC
')->fetchAll();

$labelSizes = [
    '50x30' => ['w' => 50, 'h' => 30, 'title' => '50 x 30 mm'],
    '60x40' => ['w' => 60, 'h' => 40, 'title' => '60 x 40 mm'],
    '70x50' => ['w' => 70, 'h' => 50, 'title' => '70 x 50 mm'],
];

$selectedProductId = (int) ($_GET['product_id'] ?? 0);
$copies = (int) ($_GET['copies'] ?? 1);
$copies = max(1, min(1000, $copies));
$labelSizeKey = (string) ($_GET['label_size'] ?? '50x30');
if (!isset($labelSizes[$labelSizeKey])) {
    $labelSizeKey = '50x30';
}
$labelSize = $labelSizes[$labelSizeKey];

$generated = isset($_GET['generated']) && $_GET['generated'] === '1';
$autoPrint = isset($_GET['auto_print']) && $_GET['auto_print'] === '1';

$selected = null;
foreach ($products as $row) {
    if ((int) $row['id'] === $selectedProductId) {
        $selected = $row;
        break;
    }
}

if ($generated && $selected) {
    log_admin_action('barcode.print.generate', 'product', (int) $selected['id'], [
        'barcode' => (string) ($selected['barcode'] ?: $selected['sku']),
        'copies' => $copies,
        'label_size' => $labelSizeKey,
    ]);
}

$pageTitle = 'พิมพ์บาร์โค้ด';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel no-print">
    <div class="panel-head wrap">
        <h1>พิมพ์บาร์โค้ด</h1>
        <?php if ($selected): ?>
            <div class="row gap-sm">
                <button type="button" class="btn" onclick="printIsolatedDocument('barcode_sheet')">พิมพ์ตอนนี้</button>
                <button type="button" id="export_pdf_btn" class="btn btn-ghost">ส่งออก PDF</button>
            </div>
        <?php endif; ?>
    </div>

    <form method="get" class="filter-grid" id="barcode_search_form">
        <input type="hidden" name="generated" value="1">
        <div class="barcode-product-search">
            <div class="barcode-search-field">
                <label for="barcode_product_search">ค้นหาสินค้า</label>
                <input
                    type="search"
                    id="barcode_product_search"
                    role="combobox"
                    aria-autocomplete="list"
                    autocomplete="off"
                    placeholder="พิมพ์ชื่อสินค้า, SKU หรือบาร์โค้ด"
                    value="<?= $selected ? h($selected['name'] . ' | ' . $selected['sku'] . ' | ' . ($selected['barcode'] ?: $selected['sku'])) : '' ?>"
                    aria-controls="barcode_product_results"
                    aria-expanded="false"
                    required
                >
                <input type="hidden" name="product_id" id="barcode_product_id" value="<?= $selected ? (int) $selected['id'] : '' ?>">
                <div class="barcode-product-results" id="barcode_product_results" role="listbox" aria-label="ผลการค้นหาสินค้า" hidden>
                    <?php foreach ($products as $product): ?>
                        <?php $barcodeValue = (string) ($product['barcode'] ?: $product['sku']); ?>
                        <button
                            type="button"
                            class="barcode-product-result"
                            role="option"
                            data-product-id="<?= (int) $product['id'] ?>"
                            data-label="<?= h($product['name'] . ' | ' . $product['sku'] . ' | ' . $barcodeValue) ?>"
                            data-search="<?= h($product['name'] . ' ' . $product['sku'] . ' ' . $barcodeValue) ?>"
                        >
                            <strong><?= h($product['name']) ?></strong>
                            <small>SKU: <?= h($product['sku']) ?> · บาร์โค้ด: <?= h($barcodeValue) ?></small>
                        </button>
                    <?php endforeach; ?>
                    <div class="barcode-product-empty" hidden>ไม่พบสินค้า ลองค้นด้วยชื่อ, SKU หรือบาร์โค้ด</div>
                </div>
            </div>
            <div class="hint">เลือกสินค้าจากผลการค้นหาเพื่อสร้างฉลาก</div>
        </div>

        <label>จำนวนฉลาก
            <input type="number" name="copies" min="1" max="1000" value="<?= (int) $copies ?>" required>
        </label>

        <label>ขนาดฉลาก
            <select name="label_size">
                <?php foreach ($labelSizes as $key => $size): ?>
                    <option value="<?= h($key) ?>" <?= $labelSizeKey === $key ? 'selected' : '' ?>>
                        <?= h($size['title']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>พิมพ์อัตโนมัติ
            <select name="auto_print">
                <option value="0" <?= !$autoPrint ? 'selected' : '' ?>>ไม่</option>
                <option value="1" <?= $autoPrint ? 'selected' : '' ?>>ใช่</option>
            </select>
        </label>

        <div class="row gap-sm align-end">
            <button class="btn btn-small" type="submit">สร้างฉลาก</button>
            <a class="btn btn-ghost btn-small" href="barcode_print.php">ล้างค่า</a>
        </div>
    </form>
</section>

<script>
(() => {
    const form = document.getElementById('barcode_search_form');
    const searchInput = document.getElementById('barcode_product_search');
    const productIdInput = document.getElementById('barcode_product_id');
    const results = document.getElementById('barcode_product_results');
    if (!form || !searchInput || !productIdInput || !results) {
        return;
    }

    const options = Array.from(results.querySelectorAll('.barcode-product-result'));
    const emptyMessage = results.querySelector('.barcode-product-empty');

    const closeResults = () => {
        results.hidden = true;
        searchInput.setAttribute('aria-expanded', 'false');
    };

    const filterResults = () => {
        const query = searchInput.value.trim().toLocaleLowerCase();
        if (!query) {
            closeResults();
            return;
        }

        let visibleCount = 0;
        options.forEach((option) => {
            const matches = (option.dataset.search || '').toLocaleLowerCase().includes(query);
            option.hidden = !matches;
            if (matches) {
                visibleCount++;
            }
        });

        if (emptyMessage) {
            emptyMessage.hidden = visibleCount > 0;
        }
        results.hidden = false;
        searchInput.setAttribute('aria-expanded', 'true');
    };

    const selectProduct = (option) => {
        searchInput.value = option.dataset.label || '';
        productIdInput.value = option.dataset.productId || '';
        closeResults();
    };

    searchInput.addEventListener('input', () => {
        productIdInput.value = '';
        filterResults();
    });
    searchInput.addEventListener('focus', filterResults);
    searchInput.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeResults();
        } else if (event.key === 'ArrowDown' && !results.hidden) {
            const firstOption = options.find((option) => !option.hidden);
            if (firstOption) {
                event.preventDefault();
                firstOption.focus();
            }
        } else if (event.key === 'Enter' && !results.hidden) {
            const visibleOptions = options.filter((option) => !option.hidden);
            if (visibleOptions.length === 1) {
                event.preventDefault();
                selectProduct(visibleOptions[0]);
            }
        }
    });

    options.forEach((option) => {
        option.addEventListener('click', () => selectProduct(option));
        option.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeResults();
                searchInput.focus();
            } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                const visibleOptions = options.filter((item) => !item.hidden);
                const currentIndex = visibleOptions.indexOf(option);
                const offset = event.key === 'ArrowDown' ? 1 : -1;
                const nextOption = visibleOptions[currentIndex + offset];
                if (nextOption) {
                    event.preventDefault();
                    nextOption.focus();
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    searchInput.focus();
                }
            }
        });
    });

    document.addEventListener('click', (event) => {
        if (!(event.target instanceof Node) || !results.parentElement?.contains(event.target)) {
            closeResults();
        }
    });

    form.addEventListener('submit', (event) => {
        if (!productIdInput.value) {
            event.preventDefault();
            searchInput.setCustomValidity('กรุณาเลือกสินค้าจากผลการค้นหา');
            searchInput.reportValidity();
            searchInput.addEventListener('input', () => searchInput.setCustomValidity(''), { once: true });
        }
    });
})();
</script>

<?php if ($generated && !$selected): ?>
    <section class="panel no-print">
        <div class="alert alert-error">ไม่พบสินค้าที่เลือก</div>
    </section>
<?php endif; ?>

<?php if ($selected): ?>
    <?php $barcodeValue = (string) ($selected['barcode'] ?: $selected['sku']); ?>
    <section class="panel barcode-sheet" id="barcode_sheet" style="--label-w: <?= (float) $labelSize['w'] ?>mm; --label-h: <?= (float) $labelSize['h'] ?>mm;">
        <div class="barcode-grid barcode-grid-size">
            <?php for ($i = 1; $i <= $copies; $i++): ?>
                <article class="barcode-label barcode-label-size">
                    <div class="barcode-name"><?= h($selected['name']) ?></div>
                    <svg class="barcode-svg" data-code="<?= h($barcodeValue) ?>"></svg>
                    <div class="barcode-meta">
                        <span><?= h($barcodeValue) ?></span>
                        <span><?= $i ?>/<?= $copies ?></span>
                    </div>
                </article>
            <?php endfor; ?>
        </div>
    </section>
<?php endif; ?>

<script src="assets/vendor/JsBarcode.all.min.js"></script>
<script src="assets/vendor/jspdf.umd.min.js"></script>
<script src="assets/print.js"></script>
<script>
(() => {
    const nodes = document.querySelectorAll('.barcode-svg');
    if (!nodes.length) {
        return;
    }

    if (typeof JsBarcode !== 'function') {
        const container = document.querySelector('.barcode-sheet');
        if (container) {
            container.insertAdjacentHTML('afterbegin', '<div class="alert alert-error no-print">ไม่พบไลบรารีบาร์โค้ด กรุณาตรวจสอบไฟล์ assets/vendor/JsBarcode.all.min.js</div>');
        }
        return;
    }

    nodes.forEach((node) => {
        const code = (node.dataset.code || '').trim();
        if (!code) {
            return;
        }

        JsBarcode(node, code, {
            format: 'CODE128',
            width: 1.7,
            height: 48,
            displayValue: false,
            margin: 0
        });
    });

    const exportBtn = document.getElementById('export_pdf_btn');
    const pdfData = <?= json_encode([
        'product_name' => $selected ? (string) $selected['name'] : '',
        'barcode' => $selected ? (string) ($selected['barcode'] ?: $selected['sku']) : '',
        'copies' => $copies,
        'label_width' => (float) $labelSize['w'],
        'label_height' => (float) $labelSize['h'],
        'label_size' => $labelSizeKey,
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    const renderBarcodeCanvas = (code) => {
        const canvas = document.createElement('canvas');
        JsBarcode(canvas, code, {
            format: 'CODE128',
            width: 2,
            height: 50,
            displayValue: false,
            margin: 0
        });
        return canvas;
    };

    const exportPdf = () => {
        if (!window.jspdf || typeof window.jspdf.jsPDF !== 'function') {
            alert('ไม่พบไลบรารี PDF กรุณาตรวจสอบไฟล์ assets/vendor/jspdf.umd.min.js');
            return;
        }

        const { jsPDF } = window.jspdf;
        const doc = new jsPDF({
            orientation: 'portrait',
            unit: 'mm',
            format: 'a4'
        });

        const pageW = 210;
        const pageH = 297;
        const margin = 5;
        const gapX = 2;
        const gapY = 2;
        const labelW = Number(pdfData.label_width);
        const labelH = Number(pdfData.label_height);
        const copies = Number(pdfData.copies);
        const cols = Math.max(1, Math.floor((pageW - (margin * 2) + gapX) / (labelW + gapX)));
        const rows = Math.max(1, Math.floor((pageH - (margin * 2) + gapY) / (labelH + gapY)));
        const perPage = cols * rows;

        for (let i = 0; i < copies; i++) {
            if (i > 0 && i % perPage === 0) {
                doc.addPage();
            }

            const index = i % perPage;
            const col = index % cols;
            const row = Math.floor(index / cols);
            const x = margin + (col * (labelW + gapX));
            const y = margin + (row * (labelH + gapY));

            doc.setDrawColor(120, 120, 120);
            doc.rect(x, y, labelW, labelH);

            doc.setFontSize(7);
            const title = String(pdfData.product_name || '');
            const safeTitle = title.length > 34 ? title.slice(0, 34) + '...' : title;
            doc.text(safeTitle, x + 1.5, y + 3.5);

            const canvas = renderBarcodeCanvas(String(pdfData.barcode || ''));
            const imgData = canvas.toDataURL('image/png');
            doc.addImage(imgData, 'PNG', x + 1.5, y + 4.5, Math.max(10, labelW - 3), Math.max(8, labelH - 10));

            doc.setFontSize(8);
            doc.text(String(pdfData.barcode || ''), x + 1.5, y + labelH - 2.5);
            doc.setFontSize(6);
            doc.text(`${i + 1}/${copies}`, x + labelW - 8, y + labelH - 2.5);
        }

        const fileName = `barcode_${String(pdfData.barcode || 'item')}_${String(pdfData.label_size)}_${copies}.pdf`;
        doc.save(fileName);
    };

    if (exportBtn) {
        exportBtn.addEventListener('click', exportPdf);
    }

    const autoPrint = <?= $autoPrint ? 'true' : 'false' ?>;
    if (autoPrint) {
        window.addEventListener('load', () => {
            window.setTimeout(() => window.printIsolatedDocument('barcode_sheet'), 300);
        }, { once: true });
    }
})();
</script>
<?php require_once __DIR__ . '/templates/footer.php';
