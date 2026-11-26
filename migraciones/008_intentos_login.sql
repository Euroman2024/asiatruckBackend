-- ============================================================================
-- 008 · Límite de intentos de inicio de sesión (contra adivinar contraseñas)
-- Se aplica a TODAS las bases (solo agrega una tabla).
--
-- api_auth.php guarda cada intento FALLIDO y bloquea por 15 minutos:
--   - un correo con 5 fallos seguidos (aunque vengan de distintas máquinas)
--   - una dirección IP con 20 fallos (aunque pruebe distintos correos)
-- Un inicio de sesión correcto borra los fallos de ese correo.
-- ============================================================================

CREATE TABLE IF NOT EXISTS intentos_login (
  id BIGINT NOT NULL AUTO_INCREMENT,
  email VARCHAR(255) NOT NULL,
  ip VARCHAR(45) NOT NULL,
  intentado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_intentos_email (email, intentado_en),
  KEY idx_intentos_ip (ip, intentado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='Intentos fallidos de inicio de sesión (se limpian solos)';
