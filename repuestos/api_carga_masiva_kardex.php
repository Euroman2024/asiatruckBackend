<?php
// Carga masiva de repuestos desde Excel para empresas con kárdex ('ingresos_egresos').
// (Las empresas sin kárdex siguen usando api_carga_masiva_repuestos.php como antes.)
//
//   POST { simular, fecha, documento_respaldo, observacion,
//          filas: [{ fila, codigo, descripcion, categoria, marcas, proveedor, precio, stock,
//                    stock_minimo, ubicacion, notas, cod_cliente, imagenes[] }] }
//
// - simular = true: solo revisa y devuelve qué pasaría con cada fila; no guarda nada.
// - Todo o nada: si una sola fila tiene errores no se guarda ninguna.
// - Código nuevo: se crea el repuesto y su stock entra en UN documento de saldo inicial (SI-...)
//   valorado al precio sin IVA (así se maneja el costo en esta empresa).
// - Código existente: se actualizan sus datos, pero NUNCA su stock (eso es un ingreso o ajuste).
// - Categorías, marcas y proveedores que no existan se crean por nombre.
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin, ngrok-skip-browser-warning");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}
header('Content-Type: application/json; charset=utf-8');

require_once 'conexion.php';
require_once 'inventario_lib.php';

function responder($codigo, array $datos) {
    http_response_code($codigo);
    echo json_encode($datos);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['error' => 'Método no permitido']);
}
if ($conn->connect_errno) {
    responder(500, ['error' => 'No se pudo conectar con la base de datos']);
}
if (!modulo_activo('ingresos_egresos')) {
    responder(404, ['error' => 'Esta carga masiva es para empresas con control de inventario (kárdex)']);
}
exigir('repuestos.carga_masiva', 'No tienes permiso para la carga masiva de repuestos');

const CM_MAX_FILAS = 2000;
const CM_MAX_FOTOS = 8;
const CM_MAX_BYTES_FOTO = 3 * 1024 * 1024;

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input) || !isset($input['filas']) || !is_array($input['filas'])) {
    responder(400, ['error' => 'Formato incorrecto: se esperaba la lista de filas del Excel']);
}
if (count($input['filas']) === 0) {
    responder(400, ['error' => 'El archivo no tiene filas para cargar']);
}
if (count($input['filas']) > CM_MAX_FILAS) {
    responder(400, ['error' => 'Máximo ' . CM_MAX_FILAS . ' filas por carga: divide el archivo']);
}

$simular = !empty($input['simular']);
$fecha = trim((string)($input['fecha'] ?? '')) ?: date('Y-m-d');
$respaldo = mb_substr(trim((string)($input['documento_respaldo'] ?? '')), 0, 100);
$observacion = mb_substr(trim((string)($input['observacion'] ?? '')), 0, 500);
$con_marcas = modulo_activo('marcas');

/** Texto limpio (espacios internos simples); null si queda vacío */
function cm_texto($valor) {
    if ($valor === null || is_array($valor)) return null;
    $t = trim(preg_replace('/\s+/u', ' ', (string)$valor));
    return $t === '' ? null : $t;
}

/** Número desde Excel: acepta 12.5, "12,5" y "1.234,56". null si está vacío, false si no es número */
function cm_numero($valor) {
    if ($valor === null || $valor === '') return null;
    if (is_int($valor) || is_float($valor)) return (float)$valor;
    $t = str_replace([' ', '$'], '', trim((string)$valor));
    if ($t === '') return null;
    if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $t)) {
        $t = str_replace(['.', ','], ['', '.'], $t);
    } else {
        $t = str_replace(',', '.', $t);
    }
    return is_numeric($t) ? (float)$t : false;
}

/** Lista de marcas: array o texto separado por comas, punto y coma o barras */
function cm_lista($valor) {
    $partes = is_array($valor) ? $valor : preg_split('/[,;|\/]+/', (string)($valor ?? ''));
    $limpias = [];
    foreach ($partes as $p) {
        $p = cm_texto($p);
        if ($p !== null) $limpias[mb_strtolower($p)] = $p;
    }
    return array_values($limpias);
}

/** Catálogo (categorías, marcas o proveedores) como nombre en minúsculas => id */
function cm_catalogo($conn, $tabla) {
    $mapa = [];
    $q = $conn->query("SELECT id, nombre FROM $tabla");
    while ($q && $f = $q->fetch_assoc()) {
        $mapa[mb_strtolower(trim($f['nombre']))] = (int)$f['id'];
    }
    return $mapa;
}

$categorias = cm_catalogo($conn, 'categorias_repuestos');
$proveedores = cm_catalogo($conn, 'proveedores');
$marcas = $con_marcas ? cm_catalogo($conn, 'marcas') : [];
$nuevas = ['categorias' => [], 'marcas' => [], 'proveedores' => []];

// Repuestos que ya existen (por código, sin distinguir mayúsculas)
$existentes = [];
$q = $conn->query("SELECT id, codigo, stock FROM repuestos");
while ($q && $f = $q->fetch_assoc()) {
    $existentes[mb_strtolower(trim($f['codigo']))] = ['id' => (int)$f['id'], 'stock' => (int)$f['stock']];
}

// 1) Revisar cada fila sin tocar la base
$revisadas = [];
$vistos = [];
$resumen = ['filas' => 0, 'crear' => 0, 'actualizar' => 0, 'con_errores' => 0, 'con_avisos' => 0, 'unidades' => 0, 'valor_sin_iva' => 0.0];

foreach ($input['filas'] as $i => $f) {
    $f = is_array($f) ? $f : [];
    $n = (int)($f['fila'] ?? ($i + 2));
    $errores = [];
    $avisos = [];

    $codigo = cm_texto($f['codigo'] ?? null);
    $descripcion = cm_texto($f['descripcion'] ?? null);
    $categoria = cm_texto($f['categoria'] ?? null);
    $proveedor = cm_texto($f['proveedor'] ?? null);
    $ubicacion = cm_texto($f['ubicacion'] ?? null);
    $cod_cliente = cm_texto($f['cod_cliente'] ?? null); // código alterno / de referencia (Cod_Clientes)
    $notas = isset($f['notas']) && !is_array($f['notas']) && trim((string)$f['notas']) !== '' ? trim((string)$f['notas']) : null;
    $lista_marcas = cm_lista($f['marcas'] ?? null);
    $precio = cm_numero($f['precio'] ?? null);
    $stock = cm_numero($f['stock'] ?? null);
    $stock_minimo = cm_numero($f['stock_minimo'] ?? null);

    if ($codigo === null) {
        $errores[] = 'Falta el código';
    } elseif (mb_strlen($codigo) > 50) {
        $errores[] = 'El código tiene más de 50 caracteres';
    } elseif (isset($vistos[mb_strtolower($codigo)])) {
        $errores[] = 'Código repetido en el archivo (también está en la fila ' . $vistos[mb_strtolower($codigo)] . ')';
    } else {
        $vistos[mb_strtolower($codigo)] = $n;
    }
    if ($descripcion === null) $errores[] = 'Falta la descripción';
    if ($categoria === null) {
        $errores[] = 'Falta la categoría';
    } elseif (mb_strlen($categoria) > 100) {
        $errores[] = 'La categoría tiene más de 100 caracteres';
    }
    if ($precio === null) {
        $errores[] = 'Falta el precio sin IVA';
    } elseif ($precio === false || $precio <= 0 || $precio > 99999999) {
        $errores[] = 'El precio sin IVA debe ser un número mayor que 0';
    }
    if ($stock === false || ($stock !== null && ($stock < 0 || floor($stock) != $stock))) {
        $errores[] = 'El stock debe ser un número entero, 0 o mayor';
    }
    if ($stock_minimo === false || ($stock_minimo !== null && ($stock_minimo < 0 || floor($stock_minimo) != $stock_minimo))) {
        $errores[] = 'El stock mínimo debe ser un número entero, 0 o mayor';
    }
    if ($ubicacion !== null && mb_strlen($ubicacion) > 50) $errores[] = 'La ubicación tiene más de 50 caracteres';
    if ($cod_cliente !== null && mb_strlen($cod_cliente) > 100) $errores[] = 'El código de referencia tiene más de 100 caracteres';
    if ($proveedor !== null && mb_strlen($proveedor) > 255) $errores[] = 'El proveedor tiene más de 255 caracteres';
    foreach ($lista_marcas as $m) {
        if (mb_strlen($m) > 100) $errores[] = "La marca \"$m\" tiene más de 100 caracteres";
    }
    if (!$con_marcas && count($lista_marcas) > 0) {
        $avisos[] = 'Las marcas no se usan en esta empresa: se ignoran';
        $lista_marcas = [];
    }

    // Fotos: data URL de imagen (las extrae el navegador del Excel)
    $fotos = null;
    if (isset($f['imagenes']) && is_array($f['imagenes']) && count($f['imagenes']) > 0) {
        $fotos = [];
        foreach ($f['imagenes'] as $foto) {
            if (!is_string($foto) || !preg_match('#^data:image/(png|jpe?g|webp|gif);base64,#i', $foto)) {
                $errores[] = 'Una de las fotos no es una imagen válida';
                break;
            }
            if (strlen($foto) > CM_MAX_BYTES_FOTO * 1.37) {
                $errores[] = 'Una de las fotos pesa más de 3 MB';
                break;
            }
            $fotos[] = $foto;
        }
        $fotos = array_slice($fotos, 0, CM_MAX_FOTOS);
    }

    $existente = $codigo !== null ? ($existentes[mb_strtolower($codigo)] ?? null) : null;
    $accion = $existente ? 'actualizar' : 'crear';
    $stock_entero = $stock === null || $stock === false ? 0 : (int)$stock;

    if ($existente && $stock !== null && $stock !== false && $stock_entero !== $existente['stock']) {
        $avisos[] = "Ya existe con stock {$existente['stock']}: se actualizan sus datos, pero el stock no se cambia aquí (registra un ingreso o ajuste en Inventario)";
    }

    // Catálogos que se crearán (se informan una sola vez)
    if ($categoria !== null && !isset($categorias[mb_strtolower($categoria)])) {
        $nuevas['categorias'][mb_strtolower($categoria)] = $categoria;
    }
    if ($proveedor !== null && !isset($proveedores[mb_strtolower($proveedor)])) {
        $nuevas['proveedores'][mb_strtolower($proveedor)] = $proveedor;
    }
    foreach ($lista_marcas as $m) {
        if (!isset($marcas[mb_strtolower($m)])) $nuevas['marcas'][mb_strtolower($m)] = $m;
    }

    $resumen['filas']++;
    if (count($errores) > 0) {
        $resumen['con_errores']++;
    } else {
        $resumen[$accion]++;
        if ($accion === 'crear' && $stock_entero > 0) {
            $resumen['unidades'] += $stock_entero;
            $resumen['valor_sin_iva'] += $stock_entero * round((float)$precio, 2);
        }
    }
    if (count($avisos) > 0) $resumen['con_avisos']++;

    $revisadas[] = [
        'fila' => $n,
        'codigo' => $codigo,
        'accion' => $accion,
        'errores' => $errores,
        'avisos' => $avisos,
        // Datos ya limpios para guardar
        'datos' => [
            'id' => $existente['id'] ?? null,
            'descripcion' => $descripcion,
            'categoria' => $categoria,
            'proveedor' => $proveedor,
            'marcas' => $lista_marcas,
            'marcas_enviadas' => array_key_exists('marcas', $f) && count($lista_marcas) > 0,
            'precio' => is_float($precio) ? round($precio, 2) : null,
            'stock' => $stock_entero,
            'stock_minimo' => is_float($stock_minimo) ? (int)$stock_minimo : null,
            'ubicacion' => $ubicacion,
            'cod_cliente' => $cod_cliente,
            'notas' => $notas,
            'fotos' => $fotos,
        ],
    ];
}

$resumen['valor_sin_iva'] = round($resumen['valor_sin_iva'], 2);
$resumen['valor_con_iva'] = con_iva($resumen['valor_sin_iva']);
$resumen['categorias_nuevas'] = array_values($nuevas['categorias']);
$resumen['marcas_nuevas'] = array_values($nuevas['marcas']);
$resumen['proveedores_nuevos'] = array_values($nuevas['proveedores']);

$errores_generales = [];
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || !strtotime($fecha)) {
    $errores_generales[] = 'La fecha del saldo inicial no es válida';
} elseif ($fecha > date('Y-m-d')) {
    $errores_generales[] = 'La fecha del saldo inicial no puede ser futura';
}
if ($resumen['unidades'] > 0 && !puede('inventario.ajustar')) {
    $errores_generales[] = 'Hay repuestos nuevos con stock: el saldo inicial solo lo puede registrar el superadministrador. Pídele que haga la carga, o pon el stock en 0 y registra después una compra.';
}

$puede_cargar = $resumen['con_errores'] === 0 && count($errores_generales) === 0;
$reporte = [
    'success' => true,
    'simulado' => $simular,
    'puede_cargar' => $puede_cargar,
    'resumen' => $resumen,
    'errores_generales' => $errores_generales,
    'filas' => array_map(fn($r) => [
        'fila' => $r['fila'],
        'codigo' => $r['codigo'],
        'accion' => $r['accion'],
        'errores' => $r['errores'],
        'avisos' => $r['avisos'],
    ], $revisadas),
];

if ($simular) {
    responder(200, $reporte);
}
if (!$puede_cargar) {
    responder(422, ['success' => false, 'error' => 'El archivo tiene errores: revisa las filas marcadas. No se guardó nada.'] + $reporte);
}

// 2) Guardar todo en una sola transacción
/** Id de un catálogo por nombre; lo crea si no existe */
function cm_id_catalogo($conn, $tabla, array &$mapa, $nombre) {
    $clave = mb_strtolower($nombre);
    if (!isset($mapa[$clave])) {
        inv_ejecutar($conn, "INSERT INTO $tabla (nombre, estado) VALUES (?, 'activo')", 's', $nombre);
        $mapa[$clave] = (int)$conn->insert_id;
    }
    return $mapa[$clave];
}

try {
    $resultado = en_transaccion($conn, function () use ($conn, $revisadas, &$categorias, &$proveedores, &$marcas, $con_marcas, $fecha, $respaldo, $observacion) {
        // Proveedor por defecto para repuestos nuevos sin proveedor: el 1 ("Proveedor general") o el primero
        $defecto = inv_ejecutar($conn, "SELECT id FROM proveedores ORDER BY id = 1 DESC, id LIMIT 1")->get_result()->fetch_assoc();

        $lineas_si = [];
        $creados = 0;
        $actualizados = 0;
        foreach ($revisadas as $r) {
            $d = $r['datos'];
            $categoria_id = cm_id_catalogo($conn, 'categorias_repuestos', $categorias, $d['categoria']);
            $proveedor_id = $d['proveedor'] !== null ? cm_id_catalogo($conn, 'proveedores', $proveedores, $d['proveedor']) : null;
            $fotos_json = $d['fotos'] !== null ? json_encode($d['fotos']) : null;

            if ($r['accion'] === 'crear') {
                $proveedor_id = $proveedor_id ?? ($defecto ? (int)$defecto['id'] : null);
                if (!$proveedor_id) throw new ErrorInventario('No hay proveedores registrados: crea uno o indica el proveedor en el Excel');
                inv_ejecutar(
                    $conn,
                    "INSERT INTO repuestos (codigo, descripcion, categoria_id, proveedor_id, precio, stock, stock_minimo, ubicacion, estado, notas, Cod_Clientes, imagenes, fecha_registro, fecha_actualizacion)
                     VALUES (?, ?, ?, ?, ?, 0, ?, ?, 'activo', ?, ?, ?, NOW(), NOW())",
                    'ssiidissss',
                    $r['codigo'], $d['descripcion'], $categoria_id, $proveedor_id, $d['precio'],
                    $d['stock_minimo'] ?? 0, $d['ubicacion'], $d['notas'], $d['cod_cliente'], $fotos_json
                );
                $id = (int)$conn->insert_id;
                $creados++;
                if ($d['stock'] > 0) {
                    $lineas_si[] = ['repuesto_id' => $id, 'cantidad' => $d['stock'], 'costo_unitario' => $d['precio']];
                }
            } else {
                $id = (int)$d['id'];
                inv_ejecutar(
                    $conn,
                    "UPDATE repuestos SET descripcion = ?, categoria_id = ?, precio = ?, fecha_actualizacion = NOW() WHERE id = ?",
                    'sidi', $d['descripcion'], $categoria_id, $d['precio'], $id
                );
                // Lo que viene vacío en el Excel no borra lo que ya tenía el repuesto
                if ($proveedor_id) inv_ejecutar($conn, "UPDATE repuestos SET proveedor_id = ? WHERE id = ?", 'ii', $proveedor_id, $id);
                if ($d['stock_minimo'] !== null) inv_ejecutar($conn, "UPDATE repuestos SET stock_minimo = ? WHERE id = ?", 'ii', $d['stock_minimo'], $id);
                if ($d['ubicacion'] !== null) inv_ejecutar($conn, "UPDATE repuestos SET ubicacion = ? WHERE id = ?", 'si', $d['ubicacion'], $id);
                if ($d['notas'] !== null) inv_ejecutar($conn, "UPDATE repuestos SET notas = ? WHERE id = ?", 'si', $d['notas'], $id);
                if ($d['cod_cliente'] !== null) inv_ejecutar($conn, "UPDATE repuestos SET Cod_Clientes = ? WHERE id = ?", 'si', $d['cod_cliente'], $id);
                if ($fotos_json !== null) inv_ejecutar($conn, "UPDATE repuestos SET imagenes = ? WHERE id = ?", 'si', $fotos_json, $id);
                $actualizados++;
            }

            if ($con_marcas && $d['marcas_enviadas']) {
                inv_ejecutar($conn, "DELETE FROM repuesto_marcas WHERE repuesto_id = ?", 'i', $id);
                foreach ($d['marcas'] as $m) {
                    $marca_id = cm_id_catalogo($conn, 'marcas', $marcas, $m);
                    inv_ejecutar($conn, "INSERT IGNORE INTO repuesto_marcas (repuesto_id, marca_id) VALUES (?, ?)", 'ii', $id, $marca_id);
                }
            }
            web_marcar_repuesto($id, 'completo');
        }

        $documento = null;
        if (count($lineas_si) > 0) {
            $documento = inv_registrar_documento($conn, [
                'tipo' => 'saldo_inicial',
                'fecha' => $fecha,
                'documento_respaldo' => $respaldo !== '' ? $respaldo : null,
                'observacion' => 'Carga masiva desde Excel' . ($observacion !== '' ? ": $observacion" : ''),
            ], $lineas_si);
        }
        return ['creados' => $creados, 'actualizados' => $actualizados, 'documento' => $documento];
    });
} catch (Throwable $e) {
    $GLOBALS['web_pendientes'] = []; // nada quedó guardado: no hay nada que enviar a la web
    inv_responder_error($e);
    exit();
}

// Responder ya y enviar a la página web después (con cientos de repuestos tarda): el estado de
// cada envío se ve en Inventario, columna "Página web"
$conn->close();
ignore_user_abort(true);
$cuerpo = json_encode(['success' => true] + $resultado + $reporte);
header('Content-Length: ' . strlen($cuerpo));
header('Connection: close');
http_response_code(200);
echo $cuerpo;
while (ob_get_level() > 0) {
    ob_end_flush();
}
flush();
