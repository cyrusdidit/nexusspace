SET @top_eight_tip_dismissed_at_sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'users'
          AND column_name = 'top_eight_tip_dismissed_at'
    ),
    'SELECT 1',
    'ALTER TABLE users ADD COLUMN top_eight_tip_dismissed_at DATETIME NULL'
);
PREPARE top_eight_tip_dismissal_migration FROM @top_eight_tip_dismissed_at_sql;
EXECUTE top_eight_tip_dismissal_migration;
DEALLOCATE PREPARE top_eight_tip_dismissal_migration;
