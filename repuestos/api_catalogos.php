<?php
// Catálogos de repuestos de la empresa de la sesión: categorías, marcas y proveedores.
//   GET  api_catalogos.php?tipo=categorias | proveedores | marcas         → activos (para los formularios)
//   GET  api_catalogos.php?tipo=categorias | marcas &incluir_inactivos=1   → todos, con estado y nº de repuestos
//   POST api_catalogos.php?tipo=categorias | marcas | proveedores  { "nombre": "..." }
//   PUT  api_catalogos.php?tipo=categorias | marcas &id=N  { "nombre"?: "...", "estado"?: "activo" | "inactivo" }
// Las marcas solo existen en empresas con el módulo 'marcas' (Asiatruk).
//
// Categorías y marcas se sincronizan con la página web (módulo 'pagina_web'): el cambio se envía
// a la web ANTES de guardarlo aquí; si la web lo rechaza (p. ej. está en uso allá) no se hace.
// Si la web no responde, el cambio se guarda igual y se avisa.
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
require_once 'inventario_lib.php'; // inv_ejecutar y web_sync.php

if ($conn->connect_errno) {
    http_response_code(500);
    echo json_encode(['error' => 'No se pudo conectar con la base de datos']);
    exit();
}

function responder($codigo, array $datos) {
    http_response_code($codigo);
    echo json_encode($datos);
    exit();
}

// tipo => tabla, permiso para crear, nombre en singular para mensajes y para la web
$catalogos = [
    'categorias'  => ['tabla' => 'categorias_repuestos', 'permiso' => 'catalogo.editar', 'singular' => 'categoría',
                      'web' => 'categoria', 'maximo' => 100],
    'proveedores' => ['tabla' => 'proveedores', 'permiso' => 'proveedores.crear', 'singular' => 'proveedor',
                      'web' => null, 'maximo' => 150],
    'marcas'      => ['tabla' => 'marcas', 'permiso' => 'marcas.crear', 'singular' => 'marca',
                      'web' => 'marca', 'maximo' => 100],
];
$tipo = $_GET['tipo'] ?? '';
if (!isset($catalogos[$tipo]) || ($tipo === 'marcas' && !modulo_activo('marcas'))) {
    responder(400, ['error' => 'Tipo no válido']);
}
$catalogo = $catalogos[$tipo];
$tabla = $catalogo['tabla'];
$singular = $catalogo['singular'];
$es_femenino = $tipo !== 'proveedores';

function limpiar_nombre($valor) {
    return trim(preg_replace('/\s+/', ' ', (string)$valor));
}

/** Repuestos ACTIVOS que usan esta categoría o marca (no se puede desactivar mientras haya) */
function repuestos_activos($conn, $tipo, $id) {
    $sql = $tipo === 'categorias'
        ? "SELECT COUNT(*) FROM repuestos WHERE categoria_id = ? AND estado = 'activo'"
        : "SELECT COUNT(*) FROM repuesto_marcas rm JOIN repuestos r ON r.id = rm.repuesto_id WHERE rm.marca_id = ? AND r.estado = 'activo'";
    return (int)inv_ejecutar($conn, $sql, 'i', $id)->get_result()->fetch_row()[0];
}

/** Envía el cambio a la web; corta con 409 si la web lo rechaza. Devuelve el resultado para avisar al usuario. */
function sincronizar_o_rechazar($catalogo, $accion, $nombre, $nombre_anterior = null) {
    if (!$catalogo['web']) return null;
    $r = web_enviar_catalogo($catalogo['web'], $accion, $nombre, $nombre_anterior);
    if (!$r['ok'] && !$r['sin_conexion']) {
        responder(409, ['error' => $r['error'], 'sincronizacion_web' => $r]);
    }
    return $r;
}

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        if (!empty($_GET['incluir_inactivos']) && $tipo !== 'proveedores') {
            $columna = $tipo === 'categorias'
                ? "(SELECT COUNT(*) FROM repuestos r WHERE r.categoria_id = t.id AND r.estado = 'activo')"
                : "(SELECT COUNT(*) FROM repuesto_marcas rm JOIN repuestos r ON r.id = rm.repuesto_id WHERE rm.marca_id = t.id AND r.estado = 'activo')";
            $result = $conn->query("SELECT t.id, t.nombre, COALESCE(t.estado, 'activo') AS estado, $columna AS repuestos FROM $tabla t ORDER BY t.nombre");
            $data = [];
            while ($result && $row = $result->fetch_assoc()) {
                $data[] = ['id' => (int)$row['id'], 'nombre' => $row['nombre'], 'estado' => $row['estado'], 'repuestos' => (int)$row['repuestos']];
            }
            echo json_encode($data);
            break;
        }
        // Solo los activos (o sin estado): son los que se pueden elegir al crear o editar un repuesto
        $result = $conn->query("SELECT id, nombre FROM $tabla WHERE estado IS NULL OR estado = 'activo' ORDER BY nombre");
        $data = [];
        while ($result && $row = $result->fetch_assoc()) {
            $data[] = ['id' => (int)$row['id'], 'nombre' => $row['nombre']];
        }
        echo json_encode($data);
        break;

    case 'POST':
        exigir($catalogo['permiso'], "No tienes permiso para crear " . ($tipo === 'proveedores' ? 'proveedores' : $tipo));

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $nombre = limpiar_nombre($input['nombre'] ?? '');
        if ($nombre === '' || mb_strlen($nombre) > $catalogo['maximo']) {
            responder(400, ['error' => "Escribe el nombre de " . ($es_femenino ? 'la' : 'el') . " $singular (máximo {$catalogo['maximo']} caracteres)"]);
        }

        // Si ya existe con ese nombre (sin importar mayúsculas), se reutiliza en vez de duplicarlo
        $existente = inv_ejecutar($conn, "SELECT id, nombre, estado FROM $tabla WHERE LOWER(nombre) = LOWER(?) LIMIT 1", 's', $nombre)
            ->get_result()->fetch_assoc();
        if ($existente) {
            $sync = null;
            if (($existente['estado'] ?? 'activo') === 'inactivo') {
                // Estaba desactivada: se vuelve a activar (y a publicar en la web)
                $sync = sincronizar_o_rechazar($catalogo, 'guardar', $existente['nombre']);
                inv_ejecutar($conn, "UPDATE $tabla SET estado = 'activo' WHERE id = ?", 'i', $existente['id']);
            }
            responder(200, ['id' => (int)$existente['id'], 'nombre' => $existente['nombre'], 'existente' => true, 'sincronizacion_web' => $sync]);
        }

        $sync = sincronizar_o_rechazar($catalogo, 'guardar', $nombre);
        inv_ejecutar($conn, "INSERT INTO $tabla (nombre, estado) VALUES (?, 'activo')", 's', $nombre);
        responder(201, ['id' => $conn->insert_id, 'nombre' => $nombre, 'existente' => false, 'sincronizacion_web' => $sync]);
        break;

    case 'PUT':
        if ($tipo === 'proveedores') {
            responder(405, ['error' => 'Los proveedores no se editan desde aquí']);
        }
        exigir('catalogo.editar', 'No tienes permiso para editar categorías y marcas');
        $id = intval($_GET['id'] ?? 0);
        $actual = inv_ejecutar($conn, "SELECT id, nombre, COALESCE(estado, 'activo') AS estado FROM $tabla WHERE id = ?", 'i', $id)
            ->get_result()->fetch_assoc();
        if (!$actual) {
            responder(404, ['error' => ucfirst($singular) . ' no encontrada']);
        }

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $nombre = array_key_exists('nombre', $input) ? limpiar_nombre($input['nombre']) : $actual['nombre'];
        $estado = $input['estado'] ?? $actual['estado'];
        if ($nombre === '' || mb_strlen($nombre) > $catalogo['maximo']) {
            responder(400, ['error' => "El nombre no puede estar vacío (máximo {$catalogo['maximo']} caracteres)"]);
        }
        if (!in_array($estado, ['activo', 'inactivo'], true)) {
            responder(400, ['error' => 'Estado no válido']);
        }

        $renombra = $nombre !== $actual['nombre'];
        if ($renombra) {
            $otra = inv_ejecutar($conn, "SELECT 1 FROM $tabla WHERE LOWER(nombre) = LOWER(?) AND id <> ?", 'si', $nombre, $id)
                ->get_result()->fetch_row();
            if ($otra) responder(409, ['error' => "Ya existe otra $singular con el nombre \"$nombre\""]);
        }
        if ($estado === 'inactivo' && $actual['estado'] !== 'inactivo') {
            $en_uso = repuestos_activos($conn, $tipo, $id);
            if ($en_uso > 0) {
                $que_hacer = $tipo === 'categorias' ? 'Pásalos a otra categoría' : 'Quita la marca de esos repuestos';
                responder(409, ['error' => "No se puede desactivar: la usan $en_uso " . ($en_uso === 1 ? 'repuesto activo' : 'repuestos activos') . ". $que_hacer primero."]);
            }
        }

        // Primero la web (si lo rechaza, aquí no cambia nada)
        $sync = null;
        if ($estado === 'inactivo') {
            if ($actual['estado'] !== 'inactivo') $sync = sincronizar_o_rechazar($catalogo, 'eliminar', $actual['nombre']);
        } elseif ($renombra || $actual['estado'] === 'inactivo') {
            $sync = sincronizar_o_rechazar($catalogo, 'guardar', $nombre, $actual['nombre']);
        }

        inv_ejecutar($conn, "UPDATE $tabla SET nombre = ?, estado = ? WHERE id = ?", 'ssi', $nombre, $estado, $id);
        responder(200, ['success' => true, 'id' => $id, 'nombre' => $nombre, 'estado' => $estado, 'sincronizacion_web' => $sync]);
        break;

    default:
        responder(405, ['error' => 'Método no permitido']);
}
