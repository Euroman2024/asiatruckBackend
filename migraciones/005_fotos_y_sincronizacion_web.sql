-- ============================================================================
-- 005 · Fotos de repuestos y estado de sincronización con la página web
-- Se aplica a TODAS las bases (solo agrega columnas). En Euroman quedan sin uso
-- porque el módulo 'pagina_web' está apagado.
-- ============================================================================

ALTER TABLE repuestos
  ADD COLUMN IF NOT EXISTS imagenes LONGTEXT NULL
    COMMENT 'Fotos del repuesto: arreglo JSON de imágenes (data URL)',
  ADD COLUMN IF NOT EXISTS web_sincronizado_en DATETIME NULL
    COMMENT 'Última vez que se envió con éxito a la página web',
  ADD COLUMN IF NOT EXISTS web_error VARCHAR(500) NULL
    COMMENT 'Último error al enviar a la página web (NULL si salió bien)';
