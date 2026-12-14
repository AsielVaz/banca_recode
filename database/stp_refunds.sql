CREATE TABLE IF NOT EXISTS stp_refunds (
    withdrawal_id BIGINT UNSIGNED NOT NULL,
    client_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NOT NULL,
    capture_id BIGINT UNSIGNED NOT NULL,
    folio VARCHAR(32) NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    reason TEXT NOT NULL,
    refunded_at DATETIME NOT NULL,
    receipt_sent_at DATETIME DEFAULT NULL,
    receipt_retry_at DATETIME NOT NULL,
    PRIMARY KEY (withdrawal_id),
    KEY idx_stp_refunds_receipt (receipt_sent_at, receipt_retry_at, withdrawal_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
