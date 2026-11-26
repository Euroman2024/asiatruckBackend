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

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $sql = "SELECT ot.*, c.nombre AS cliente_nombre, c.ruc AS cliente_ruc, v.marca, v.modelo, v.placa 
                    FROM ordenes_trabajo ot
                    LEFT JOIN clientes c ON ot.cliente_id = c.id
                    LEFT JOIN vehiculos v ON ot.vehiculo_id = v.id
                    WHERE ot.id = $id";
            $result = $conn->query($sql);
            if ($result && $row = $result->fetch_assoc()) {
                echo json_encode($row);
            } else {
                http_response_code(404);
                echo json_encode(['error' => 'Orden de Trabajo no encontrada']);
            }
        } else {
            // Mostrar órdenes activas
            $sql = "SELECT ot.*, c.nombre AS cliente_nombre, v.placa, v.marca, v.modelo
                    FROM ordenes_trabajo ot
                    LEFT JOIN clientes c ON ot.cliente_id = c.id
                    LEFT JOIN vehiculos v ON ot.vehiculo_id = v.id
                    WHERE ot.activo = 1 
                    ORDER BY ot.fecha_ingreso DESC, ot.id DESC";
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

        $numero = isset($input['numero']) ? $input['numero'] : null;
        $cliente_id = isset($input['cliente_id']) ? intval($input['cliente_id']) : null;
        $vehiculo_id = isset($input['vehiculo_id']) ? intval($input['vehiculo_id']) : null;
        $entidad_id = isset($input['entidad_id']) ? intval($input['entidad_id']) : 1;
        
        // CORRECCION MAS ROBUSTA PARA FECHA INGRESO
        if (isset($input['fecha_ingreso']) && trim($input['fecha_ingreso']) !== '') {
            $fecha_ingreso = trim($input['fecha_ingreso']);
            if (strlen($fecha_ingreso) === 10) {
                $fecha_ingreso .= ' 00:00:00';
            }
        } else {
            $fecha_ingreso = date('Y-m-d H:i:s');
        }
        $fecha_salida = isset($input['fecha_salida']) ? $input['fecha_salida'] : null;
        $kilometraje = isset($input['kilometraje']) ? $input['kilometraje'] : null;
        $factura_ne_nro = isset($input['factura_ne_nro']) ? $input['factura_ne_nro'] : null;
        $trabajos_pendientes = isset($input['trabajos_pendientes']) ? $input['trabajos_pendientes'] : null;
        
        $subtotal_trabajo = isset($input['subtotal_trabajo']) ? floatval($input['subtotal_trabajo']) : 0;
        $subtotal_repuestos = isset($input['subtotal_repuestos']) ? floatval($input['subtotal_repuestos']) : 0;
        $iva_porcentaje = isset($input['iva_porcentaje']) ? floatval($input['iva_porcentaje']) : 15.00;
        $iva_valor = isset($input['iva_valor']) ? floatval($input['iva_valor']) : 0;
        $total = isset($input['total']) ? floatval($input['total']) : 0;
        
        $version = isset($input['version']) ? intval($input['version']) : 1;
        $id_referencia = isset($input['id_referencia']) && $input['id_referencia'] !== '' ? intval($input['id_referencia']) : null;
        $estado = isset($input['estado']) ? $input['estado'] : 'ingresado';
        $usuario_creacion = isset($input['usuario_creacion']) ? $input['usuario_creacion'] : 'sistema';

        $stmt = $conn->prepare("INSERT INTO ordenes_trabajo (numero, version, id_referencia, cliente_id, vehiculo_id, entidad_id, fecha_ingreso, fecha_salida, kilometraje, factura_ne_nro, trabajos_pendientes, subtotal_trabajo, subtotal_repuestos, iva_porcentaje, iva_valor, total, estado, usuario_creacion) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        
        $stmt->bind_param('siiiiisssssdddddss', 
            $numero, $version, $id_referencia, $cliente_id, $vehiculo_id, $entidad_id, 
            $fecha_ingreso, $fecha_salida, $kilometraje, $factura_ne_nro, 
            $trabajos_pendientes, $subtotal_trabajo, $subtotal_repuestos, 
            $iva_porcentaje, $iva_valor, $total, $estado, $usuario_creacion
        );

        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'id' => $conn->insert_id]);
        } else {
            http_response_code(400);
            echo json_encode(['error' => $stmt->error]);
        }
        break;

    case 'PUT':
    case 'PATCH':
        // Manejar datos de entrada para PUT/PATCH
        $raw_input = file_get_contents('php://input');
        $input = json_decode($raw_input, true);
        if (!$input) {
            parse_str($raw_input, $input);
        }

        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $campos = [
                'numero', 'version', 'id_referencia', 'cliente_id', 'vehiculo_id', 'entidad_id', 'fecha_ingreso', 
                'fecha_salida', 'kilometraje', 'factura_ne_nro', 'trabajos_pendientes', 
                'subtotal_trabajo', 'subtotal_repuestos', 'iva_porcentaje', 'iva_valor', 
                'total', 'estado', 'usuario_creacion', 'activo'
            ];
            $sets = [];
            foreach ($campos as $campo) {
                if (isset($input[$campo])) {
                    $valor = $conn->real_escape_string($input[$campo]);
                    $sets[] = "$campo = '$valor'";
                }
            }
            if (count($sets) > 0 && modulo_activo('ingresos_egresos')) {
                // Kárdex: al pasar a facturado se descuenta lo que haya en stock (lo que falte queda
                // como "fuera de inventario"); al salir de facturado o desactivarla se anula el egreso.
                $anterior = $conn->query("SELECT estado, activo FROM ordenes_trabajo WHERE id = $id");
                $anterior = $anterior ? $anterior->fetch_assoc() : null;
                $old_estado = $anterior['estado'] ?? '';
                $nuevo_estado = isset($input['estado']) ? (string)$input['estado'] : $old_estado;
                $desactiva = isset($input['activo']) && (string)$input['activo'] === '0' && ($anterior['activo'] ?? '1') == '1';
                $entra = $old_estado !== 'facturado' && $nuevo_estado === 'facturado';
                $sale = $old_estado === 'facturado' && ($nuevo_estado !== 'facturado' || $desactiva);
                if ($entra || $sale) {
                    exigir('documentos.facturar', 'Solo un administrador puede facturar o quitar la facturación de una orden de trabajo');
                }
                $sql = "UPDATE ordenes_trabajo SET " . implode(',', $sets) . " WHERE id = $id";
                try {
                    $egreso = en_transaccion($conn, function () use ($conn, $sql, $id, $entra, $sale, $nuevo_estado) {
                        inv_ejecutar($conn, $sql);
                        if ($sale) {
                            inv_reversar_origen($conn, 'orden_trabajo', $id, "La orden de trabajo dejó de estar facturada ($nuevo_estado)");
                        }
                        if ($entra) {
                            return inv_egreso_por_origen($conn, 'orden_trabajo', $id);
                        }
                        return null;
                    });
                    echo json_encode(['success' => true, 'egreso' => $egreso]);
                } catch (Throwable $e) {
                    inv_responder_error($e);
                }
            } elseif (count($sets) > 0) {
                $sql = "UPDATE ordenes_trabajo SET " . implode(',', $sets) . " WHERE id = $id";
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
        exigir('documentos.eliminar', 'Solo un administrador puede eliminar órdenes de trabajo');
        if (isset($_GET['id']) && modulo_activo('ingresos_egresos')) {
            // Kárdex: si estaba facturada, se anula su egreso (vuelve el stock) junto con la desactivación
            $id = intval($_GET['id']);
            try {
                en_transaccion($conn, function () use ($conn, $id) {
                    $fila = inv_ejecutar($conn, "SELECT estado FROM ordenes_trabajo WHERE id = ? FOR UPDATE", 'i', $id)
                        ->get_result()->fetch_assoc();
                    if (!$fila) {
                        throw new ErrorInventario('Orden de trabajo no encontrada');
                    }
                    if ($fila['estado'] === 'facturado') {
                        exigir('documentos.facturar', 'Solo un administrador puede eliminar una orden de trabajo facturada');
                        inv_reversar_origen($conn, 'orden_trabajo', $id, 'Orden de trabajo facturada eliminada');
                    }
                    inv_ejecutar($conn, "UPDATE ordenes_trabajo SET activo = 0 WHERE id = ?", 'i', $id);
                });
                echo json_encode(['success' => true, 'message' => 'Orden de trabajo desactivada']);
            } catch (Throwable $e) {
                inv_responder_error($e);
            }
        } elseif (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            // Soft delete
            $sql = "UPDATE ordenes_trabajo SET activo = 0 WHERE id = $id";
            if ($conn->query($sql)) {
                echo json_encode(['success' => true, 'message' => 'Orden de trabajo desactivada']);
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
