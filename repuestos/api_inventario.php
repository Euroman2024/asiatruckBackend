<?php
// Inventario (kárdex) de la empresa de la sesión. Solo para empresas con 'ingresos_egresos'.
//
//   GET  ?vista=stock[&busqueda=]                         stock, reservado, disponible y valor
//   GET  ?vista=documentos[&tipo=&desde=&hasta=]          documentos de ingreso / egreso
//   GET  ?vista=documento&id=                             un documento con sus líneas
//   GET  ?vista=kardex&repuesto_id=[&desde=&hasta=]       kárdex de un repuesto
//   POST ?accion=registrar  {tipo, fecha, proveedor_id, documento_respaldo, observacion,
//                            lineas: [{repuesto_id, cantidad, costo_unitario}]}
//   POST ?accion=anular     {documento_id, motivo}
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
require_once 'inventario_lib.php';

if ($conn->connect_errno) {
    http_response_code(500);
    echo json_encode(['error' => 'No se pudo conectar con la base de datos']);
    exit();
}
if (!modulo_activo('ingresos_egresos')) {
    http_response_code(404);
    echo json_encode(['error' => 'El control de inventario no está activo para esta empresa']);
    exit();
}
exigir('inventario.ver');

$ver_costos = puede('repuestos.ver_costos');

/** Fecha AAAA-MM-DD válida o null */
function fecha_param($nombre) {
    $v = $_GET[$nombre] ?? '';
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
}

/** Quita los campos de costo para quien no puede verlos; agrega el valor con IVA para quien sí */
function filtrar_costos(array $fila, array $campos, $ver_costos) {
    foreach ($campos as $campo) {
        if (!array_key_exists($campo, $fila)) continue;
        if ($ver_costos) {
            $fila[$campo] = (float)$fila[$campo];
            $fila[$campo . '_iva'] = con_iva($fila[$campo]);
        } else {
            unset($fila[$campo]);
        }
    }
    return $fila;
}

try {
    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            $vista = $_GET['vista'] ?? 'stock';

            if ($vista === 'stock') {
                $sql = "SELECT r.id, r.codigo, r.descripcion, c.nombre AS categoria, p.nombre AS proveedor,
                               r.stock, r.stock_reservado, r.stock_minimo, r.costo, r.precio, r.estado,
                               r.web_sincronizado_en, r.web_error
                          FROM repuestos r
                          LEFT JOIN categorias_repuestos c ON c.id = r.categoria_id
                          LEFT JOIN proveedores p ON p.id = r.proveedor_id";
                $busqueda = trim($_GET['busqueda'] ?? '');
                if ($busqueda !== '') {
                    $like = '%' . $busqueda . '%';
                    $stmt = inv_ejecutar($conn, "$sql WHERE r.codigo LIKE ? OR r.descripcion LIKE ? ORDER BY r.codigo", 'ss', $like, $like);
                } else {
                    $stmt = inv_ejecutar($conn, "$sql ORDER BY r.codigo");
                }
                $filas = [];
                $resumen = ['productos' => 0, 'unidades' => 0, 'bajo_minimo' => 0, 'valor_total' => 0.0];
                foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
                    $f['stock'] = (int)$f['stock'];
                    $f['stock_reservado'] = (int)round((float)$f['stock_reservado']);
                    $f['stock_minimo'] = (int)$f['stock_minimo'];
                    $f['disponible'] = $f['stock'] - $f['stock_reservado'];
                    $f['valor_total'] = round($f['stock'] * (float)$f['costo'], 2);
                    $resumen['productos']++;
                    $resumen['unidades'] += $f['stock'];
                    $resumen['valor_total'] += $f['valor_total'];
                    if ($f['stock'] <= $f['stock_minimo']) $resumen['bajo_minimo']++;
                    if (!$ver_costos) unset($f['valor_total']);
                    $filas[] = filtrar_costos($f, ['costo'], $ver_costos);
                }
                $resumen['valor_total'] = round($resumen['valor_total'], 2);
                if (!$ver_costos) unset($resumen['valor_total']);
                echo json_encode(['data' => $filas, 'resumen' => $resumen]);
                break;
            }

            if ($vista === 'documentos') {
                $where = [];
                $tipos = '';
                $params = [];
                if (!empty($_GET['tipo']) && isset(TIPOS_DOCUMENTO[$_GET['tipo']])) {
                    $where[] = 'd.tipo = ?'; $tipos .= 's'; $params[] = $_GET['tipo'];
                }
                if (in_array($_GET['naturaleza'] ?? '', ['ingreso', 'egreso'], true)) {
                    $where[] = 'd.naturaleza = ?'; $tipos .= 's'; $params[] = $_GET['naturaleza'];
                }
                if ($desde = fecha_param('desde')) { $where[] = 'd.fecha >= ?'; $tipos .= 's'; $params[] = $desde; }
                if ($hasta = fecha_param('hasta')) { $where[] = 'd.fecha <= ?'; $tipos .= 's'; $params[] = $hasta; }
                $sql = "SELECT d.id, d.numero, d.tipo, d.naturaleza, d.fecha, d.documento_respaldo, d.origen_tipo, d.origen_id,
                               d.observacion, d.total_costo, d.estado, d.usuario_nombre, d.creado_en,
                               p.nombre AS proveedor, c.nombre AS cliente,
                               (SELECT COUNT(*) FROM inventario_movimientos m WHERE m.documento_id = d.id) AS lineas
                          FROM inventario_documentos d
                          LEFT JOIN proveedores p ON p.id = d.proveedor_id
                          LEFT JOIN clientes c ON c.id = d.cliente_id"
                     . (count($where) ? ' WHERE ' . implode(' AND ', $where) : '')
                     . " ORDER BY d.id DESC LIMIT 500";
                $filas = inv_ejecutar($conn, $sql, $tipos, ...$params)->get_result()->fetch_all(MYSQLI_ASSOC);
                $filas = array_map(function ($f) use ($ver_costos) {
                    $f['tipo_nombre'] = TIPOS_DOCUMENTO[$f['tipo']]['nombre'];
                    return filtrar_costos($f, ['total_costo'], $ver_costos);
                }, $filas);
                echo json_encode($filas);
                break;
            }

            if ($vista === 'documento') {
                $id = intval($_GET['id'] ?? 0);
                $doc = inv_ejecutar(
                    $conn,
                    "SELECT d.*, p.nombre AS proveedor, c.nombre AS cliente, a.numero AS anula_a_numero
                       FROM inventario_documentos d
                       LEFT JOIN proveedores p ON p.id = d.proveedor_id
                       LEFT JOIN clientes c ON c.id = d.cliente_id
                       LEFT JOIN inventario_documentos a ON a.id = d.anula_a_id
                      WHERE d.id = ?",
                    'i', $id
                )->get_result()->fetch_assoc();
                if (!$doc) {
                    http_response_code(404);
                    echo json_encode(['error' => 'Documento no encontrado']);
                    break;
                }
                $doc['tipo_nombre'] = TIPOS_DOCUMENTO[$doc['tipo']]['nombre'];
                $anulado_por = inv_ejecutar($conn, "SELECT id, numero FROM inventario_documentos WHERE anula_a_id = ?", 'i', $id)
                    ->get_result()->fetch_assoc();
                $doc['anulacion'] = $anulado_por ?: null;
                $lineas = inv_ejecutar(
                    $conn,
                    "SELECT m.*, r.codigo, r.descripcion FROM inventario_movimientos m
                       JOIN repuestos r ON r.id = m.repuesto_id
                      WHERE m.documento_id = ? ORDER BY m.id",
                    'i', $id
                )->get_result()->fetch_all(MYSQLI_ASSOC);
                $doc = filtrar_costos($doc, ['total_costo'], $ver_costos);
                $doc['lineas'] = array_map(
                    fn($l) => filtrar_costos($l, ['costo_unitario', 'costo_total', 'costo_promedio_anterior', 'costo_promedio_nuevo'], $ver_costos),
                    $lineas
                );
                echo json_encode($doc);
                break;
            }

            if ($vista === 'kardex') {
                $repuesto_id = intval($_GET['repuesto_id'] ?? 0);
                $repuesto = inv_ejecutar($conn, "SELECT id, codigo, descripcion, stock, stock_reservado, stock_minimo, costo FROM repuestos WHERE id = ?", 'i', $repuesto_id)
                    ->get_result()->fetch_assoc();
                if (!$repuesto) {
                    http_response_code(404);
                    echo json_encode(['error' => 'Repuesto no encontrado']);
                    break;
                }
                $where = ['m.repuesto_id = ?'];
                $tipos = 'i';
                $params = [$repuesto_id];
                if ($desde = fecha_param('desde')) { $where[] = 'd.fecha >= ?'; $tipos .= 's'; $params[] = $desde; }
                if ($hasta = fecha_param('hasta')) { $where[] = 'd.fecha <= ?'; $tipos .= 's'; $params[] = $hasta; }
                $movimientos = inv_ejecutar(
                    $conn,
                    "SELECT m.id, m.naturaleza, m.cantidad, m.costo_unitario, m.costo_total, m.stock_anterior, m.stock_nuevo,
                            m.costo_promedio_nuevo, m.cantidad_fuera_inventario, m.creado_en,
                            d.id AS documento_id, d.numero, d.tipo, d.fecha, d.documento_respaldo, d.estado, d.usuario_nombre,
                            d.observacion, p.nombre AS proveedor, c.nombre AS cliente
                       FROM inventario_movimientos m
                       JOIN inventario_documentos d ON d.id = m.documento_id
                       LEFT JOIN proveedores p ON p.id = d.proveedor_id
                       LEFT JOIN clientes c ON c.id = d.cliente_id
                      WHERE " . implode(' AND ', $where) . "
                      ORDER BY m.id",
                    $tipos, ...$params
                )->get_result()->fetch_all(MYSQLI_ASSOC);
                $movimientos = array_map(function ($m) use ($ver_costos) {
                    $m['tipo_nombre'] = TIPOS_DOCUMENTO[$m['tipo']]['nombre'];
                    return filtrar_costos($m, ['costo_unitario', 'costo_total', 'costo_promedio_nuevo'], $ver_costos);
                }, $movimientos);
                echo json_encode([
                    'repuesto' => filtrar_costos($repuesto, ['costo'], $ver_costos),
                    'movimientos' => $movimientos,
                ]);
                break;
            }

            http_response_code(400);
            echo json_encode(['error' => 'Vista no válida']);
            break;

        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            $accion = $_GET['accion'] ?? '';

            if ($accion === 'registrar') {
                $tipo = $input['tipo'] ?? '';
                $permiso = TIPOS_DOCUMENTO[$tipo]['permiso'] ?? null;
                if (!$permiso || $tipo === 'anulacion') {
                    http_response_code(400);
                    echo json_encode(['error' => 'Este tipo de documento no se registra a mano']);
                    break;
                }
                exigir($permiso, 'No tienes permiso para registrar este tipo de movimiento');

                // Respaldo obligatorio según el tipo de documento
                $respaldo = trim((string)($input['documento_respaldo'] ?? ''));
                $observacion = trim((string)($input['observacion'] ?? ''));
                if (in_array($tipo, ['compra', 'devolucion_proveedor'], true) && empty($input['proveedor_id'])) {
                    throw new ErrorInventario('Selecciona el proveedor');
                }
                if ($tipo === 'compra' && $respaldo === '') {
                    throw new ErrorInventario('Indica el número de la factura de compra');
                }
                if (in_array($tipo, ['ajuste_positivo', 'ajuste_negativo', 'devolucion_cliente', 'devolucion_proveedor'], true) && $observacion === '') {
                    throw new ErrorInventario('Escribe el motivo del movimiento');
                }
                $lineas = is_array($input['lineas'] ?? null) ? $input['lineas'] : [];

                $documento = en_transaccion($conn, fn() => inv_registrar_documento($conn, [
                    'tipo' => $tipo,
                    'fecha' => $input['fecha'] ?? null,
                    'proveedor_id' => $input['proveedor_id'] ?? null,
                    'documento_respaldo' => $respaldo,
                    'observacion' => $observacion,
                ], $lineas));
                http_response_code(201);
                echo json_encode(['success' => true, 'documento' => $documento]);
                break;
            }

            if ($accion === 'sincronizar_web') {
                // Reenvía a la página web un repuesto (repuesto_id) o todos: carga inicial o reintento tras un error
                exigir('repuestos.editar', 'No tienes permiso para sincronizar con la página web');
                if (!modulo_activo('pagina_web')) {
                    throw new ErrorInventario('La conexión con la página web no está activa para esta empresa');
                }
                set_time_limit(0);
                $ids = !empty($input['repuesto_id'])
                    ? [(int)$input['repuesto_id']]
                    : array_column(inv_ejecutar($conn, "SELECT id FROM repuestos ORDER BY id")->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
                $resumen = ['enviados' => 0, 'errores' => 0, 'detalle_errores' => [], 'catalogo_enviado' => 0];
                // Envío completo: primero las categorías y marcas activas (también las que aún no tienen repuestos)
                if (empty($input['repuesto_id'])) {
                    $catalogo = [
                        'categoria' => "SELECT nombre FROM categorias_repuestos WHERE estado IS NULL OR estado = 'activo' ORDER BY nombre",
                        'marca' => modulo_activo('marcas') ? "SELECT nombre FROM marcas WHERE estado = 'activo' ORDER BY nombre" : null,
                    ];
                    foreach ($catalogo as $tipo_web => $sql) {
                        if (!$sql) continue;
                        foreach (inv_ejecutar($conn, $sql)->get_result()->fetch_all(MYSQLI_ASSOC) as $fila) {
                            $r = web_enviar_catalogo($tipo_web, 'guardar', $fila['nombre']);
                            if ($r['ok']) { $resumen['catalogo_enviado']++; continue; }
                            $resumen['errores']++;
                            if (count($resumen['detalle_errores']) < 10) $resumen['detalle_errores'][] = $r['error'];
                            if ($r['sin_conexion']) {
                                echo json_encode(['success' => false] + $resumen);
                                break 3; // la web no responde: no tiene sentido seguir
                            }
                        }
                    }
                }
                foreach ($ids as $id) {
                    $r = web_enviar_repuesto($conn, (int)$id, 'completo');
                    if ($r['ok']) {
                        $resumen['enviados']++;
                        continue;
                    }
                    $resumen['errores']++;
                    if (count($resumen['detalle_errores']) < 10) $resumen['detalle_errores'][] = $r['error'];
                    if ($r['sin_conexion']) {
                        $resumen['errores'] += count($ids) - $resumen['enviados'] - $resumen['errores'];
                        break; // la web no responde: no tiene sentido seguir
                    }
                }
                echo json_encode(['success' => $resumen['errores'] === 0] + $resumen);
                break;
            }

            if ($accion === 'anular') {
                exigir('inventario.anular', 'Solo el superadministrador puede anular documentos de inventario');
                $id = intval($input['documento_id'] ?? 0);
                $anulacion = en_transaccion($conn, fn() => inv_anular_documento($conn, $id, $input['motivo'] ?? ''));
                echo json_encode(['success' => true, 'anulacion' => $anulacion]);
                break;
            }

            http_response_code(400);
            echo json_encode(['error' => 'Acción no válida']);
            break;

        default:
            http_response_code(405);
            echo json_encode(['error' => 'Método no permitido']);
    }
} catch (Throwable $e) {
    inv_responder_error($e);
}
$conn->close();
