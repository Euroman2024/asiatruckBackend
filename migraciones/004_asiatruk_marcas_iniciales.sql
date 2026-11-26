-- ============================================================================
-- 004 · SOLO para la base de Asiatruk: las mismas marcas que tiene la página web,
-- escritas igual, para que al sincronizar los repuestos coincidan.
-- Se pueden agregar más desde el formulario de repuestos.
-- ============================================================================
INSERT IGNORE INTO marcas (nombre) VALUES
  ('Foton'), ('JAC'), ('Dongfeng Truck'), ('Faw'),
  ('Higer'), ('KingLong'), ('Shacman'), ('Weichai');
