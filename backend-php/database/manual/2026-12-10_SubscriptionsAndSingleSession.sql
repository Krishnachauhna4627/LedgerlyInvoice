-- Plain-SQL version of the four 2026-12-10 migrations in app/Database/Migrations:
--   2026-12-10-120000_CreatePlansTable
--   2026-12-10-120100_CreateSubscriptionsTable
--   2026-12-10-120200_CreateSubscriptionPaymentsTable
--   2026-12-10-130000_AddSessionIdToUsers
-- for servers without SSH: run it once in phpMyAdmin (SQL tab) on the app's database.
-- Do NOT run it if 'php spark migrate' already applied these migrations (check the migrations table).
-- Needs the 2026-11-26 migrations first (users.token_version must exist).

-- 1. Plans. Prices are in INR and include GST.
CREATE TABLE IF NOT EXISTS `plans` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(30) NOT NULL,
  `name` VARCHAR(60) NOT NULL,
  `price` DECIMAL(10,2) NOT NULL DEFAULT 0,
  `duration_months` INT UNSIGNED NOT NULL DEFAULT 0,
  `can_export` TINYINT(1) NOT NULL DEFAULT 0,
  `is_purchasable` TINYINT(1) NOT NULL DEFAULT 0,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `plans_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- INSERT IGNORE: skips plans that already exist (code is unique).
INSERT IGNORE INTO `plans` (`code`, `name`, `price`, `duration_months`, `can_export`, `is_purchasable`, `sort_order`) VALUES
('trial',       'Free trial', 0,   1,  1, 0, 0),
('free',        'Free',       0,   0,  0, 0, 1),
('monthly',     '1 Month',    49,  1,  1, 1, 2),
('half_yearly', '6 Months',   269, 6,  1, 1, 3),
('yearly',      '1 Year',     499, 12, 1, 1, 4);

-- 2. Subscriptions: a company's plan periods. starts_at / ends_at are UTC; ends_at NULL never ends.
CREATE TABLE IF NOT EXISTS `subscriptions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `plan_id` INT UNSIGNED NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'active',
  `starts_at` DATETIME NOT NULL,
  `ends_at` DATETIME NULL,
  `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `subscriptions_company_id_ends_at_index` (`company_id`, `ends_at`),
  KEY `subscriptions_plan_id_index` (`plan_id`),
  CONSTRAINT `subscriptions_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `subscriptions_plan_id_foreign` FOREIGN KEY (`plan_id`) REFERENCES `plans` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Subscription payments. amount includes GST; gst_amount is the GST part of it.
CREATE TABLE IF NOT EXISTS `subscription_payments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `plan_id` INT UNSIGNED NOT NULL,
  `subscription_id` INT UNSIGNED NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `gst_amount` DECIMAL(10,2) NOT NULL DEFAULT 0,
  `currency` CHAR(3) NOT NULL DEFAULT 'INR',
  `status` VARCHAR(20) NOT NULL DEFAULT 'created',
  `gateway` VARCHAR(30) NULL,
  `gateway_order_id` VARCHAR(100) NULL,
  `gateway_payment_id` VARCHAR(100) NULL,
  `paid_at` DATETIME NULL,
  `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `subscription_payments_company_id_index` (`company_id`),
  KEY `subscription_payments_plan_id_index` (`plan_id`),
  KEY `subscription_payments_subscription_id_index` (`subscription_id`),
  UNIQUE KEY `subscription_payments_gateway_gateway_order_id_unique` (`gateway`, `gateway_order_id`),
  UNIQUE KEY `subscription_payments_gateway_gateway_payment_id_unique` (`gateway`, `gateway_payment_id`),
  CONSTRAINT `subscription_payments_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `subscription_payments_plan_id_foreign` FOREIGN KEY (`plan_id`) REFERENCES `plans` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `subscription_payments_subscription_id_foreign` FOREIGN KEY (`subscription_id`) REFERENCES `subscriptions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. One device at a time: the latest login's session id. NULL accepts any token until the user's next login.
--    (Fails with "Duplicate column name" if the column is already there; then skip this statement.)
ALTER TABLE `users`
  ADD COLUMN `session_id` CHAR(32) NULL AFTER `token_version`;

-- 5. Record them as applied, so 'php spark migrate' won't try to run them again later.
INSERT INTO `migrations` (`version`, `class`, `group`, `namespace`, `time`, `batch`)
SELECT v.`version`, v.`class`, 'default', 'App', UNIX_TIMESTAMP(), m.`next_batch`
FROM (
  SELECT '2026-12-10-120000' AS `version`, 'App\\Database\\Migrations\\CreatePlansTable' AS `class`
  UNION ALL SELECT '2026-12-10-120100', 'App\\Database\\Migrations\\CreateSubscriptionsTable'
  UNION ALL SELECT '2026-12-10-120200', 'App\\Database\\Migrations\\CreateSubscriptionPaymentsTable'
  UNION ALL SELECT '2026-12-10-130000', 'App\\Database\\Migrations\\AddSessionIdToUsers'
) AS v
CROSS JOIN (SELECT COALESCE(MAX(`batch`), 0) + 1 AS `next_batch` FROM `migrations`) AS m
WHERE NOT EXISTS (SELECT 1 FROM `migrations` x WHERE x.`version` = v.`version`);
