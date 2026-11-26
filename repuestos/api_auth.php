<?php
// Habilitar CORS con configuración robusta
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin, ngrok-skip-browser-warning");
header("Access-Control-Max-Age: 86400");
header("Access-Control-Allow-Credentials: false");
header("Content-Type: application/json; charset=utf-8");

// Manejar preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// El inicio de sesión es lo único que se puede usar sin token; verify/profile/refresh validan el suyo
define('PERMITIR_SIN_SESION', true);
require_once 'conexion.php';
require_once 'jwt_helper.php';

// Límite de intentos fallidos (migración 008): bloqueo de 15 minutos.
// Van antes del switch: una constante "const" existe recién cuando se ejecuta su línea.
const MAX_FALLOS_CORREO = 5;
const MAX_FALLOS_IP = 20;
const MINUTOS_BLOQUEO = 15;

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'POST':
        if (isset($_GET['action'])) {
            switch ($_GET['action']) {
                case 'login':
                    handleLogin();
                    break;
                case 'refresh':
                    handleRefreshToken();
                    break;
                case 'logout':
                    handleLogout();
                    break;
                default:
                    sendError("Acción no válida", 400);
            }
        } else {
            sendError("Acción requerida", 400);
        }
        break;
    
    case 'GET':
        if (isset($_GET['action'])) {
            switch ($_GET['action']) {
                case 'verify':
                    handleVerifyToken();
                    break;
                case 'profile':
                    handleGetProfile();
                    break;
                default:
                    sendError("Acción no válida", 400);
            }
        } else {
            sendError("Acción requerida", 400);
        }
        break;

    default:
        sendError("Método no permitido", 405);
        break;
}

/**
 * IP real de quien inicia sesión. Detrás de un túnel (ngrok, Cloudflare) todas las peticiones
 * llegan desde la propia máquina: solo en ese caso se confía en el encabezado del túnel.
 */
function ip_cliente() {
    $remota = $_SERVER['REMOTE_ADDR'] ?? '';
    if (in_array($remota, ['127.0.0.1', '::1'], true)) {
        // Cloudflare entrega la IP real en su propio encabezado. En X-Forwarded-For el cliente puede
        // escribir lo que quiera al inicio: el valor confiable es el ÚLTIMO, que agrega el túnel.
        $cloudflare = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
        if (filter_var($cloudflare, FILTER_VALIDATE_IP)) return $cloudflare;
        $cadena = array_filter(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
        $ultima = end($cadena);
        if ($ultima && filter_var($ultima, FILTER_VALIDATE_IP)) return $ultima;
    }
    return $remota ?: 'desconocida';
}

function contar_fallos($conexion, $columna, $valor) {
    $stmt = $conexion->prepare("SELECT COUNT(*) FROM intentos_login WHERE $columna = ? AND intentado_en > NOW() - INTERVAL " . MINUTOS_BLOQUEO . " MINUTE");
    $stmt->bind_param('s', $valor);
    $stmt->execute();
    return (int)$stmt->get_result()->fetch_row()[0];
}

function registrar_fallo($conexion, $email, $ip) {
    $stmt = $conexion->prepare("INSERT INTO intentos_login (email, ip) VALUES (?, ?)");
    $stmt->bind_param('ss', $email, $ip);
    $stmt->execute();
}

/**
 * Usuario activo leído de la base (el rol y el estado pueden haber cambiado desde que se emitió el token).
 * null si ya no existe o está desactivado.
 */
function usuario_vigente($conexion, $id) {
    if ($conexion->connect_errno) return null;
    $stmt = $conexion->prepare("SELECT id, nombre, email, rol FROM usuarios WHERE id = ? AND estado = 'activo'");
    $id = (int)$id;
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

/**
 * Maneja el login de usuario
 */
function handleLogin() {
    global $conexion;

    $input = json_decode(file_get_contents('php://input'), true);

    if (!isset($input['email']) || !isset($input['password']) || !is_string($input['email']) || !is_string($input['password'])) {
        sendError("Email y contraseña son requeridos", 400);
        return;
    }

    // Cada empresa tiene su propia base y sus propios usuarios
    $empresa = $input['empresa'] ?? null;
    if (!conectar_empresa($empresa)) {
        sendError("Selecciona la empresa con la que vas a trabajar", 400);
        return;
    }
    if ($conexion->connect_errno) {
        sendError("No se pudo conectar con la base de datos de la empresa", 500);
        return;
    }

    $email = mb_strtolower(trim($input['email']));
    $password = $input['password'];
    $ip = ip_cliente();

    // Demasiados fallos recientes: se bloquea antes de revisar la contraseña
    if (contar_fallos($conexion, 'email', $email) >= MAX_FALLOS_CORREO || contar_fallos($conexion, 'ip', $ip) >= MAX_FALLOS_IP) {
        sendError("Demasiados intentos fallidos. Espera " . MINUTOS_BLOQUEO . " minutos y vuelve a intentarlo.", 429);
        return;
    }

    // Buscar usuario por email
    $sql = "SELECT id, nombre, email, password, rol, estado FROM usuarios WHERE LOWER(email) = ? AND estado = 'activo'";
    $stmt = $conexion->prepare($sql);
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();

    // Se verifica una contraseña aunque el correo no exista: así la respuesta tarda lo mismo
    // y no revela qué correos están registrados
    $hash = $user['password'] ?? '$2y$10$D5GAyTqNKlbpkEhg2s0rkuB5Za7r9RCkWmORouwmdD7BAaVHULW1C'; // de una clave al azar
    $clave_correcta = password_verify($password, $hash);

    if (!$user || !$clave_correcta) {
        registrar_fallo($conexion, $email, $ip);
        sendError("Credenciales inválidas", 401);
        return;
    }

    // Correcto: se olvidan los fallos de este correo y los registros viejos
    $limpiar = $conexion->prepare("DELETE FROM intentos_login WHERE email = ? OR intentado_en < NOW() - INTERVAL 1 DAY");
    $limpiar->bind_param('s', $email);
    $limpiar->execute();

    // Actualizar último acceso
    $update_sql = "UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?";
    $update_stmt = $conexion->prepare($update_sql);
    $update_stmt->bind_param("i", $user['id']);
    $update_stmt->execute();

    // Generar token JWT
    $token_data = [
        'id' => $user['id'],
        'email' => $user['email'],
        'nombre' => $user['nombre'],
        'rol' => $user['rol'],
        'empresa' => $empresa
    ];

    $token = JWTHelper::generateToken($token_data);

    // Respuesta exitosa
    sendResponse([
        'success' => true,
        'message' => 'Login exitoso',
        'token' => $token,
        'user' => [
            'id' => $user['id'],
            'nombre' => $user['nombre'],
            'email' => $user['email'],
            'rol' => $user['rol']
        ] + datosEmpresa($empresa)
    ]);
}

/**
 * Verifica si un token es válido
 */
function handleVerifyToken() {
    $token = JWTHelper::extractTokenFromHeader();
    
    if (!$token) {
        sendError("Token no proporcionado", 401);
        return;
    }

    $payload = JWTHelper::validateToken($token);

    global $conexion;
    if (!$payload || !conectar_empresa($payload['empresa'] ?? null)) {
        sendError("Token inválido o expirado", 401);
        return;
    }
    // Un usuario desactivado deja de tener sesión de inmediato; el rol es el actual
    $usuario = usuario_vigente($conexion, $payload['user_id'] ?? 0);
    if (!$usuario) {
        sendError("Tu usuario está desactivado. Consulta con el administrador.", 401);
        return;
    }

    sendResponse([
        'success' => true,
        'valid' => true,
        'user' => [
            'id' => (int)$usuario['id'],
            'email' => $usuario['email'],
            'nombre' => $usuario['nombre'],
            'rol' => $usuario['rol']
        ] + datosEmpresa($payload['empresa'])
    ]);
}

/**
 * Datos de la empresa de la sesión que necesita el frontend (nombre visible y módulos activos)
 */
function datosEmpresa($clave) {
    global $EMPRESAS;
    return [
        'empresa' => $clave,
        'empresa_nombre' => $EMPRESAS[$clave]['nombre'],
        'modulos' => $EMPRESAS[$clave]['modulos'],
    ];
}

/**
 * Obtiene el perfil del usuario autenticado
 */
function handleGetProfile() {
    $payload = JWTHelper::requireAuth();

    global $conexion;
    if (!conectar_empresa($payload['empresa'] ?? null)) {
        sendError("Token inválido o expirado", 401);
        return;
    }

    $sql = "SELECT id, nombre, email, rol, ultimo_acceso, fecha_registro FROM usuarios WHERE id = ? AND estado = 'activo'";
    $stmt = $conexion->prepare($sql);
    $stmt->bind_param("i", $payload['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows === 0) {
        sendError("Usuario no encontrado", 404);
        return;
    }

    $user = $result->fetch_assoc();

    sendResponse([
        'success' => true,
        'user' => $user
    ]);
}

/**
 * Refresca un token (genera uno nuevo)
 */
function handleRefreshToken() {
    $token = JWTHelper::extractTokenFromHeader();
    
    if (!$token) {
        sendError("Token no proporcionado", 401);
        return;
    }

    $payload = JWTHelper::validateToken($token);

    global $conexion;
    if (!$payload || !conectar_empresa($payload['empresa'] ?? null)) {
        sendError("Token inválido o expirado", 401);
        return;
    }
    // No se renueva la sesión de un usuario desactivado
    $usuario = usuario_vigente($conexion, $payload['user_id'] ?? 0);
    if (!$usuario) {
        sendError("Tu usuario está desactivado. Consulta con el administrador.", 401);
        return;
    }

    // Generar nuevo token (misma empresa, datos actuales del usuario)
    $new_token = JWTHelper::generateToken([
        'id' => $usuario['id'],
        'email' => $usuario['email'],
        'nombre' => $usuario['nombre'],
        'rol' => $usuario['rol'],
        'empresa' => $payload['empresa']
    ]);

    sendResponse([
        'success' => true,
        'token' => $new_token
    ]);
}

/**
 * Maneja el logout (en el cliente se debe eliminar el token)
 */
function handleLogout() {
    sendResponse([
        'success' => true,
        'message' => 'Logout exitoso'
    ]);
}

/**
 * Envía una respuesta exitosa
 */
function sendResponse($data, $status_code = 200) {
    http_response_code($status_code);
    echo json_encode($data);
    exit;
}

/**
 * Envía una respuesta de error
 */
function sendError($message, $status_code = 500) {
    http_response_code($status_code);
    echo json_encode([
        'success' => false,
        'message' => $message
    ]);
    exit;
}

?>