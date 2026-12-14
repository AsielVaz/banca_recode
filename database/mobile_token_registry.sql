CREATE TABLE IF NOT EXISTS mobile_token_registry (
    token_hash BINARY(32) NOT NULL,
    issued_on DATE NOT NULL,
    PRIMARY KEY (token_hash),
    INDEX idx_mobile_token_issued_on (issued_on)
) ENGINE=InnoDB;
