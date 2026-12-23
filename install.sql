CREATE TABLE IF NOT EXISTS `mac_wnpay_order_product` (
    `order_code` VARCHAR(30) NOT NULL,
    `product_id` VARCHAR(24) NOT NULL,
    PRIMARY KEY (`order_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
