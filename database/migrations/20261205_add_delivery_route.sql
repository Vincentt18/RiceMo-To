-- Road route saved when a delivery order is placed, so riders and customers see the same line
-- the delivery fee was based on: {"path":[[lat,lng],...] or null when estimated,"minutes":n}.
ALTER TABLE orders
  ADD COLUMN delivery_route_json TEXT NULL AFTER delivery_distance_km;
