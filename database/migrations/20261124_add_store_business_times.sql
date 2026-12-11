ALTER TABLE store_settings
  ADD COLUMN open_time TIME NOT NULL DEFAULT '10:00:00' AFTER business_hours,
  ADD COLUMN close_time TIME NOT NULL DEFAULT '22:00:00' AFTER open_time;

UPDATE store_settings
SET open_time = COALESCE(open_time, '10:00:00'),
    close_time = COALESCE(close_time, '22:00:00'),
    business_hours = CASE
        WHEN open_time IS NOT NULL AND close_time IS NOT NULL THEN
            CONCAT('Daily · ', TIME_FORMAT(open_time, '%h:%i %p'), ' – ', TIME_FORMAT(close_time, '%h:%i %p'))
        ELSE business_hours
    END
WHERE id = 1;
