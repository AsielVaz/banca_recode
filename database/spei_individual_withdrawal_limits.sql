CREATE TABLE IF NOT EXISTS spei_individual_withdrawal_limits (
    client_id BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    account_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    amount_cents INT UNSIGNED NOT NULL,
    withdrawal_day DATE NOT NULL,
    PRIMARY KEY (client_id, reference),
    INDEX idx_spei_individual_account_day (account_key, withdrawal_day)
) ENGINE=InnoDB;
