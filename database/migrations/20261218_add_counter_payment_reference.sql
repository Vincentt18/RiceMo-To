-- Payments taken at the counter (POS sales and QR table bills, CounterPayment): orders.paid_via
-- says how ('cash' or 'gcash'; PayMongo uses the same column for online payments), and this holds
-- the GCash reference number the cashier typed, if any, for matching against the GCash account.
ALTER TABLE orders
  ADD COLUMN counter_reference VARCHAR(40) NULL AFTER paid_at;
