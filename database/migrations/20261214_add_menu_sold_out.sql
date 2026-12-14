-- The kitchen can mark a dish sold out from the kitchen board. It stays sold out until this time
-- (the store's next opening), then it is back on the menu automatically. NULL: not sold out.
ALTER TABLE menu_items
  ADD COLUMN sold_out_until DATETIME NULL AFTER is_available;
