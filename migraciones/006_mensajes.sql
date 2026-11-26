-- ============================================================================
-- 006 · Mensajes internos entre usuarios (chat de usuario a usuario)
-- Se aplica a TODAS las bases (solo agrega tablas). Cada empresa guarda sus
-- mensajes en su propia base, así que nunca se mezclan. Se usa solo donde el
-- módulo 'mensajes' esté encendido (empresas.php).
--
--   conversaciones    una por cada pareja de usuarios (A↔B es la misma que B↔A)
--   mensajes          lo que se escribe; puede llevar un documento vinculado
--   mensajes_leidos   hasta qué mensaje leyó cada usuario (no leídos y ✓✓)
--
-- Los mensajes no se editan ni se borran (los triggers lo impiden), igual que el kárdex.
-- ============================================================================

CREATE TABLE IF NOT EXISTS conversaciones (
  id INT NOT NULL AUTO_INCREMENT,
  -- La pareja se guarda siempre ordenada (menor, mayor): así no puede haber dos chats entre los mismos usuarios
  usuario_menor_id INT NOT NULL,
  usuario_mayor_id INT NOT NULL,
  creada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Copia del último mensaje, para listar y ordenar los chats sin recorrer todos los mensajes
  ultimo_mensaje_id BIGINT NULL,
  ultimo_mensaje_en DATETIME(3) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_conversacion_pareja (usuario_menor_id, usuario_mayor_id),
  KEY idx_conversacion_mayor (usuario_mayor_id),
  KEY idx_conversacion_reciente (ultimo_mensaje_en),
  CONSTRAINT fk_conversacion_menor FOREIGN KEY (usuario_menor_id) REFERENCES usuarios (id),
  CONSTRAINT fk_conversacion_mayor FOREIGN KEY (usuario_mayor_id) REFERENCES usuarios (id),
  CONSTRAINT ck_conversacion_pareja CHECK (usuario_menor_id < usuario_mayor_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='Chat entre dos usuarios de la empresa';

CREATE TABLE IF NOT EXISTS mensajes (
  id BIGINT NOT NULL AUTO_INCREMENT,
  conversacion_id INT NOT NULL,
  remitente_id INT NOT NULL,
  texto TEXT NOT NULL COMMENT 'Hasta 2000 caracteres (lo controla la API)',
  -- Documento vinculado (opcional): el chat lo muestra como tarjeta con enlace
  referencia_tipo ENUM('proforma', 'orden_trabajo', 'repuesto') NULL,
  referencia_id INT NULL,
  enviado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY idx_mensajes_conversacion (conversacion_id, id),
  KEY idx_mensajes_remitente (remitente_id),
  CONSTRAINT fk_mensaje_conversacion FOREIGN KEY (conversacion_id) REFERENCES conversaciones (id),
  CONSTRAINT fk_mensaje_remitente FOREIGN KEY (remitente_id) REFERENCES usuarios (id),
  CONSTRAINT ck_mensaje_referencia CHECK ((referencia_tipo IS NULL) = (referencia_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='Mensajes del chat interno (no se editan ni se borran)';

CREATE TABLE IF NOT EXISTS mensajes_leidos (
  conversacion_id INT NOT NULL,
  usuario_id INT NOT NULL,
  ultimo_leido_id BIGINT NOT NULL DEFAULT 0 COMMENT 'Id del último mensaje que este usuario vio en la conversación',
  leido_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (conversacion_id, usuario_id),
  KEY idx_leidos_usuario (usuario_id),
  CONSTRAINT fk_leido_conversacion FOREIGN KEY (conversacion_id) REFERENCES conversaciones (id),
  CONSTRAINT fk_leido_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='Hasta dónde leyó cada usuario cada conversación';

-- Protección a nivel de base de datos: lo enviado queda como se envió
DROP TRIGGER IF EXISTS tr_mensajes_no_update;
DROP TRIGGER IF EXISTS tr_mensajes_no_delete;

DELIMITER $$

CREATE TRIGGER tr_mensajes_no_update BEFORE UPDATE ON mensajes
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los mensajes no se modifican';
END$$

CREATE TRIGGER tr_mensajes_no_delete BEFORE DELETE ON mensajes
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los mensajes no se borran';
END$$

DELIMITER ;
