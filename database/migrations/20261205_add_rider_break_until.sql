-- A rider on a break is not offered new deliveries until this time; then they are Online again automatically.
ALTER TABLE users
  ADD COLUMN rider_break_until DATETIME NULL AFTER rider_online;
