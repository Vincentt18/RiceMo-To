ALTER TABLE store_settings
  ADD COLUMN contact_phone VARCHAR(32) NOT NULL DEFAULT '0917 000 0000' AFTER address,
  ADD COLUMN contact_email VARCHAR(190) NOT NULL DEFAULT 'ricemoto.store@gmail.com' AFTER contact_phone,
  ADD COLUMN business_hours VARCHAR(120) NOT NULL DEFAULT 'Daily · 10:00 AM – 10:00 PM' AFTER contact_email;
