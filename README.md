# Nister Digital Signate — ระบบจัดการสต็อก

Complete online inventory management system (PHP + MySQL) for XAMPP.

## Features
- Login/Logout with sessions and CSRF protection
- Dashboard with totals, low stock count, monthly stock in/out
- Product management: create/edit/archive, automatic SKU suggestions from category, product type/model, and a unique sequence; opening stock, cost, sell price, and reorder level
- Product image upload and thumbnail preview (JPG, PNG, WEBP, GIF)
- Product barcode support (CODE128), bulk label printing
- PDF export for labels with size options (50x30, 60x40, 70x50 mm)
- Category management
- Digital Signage categories: displays, players/controllers, mounts, cables/accessories, and spare parts
- Existing categories and product assignments are preserved when these defaults are added
- Stock In/Out transactions with negative stock validation
- Checkout tracking with borrower names, due dates, partial returns, and return history
- Barcode/SKU scanning in Stock In/Out for auto product selection
- Batch Receive/Issue in one document with continuous scanner workflow
- Multi-unit conversion per product (e.g. pcs, box, carton)
- Lot/Expiry support in stock movement
- Reports: low stock, expiring lots, and product stock card
- Low stock real-time alerts via Email/LINE webhook (with cooldown)
- Admin audit logs (login/logout and key data changes)

## Files
- `install.php` auto-creates database tables
- `login.php` sign in page
- `index.php` dashboard
- `products.php` product list
- `product_form.php` add/edit product
- `barcode_print.php` barcode label generator/print page
- `categories.php` category management
- `stock_movements.php` stock in/out module
- `stock_batch.php` batch stock in/out module
- `loans.php` create a separate, printable equipment loan slip
- `loan_form.php` print the loan slip and confirm signed handover
- `returns.php` pending loan approvals and outstanding return recording
- `return_form.php` print a return receipt with the borrower name and returned items
- `loan_history.php` search loan/return history by borrower and open saved documents
- `repairs.php` track returned equipment awaiting repair and receive repaired items back into stock
- `send_return_reminders.php` scheduled LINE/email return reminder task (CLI only)
- `reports.php` reporting module
- `low_stock_settings.php` bulk low-stock reorder-level settings
- `alerts.php` low-stock alert settings page
- `admin_logs.php` admin audit log viewer

## Setup
1. Open `config.php` and verify DB settings:
   - `DB_HOST`
   - `DB_PORT`
   - `DB_NAME`
   - `DB_USER`
   - `DB_PASS`
2. Start Apache and MySQL in XAMPP.
3. Ensure `uploads/products` is writable by PHP.
4. Open: `http://localhost/pos/install.php`
5. Click `Install now`.
6. Open: `http://localhost/pos/login.php`

## SKU Usage
1. In `Add/Edit Product`, enter a product name and select a category to see an automatic SKU suggestion.
2. Keep the suggestion or edit it manually. Existing SKUs stay unchanged unless you request a new suggestion.

## Product Entry
1. Choose the base unit (for example, `ชิ้น`) separately from the opening stock quantity.
2. Opening stock defaults to 1; change it to 0 if the product is not yet in stock.
3. Enter only the unit name in the unit field. Put quantities in the stock quantity field, not in the unit name.

## Barcode Usage
1. Set or edit product barcode in `Add/Edit Product` (if blank, SKU is used as barcode).
2. Open `Barcodes` menu (`barcode_print.php`).
3. Select product and number of labels (e.g. 10 = 10 barcode labels), then click `Generate Labels`.
4. Select label size and click `Export PDF` or `Print Now`.
5. In `Stock In/Out`, scan barcode/SKU in `Scan Barcode` field to auto-select product.

## Batch In/Out Usage
1. Open `Batch In/Out` (`stock_batch.php`).
2. Set movement type/date/reference once.
3. Use `เบิกออก` for supplies or items issued for use. This page is not used for loans.
4. Scan barcodes continuously to add line items quickly.
5. Adjust unit, quantity, lot, expiry by line if needed.
6. Save once to post all lines in one document.

## Equipment Loan and Return Usage
1. Use `ยืมอุปกรณ์` (`loans.php`) for reusable equipment. Search by product name, SKU, or barcode (or scan a barcode), set the borrower and due date, then add all equipment to one slip.
2. Creating the slip immediately deducts the listed quantities from available stock, including while the slip is waiting for a signature.
3. Print the slip and have the borrower sign the paper copy before handover. A staff member must verify the paper signature and confirm the handover in `loan_form.php`.
4. On `คืนอุปกรณ์` (`returns.php`), returns are grouped by loan slip and all outstanding items are ready by default. Adjust each returned quantity/status/note and save the slip once; use quantity `0` or blank for items not returned this round. The batch is all-or-nothing if any item fails validation.
5. Repair items stay out of available stock until marked repaired in `repairs.php`. Add a replacement to the same loan slip when needed; it is deducted from stock and remains due from the borrower.
6. Partial returns remain open until all borrowed/replacement quantities are returned. The regular `เบิกออก` flow is separate and is not used for loans.
7. In `Alerts` (`alerts.php`), configure the email and/or LINE destination and enable return reminders.
8. To send reminders automatically once per day, schedule this CLI task for 08:00 on the server:

   ```cron
   0 8 * * * /path/to/php /path/to/pos/send_return_reminders.php
   ```

   Replace both paths with the PHP executable and project paths on the host. The task reminds one day before the due date, on the due date, and daily while overdue. The server must be awake and connected to the network for scheduled reminders to run.

## Alerts Usage
1. Open `Alerts` (`alerts.php`) as admin.
2. Enable alert and set Email and/or LINE webhook/token.
3. Set cooldown minutes.
4. Use `Send Test Alert` to verify channel.
5. System auto-triggers low-stock alerts after stock transactions.

## Default account
- Username: `admin`
- Password: `admin123`

Change the password after first login (you can add a user management page later if needed).
