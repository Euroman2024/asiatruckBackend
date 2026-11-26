-- ============================================================================
-- 003 · Marcas de camión y su relación con los repuestos
-- Se aplica a TODAS las bases (solo agrega tablas). En Euroman quedan vacías y
-- sin uso porque el módulo 'marcas' está apagado (ver repuestos/empresas.php).
-- ============================================================================

CREATE TABLE IF NOT EXISTS marcas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(100) NOT NULL,
  estado ENUM('activo','inactivo') NOT NULL DEFAULT 'activo',
  fecha_registro TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_marcas_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Un repuesto puede servir para varias marcas (igual que en la página web)
CREATE TABLE IF NOT EXISTS repuesto_marcas (
  repuesto_id INT NOT NULL,
  marca_id INT NOT NULL,
  PRIMARY KEY (repuesto_id, marca_id),
  KEY idx_repuesto_marcas_marca (marca_id),
  CONSTRAINT fk_repmarca_repuesto FOREIGN KEY (repuesto_id) REFERENCES repuestos (id) ON DELETE CASCADE,
  CONSTRAINT fk_repmarca_marca FOREIGN KEY (marca_id) REFERENCES marcas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
