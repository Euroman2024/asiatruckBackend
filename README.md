# Asiatruk — Backend del sistema de proformas

API en PHP + MySQL del sistema de proformas, órdenes de trabajo, inventario (kárdex) y mensajes internos de Asiatruk.
El frontend está en el repositorio `asiatruckFrontend`.

## Requisitos

- PHP 8.x con `mysqli`, `mbstring`, `fileinfo` y `openssl`
- MySQL / MariaDB
- Apache con `mod_rewrite`/`mod_alias` y `AllowOverride All` (las reglas de seguridad están en `.htaccess`)
- Composer

## Instalación

```bash
git clone https://github.com/Euroman2024/asiatruckBackend.git asiatruck
cd asiatruck
composer install --no-dev
```

### Archivos de configuración (no están en git)

Copia cada plantilla y complétala:

| Plantilla | Archivo real | Contenido |
|---|---|---|
| `repuestos/secreto_jwt.example.php` | `repuestos/secreto_jwt.php` | Clave para firmar las sesiones (mín. 32 caracteres) |
| `repuestos/correo_empresas.example.php` | `repuestos/correo_empresas.php` | Cuenta de Gmail para enviar proformas |
| `repuestos/pagina_web.example.php` | `repuestos/pagina_web.php` | URL y clave de sincronización con la página web (opcional) |

Genera la clave de sesión con:

```bash
php -r "echo bin2hex(random_bytes(32));"
```

En `repuestos/configuracion.php` pon la dirección del frontend en `origenes_permitidos`
(o usa la variable de entorno `CORS_ORIGINS`). Vacío solo sirve para desarrollo.

### Base de datos

La conexión usa las variables de entorno `DB_HOST`, `DB_USER`, `DB_PASS` y `DB_NAME` (por defecto `localhost` / `root` /
sin clave / `sistema_proformas_asiatruk`, solo para desarrollo). En producción crea un usuario solo para esta base:

```sql
CREATE USER 'asiatruk_app'@'localhost' IDENTIFIED BY 'una-clave-larga';
GRANT SELECT, INSERT, UPDATE, DELETE ON sistema_proformas_asiatruk.* TO 'asiatruk_app'@'localhost';
```

Para pasar la base de un equipo a otro usa siempre `--hex-blob` (los adjuntos y fotos se guardan como binario):

```bash
mysqldump --hex-blob --routines --triggers sistema_proformas_asiatruk > respaldo.sql
```

Los cambios de estructura están en `migraciones/` y se aplican en orden (001 → 008).
Una base copiada de otra instalación ya los tiene.

## Seguridad

- Todas las APIs exigen sesión (token JWT), salvo el inicio de sesión.
- Inicio de sesión con límite de intentos: 5 fallos por correo o 20 por IP en 15 minutos.
- `.htaccess` bloquea por web la configuración, las migraciones, `vendor/` y los archivos internos.
- Nunca subas a git los archivos de la tabla de arriba, `.env` ni respaldos `.sql`.
