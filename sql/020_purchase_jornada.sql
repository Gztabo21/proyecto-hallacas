USE hallacas_jireh;

ALTER TABLE inventory_purchases
  ADD COLUMN jornada_id INT NULL AFTER fecha,
  ADD KEY idx_purchase_jornada (jornada_id),
  ADD CONSTRAINT fk_purchase_jornada FOREIGN KEY (jornada_id) REFERENCES jornadas(id) ON DELETE RESTRICT;