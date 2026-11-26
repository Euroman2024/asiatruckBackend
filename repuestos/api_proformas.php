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

// ── Auto-crear columna 'activo' si no existe (soft delete) ──
$check = $conn->query("SHOW COLUMNS FROM proformas LIKE 'activo'");
if ($check && $check->num_rows === 0) {
    $conn->query("ALTER TABLE proformas ADD COLUMN activo TINYINT(1) NOT NULL DEFAULT 1");
}

// ── Auto-crear columna 'stock_reservado' en repuestos si no existe ──
$checkStock = $conn->query("SHOW COLUMNS FROM repuestos LIKE 'stock_reservado'");
if ($checkStock && $checkStock->num_rows === 0) {
    $conn->query("ALTER TABLE repuestos ADD COLUMN stock_reservado DECIMAL(10,2) NOT NULL DEFAULT 0.00");
}

function sync_stock_reservado($conn) {
    // Sincroniza el stock reservado basándose en las proformas aprobadas y activas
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
            $sql = "SELECT * FROM proformas WHERE id = $id";
            $result = $conn->query($sql);
            if ($result && $row = $result->fetch_assoc()) {
                echo json_encode($row);
            } else {
                http_response_code(404);
                echo json_encode(['error' => 'Proforma no encontrada']);
            }
        } else {
            // Solo mostrar proformas activas (soft delete) a menos que se pida all=1
            if (isset($_GET['all']) && $_GET['all'] == '1') {
                $sql = "SELECT * FROM proformas ORDER BY fecha DESC, id DESC";
            } else {
                $sql = "SELECT * FROM proformas WHERE activo = 1 ORDER BY fecha DESC, id DESC";
            }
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
        // Forzar estado 'ingresado' al crear una proforma nueva
        $estado = isset($input['estado']) && !empty($input['estado']) ? $input['estado'] : 'ingresado';
        $kilometraje = isset($input['kilometraje']) ? $input['kilometraje'] : null;
        $nota_aviso = isset($input['nota_aviso']) ? $input['nota_aviso'] : null;
        $aviso = isset($input['aviso']) ? $input['aviso'] : null;
        $fecha_vencimiento = isset($input['fecha_vencimiento']) ? $input['fecha_vencimiento'] : null;
        $usuario_creacion = isset($input['usuario_creacion']) ? $input['usuario_creacion'] : null;
        $stmt = $conn->prepare("INSERT INTO proformas (numero, fecha, cliente_id, vehiculo_id, entidad_id, kilometraje, descripcion, subtotal, iva, total, estado, nota_aviso, aviso, fecha_vencimiento, usuario_creacion) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('ssiisssdddsssss', $input['numero'], $input['fecha'], $input['cliente_id'], $input['vehiculo_id'], $input['entidad_id'], $kilometraje, $input['descripcion'], $input['subtotal'], $input['iva'], $input['total'], $estado, $nota_aviso, $aviso, $fecha_vencimiento, $usuario_creacion);
        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'id' => $conn->insert_id]);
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
            
            // Obtener estado anterior
            $old_estado = '';
            $q = $conn->query("SELECT estado FROM proformas WHERE id = $id");
            if ($q && $r = $q->fetch_assoc()) {
                $old_estado = $r['estado'];
            }
            
            $campos = ['numero','fecha','cliente_id','vehiculo_id','entidad_id','kilometraje','descripcion','subtotal','iva','total','estado','nota_aviso','aviso','fecha_vencimiento','usuario_creacion'];
            $sets = [];
            $nuevo_estado = $old_estado;
            
            foreach ($campos as $campo) {
                if (isset($input[$campo])) {
                    $valor = $conn->real_escape_string($input[$campo]);
                    $sets[] = "$campo = '$valor'";
                    if ($campo === 'estado') {
                        $nuevo_estado = $valor;
                    }
                }
            }
            if (count($sets) > 0 && modulo_activo('ingresos_egresos')) {
                // Kárdex: al pasar a facturada se registra el egreso; al salir de facturada se anula.
                // Todo en una transacción: si falta stock, la proforma no cambia de estado.
                $entra = $old_estado !== 'facturada' && $nuevo_estado === 'facturada';
                $sale = $old_estado === 'facturada' && $nuevo_estado !== 'facturada';
                if ($entra || $sale) {
                    exigir('documentos.facturar', 'Solo un administrador puede facturar o quitar la facturación de una proforma');
                }
                $sql = "UPDATE proformas SET ".implode(',', $sets)." WHERE id = $id";
                try {
                    $egreso = en_transaccion($conn, function () use ($conn, $sql, $id, $entra, $sale, $nuevo_estado) {
                        inv_ejecutar($conn, $sql);
                        if ($entra) {
                            return inv_egreso_por_origen($conn, 'proforma', $id);
                        }
                        if ($sale) {
                            inv_reversar_origen($conn, 'proforma', $id, "La proforma pasó de facturada a $nuevo_estado");
                        }
                        return null;
                    });
                    sync_stock_reservado($conn);
                    echo json_encode(['success' => true, 'egreso' => $egreso]);
                } catch (Throwable $e) {
                    inv_responder_error($e);
                }
            } elseif (count($sets) > 0) {
                $sql = "UPDATE proformas SET ".implode(',', $sets)." WHERE id = $id";
                if ($conn->query($sql)) {
                    // Lógica de inventario físico
                    if ($old_estado !== 'facturada' && $nuevo_estado === 'facturada') {
                        $conn->query("UPDATE repuestos r JOIN proforma_items pi ON r.id = pi.repuesto_id SET r.stock = r.stock - pi.cantidad WHERE pi.proforma_id = $id");
                    } elseif ($old_estado === 'facturada' && $nuevo_estado !== 'facturada') {
                        $conn->query("UPDATE repuestos r JOIN proforma_items pi ON r.id = pi.repuesto_id SET r.stock = r.stock + pi.cantidad WHERE pi.proforma_id = $id");
                    }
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
        exigir('documentos.eliminar', 'Solo un administrador puede eliminar proformas');
        // Soft delete: solo desactivar, NO eliminar datos
        if (isset($_GET['id']) && modulo_activo('ingresos_egresos')) {
            // Kárdex: si estaba facturada, se anula su egreso (vuelve el stock) junto con la desactivación
            $id = intval($_GET['id']);
            try {
                en_transaccion($conn, function () use ($conn, $id) {
                    $fila = inv_ejecutar($conn, "SELECT estado FROM proformas WHERE id = ? AND activo = 1 FOR UPDATE", 'i', $id)
                        ->get_result()->fetch_assoc();
                    if (!$fila) {
                        throw new ErrorInventario('Proforma no encontrada o ya está desactivada');
                    }
                    if ($fila['estado'] === 'facturada') {
                        exigir('documentos.facturar', 'Solo un administrador puede eliminar una proforma facturada');
                        inv_reversar_origen($conn, 'proforma', $id, 'Proforma facturada eliminada');
                    }
                    inv_ejecutar($conn, "UPDATE proformas SET activo = 0 WHERE id = ?", 'i', $id);
                });
                sync_stock_reservado($conn);
                echo json_encode(['success' => true, 'message' => 'Proforma desactivada correctamente']);
            } catch (Throwable $e) {
                inv_responder_error($e);
            }
        } elseif (isset($_GET['id'])) {
            $id = intval($_GET['id']);

            // Revertir físico si estaba facturada antes de borrar
            $old_estado = '';
            $q = $conn->query("SELECT estado FROM proformas WHERE id = $id AND activo = 1");
            if ($q && $r = $q->fetch_assoc()) {
                $old_estado = $r['estado'];
            }
            
            $sql = "UPDATE proformas SET activo = 0 WHERE id = $id AND activo = 1";
            if ($conn->query($sql) && $conn->affected_rows > 0) {
                if ($old_estado === 'facturada') {
                    $conn->query("UPDATE repuestos r JOIN proforma_items pi ON r.id = pi.repuesto_id SET r.stock = r.stock + pi.cantidad WHERE pi.proforma_id = $id");
                }
                sync_stock_reservado($conn);
                echo json_encode(['success' => true, 'message' => 'Proforma desactivada correctamente']);
            } else {
                http_response_code(404);
                echo json_encode(['error' => 'Proforma no encontrada o ya está desactivada']);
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
