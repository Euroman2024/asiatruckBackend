<?php
// VERSIÓN REESCRITA 2026-05-14 16:55 - SIN bind_param, SQL directo
// Forzar limpieza de caché PHP
if (function_exists('opcache_invalidate')) {
    opcache_invalidate(__FILE__, true);
}

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin, ngrok-skip-browser-warning");
header("Access-Control-Max-Age: 86400");
header("Access-Control-Allow-Credentials: false");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

header('Content-Type: application/json; charset=utf-8');
require_once 'conexion.php';
require_once 'inventario_lib.php';

$method = $_SERVER['REQUEST_METHOD'];

// Con kárdex, una orden facturada ya descontó su stock: sus ítems no se tocan.
// Para corregirla hay que cambiarla de estado (eso anula el egreso y devuelve el stock).
if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) && modulo_activo('ingresos_egresos')) {
    if ($method === 'POST') {
        $cuerpo = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $orden_bloqueo = intval($cuerpo['orden_id'] ?? 0);
    } else {
        $fila = $conn->query("SELECT orden_id FROM orden_trabajo_items WHERE id = " . intval($_GET['id'] ?? 0));
        $orden_bloqueo = ($fila && $f = $fila->fetch_assoc()) ? intval($f['orden_id']) : 0;
    }
    if ($orden_bloqueo && inv_origen_bloqueado($conn, 'orden_trabajo', $orden_bloqueo)) {
        http_response_code(409);
        echo json_encode(['error' => 'La orden de trabajo está facturada: sus ítems no se pueden cambiar. Cámbiala de estado primero.']);
        exit();
    }
}

// Función para leer el input de cualquier formato
function leerInput() {
    $raw = file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (!$input || !is_array($input)) {
        $input = $_POST;
    }
    if (!$input || !is_array($input)) {
        parse_str($raw, $input);
    }
    return $input;
}

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $sql = "SELECT * FROM orden_trabajo_items WHERE id = $id";
            $result = $conn->query($sql);
            if ($result && $row = $result->fetch_assoc()) {
                echo json_encode($row);
            } else {
                http_response_code(404);
                echo json_encode(['error' => 'Item no encontrado']);
            }
        } else if (isset($_GET['orden_id'])) {
            $orden_id = intval($_GET['orden_id']);
            $sql = "SELECT * FROM orden_trabajo_items WHERE orden_id = $orden_id ORDER BY id";
            $result = $conn->query($sql);
            $data = [];
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
            echo json_encode($data);
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'orden_id requerido']);
        }
        break;

    case 'POST':
        $input = leerInput();

        // Extraer campos con valores por defecto seguros
        $orden_id = intval($input['orden_id'] ?? 0);
        $tipo = $conn->real_escape_string($input['tipo'] ?? 'trabajo');
        
        // repuesto_id: puede ser null para trabajos
        $repuesto_id_raw = $input['repuesto_id'] ?? null;
        $repuesto_id_sql = ($repuesto_id_raw !== null && $repuesto_id_raw !== '' && $repuesto_id_raw !== 'null') 
            ? intval($repuesto_id_raw) : 'NULL';
        
        // codigo: puede ser null para trabajos
        $codigo_raw = $input['codigo'] ?? null;
        $codigo_sql = ($codigo_raw !== null && $codigo_raw !== '') 
            ? "'" . $conn->real_escape_string($codigo_raw) . "'" : 'NULL';
        
        // DESCRIPCION: SIEMPRE como texto, escapado correctamente
        $descripcion_raw = $input['descripcion'] ?? '';
        $descripcion_sql = "'" . $conn->real_escape_string(strval($descripcion_raw)) . "'";
        
        $cantidad = floatval($input['cantidad'] ?? 1);
        $precio_unitario = floatval($input['precio_unitario'] ?? 0);
        $subtotal = $cantidad * $precio_unitario;

        // SQL directo SIN bind_param para evitar cualquier conversión de tipos
        $sql = "INSERT INTO orden_trabajo_items 
                (orden_id, tipo, repuesto_id, codigo, descripcion, cantidad, precio_unitario, subtotal) 
                VALUES 
                ($orden_id, '$tipo', $repuesto_id_sql, $codigo_sql, $descripcion_sql, $cantidad, $precio_unitario, $subtotal)";

        if ($conn->query($sql)) {
            echo json_encode(['success' => true, 'id' => $conn->insert_id]);
        } else {
            // El detalle va al log del servidor; al navegador no se le muestra la consulta ni la estructura
            error_log('api_orden_trabajo_items POST: ' . $conn->error);
            http_response_code(400);
            echo json_encode(['error' => 'No se pudo agregar el ítem a la orden de trabajo']);
        }
        break;

    case 'PUT':
    case 'PATCH':
        $input = leerInput();

        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $campos = ['orden_id', 'tipo', 'repuesto_id', 'codigo', 'descripcion', 'cantidad', 'precio_unitario', 'subtotal'];
            $sets = [];

            foreach ($campos as $campo) {
                if (isset($input[$campo])) {
                    $valor = $conn->real_escape_string(strval($input[$campo]));
                    $sets[] = "$campo = '$valor'";
                }
            }
            if (count($sets) > 0) {
                $sql = "UPDATE orden_trabajo_items SET " . implode(',', $sets) . " WHERE id = $id";
                if ($conn->query($sql)) {
                    echo json_encode(['success' => true]);
                } else {
                    http_response_code(400);
                    echo json_encode(['error' => $conn->error]);
                }
            } else {
                http_response_code(400);
                echo json_encode(['error' => 'No hay campos para actualizar']);
            }
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'ID requerido']);
        }
        break;

    case 'DELETE':
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $sql = "DELETE FROM orden_trabajo_items WHERE id = $id";
            if ($conn->query($sql)) {
                echo json_encode(['success' => true]);
            } else {
                http_response_code(400);
                echo json_encode(['error' => $conn->error]);
            }
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'ID requerido']);
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(['error' => 'Método no permitido']);
        break;
}
$conn->close();
?>
