-- Fecha en que el miembro realizó el pago (distinta de pagos.fecha = registro en sistema)
ALTER TABLE pagos
  ADD COLUMN fecha_pago DATE NULL AFTER fecha;

UPDATE pagos SET fecha_pago = DATE(fecha) WHERE fecha_pago IS NULL;