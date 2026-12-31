CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(32) NOT NULL,
    applied_at DATETIME(6) NOT NULL,
    PRIMARY KEY (version)
) ENGINE=InnoDB;

INSERT INTO schema_migrations (version, applied_at)
VALUES ('0001', UTC_TIMESTAMP(6))
ON DUPLICATE KEY UPDATE version = '0001';
