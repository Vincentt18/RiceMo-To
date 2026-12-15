-- Add-ons (an extra egg, iced tea …) can be marked sold out from the kitchen board too, until the
-- store next opens, like dishes (menu_items.sold_out_until). NULL: not sold out.
ALTER TABLE addons
  ADD COLUMN sold_out_until DATETIME NULL AFTER is_available;
