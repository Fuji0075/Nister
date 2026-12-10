(() => {
    const printStyles = `
        * { box-sizing: border-box; }
        body { margin: 0; padding: 12mm; color: #101828; background: #fff; font: 10pt/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
        .panel, .barcode-sheet { max-width: 190mm; margin: 0 auto; padding: 0; border: 0; box-shadow: none; background: #fff; color: #101828; }
        .panel-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 12px; }
        h1 { margin: 0; font-size: 19pt; }
        h2 { margin: 0; font-size: 14pt; }
        .small-muted { color: #475467; font-size: 9pt; }
        .loan-slip-details { display: flex; flex-wrap: wrap; gap: 6px 24px; margin-bottom: 12px; }
        .loan-slip-agreement { margin-top: 16px; padding-top: 10px; border-top: 1px solid #98a2b3; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 7px; border: 1px solid #98a2b3; text-align: left; vertical-align: top; }
        th { background: #f2f4f7; }
        .text-right { text-align: right; white-space: nowrap; }
        .loan-slip-signatures { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; margin: 26px 0 0; }
        .signature-block { display: grid; align-content: start; gap: 8px; }
        .signature-row { display: grid; grid-template-columns: 90px minmax(0, 1fr); align-items: end; gap: 8px; }
        .signature-value, .signature-writein { min-width: 0; min-height: 26px; padding: 3px 6px; text-align: center; }
        .signature-value { overflow-wrap: anywhere; border: 1px solid #98a2b3; border-radius: 3px; font-weight: 400; }
        .signature-writein { border-bottom: 1px solid #667085; }
        .barcode-grid-size { display: flex; flex-wrap: wrap; gap: 2mm; }
        .barcode-label-size { width: var(--label-w); min-height: var(--label-h); flex: 0 0 var(--label-w); }
        .barcode-label { display: grid; gap: 1mm; padding: 2mm; border: .2mm solid #667085; border-radius: 0; background: #fff; break-inside: avoid; page-break-inside: avoid; }
        .barcode-name { min-height: 2.2em; font-size: 8pt; font-weight: 600; line-height: 1.2; }
        .barcode-svg { display: block; width: 100%; height: 14mm; }
        .barcode-meta { display: flex; justify-content: space-between; gap: 2mm; font-size: 7pt; }
        .no-print, .loan-slip-item-image, .product-image-link { display: none !important; }
        .table-wrap { overflow: visible !important; }
        thead { display: table-header-group; }
        tr { break-inside: avoid; page-break-inside: avoid; }
        @page { margin: 12mm; }
        @media print {
            body { padding: 0; }
            .panel, .barcode-sheet { max-width: none; }
        }
        @media screen and (max-width: 640px) {
            body { padding: 10px; }
            .loan-slip-signatures { grid-template-columns: 1fr; gap: 12px; }
        }
    `;

    window.printIsolatedDocument = (targetId) => {
        const source = document.getElementById(targetId);
        if (!(source instanceof HTMLElement)) {
            window.alert('ไม่พบเอกสารที่ต้องการพิมพ์ กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง');
            return;
        }

        const documentCopy = source.cloneNode(true);
        documentCopy.querySelectorAll('.no-print, .loan-slip-item-image, .product-image-link').forEach((element) => element.remove());
        const previousFocus = document.activeElement;

        const frame = document.createElement('iframe');
        frame.setAttribute('title', 'เอกสารสำหรับพิมพ์');
        frame.setAttribute('aria-hidden', 'true');
        Object.assign(frame.style, {
            position: 'fixed',
            left: '-10000px',
            top: '0',
            width: '1000px',
            height: '1200px',
            border: '0',
        });
        document.body.appendChild(frame);

        const printWindow = frame.contentWindow;
        const printDocument = frame.contentDocument;
        if (!printWindow || !printDocument || typeof printWindow.print !== 'function') {
            frame.remove();
            window.alert('Safari ไม่สามารถเปิดเอกสารพิมพ์ได้ กรุณาลองโหลดหน้าใหม่อีกครั้ง');
            return;
        }

        let cleanupTimer = 0;
        const cleanup = () => {
            window.clearTimeout(cleanupTimer);
            window.setTimeout(() => {
                frame.remove();
                if (previousFocus instanceof HTMLElement && previousFocus.isConnected) {
                    previousFocus.focus();
                }
            }, 1000);
        };
        printWindow.addEventListener('afterprint', cleanup, { once: true });

        try {
            printDocument.open();
            printDocument.write(
                '<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
                + document.title.replace(/[<&]/g, '')
                + '</title><style>' + printStyles + '</style></head><body>'
                + documentCopy.outerHTML
                + '</body></html>'
            );
            printDocument.close();
            printWindow.focus();
            printWindow.print();
            cleanupTimer = window.setTimeout(() => frame.remove(), 120000);
        } catch (error) {
            window.clearTimeout(cleanupTimer);
            frame.remove();
            console.error('Unable to print document', error);
            window.alert('เปิดหน้าพิมพ์ไม่สำเร็จ กรุณาลองอีกครั้ง');
        }
    };
})();
