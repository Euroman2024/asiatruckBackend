<?php
// Listas que usan los formularios de repuestos (de la empresa de la sesión).
//   GET  api_catalogos.php?tipo=categorias | proveedores | marcas
//   POST api_catalogos.php?tipo=proveedores | marcas   { "nombre": "..." }  (ver permisos.php)
// Las marcas solo existen en empresas con el módulo 'marcas' (Asiatruk).
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin, ngrok-skip-browser-warning");
header("Access-Control-Max-Age: 86400");
header("Access-Control-Allow-Credentials: false");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

header('Content-Type: application/json; charset=utf-8');
require_once 'conexion.php';

if ($conn->connect_errno) {
    http_response_code(500);
    echo json_encode(['error' => 'No se pudo conectar con la base de datos']);
    exit();
}

// tipo => tabla, permiso para crear (null = no se crean aquí) y mensajes
$catalogos = [
    'categorias'  => ['tabla' => 'categorias_repuestos', 'permiso' => null, 'sin_permiso' => '', 'falta_nombre' => '', 'error' => ''],
    'proveedores' => ['tabla' => 'proveedores', 'permiso' => 'proveedores.crear',
                      'sin_permiso' => 'No tienes permiso para crear proveedores',
                      'falta_nombre' => 'Escribe el nombre del proveedor', 'error' => 'No se pudo crear el proveedor'],
    'marcas'      => ['tabla' => 'marcas', 'permiso' => 'marcas.crear',
                      'sin_permiso' => 'No tienes permiso para crear marcas',
                      'falta_nombre' => 'Escribe el nombre de la marca', 'error' => 'No se pudo crear la marca'],
];
$tipo = $_GET['tipo'] ?? '';
if (!isset($catalogos[$tipo]) || ($tipo === 'marcas' && !modulo_activo('marcas'))) {
    http_response_code(400);
    echo json_encode(['error' => 'Tipo no válido']);
    exit();
}
$catalogo = $catalogos[$tipo];
$tabla = $catalogo['tabla'];

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        // Solo los activos (o sin estado): son los que se pueden elegir al crear o editar un repuesto
        $result = $conn->query("SELECT id, nombre FROM $tabla WHERE estado IS NULL OR estado = 'activo' ORDER BY nombre");
        $data = [];
        while ($result && $row = $result->fetch_assoc()) {
            $data[] = ['id' => (int)$row['id'], 'nombre' => $row['nombre']];
        }
        echo json_encode($data);
        break;

    case 'POST':
        if (!$catalogo['permiso']) {
            http_response_code(405);
            echo json_encode(['error' => 'Las categorías no se pueden crear desde aquí']);
            break;
        }
        exigir($catalogo['permiso'], $catalogo['sin_permiso']);

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $nombre = trim(preg_replace('/\s+/', ' ', (string)($input['nombre'] ?? '')));
        $maximo = $tipo === 'marcas' ? 100 : 150;
        if ($nombre === '' || mb_strlen($nombre) > $maximo) {
            http_response_code(400);
            echo json_encode(['error' => "{$catalogo['falta_nombre']} (máximo $maximo caracteres)"]);
            break;
        }

        // Si ya existe con ese nombre (sin importar mayúsculas), se reutiliza en vez de duplicarlo
        $stmt = $conn->prepare("SELECT id, nombre FROM $tabla WHERE LOWER(nombre) = LOWER(?) LIMIT 1");
        $stmt->bind_param('s', $nombre);
        $stmt->execute();
        $existente = $stmt->get_result()->fetch_assoc();
        if ($existente) {
            echo json_encode(['id' => (int)$existente['id'], 'nombre' => $existente['nombre'], 'existente' => true]);
            break;
        }

        $stmt = $conn->prepare("INSERT INTO $tabla (nombre, estado) VALUES (?, 'activo')");
        $stmt->bind_param('s', $nombre);
        if ($stmt->execute()) {
            http_response_code(201);
            echo json_encode(['id' => $conn->insert_id, 'nombre' => $nombre, 'existente' => false]);
        } else {
            http_response_code(500);
            echo json_encode(['error' => $catalogo['error']]);
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(['error' => 'Método no permitido']);
}
$conn->close();
