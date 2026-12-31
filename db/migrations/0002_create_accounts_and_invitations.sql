-- Darts Master / MySQL 8.4. Appliquer après 0001. Toutes les dates sont en UTC.
-- Les clés de recherche sont calculées par MySQL. Ne pas les fournir en INSERT.
-- Les jetons sont représentés par leur empreinte SHA-256 binaire (32 octets).

CREATE TABLE IF NOT EXISTS accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(254) NOT NULL,
    email_key VARCHAR(254) GENERATED ALWAYS AS (LOWER(TRIM(email))) STORED,
    password_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    role ENUM('player', 'admin') NOT NULL DEFAULT 'player',
    status ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
    email_verified_at DATETIME(6) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    updated_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    last_login_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_accounts_email (email_key),
    UNIQUE KEY uq_accounts_id_email (id, email_key),
    CONSTRAINT ck_accounts_email CHECK (CHAR_LENGTH(email_key) > 0),
    CONSTRAINT ck_accounts_password CHECK (CHAR_LENGTH(password_hash) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci;

CREATE TABLE IF NOT EXISTS account_profiles (
    account_id BIGINT UNSIGNED NOT NULL,
    nickname VARCHAR(20) NOT NULL,
    nickname_key VARCHAR(20) GENERATED ALWAYS AS (LOWER(TRIM(nickname))) STORED,
    nickname_changed_at DATETIME(6) NULL,
    country_code CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL,
    avatar_key VARCHAR(255) NULL,
    visibility ENUM('private', 'friends', 'community') NOT NULL DEFAULT 'private',
    PRIMARY KEY (account_id),
    UNIQUE KEY uq_profiles_nickname (nickname_key),
    CONSTRAINT fk_profiles_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE,
    CONSTRAINT ck_profiles_nickname CHECK (
        CHAR_LENGTH(nickname) BETWEEN 3 AND 20 AND nickname = TRIM(nickname)
    ),
    CONSTRAINT ck_profiles_country CHECK (country_code IS NULL OR country_code REGEXP '^[A-Z]{2}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci;

CREATE TABLE IF NOT EXISTS invitation_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(254) NOT NULL,
    email_key VARCHAR(254) GENERATED ALWAYS AS (LOWER(TRIM(email))) STORED,
    status ENUM('pending', 'accepted', 'rejected') NOT NULL DEFAULT 'pending',
    requested_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    reviewed_at DATETIME(6) NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    pending_slot TINYINT GENERATED ALWAYS AS (IF(status = 'pending', 1, NULL)) VIRTUAL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_requests_pending (email_key, pending_slot),
    UNIQUE KEY uq_requests_id_email (id, email_key),
    KEY ix_requests_queue (status, requested_at),
    CONSTRAINT fk_requests_reviewer FOREIGN KEY (reviewed_by) REFERENCES accounts (id),
    CONSTRAINT ck_requests_email CHECK (CHAR_LENGTH(email_key) > 0),
    CONSTRAINT ck_requests_review CHECK (
        (status = 'pending' AND reviewed_at IS NULL AND reviewed_by IS NULL)
        OR (status IN ('accepted', 'rejected') AND reviewed_at IS NOT NULL
            AND reviewed_at >= requested_at AND reviewed_by IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci;

-- L'invitation initiale est créée séparément, hors du site public.
-- Un renvoi remplace le hash sur la même ligne et actualise sent_at.
-- Avant de réémettre une invitation expirée, la révoquer ou réutiliser sa ligne.
CREATE TABLE IF NOT EXISTS invitations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id BIGINT UNSIGNED NULL,
    email VARCHAR(254) NOT NULL,
    email_key VARCHAR(254) GENERATED ALWAYS AS (LOWER(TRIM(email))) STORED,
    kind ENUM('player', 'bootstrap_admin') NOT NULL DEFAULT 'player',
    invited_by BIGINT UNSIGNED NULL,
    token_hash VARBINARY(32) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    sent_at DATETIME(6) NULL,
    expires_at DATETIME(6) GENERATED ALWAYS AS (sent_at + INTERVAL 7 DAY) STORED,
    revoked_at DATETIME(6) NULL,
    used_at DATETIME(6) NULL,
    accepted_by BIGINT UNSIGNED NULL,
    open_slot TINYINT GENERATED ALWAYS AS (IF(used_at IS NULL AND revoked_at IS NULL, 1, NULL)) VIRTUAL,
    bootstrap_slot TINYINT GENERATED ALWAYS AS (IF(kind = 'bootstrap_admin', 1, NULL)) VIRTUAL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_invitations_token (token_hash),
    UNIQUE KEY uq_invitations_request (request_id),
    UNIQUE KEY uq_invitations_open (email_key, open_slot),
    UNIQUE KEY uq_invitations_bootstrap (bootstrap_slot),
    UNIQUE KEY uq_invitations_accepted_by (accepted_by),
    KEY ix_invitations_expiry (expires_at),
    CONSTRAINT fk_invitations_request FOREIGN KEY (request_id, email_key)
        REFERENCES invitation_requests (id, email_key),
    CONSTRAINT fk_invitations_sender FOREIGN KEY (invited_by) REFERENCES accounts (id),
    CONSTRAINT fk_invitations_recipient FOREIGN KEY (accepted_by, email_key)
        REFERENCES accounts (id, email_key),
    CONSTRAINT ck_invitations_email CHECK (CHAR_LENGTH(email_key) > 0),
    CONSTRAINT ck_invitations_token CHECK (OCTET_LENGTH(token_hash) = 32),
    CONSTRAINT ck_invitations_origin CHECK (
        (kind = 'bootstrap_admin' AND invited_by IS NULL AND request_id IS NULL)
        OR (kind = 'player' AND invited_by IS NOT NULL)
    ),
    CONSTRAINT ck_invitations_sent CHECK (sent_at IS NULL OR sent_at >= created_at),
    CONSTRAINT ck_invitations_revoked CHECK (revoked_at IS NULL OR revoked_at >= created_at),
    CONSTRAINT ck_invitations_use CHECK (
        (used_at IS NULL AND accepted_by IS NULL)
        OR (used_at IS NOT NULL AND accepted_by IS NOT NULL AND revoked_at IS NULL
            AND sent_at IS NOT NULL AND used_at >= sent_at AND used_at < expires_at)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci;

CREATE TABLE IF NOT EXISTS account_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id BIGINT UNSIGNED NOT NULL,
    token_hash VARBINARY(32) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    expires_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sessions_token (token_hash),
    KEY ix_sessions_account (account_id, revoked_at, expires_at),
    KEY ix_sessions_expiry (expires_at),
    CONSTRAINT fk_sessions_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE,
    CONSTRAINT ck_sessions_token CHECK (OCTET_LENGTH(token_hash) = 32),
    CONSTRAINT ck_sessions_dates CHECK (
        expires_at > created_at AND (revoked_at IS NULL OR revoked_at >= created_at)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci;

-- Révoquer le lien précédent, même expiré, avant de créer le suivant.
CREATE TABLE IF NOT EXISTS password_reset_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id BIGINT UNSIGNED NOT NULL,
    token_hash VARBINARY(32) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    expires_at DATETIME(6) NOT NULL,
    used_at DATETIME(6) NULL,
    revoked_at DATETIME(6) NULL,
    open_slot TINYINT GENERATED ALWAYS AS (IF(used_at IS NULL AND revoked_at IS NULL, 1, NULL)) VIRTUAL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_reset_token (token_hash),
    UNIQUE KEY uq_reset_open (account_id, open_slot),
    KEY ix_reset_expiry (expires_at),
    CONSTRAINT fk_reset_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE,
    CONSTRAINT ck_reset_token CHECK (OCTET_LENGTH(token_hash) = 32),
    CONSTRAINT ck_reset_dates CHECK (
        expires_at > created_at AND (revoked_at IS NULL OR revoked_at >= created_at)
        AND (used_at IS NULL OR (revoked_at IS NULL AND used_at >= created_at AND used_at < expires_at))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci;

CREATE TABLE IF NOT EXISTS guest_trials (
    browser_token_hash VARBINARY(32) NOT NULL,
    game_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    started_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    finished_at DATETIME(6) NULL,
    PRIMARY KEY (browser_token_hash),
    UNIQUE KEY uq_trials_game (game_id),
    CONSTRAINT ck_trials_token CHECK (OCTET_LENGTH(browser_token_hash) = 32),
    CONSTRAINT ck_trials_game CHECK (game_id REGEXP '^[0-9a-f]{32}$'),
    CONSTRAINT ck_trials_dates CHECK (finished_at IS NULL OR finished_at >= started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci;

INSERT INTO schema_migrations (version, applied_at)
VALUES ('0002', UTC_TIMESTAMP(6))
ON DUPLICATE KEY UPDATE version = '0002';
