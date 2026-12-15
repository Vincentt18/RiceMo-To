-- Auto-print on the kitchen board: when a kitchen device printed the order's ticket. A device
-- claims the ticket by setting this (only if empty), so two devices never print the same order.
ALTER TABLE orders
  ADD COLUMN kitchen_ticket_printed_at DATETIME NULL AFTER confirmed_at;
