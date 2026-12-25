-- One-time role promotion for the existing SBG Super Admin account.
-- Back up sbg_portfolio before running this migration.
-- Safe to run more than once; it does not modify passwords or attendee/member records.

START TRANSACTION;

UPDATE users
SET role = 'super_admin'
WHERE LOWER(email) = LOWER('admin@sbg.bzu');

-- Verify this returns exactly one row and role = super_admin before considering
-- the migration complete. If it returns no row, ROLLBACK and inspect users.
SELECT id, email, role
FROM users
WHERE LOWER(email) = LOWER('admin@sbg.bzu');

COMMIT;
