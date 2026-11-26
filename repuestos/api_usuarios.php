<?php
// Usuarios de la empresa de la sesión. Solo el superadministrador.
//
//   GET  api_usuarios.php                 lista (sin contraseñas)
//   POST api_usuarios.php                 {nombre, email, password, rol}
//   PUT  api_usuarios.php?id=             {nombre?, email?, rol?, estado?, password?}
//
// No se borran usuarios (su nombre queda en el historial del kárdex): se desactivan.
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin, ngrok-skip-browser-warning");
header("Access-Control-Max-Age: 86400");
header("Access-Control-Allow-Credentials: false");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

header('Content-Type: application/json; charset=utf-8');
require_once 'conexion.php';
require_once 'inventario_lib.php'; // inv_ejecutar, ErrorInventario, inv_responder_error

exigir('usuarios.administrar', 'Solo el superadministrador puede administrar usuarios');

const ROLES_ASIGNABLES = ['superadmin', 'admin', 'vendedor'];
const MINIMO_CLAVE = 8;

function validar_datos_usuario(array $input, $creando) {
    if ($creando || array_key_exists('nombre', $input)) {
        if (trim((string)($input['nombre'] ?? '')) === '') throw new ErrorInventario('Escribe el nombre del usuario');
    }
    if ($creando || array_key_exists('email', $input)) {
        if (!filter_var(trim((string)($input['email'] ?? '')), FILTER_VALIDATE_EMAIL)) throw new ErrorInventario('Escribe un correo válido');
    }
    if ($creando || array_key_exists('rol', $input)) {
        if (!in_array($input['rol'] ?? '', ROLES_ASIGNABLES, true)) throw new ErrorInventario('Rol no válido: usa superadmin, admin o vendedor');
    }
    if ($creando || (isset($input['password']) && $input['password'] !== '')) {
        if (strlen((string)($input['password'] ?? '')) < MINIMO_CLAVE) throw new ErrorInventario('La contraseña debe tener al menos ' . MINIMO_CLAVE . ' caracteres');
    }
    if (array_key_exists('estado', $input) && !in_array($input['estado'], ['activo', 'inactivo'], true)) {
        throw new ErrorInventario('Estado no válido');
    }
}

function correo_en_uso($conn, $email, $excepto_id = 0) {
    return (bool)inv_ejecutar($conn, "SELECT 1 FROM usuarios WHERE LOWER(email) = LOWER(?) AND id <> ?", 'si', $email, $excepto_id)
        ->get_result()->fetch_row();
}

try {
    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            $filas = inv_ejecutar($conn, "SELECT id, nombre, email, rol, estado, ultimo_acceso, fecha_registro FROM usuarios ORDER BY estado, nombre")
                ->get_result()->fetch_all(MYSQLI_ASSOC);
            echo json_encode($filas);
            break;

        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            validar_datos_usuario($input, true);
            $email = trim($input['email']);
            if (correo_en_uso($conn, $email)) throw new ErrorInventario('Ya existe un usuario con ese correo');
            $nombre = trim($input['nombre']);
            $hash = password_hash($input['password'], PASSWORD_DEFAULT);
            inv_ejecutar($conn, "INSERT INTO usuarios (nombre, email, password, rol, estado) VALUES (?, ?, ?, ?, 'activo')", 'ssss', $nombre, $email, $hash, $input['rol']);
            http_response_code(201);
            echo json_encode(['success' => true, 'id' => $conn->insert_id]);
            break;

        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            $id = intval($_GET['id'] ?? 0);
            $actual = inv_ejecutar($conn, "SELECT id, rol, estado FROM usuarios WHERE id = ?", 'i', $id)->get_result()->fetch_assoc();
            if (!$actual) throw new ErrorInventario('El usuario no existe');
            validar_datos_usuario($input, false);

            $es_uno_mismo = $id === (int)($usuario_actual['user_id'] ?? 0);
            $nuevo_rol = $input['rol'] ?? $actual['rol'];
            $nuevo_estado = $input['estado'] ?? $actual['estado'];
            if ($es_uno_mismo && ($nuevo_rol !== $actual['rol'] || $nuevo_estado !== 'activo')) {
                throw new ErrorInventario('No puedes cambiar tu propio rol ni desactivarte');
            }
            // Siempre debe quedar al menos un superadministrador activo
            if ($actual['rol'] === 'superadmin' && $actual['estado'] === 'activo' && ($nuevo_rol !== 'superadmin' || $nuevo_estado !== 'activo')) {
                $otros = inv_ejecutar($conn, "SELECT COUNT(*) FROM usuarios WHERE rol = 'superadmin' AND estado = 'activo' AND id <> ?", 'i', $id)
                    ->get_result()->fetch_row()[0];
                if ((int)$otros === 0) throw new ErrorInventario('Debe quedar al menos un superadministrador activo');
            }

            $sets = [];
            $tipos = '';
            $params = [];
            if (array_key_exists('nombre', $input)) { $sets[] = 'nombre = ?'; $tipos .= 's'; $params[] = trim($input['nombre']); }
            if (array_key_exists('email', $input)) {
                $email = trim($input['email']);
                if (correo_en_uso($conn, $email, $id)) throw new ErrorInventario('Ya existe un usuario con ese correo');
                $sets[] = 'email = ?'; $tipos .= 's'; $params[] = $email;
            }
            if (array_key_exists('rol', $input)) { $sets[] = 'rol = ?'; $tipos .= 's'; $params[] = $nuevo_rol; }
            if (array_key_exists('estado', $input)) { $sets[] = 'estado = ?'; $tipos .= 's'; $params[] = $nuevo_estado; }
            if (isset($input['password']) && $input['password'] !== '') {
                $sets[] = 'password = ?'; $tipos .= 's'; $params[] = password_hash($input['password'], PASSWORD_DEFAULT);
            }
            if (!$sets) throw new ErrorInventario('No hay cambios para guardar');
            $tipos .= 'i';
            $params[] = $id;
            inv_ejecutar($conn, "UPDATE usuarios SET " . implode(', ', $sets) . " WHERE id = ?", $tipos, ...$params);
            echo json_encode(['success' => true]);
            break;

        default:
            http_response_code(405);
            echo json_encode(['error' => 'Método no permitido']);
    }
} catch (Throwable $e) {
    inv_responder_error($e);
}
$conn->close();
