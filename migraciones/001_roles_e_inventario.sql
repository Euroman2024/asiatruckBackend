-- ============================================================================
-- 001 · Roles (superadmin) e inventario con kárdex
-- Se aplica a TODAS las bases (Euroman y Asiatruk). Solo AGREGA: no cambia ni
-- borra datos existentes. En Euroman las tablas nuevas quedan vacías porque el
-- módulo de ingresos y egresos está apagado (ver repuestos/empresas.php).
-- ============================================================================

-- Rol nuevo. 'consulta' se mantiene porque Euroman lo usa.
ALTER TABLE usuarios
  MODIFY rol ENUM('superadmin','admin','vendedor','consulta') DEFAULT 'vendedor';

-- Costo promedio ponderado de cada repuesto, SIN IVA (el valor con IVA se calcula)
ALTER TABLE repuestos
  ADD COLUMN IF NOT EXISTS costo DECIMAL(12,4) NOT NULL DEFAULT 0
  COMMENT 'Costo promedio ponderado sin IVA';

-- Numeración correlativa de documentos por prefijo y año (ING-2026-0001, EGR-..., etc.)
CREATE TABLE IF NOT EXISTS inventario_secuencias (
  prefijo VARCHAR(5) NOT NULL,
  anio SMALLINT NOT NULL,
  ultimo INT NOT NULL,
  PRIMARY KEY (prefijo, anio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Cabecera: cada ingreso o egreso es un documento con respaldo, autor y fecha
CREATE TABLE IF NOT EXISTS inventario_documentos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  numero VARCHAR(20) NOT NULL,
  tipo ENUM('saldo_inicial','compra','devolucion_cliente','ajuste_positivo',
            'venta','orden_trabajo','devolucion_proveedor','ajuste_negativo',
            'anulacion') NOT NULL,
  naturaleza ENUM('ingreso','egreso') NOT NULL,
  fecha DATE NOT NULL,
  proveedor_id INT NULL,
  cliente_id INT NULL,
  documento_respaldo VARCHAR(100) NULL COMMENT 'Factura de compra o venta, guía, etc.',
  origen_tipo ENUM('proforma','orden_trabajo') NULL COMMENT 'Documento que generó el egreso automático',
  origen_id INT NULL,
  anula_a_id INT NULL COMMENT 'En una anulación: el documento que revierte',
  observacion TEXT NULL,
  total_costo DECIMAL(14,4) NOT NULL DEFAULT 0,
  estado ENUM('vigente','anulado') NOT NULL DEFAULT 'vigente',
  usuario_id INT NOT NULL,
  usuario_nombre VARCHAR(255) NOT NULL,
  creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  anulado_por_id INT NULL,
  anulado_por_nombre VARCHAR(255) NULL,
  anulado_en TIMESTAMP NULL DEFAULT NULL,
  motivo_anulacion TEXT NULL,
  UNIQUE KEY uq_inventario_documentos_numero (numero),
  KEY idx_inventario_documentos_origen (origen_tipo, origen_id),
  KEY idx_inventario_documentos_fecha (fecha),
  CONSTRAINT fk_invdoc_proveedor FOREIGN KEY (proveedor_id) REFERENCES proveedores (id),
  CONSTRAINT fk_invdoc_anula FOREIGN KEY (anula_a_id) REFERENCES inventario_documentos (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Detalle (kárdex): una línea por producto, con stock y costo antes y después
CREATE TABLE IF NOT EXISTS inventario_movimientos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  documento_id INT NOT NULL,
  repuesto_id INT NOT NULL,
  naturaleza ENUM('ingreso','egreso') NOT NULL,
  cantidad INT NOT NULL,
  costo_unitario DECIMAL(12,4) NOT NULL,
  costo_total DECIMAL(14,4) NOT NULL,
  stock_anterior INT NOT NULL,
  stock_nuevo INT NOT NULL,
  costo_promedio_anterior DECIMAL(12,4) NOT NULL,
  costo_promedio_nuevo DECIMAL(12,4) NOT NULL,
  cantidad_fuera_inventario INT NOT NULL DEFAULT 0
    COMMENT 'Órdenes de trabajo: unidades usadas que no estaban en stock',
  creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_inventario_movimientos_repuesto (repuesto_id, id),
  CONSTRAINT fk_invmov_documento FOREIGN KEY (documento_id) REFERENCES inventario_documentos (id),
  CONSTRAINT fk_invmov_repuesto FOREIGN KEY (repuesto_id) REFERENCES repuestos (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Protección a nivel de base de datos: el historial no se edita ni se borra.
-- Un error se corrige con una anulación (documento contrario), nunca tocando lo registrado.
DROP TRIGGER IF EXISTS tr_inv_movimientos_no_update;
DROP TRIGGER IF EXISTS tr_inv_movimientos_no_delete;
DROP TRIGGER IF EXISTS tr_inv_documentos_no_delete;
DROP TRIGGER IF EXISTS tr_inv_documentos_solo_anular;

DELIMITER $$

CREATE TRIGGER tr_inv_movimientos_no_update BEFORE UPDATE ON inventario_movimientos
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de inventario no se modifican: se anulan con un documento contrario';
END$$

CREATE TRIGGER tr_inv_movimientos_no_delete BEFORE DELETE ON inventario_movimientos
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de inventario no se borran: se anulan con un documento contrario';
END$$

CREATE TRIGGER tr_inv_documentos_no_delete BEFORE DELETE ON inventario_documentos
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los documentos de inventario no se borran: se anulan';
END$$

-- De un documento solo puede cambiar su estado a "anulado" (con quién, cuándo y por qué)
CREATE TRIGGER tr_inv_documentos_solo_anular BEFORE UPDATE ON inventario_documentos
FOR EACH ROW
BEGIN
  IF NOT (OLD.estado = 'vigente' AND NEW.estado = 'anulado'
          AND NEW.numero <=> OLD.numero AND NEW.tipo <=> OLD.tipo
          AND NEW.naturaleza <=> OLD.naturaleza AND NEW.fecha <=> OLD.fecha
          AND NEW.total_costo <=> OLD.total_costo AND NEW.origen_id <=> OLD.origen_id
          AND NEW.documento_respaldo <=> OLD.documento_respaldo) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Un documento de inventario solo puede anularse; no se modifica';
  END IF;
END$$

DELIMITER ;
