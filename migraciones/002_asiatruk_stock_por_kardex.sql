-- ============================================================================
-- 002 · SOLO para la base de Asiatruk (módulo de ingresos y egresos activo)
-- ============================================================================

-- Este trigger descontaba stock apenas se agregaba un repuesto a una proforma
-- (aunque fuera solo una cotización). En Asiatruk el stock baja únicamente con
-- un egreso del kárdex, al pasar la proforma a "facturada".
-- En Euroman NO se aplica: sigue funcionando como siempre.
DROP TRIGGER IF EXISTS tr_movimiento_stock_insert;

-- El administrador provisional pasa a superadmin (puede administrar usuarios)
UPDATE usuarios SET rol = 'superadmin' WHERE email = 'admin@gmail.com';
