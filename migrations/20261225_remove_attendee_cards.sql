-- SBG BZU: remove attendee-card-only database objects.
-- Run once after deploying the attendee-card removal.
-- This does NOT delete event_signups, attendee check-in data, verified attendee
-- records, attendee IDs, or attendee_email_logs.

DROP TABLE IF EXISTS attendee_card_requests;

SET @has_attendee_name_column = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'attendee_eligibility'
      AND COLUMN_NAME = 'attendee_name'
);

SET @remove_attendee_name_sql = IF(
    @has_attendee_name_column > 0,
    'ALTER TABLE attendee_eligibility DROP COLUMN attendee_name',
    'SELECT ''attendee_name column already absent'' AS migration_status'
);

PREPARE remove_attendee_name_stmt FROM @remove_attendee_name_sql;
EXECUTE remove_attendee_name_stmt;
DEALLOCATE PREPARE remove_attendee_name_stmt;
