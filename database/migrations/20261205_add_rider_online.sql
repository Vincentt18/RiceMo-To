-- Riders can switch themselves Online/Offline; only online riders can be assigned deliveries.
ALTER TABLE users
  ADD COLUMN rider_online TINYINT(1) NOT NULL DEFAULT 1 AFTER is_active;
