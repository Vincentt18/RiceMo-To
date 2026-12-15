-- Staff positions (StaffAccess): a staff account works the kitchen and the counter ('all', every
-- staff account so far), the counter only ('cashier': sales, table bills, handing orders over,
-- cancelling) or the kitchen only ('cook': accepting and cooking orders, sold out). Ignored for
-- other roles.
ALTER TABLE users
  ADD COLUMN staff_position ENUM('all','cashier','cook') NOT NULL DEFAULT 'all' AFTER role;
