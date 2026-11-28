-- ========================================
-- 润知云业务系统 - 数据库初始化脚本
-- 兼容版本: MySQL 5.5 / 5.6 / 5.7 / 8.0
-- 字符集: utf8mb4 | 排序规则: utf8mb4_unicode_ci
-- ========================================

-- 🔧 兼容性设置（确保在所有版本中正确执行）
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ========================================
-- 📦 核心表（无外键依赖，优先创建）
-- ========================================

-- 1. 用户表 `users`
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `username` VARCHAR(50) NOT NULL,
  `email` VARCHAR(100) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `points` INT DEFAULT 0,
  `created_at` DATETIME DEFAULT NULL,
  `last_login` DATETIME DEFAULT NULL,
  `is_admin` TINYINT(1) DEFAULT 0,
  `is_banned` TINYINT(1) DEFAULT 0,
  `avatar` VARCHAR(500) DEFAULT NULL,
  UNIQUE KEY `uk_username` (`username`),
  UNIQUE KEY `uk_email` (`email`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. 产品表 `products`
CREATE TABLE IF NOT EXISTS `products` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL,
  `description` TEXT,
  `price_points` INT NOT NULL,
  `duration_days` INT NOT NULL,
  `is_active` TINYINT(1) DEFAULT 1,
  `created_at` DATETIME DEFAULT NULL,
  KEY `idx_is_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. 公告表 `announcements`
CREATE TABLE IF NOT EXISTS `announcements` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `title` VARCHAR(200) NOT NULL,
  `content` TEXT NOT NULL,
  `is_active` TINYINT(1) DEFAULT 1,
  `created_at` DATETIME DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  KEY `idx_is_active` (`is_active`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. 下载文件表 `download_files`
CREATE TABLE IF NOT EXISTS `download_files` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `title` VARCHAR(200) NOT NULL,
  `description` TEXT,
  `file_path` VARCHAR(500) NOT NULL,
  `file_size` VARCHAR(50) NOT NULL,
  `version` VARCHAR(50) NOT NULL,
  `category` VARCHAR(50) NOT NULL,
  `download_count` INT DEFAULT 0,
  `is_active` TINYINT(1) DEFAULT 1,
  `created_at` DATETIME DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  KEY `idx_category` (`category`),
  KEY `idx_is_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. 优惠码表 `discount_codes`
CREATE TABLE IF NOT EXISTS `discount_codes` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `code` VARCHAR(50) NOT NULL,
  `points_value` INT NOT NULL,
  `is_used` TINYINT(1) DEFAULT 0,
  `used_by` INT UNSIGNED DEFAULT NULL,
  `used_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME DEFAULT NULL,
  `expires_at` DATETIME DEFAULT NULL,
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_is_used` (`is_used`),
  KEY `idx_expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. 首页配置表 `homepage_hero`
CREATE TABLE IF NOT EXISTS `homepage_hero` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `image_path` VARCHAR(500) NOT NULL DEFAULT 'assets/default-hero.jpg',
  `video_path` VARCHAR(500) DEFAULT NULL,
  `global_logo_path` VARCHAR(500) DEFAULT NULL,
  `custom_bg_path` VARCHAR(500) DEFAULT NULL,
  `title` VARCHAR(200) NOT NULL DEFAULT '润知云业务系统',
  `subtitle` VARCHAR(500) NOT NULL DEFAULT '提供极致体验的企业上云服务...',
  `button_text` VARCHAR(100) NOT NULL DEFAULT '立即体验',
  `button_link` VARCHAR(500) NOT NULL DEFAULT '#products',
  `is_active` TINYINT(1) DEFAULT 1,
  `maintenance_mode` TINYINT(1) DEFAULT 0,
  `created_at` DATETIME DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. 导航链接表 `navigation_links`
CREATE TABLE IF NOT EXISTS `navigation_links` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `label` VARCHAR(100) NOT NULL,
  `url` VARCHAR(500) NOT NULL,
  `sort_order` INT DEFAULT 0,
  `is_active` TINYINT(1) DEFAULT 1,
  `created_at` DATETIME DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  KEY `idx_sort_order` (`sort_order`),
  KEY `idx_is_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. 站点页面表 `site_pages`（隐私政策/服务条款）
CREATE TABLE IF NOT EXISTS `site_pages` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `page_key` VARCHAR(50) NOT NULL,
  `title` VARCHAR(200) NOT NULL,
  `content` LONGTEXT NOT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME DEFAULT NULL,
  UNIQUE KEY `uk_page_key` (`page_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. 系统设置表 `settings`
CREATE TABLE IF NOT EXISTS `settings` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `setting_key` VARCHAR(50) NOT NULL,
  `setting_value` TEXT NOT NULL,
  `description` VARCHAR(500) DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  UNIQUE KEY `uk_setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ========================================
-- 🔗 依赖表（含外键，后创建）
-- ========================================

-- 10. 积分日志表 `points_log`
CREATE TABLE IF NOT EXISTS `points_log` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `points_change` INT NOT NULL,
  `reason` VARCHAR(100) NOT NULL,
  `created_at` DATETIME DEFAULT NULL,
  KEY `idx_user_created` (`user_id`, `created_at`),
  CONSTRAINT `fk_points_log_user` 
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) 
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. 签到记录表 `sign_ins`
CREATE TABLE IF NOT EXISTS `sign_ins` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `sign_date` DATE NOT NULL,
  `points_awarded` INT NOT NULL,
  `created_at` DATETIME DEFAULT NULL,
  UNIQUE KEY `uk_user_date` (`user_id`, `sign_date`),
  KEY `idx_sign_date` (`sign_date`),
  CONSTRAINT `fk_sign_ins_user` 
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) 
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. 订单表 `orders`
CREATE TABLE IF NOT EXISTS `orders` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `points_used` INT NOT NULL,
  `status` ENUM('pending', 'completed', 'cancelled') NOT NULL DEFAULT 'pending',
  `created_at` DATETIME DEFAULT NULL,
  KEY `idx_user_status` (`user_id`, `status`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `fk_orders_user` 
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) 
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_orders_product` 
    FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) 
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 🔧 恢复外键检查
SET FOREIGN_KEY_CHECKS = 1;

-- ========================================
-- 📋 兼容性说明
-- ========================================
-- ✅ 所有字段名使用反引号 ` 包裹，避免 MySQL 8.0 保留字冲突
-- ✅ 使用 INT UNSIGNED 替代 INT，明确无符号整数，兼容所有版本
-- ✅ TINYINT(1) 明确布尔类型，避免版本差异
-- ✅ 外键约束使用标准语法，兼容 5.5+
-- ✅ 字符集统一使用 utf8mb4_unicode_ci，5.5+ 均支持
-- ✅ 索引命名使用标准前缀 (uk_=unique, idx_=index, fk_=foreign key)
-- ✅ 避免使用 MySQL 8.0 新增保留字作为字段名
-- ========================================