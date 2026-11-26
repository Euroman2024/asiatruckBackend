<?php
// Toda API que carga este archivo exige una sesión válida (token en el header Authorization)
// y trabaja con la base de la empresa de esa sesión (Euroman o Asiatruk, ver empresas.php).
// Solo api_auth.php define PERMITIR_SIN_SESION: ahí la base se abre al iniciar sesión.
require_once __DIR__ . '/jwt_helper.php';
$EMPRESAS = require __DIR__ . '/empresas.php';
$CONFIGURACION = require __DIR__ . '/configuracion.php';

// ── Seguridad común a todas las APIs ─────────────────────────────────────────
// Los errores de PHP nunca se muestran al usuario (revelan rutas y estructura); van al log del servidor
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

// CORS: con la lista configurada, solo el frontend autorizado puede leer las respuestas desde el navegador.
// (Las APIs responden "*" a la consulta previa OPTIONS; la respuesta real se restringe aquí.)
$origenes = array_filter(array_map('trim', explode(',', (string)getenv('CORS_ORIGINS'))))
    ?: ($CONFIGURACION['origenes_permitidos'] ?? []);
if ($origenes) {
    $origen = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (in_array($origen, $origenes, true)) {
        header('Access-Control-Allow-Origin: ' . $origen);
        header('Vary: Origin');
    } else {
        header_remove('Access-Control-Allow-Origin');
    }
}

$conexion = null;
$conn = null;
$usuario_actual = null;
$empresa_actual = null;

/**
 * Abre la base de datos de una empresa. Devuelve false si la empresa no existe.
 * Deja la conexión en $conexion / $conn, como la usan todas las APIs.
 */
function conectar_empresa($clave) {
    global $EMPRESAS, $conexion, $conn, $empresa_actual;

    // Una empresa deshabilitada en esta instalación no se puede usar (ni con un token anterior)
    if (!is_string($clave) || !isset($EMPRESAS[$clave]) || ($EMPRESAS[$clave]['habilitada'] ?? true) === false) {
        return false;
    }

    $db_host = getenv('DB_HOST') ?: 'localhost';
    $db_user = getenv('DB_USER') ?: 'root';
    $db_pass = getenv('DB_PASS') ?: '';

    // Silenciar errores de conexión para manejarlos manualmente
    mysqli_report(MYSQLI_REPORT_OFF);
    $conexion = new mysqli($db_host, $db_user, $db_pass, $EMPRESAS[$clave]['base']);
    $conn = $conexion;
    $empresa_actual = $clave;

    // NO lanzar excepción aquí — el script que hace require_once debe verificar connect_errno
    // y devolver JSON con CORS headers correctos antes de salir
    if (!$conexion->connect_errno) {
        $conexion->set_charset("utf8mb4");
    }
    return true;
}

if (!defined('PERMITIR_SIN_SESION')) {
    $usuario_actual = JWTHelper::requireAuth();

    // Un token sin empresa (o de una empresa que ya no existe) no sirve: hay que volver a iniciar sesión
    if (!conectar_empresa($usuario_actual['empresa'] ?? null)) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Sesión sin empresa válida. Inicia sesión nuevamente.']);
        exit;
    }

    // El rol y el estado se leen de la base en cada petición: si un superadmin desactiva a un
    // usuario o le cambia el rol, aplica de inmediato (no recién cuando vence su sesión)
    if (!$conexion->connect_errno) {
        $stmt = $conexion->prepare("SELECT nombre, rol, estado FROM usuarios WHERE id = ?");
        $id_usuario = (int)($usuario_actual['user_id'] ?? 0);
        $stmt->bind_param('i', $id_usuario);
        $stmt->execute();
        $fila = $stmt->get_result()->fetch_assoc();
        if (!$fila || $fila['estado'] !== 'activo') {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Tu usuario está desactivado. Consulta con el administrador.']);
            exit;
        }
        $usuario_actual['rol'] = $fila['rol'];
        $usuario_actual['nombre'] = $fila['nombre'];
    }
}

require_once __DIR__ . '/permisos.php';
