CREATE TABLE IF NOT EXISTS transfer_exceptions (
    origin_client_id INT NOT NULL,
    destination_client_id INT NOT NULL,
    PRIMARY KEY (origin_client_id, destination_client_id)
) ENGINE=InnoDB;

INSERT INTO transfer_exceptions (origin_client_id, destination_client_id)
VALUES (117, 176)
ON DUPLICATE KEY UPDATE destination_client_id = 176;
