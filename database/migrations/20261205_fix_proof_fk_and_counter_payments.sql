-- 1. A delivery proof is removed together with its order (it used to block deleting the order).
--    (Two statements: MariaDB cannot drop and re-add a same-named constraint in one ALTER.)
ALTER TABLE delivery_proofs DROP FOREIGN KEY fk_proof_order;
ALTER TABLE delivery_proofs
  ADD CONSTRAINT fk_proof_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE;

-- 2. Takeout / dine-in cash orders completed at the counter were left "unpaid", so they were
--    missing from dashboard revenue. Mark the already-completed ones as paid.
UPDATE orders SET payment_status='paid'
WHERE status='completed' AND order_type<>'delivery' AND payment_method='cod' AND payment_status<>'paid';
