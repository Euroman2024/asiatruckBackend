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

/**
 * La categoría y el proveedor deben existir en la base de la empresa.
 * (Antes, si no llegaban, se guardaba siempre la categoría 1 y el proveedor 1.)
 */
function validar_referencia($conn, $tabla, $id) {
    $stmt = $conn->prepare("SELECT 1 FROM $tabla WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    if ($id > 0 && $stmt->get_result()->fetch_row()) {
        return true;
    }
    $mensajes = [
        'categorias_repuestos' => 'Selecciona una categoría válida',
        'proveedores' => 'Selecciona un proveedor válido',
    ];
    http_response_code(400);
    echo json_encode(['error' => $mensajes[$tabla]]);
    return false;
}

require_once 'inventario_lib.php';

/** El costo (sin IVA) y su valor con IVA solo los ven quienes tienen permiso (no el vendedor) */
function mostrar_costos(array $row) {
    if (puede('repuestos.ver_costos')) {
        $row['costo'] = (float)($row['costo'] ?? 0);
        $row['costo_iva'] = con_iva($row['costo']);
    } else {
        unset($row['costo']);
    }
    return $row;
}

// ── Marcas (empresas con el módulo 'marcas') ─────────────────────────────────

/** Marcas de varios repuestos: [repuesto_id => [['id' => .., 'nombre' => ..], ...]] */
function marcas_de_repuestos($conn, array $ids) {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids || !modulo_activo('marcas')) return [];
    $lista = implode(',', $ids);
    $resultado = [];
    $q = $conn->query("SELECT rm.repuesto_id, m.id, m.nombre FROM repuesto_marcas rm
                         JOIN marcas m ON m.id = rm.marca_id
                        WHERE rm.repuesto_id IN ($lista) ORDER BY m.nombre");
    while ($q && $f = $q->fetch_assoc()) {
        $resultado[(int)$f['repuesto_id']][] = ['id' => (int)$f['id'], 'nombre' => $f['nombre']];
    }
    return $resultado;
}

/** Ids de marca recibidos, validados contra la base. Devuelve null (y responde 400) si alguno no existe */
function leer_marcas($conn, $valor) {
    $ids = array_values(array_unique(array_filter(array_map('intval', is_array($valor) ? $valor : []))));
    if (!$ids) return [];
    $lista = implode(',', $ids);
    $q = $conn->query("SELECT COUNT(*) AS n FROM marcas WHERE id IN ($lista)");
    if (!$q || (int)$q->fetch_assoc()['n'] !== count($ids)) {
        http_response_code(400);
        echo json_encode(['error' => 'Alguna de las marcas elegidas no existe. Vuelve a seleccionarlas.']);
        return null;
    }
    return $ids;
}

/** Reemplaza las marcas de un repuesto */
function guardar_marcas($conn, $repuesto_id, array $marca_ids) {
    inv_ejecutar($conn, "DELETE FROM repuesto_marcas WHERE repuesto_id = ?", 'i', $repuesto_id);
    foreach ($marca_ids as $marca_id) {
        inv_ejecutar($conn, "INSERT INTO repuesto_marcas (repuesto_id, marca_id) VALUES (?, ?)", 'ii', $repuesto_id, $marca_id);
    }
}

// ── Fotos (empresas con el módulo 'pagina_web') ──────────────────────────────

const MAX_FOTOS = 8;
const MAX_BYTES_FOTO = 3 * 1024 * 1024; // el navegador las reduce antes de enviarlas

/** Fotos recibidas (data URL de imagen o enlace https). Devuelve null (y responde 400) si no son válidas */
function leer_imagenes($valor) {
    if (!is_array($valor)) $valor = [];
    $fotos = array_values(array_filter($valor, 'is_string'));
    if (count($fotos) > MAX_FOTOS) {
        http_response_code(400);
        echo json_encode(['error' => 'Máximo ' . MAX_FOTOS . ' fotos por repuesto']);
        return null;
    }
    foreach ($fotos as $foto) {
        $es_imagen = preg_match('#^data:image/(png|jpe?g|webp|gif);base64,#', $foto) || preg_match('#^https://#', $foto);
        if (!$es_imagen || strlen($foto) > MAX_BYTES_FOTO * 1.4) {
            http_response_code(400);
            echo json_encode(['error' => 'Alguna foto no es válida o es demasiado pesada']);
            return null;
        }
    }
    return $fotos;
}

function guardar_imagenes($conn, $repuesto_id, array $fotos) {
    $json = json_encode($fotos);
    inv_ejecutar($conn, "UPDATE repuestos SET imagenes = ? WHERE id = ?", 'si', $json, $repuesto_id);
}

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            // Obtener un repuesto por ID
            $id = intval($_GET['id']);
            $sql = "SELECT r.*, p.nombre AS proveedor, c.nombre AS categoria 
                    FROM repuestos r 
                    LEFT JOIN proveedores p ON r.proveedor_id = p.id 
                    LEFT JOIN categorias_repuestos c ON r.categoria_id = c.id 
                    WHERE r.id = $id";
            $result = $conn->query($sql);
            if ($result && $row = $result->fetch_assoc()) {
                // Convertir números para mejor manejo en frontend                $row['precio'] = floatval($row['precio']);
                $row['precio_iva'] = floatval($row['precio']) * 1.15;
                $row['stock'] = intval($row['stock']);
                $row['stock_minimo'] = intval($row['stock_minimo']);
                $row['Cod_Clientes'] = $row['Cod_Clientes'] ?? null;
                if (modulo_activo('marcas')) {
                    $row['marcas'] = marcas_de_repuestos($conn, [$id])[$id] ?? [];
                }
                $fotos = json_decode($row['imagenes'] ?? '[]', true);
                $row['imagenes'] = is_array($fotos) ? $fotos : [];

                echo json_encode([
                    'success' => true,
                    'repuesto' => mostrar_costos($row),
                    'message' => 'Repuesto encontrado'
                ]);
            } else {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'message' => 'Repuesto no encontrado',
                    'repuesto' => null
                ]);
            }
        } else {
            // Listar y filtrar repuestos
            $where = [];
            if (isset($_GET['busqueda'])) {
                $busqueda = $conn->real_escape_string($_GET['busqueda']);
                $where[] = "(r.codigo LIKE '%$busqueda%' OR r.descripcion LIKE '%$busqueda%' OR p.nombre LIKE '%$busqueda%' OR r.Cod_Clientes LIKE '%$busqueda%')";
            }
            if (isset($_GET['categoria']) && $_GET['categoria'] !== 'todas') {
                $categoria = $conn->real_escape_string($_GET['categoria']);
                $where[] = "r.categoria_id = '$categoria'";
            }
            if (isset($_GET['stock'])) {
                if ($_GET['stock'] === 'bajo') {
                    $where[] = "r.stock <= r.stock_minimo AND r.stock > 0";
                } elseif ($_GET['stock'] === 'agotado') {
                    $where[] = "r.stock = 0";
                } elseif ($_GET['stock'] === 'disponible') {
                    $where[] = "r.stock > r.stock_minimo";
                }
            }
            $sql_base = "FROM repuestos r LEFT JOIN proveedores p ON r.proveedor_id = p.id LEFT JOIN categorias_repuestos c ON r.categoria_id = c.id";
            $where_sql = count($where) > 0 ? (" WHERE " . implode(' AND ', $where)) : "";
            // Total count
            $sql_count = "SELECT COUNT(*) as total " . $sql_base . $where_sql;
            $result_count = $conn->query($sql_count);
            $total = 0;
            if ($result_count && $row_count = $result_count->fetch_assoc()) {
                $total = (int)$row_count['total'];
            }

            // Pagination: si no se especifica limit, traer todos los repuestos
            $limit = isset($_GET['limit']) ? intval($_GET['limit']) : null;
            $offset = isset($_GET['offset']) ? intval($_GET['offset']) : 0;
            if ($limit !== null && $limit < 1) $limit = 20;
            if ($offset < 0) $offset = 0;

            $orden = 'r.codigo';
            if (isset($_GET['orden'])) {
                $ordenes = ['codigo','descripcion','precio','stock'];
                if (in_array($_GET['orden'], $ordenes)) {
                    $orden = 'r.' . $_GET['orden'];
                }
            }

            $sql = "SELECT r.*, p.nombre AS proveedor, c.nombre AS categoria " . $sql_base . $where_sql . " ORDER BY $orden";
            if ($limit !== null) {
                $sql .= " LIMIT $limit OFFSET $offset";
            }
            $result = $conn->query($sql);
            if (!$result) {
                // Si el error es de permisos, devolver 403, si no, 500
                if (strpos(strtolower($conn->error), 'denied') !== false || strpos(strtolower($conn->error), 'permis') !== false) {
                    http_response_code(403);
                } else {
                    http_response_code(500);
                }
                echo json_encode([
                    'error' => $conn->error,
                    'sql' => $sql
                ]);
                break;
            }
            $data = [];
            while ($row = $result->fetch_assoc()) {
                // Las fotos pesan: la lista solo indica cuántas hay (el detalle las trae completas)
                $fotos = json_decode($row['imagenes'] ?? '[]', true);
                $row['fotos'] = is_array($fotos) ? count($fotos) : 0;
                unset($row['imagenes']);
                $data[] = mostrar_costos($row);
            }
            if (modulo_activo('marcas')) {
                $marcas = marcas_de_repuestos($conn, array_column($data, 'id'));
                foreach ($data as &$fila) {
                    $fila['marcas'] = $marcas[(int)$fila['id']] ?? [];
                }
                unset($fila);
            }
            // Si hay paginación (limit), devolver objeto con data y total
            if ($limit !== null) {
                echo json_encode([
                    'data' => $data,
                    'total' => $total
                ]);
            } else {
                // Si no hay paginación, solo array plano
                echo json_encode($data);
            }
        }
        break;    case 'POST':
        exigir('repuestos.editar', 'No tienes permiso para crear repuestos');
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) $input = $_POST;

        $codigo       = $conn->real_escape_string($input['codigo'] ?? '');
        $descripcion  = $conn->real_escape_string($input['descripcion'] ?? '');
        $categoria_id = intval($input['categoria_id'] ?? 0);
        $proveedor_id = intval($input['proveedor_id'] ?? 0);
        if (!validar_referencia($conn, 'categorias_repuestos', $categoria_id)
            || !validar_referencia($conn, 'proveedores', $proveedor_id)) {
            break;
        }
        $marca_ids = modulo_activo('marcas') ? leer_marcas($conn, $input['marca_ids'] ?? []) : [];
        if ($marca_ids === null) {
            break;
        }
        $fotos = modulo_activo('pagina_web') ? leer_imagenes($input['imagenes'] ?? []) : [];
        if ($fotos === null) {
            break;
        }
        $precio       = floatval($input['precio'] ?? 0);
        $stock        = intval($input['stock'] ?? 0);
        $stock_minimo = intval($input['stock_minimo'] ?? 0);
        $ubicacion    = isset($input['ubicacion'])    && $input['ubicacion']    !== '' ? $conn->real_escape_string($input['ubicacion'])    : null;
        $estado       = isset($input['estado'])       && $input['estado']       !== '' ? $conn->real_escape_string($input['estado'])       : 'activo';
        $notas        = isset($input['notas'])        && $input['notas']        !== '' ? $conn->real_escape_string($input['notas'])        : null;
        $cod_clientes = isset($input['Cod_Clientes']) && $input['Cod_Clientes'] !== '' ? $conn->real_escape_string($input['Cod_Clientes']) : null;
        $fecha        = date('Y-m-d H:i:s');
        // Con kárdex el repuesto nace en 0 y su stock inicial entra como documento "Saldo inicial"
        $stock_columna = modulo_activo('ingresos_egresos') ? 0 : $stock;

        $sql_insert = "INSERT INTO repuestos
            (codigo, descripcion, categoria_id, proveedor_id, precio, stock, stock_minimo, ubicacion, estado, notas, Cod_Clientes, fecha_registro, fecha_actualizacion)
            VALUES (
                '$codigo', '$descripcion', $categoria_id, $proveedor_id, $precio, $stock_columna, $stock_minimo,
                " . ($ubicacion    === null ? "NULL" : "'$ubicacion'")    . ",
                " . ($estado       === null ? "NULL" : "'$estado'")       . ",
                " . ($notas        === null ? "NULL" : "'$notas'")        . ",
                " . ($cod_clientes === null ? "NULL" : "'$cod_clientes'") . ",
                '$fecha', '$fecha'
            )";

        if (modulo_activo('ingresos_egresos')) {
            // Kárdex: el repuesto se crea con stock 0 y el stock inicial entra como documento
            // "Saldo inicial" con su costo (sin IVA). Ambos se guardan juntos o ninguno.
            // Se trabaja con precios unitarios: si no se indica un costo aparte, se usa el precio sin IVA.
            $costo = $input['costo'] ?? $input['precio'] ?? null;
            if ($stock < 0) {
                http_response_code(400);
                echo json_encode(['error' => 'El stock inicial no puede ser negativo']);
                break;
            }
            if ($stock > 0) {
                exigir('inventario.ajustar', 'Solo el superadministrador puede cargar stock inicial. Crea el repuesto con stock 0 y registra una compra en Inventario.');
                if (!is_numeric($costo) || $costo < 0) {
                    http_response_code(400);
                    echo json_encode(['error' => 'Indica el costo unitario sin IVA del stock inicial']);
                    break;
                }
            }
            try {
                $resultado = en_transaccion($conn, function () use ($conn, $sql_insert, $stock, $costo, $codigo, $marca_ids, $fotos) {
                    if (!$conn->query($sql_insert)) {
                        throw new ErrorInventario($conn->error);
                    }
                    $nuevo_id = (int)$conn->insert_id;
                    guardar_marcas($conn, $nuevo_id, $marca_ids);
                    if ($fotos) {
                        guardar_imagenes($conn, $nuevo_id, $fotos);
                    }
                    $saldo = null;
                    if ($stock > 0) {
                        $saldo = inv_registrar_documento($conn, [
                            'tipo' => 'saldo_inicial',
                            'observacion' => "Stock inicial al crear el repuesto $codigo",
                        ], [['repuesto_id' => $nuevo_id, 'cantidad' => $stock, 'costo_unitario' => (float)$costo]]);
                    }
                    return ['id' => $nuevo_id, 'saldo_inicial' => $saldo];
                });
                web_marcar_repuesto($resultado['id'], 'completo'); // se publica en la página web
                echo json_encode(['success' => true] + $resultado);
            } catch (Throwable $e) {
                inv_responder_error($e);
            }
        } elseif ($conn->query($sql_insert)) {
            $nuevo_id = (int)$conn->insert_id;
            if ($marca_ids) {
                guardar_marcas($conn, $nuevo_id, $marca_ids);
            }
            if ($fotos) {
                guardar_imagenes($conn, $nuevo_id, $fotos);
            }
            web_marcar_repuesto($nuevo_id, 'completo');
            echo json_encode(['success' => true, 'id' => $nuevo_id]);
        } else {
            http_response_code(400);
            echo json_encode(['error' => $conn->error]);
        }
        break;    case 'PUT':
    case 'PATCH':
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) { parse_str(file_get_contents('php://input'), $input); }
        exigir('repuestos.editar', 'No tienes permiso para editar repuestos');
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            // Kárdex: el stock no se edita a mano, solo cambia con ingresos y egresos
            if (array_key_exists('stock', $input) && modulo_activo('ingresos_egresos')) {
                $actual = $conn->query("SELECT stock FROM repuestos WHERE id = $id");
                $actual = $actual ? $actual->fetch_assoc() : null;
                if ($actual && (int)$input['stock'] !== (int)$actual['stock']) {
                    http_response_code(409);
                    echo json_encode(['error' => 'El stock solo cambia con ingresos y egresos de inventario']);
                    break;
                }
                unset($input['stock']);
            }
            if (array_key_exists('categoria_id', $input)
                && !validar_referencia($conn, 'categorias_repuestos', intval($input['categoria_id']))) {
                break;
            }
            if (array_key_exists('proveedor_id', $input)
                && !validar_referencia($conn, 'proveedores', intval($input['proveedor_id']))) {
                break;
            }
            // Marcas: si llega la lista, reemplaza por completo las del repuesto
            $marca_ids = null;
            if (array_key_exists('marca_ids', $input) && modulo_activo('marcas')) {
                $marca_ids = leer_marcas($conn, $input['marca_ids']);
                if ($marca_ids === null) {
                    break;
                }
                guardar_marcas($conn, $id, $marca_ids);
            }
            // Fotos: si llega la lista, reemplaza por completo las del repuesto
            if (array_key_exists('imagenes', $input) && modulo_activo('pagina_web')) {
                $fotos = leer_imagenes($input['imagenes']);
                if ($fotos === null) {
                    break;
                }
                guardar_imagenes($conn, $id, $fotos);
            }
            $campos = ['codigo','descripcion','categoria_id','proveedor_id','precio','stock','stock_minimo','ubicacion','estado','notas','Cod_Clientes'];
            $sets = [];
            foreach ($campos as $campo) {
                if (array_key_exists($campo, $input)) {
                    $valor = ($input[$campo] === null || $input[$campo] === '') ? null : $conn->real_escape_string($input[$campo]);
                    $sets[] = $valor === null ? "`$campo` = NULL" : "`$campo` = '$valor'";
                }
            }
            $sets[] = "`fecha_actualizacion` = '" . date('Y-m-d H:i:s') . "'";
            if (count($sets) > 0) {
                $sql = "UPDATE repuestos SET ".implode(',', $sets)." WHERE id = $id";
                if ($conn->query($sql)) {
                    web_marcar_repuesto($id, 'completo'); // la página web recibe los cambios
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
        exigir('repuestos.eliminar', 'Solo el superadministrador puede eliminar repuestos');
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            if (modulo_activo('ingresos_egresos')) {
                $con_historial = $conn->query("SELECT 1 FROM inventario_movimientos WHERE repuesto_id = $id LIMIT 1");
                if ($con_historial && $con_historial->num_rows > 0) {
                    http_response_code(409);
                    echo json_encode(['error' => 'El repuesto tiene movimientos en el kárdex y no se puede eliminar. Márcalo como inactivo o descontinuado.']);
                    break;
                }
            }
            $fila_codigo = $conn->query("SELECT codigo FROM repuestos WHERE id = $id");
            $codigo_eliminado = $fila_codigo ? ($fila_codigo->fetch_row()[0] ?? null) : null;
            $sql = "DELETE FROM repuestos WHERE id = $id";
            if ($conn->query($sql)) {
                // También deja de mostrarse en la página web
                $sync = ($codigo_eliminado !== null && modulo_activo('pagina_web')) ? web_eliminar_repuesto($codigo_eliminado) : null;
                echo json_encode(['success' => true, 'sincronizacion_web' => $sync]);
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
