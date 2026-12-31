-- MySQL 8.4, après 0002. Vérifier que invitation_requests est vide avant le premier import.
-- Une ligne héritée sans prénom ferait échouer l'ALTER atomique. Ne pas inventer de prénom.
SET @migration_0003 = IF(
    EXISTS (SELECT 1 FROM schema_migrations WHERE version = '0003'),
    'SELECT ''0003'' AS already_applied',
    'ALTER TABLE invitation_requests
        ADD COLUMN first_name VARCHAR(80) NOT NULL,
        ADD COLUMN message VARCHAR(500) NULL,
        ADD CONSTRAINT ck_requests_first_name CHECK (first_name REGEXP ''[^[:space:]]'')'
);
PREPARE apply_0003 FROM @migration_0003;
EXECUTE apply_0003;
DEALLOCATE PREPARE apply_0003;

-- Ne pas marquer la migration comme appliquée si le client continue après une erreur.
INSERT INTO schema_migrations (version, applied_at)
SELECT '0003', UTC_TIMESTAMP(6)
WHERE EXISTS (
    SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invitation_requests'
        AND CONSTRAINT_NAME = 'ck_requests_first_name' AND ENFORCED = 'YES'
)
ON DUPLICATE KEY UPDATE version = '0003';
