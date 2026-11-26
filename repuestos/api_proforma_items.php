<?php
// Habilitar CORS con configuración robusta
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin, ngrok-skip-browser-warning");
header("Access-Control-Max-Age: 86400");
header("Access-Control-Allow-Credentials: false");

// Manejar preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

header('Content-Type: application/json; charset=utf-8');
require_once 'conexion.php';
require_once 'inventario_lib.php';

// Con kárdex, una proforma facturada ya descontó su stock: sus ítems no se tocan.
// Para corregirla hay que cambiarla de estado (eso anula el egreso y devuelve el stock).
if (in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'PATCH', 'DELETE'], true) && modulo_activo('ingresos_egresos')) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $cuerpo = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $proforma_bloqueo = intval($cuerpo['proforma_id'] ?? 0);
    } else {
        $fila = $conn->query("SELECT proforma_id FROM proforma_items WHERE id = " . intval($_GET['id'] ?? 0));
        $proforma_bloqueo = ($fila && $f = $fila->fetch_assoc()) ? intval($f['proforma_id']) : 0;
    }
    if ($proforma_bloqueo && inv_origen_bloqueado($conn, 'proforma', $proforma_bloqueo)) {
        http_response_code(409);
        echo json_encode(['error' => 'La proforma está facturada: sus ítems no se pueden cambiar. Cámbiala de estado primero.']);
        exit();
    }
}

function sync_stock_reservado($conn) {
    $sql = "UPDATE repuestos r
            SET stock_reservado = COALESCE((
                SELECT SUM(pi.cantidad)
                FROM proforma_items pi
                JOIN proformas p ON p.id = pi.proforma_id
                WHERE pi.repuesto_id = r.id AND p.estado = 'aprobada' AND p.activo = 1
            ), 0)";
    $conn->query($sql);
}

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $sql = "SELECT * FROM proforma_items WHERE id = $id";
            $result = $conn->query($sql);
            if ($result && $row = $result->fetch_assoc()) {
                echo json_encode($row);
            } else {
                http_response_code(404);
                echo json_encode(['error' => 'Item no encontrado']);
            }
        } else if (isset($_GET['proforma_id'])) {
            $proforma_id = intval($_GET['proforma_id']);
            $sql = "SELECT pi.*, r.Cod_Clientes FROM proforma_items pi LEFT JOIN repuestos r ON pi.repuesto_id = r.id WHERE pi.proforma_id = $proforma_id ORDER BY pi.id";
            $result = $conn->query($sql);
            $data = [];
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
            echo json_encode($data);
        } else {
            $sql = "SELECT * FROM proforma_items ORDER BY id DESC";
            $result = $conn->query($sql);
            $data = [];
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
            echo json_encode($data);
        }
        break;
    case 'POST':
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) $input = $_POST;
        // Permitir repuesto_id, codigo y descripcion editables
        $proforma_id = isset($input['proforma_id']) ? $input['proforma_id'] : null;
        $repuesto_id = isset($input['repuesto_id']) && $input['repuesto_id'] !== '' ? $input['repuesto_id'] : null;
        $codigo = isset($input['codigo']) ? $input['codigo'] : null;
        $descripcion = isset($input['descripcion']) ? $input['descripcion'] : null;
        $cantidad = isset($input['cantidad']) ? $input['cantidad'] : null;
        $precio_unitario = isset($input['precio_unitario']) ? $input['precio_unitario'] : null;
        $stmt = $conn->prepare("INSERT INTO proforma_items (proforma_id, repuesto_id, codigo, descripcion, cantidad, precio_unitario) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('iissid', $proforma_id, $repuesto_id, $codigo, $descripcion, $cantidad, $precio_unitario);
        if ($stmt->execute()) {
            // Leer el id antes de sync_stock_reservado: su UPDATE deja insert_id en 0
            $nuevo_id = $conn->insert_id;
            sync_stock_reservado($conn);
            echo json_encode(['success' => true, 'id' => $nuevo_id]);
        } else {
            http_response_code(400);
            echo json_encode(['error' => $stmt->error]);
        }
        break;
    case 'PUT':
    case 'PATCH':
        parse_str(file_get_contents('php://input'), $input);
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $campos = ['proforma_id','repuesto_id','codigo','descripcion','cantidad','precio_unitario'];
            $sets = [];
            foreach ($campos as $campo) {
                if (isset($input[$campo])) {
                    $valor = $conn->real_escape_string($input[$campo]);
                    $sets[] = "$campo = '$valor'";
                }
            }
            if (count($sets) > 0) {
                $sql = "UPDATE proforma_items SET ".implode(',', $sets)." WHERE id = $id";
                if ($conn->query($sql)) {
                    sync_stock_reservado($conn);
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
            $sql = "DELETE FROM proforma_items WHERE id = $id";
            if ($conn->query($sql)) {
                sync_stock_reservado($conn);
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
