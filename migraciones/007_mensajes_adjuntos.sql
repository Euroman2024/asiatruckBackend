-- ============================================================================
-- 007 · Archivos adjuntos en los mensajes internos (PDF, imágenes, Excel, Word)
-- Se aplica a TODAS las bases (solo agrega una tabla). Requiere la 006.
--
-- El archivo se guarda en la base (no en una carpeta del servidor): así entra en
-- los respaldos de la base y solo se descarga a través de api_mensajes.php, que
-- revisa que quien lo pide participe en la conversación.
-- Un mensaje tiene como máximo un archivo; igual que los mensajes, no se edita ni se borra.
-- ============================================================================

CREATE TABLE IF NOT EXISTS mensajes_adjuntos (
  mensaje_id BIGINT NOT NULL,
  nombre VARCHAR(255) NOT NULL COMMENT 'Nombre original del archivo',
  tipo_mime VARCHAR(100) NOT NULL,
  tamano INT NOT NULL COMMENT 'Bytes (máximo 10 MB, lo controla la API)',
  contenido LONGBLOB NOT NULL,
  PRIMARY KEY (mensaje_id),
  CONSTRAINT fk_adjunto_mensaje FOREIGN KEY (mensaje_id) REFERENCES mensajes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='Archivo adjunto de un mensaje (no se edita ni se borra)';

DROP TRIGGER IF EXISTS tr_adjuntos_no_update;
DROP TRIGGER IF EXISTS tr_adjuntos_no_delete;

DELIMITER $$

CREATE TRIGGER tr_adjuntos_no_update BEFORE UPDATE ON mensajes_adjuntos
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los archivos de los mensajes no se modifican';
END$$

CREATE TRIGGER tr_adjuntos_no_delete BEFORE DELETE ON mensajes_adjuntos
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los archivos de los mensajes no se borran';
END$$

DELIMITER ;
