CREATE TABLE IF NOT EXISTS mobile_transfer_replays (
    origin_client_id INT NOT NULL,
    request_hash BINARY(32) NOT NULL,
    recorded_at DATETIME NOT NULL,
    PRIMARY KEY (origin_client_id, request_hash)
) ENGINE=InnoDB;
