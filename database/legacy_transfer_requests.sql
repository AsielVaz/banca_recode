CREATE TABLE IF NOT EXISTS legacy_transfer_requests (
    origin_client_id INT NOT NULL,
    request_key BINARY(32) NOT NULL,
    payload_hash BINARY(32) NOT NULL,
    PRIMARY KEY (origin_client_id, request_key)
) ENGINE=InnoDB;
