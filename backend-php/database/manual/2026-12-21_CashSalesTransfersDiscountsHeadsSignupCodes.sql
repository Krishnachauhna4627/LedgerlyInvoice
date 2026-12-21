-- Plain-SQL version of the eight 2026-12-21 migrations in app/Database/Migrations:
--   2026-12-21-120000_CreateCashTransfersTable          cash deposited into / withdrawn from a bank (Contra)
--   2026-12-21-120100_AddPaymentModeToInvoices          cash / bank sales
--   2026-12-21-120200_AddInvoiceIdToReceipts            the receipt a cash / bank sale makes
--   2026-12-21-120300_AddPaymentModeToPurchases         cash / bank purchases
--   2026-12-21-120400_AddPurchaseIdToVendorPayments     the payment a cash / bank purchase makes
--   2026-12-21-120500_AddDiscountToInvoiceItems         per-line discount (% or ₹)
--   2026-12-21-120600_AddPartyTypeToClients             expense / income heads
--   2026-12-21-120700_CreateSignupCodesTable            email code at sign-up
-- for servers without SSH: run it once in phpMyAdmin (SQL tab) on the app's database.
-- Do NOT run it if 'php spark migrate' already applied these migrations (check the migrations table).
-- Needs the earlier migrations first (company_bank_accounts, receipts, purchases, vendor_payments must exist).

-- 1. Contra entries: cash deposited into a bank, withdrawn from one, or moved between two.
CREATE TABLE IF NOT EXISTS `cash_transfers` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `transfer_number` VARCHAR(40) NOT NULL,
  `transfer_date` DATE NOT NULL,
  `from_mode` ENUM('cash','bank') NOT NULL,
  `from_bank_account_id` INT UNSIGNED NULL,
  `to_mode` ENUM('cash','bank') NOT NULL,
  `to_bank_account_id` INT UNSIGNED NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `reference` VARCHAR(100) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cash_transfers_company_id_transfer_number_unique` (`company_id`, `transfer_number`),
  KEY `cash_transfers_company_id_transfer_date_index` (`company_id`, `transfer_date`),
  CONSTRAINT `cash_transfers_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cash_transfers_from_bank_account_id_foreign` FOREIGN KEY (`from_bank_account_id`) REFERENCES `company_bank_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `cash_transfers_to_bank_account_id_foreign` FOREIGN KEY (`to_bank_account_id`) REFERENCES `company_bank_accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Cash / bank sales: how the invoice was paid; a paid-on-the-spot sale has one linked receipt.
ALTER TABLE `invoices`
  ADD COLUMN `payment_mode` ENUM('credit','cash','bank') NOT NULL DEFAULT 'credit' AFTER `status`,
  ADD COLUMN `payment_bank_account_id` INT UNSIGNED NULL AFTER `payment_mode`,
  ADD CONSTRAINT `invoices_payment_bank_account_id_foreign` FOREIGN KEY (`payment_bank_account_id`) REFERENCES `company_bank_accounts` (`id`) ON DELETE SET NULL;

ALTER TABLE `receipts`
  ADD COLUMN `invoice_id` INT UNSIGNED NULL AFTER `client_id`,
  ADD UNIQUE KEY `receipts_invoice_id_unique` (`invoice_id`),
  ADD CONSTRAINT `receipts_invoice_id_foreign` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE;

-- 3. Cash / bank purchases, the same way, with one linked vendor payment.
ALTER TABLE `purchases`
  ADD COLUMN `payment_mode` ENUM('credit','cash','bank') NOT NULL DEFAULT 'credit' AFTER `purchase_date`,
  ADD COLUMN `payment_bank_account_id` INT UNSIGNED NULL AFTER `payment_mode`,
  ADD CONSTRAINT `purchases_payment_bank_account_id_foreign` FOREIGN KEY (`payment_bank_account_id`) REFERENCES `company_bank_accounts` (`id`) ON DELETE SET NULL;

ALTER TABLE `vendor_payments`
  ADD COLUMN `purchase_id` INT UNSIGNED NULL AFTER `client_id`,
  ADD UNIQUE KEY `vendor_payments_purchase_id_unique` (`purchase_id`),
  ADD CONSTRAINT `vendor_payments_purchase_id_foreign` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE CASCADE;

-- 4. Per-line discount on invoices; existing lines get no discount.
ALTER TABLE `invoice_items`
  ADD COLUMN `discount_type` ENUM('percent','amount') NOT NULL DEFAULT 'percent' AFTER `unit_price`,
  ADD COLUMN `discount_value` DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER `discount_type`,
  ADD COLUMN `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER `discount_value`;

-- 5. Expense / income heads; every existing party stays a customer / vendor.
ALTER TABLE `clients`
  ADD COLUMN `party_type` ENUM('party','expense','income') NOT NULL DEFAULT 'party' AFTER `name`,
  ADD INDEX `clients_company_id_party_type_index` (`company_id`, `party_type`);

-- 6. Sign-up email codes (only a hash of each code is kept).
CREATE TABLE IF NOT EXISTS `signup_codes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(254) NOT NULL,
  `code_hash` CHAR(64) NOT NULL,
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `sent_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `signup_codes_email_unique` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Tell 'php spark migrate' these are applied (skips any already recorded).
INSERT INTO `migrations` (`version`, `class`, `group`, `namespace`, `time`, `batch`)
SELECT v.`version`, v.`class`, 'default', 'App', UNIX_TIMESTAMP(), m.`next_batch`
FROM (
  SELECT '2026-12-21-120000' AS `version`, 'App\\Database\\Migrations\\CreateCashTransfersTable' AS `class`
  UNION ALL SELECT '2026-12-21-120100', 'App\\Database\\Migrations\\AddPaymentModeToInvoices'
  UNION ALL SELECT '2026-12-21-120200', 'App\\Database\\Migrations\\AddInvoiceIdToReceipts'
  UNION ALL SELECT '2026-12-21-120300', 'App\\Database\\Migrations\\AddPaymentModeToPurchases'
  UNION ALL SELECT '2026-12-21-120400', 'App\\Database\\Migrations\\AddPurchaseIdToVendorPayments'
  UNION ALL SELECT '2026-12-21-120500', 'App\\Database\\Migrations\\AddDiscountToInvoiceItems'
  UNION ALL SELECT '2026-12-21-120600', 'App\\Database\\Migrations\\AddPartyTypeToClients'
  UNION ALL SELECT '2026-12-21-120700', 'App\\Database\\Migrations\\CreateSignupCodesTable'
) AS v
CROSS JOIN (SELECT COALESCE(MAX(`batch`), 0) + 1 AS `next_batch` FROM `migrations`) AS m
WHERE NOT EXISTS (SELECT 1 FROM `migrations` x WHERE x.`version` = v.`version`);
