-- Two-level admin migration for sbg_portfolio.
-- Back up the database before running this script.
-- This changes only the role of the confirmed existing Super Admin account.
START TRANSACTION;
UPDATE users
SET role = 'super_admin'
WHERE LOWER(email) = LOWER('admin@sbg.bzu');
SELECT id, email, role FROM users WHERE LOWER(email) = LOWER('admin@sbg.bzu');
COMMIT;

-- Confirm the SELECT result shows exactly one row with role = super_admin.
-- If no row is returned, stop and inspect users before proceeding.
