<?php
// Cambios que llegan DESDE la página web (cuando se edita el catálogo en su panel).
// No usa sesión de usuario: la web se identifica con la clave compartida de pagina_web.php
// (header "x-clave-sincronizacion"), que además indica de qué empresa es.
//
//   POST                              { sku, sku_anterior?, nombre, descripcion?, precio, categoria, marcas[], imagenes[] }
//        → actualiza (o crea) el repuesto por código = SKU. NUNCA toca el stock: solo cambia con el kárdex.
//          Responde con su codigo_cliente (si no tenía, se genera) para que la web lo muestre en vez del SKU.
//   POST ?recurso=repuesto_eliminar   { sku }
//        → el repuesto se eliminó en la web: aquí queda INACTIVO (conserva su historial de kárdex)
//   POST ?recurso=catalogo            { tipo: categoria|marca, accion: guardar|eliminar, nombre, nombre_anterior?, descripcion? }
//        → guardar: crea, renombra (busca por nombre_anterior) o reactiva. eliminar: la deja inactiva.
//
// No reenvía nada a la web (evita que los cambios reboten entre los dos sistemas).
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, x-clave-sincronizacion");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}
header('Content-Type: application/json; charset=utf-8');

define('PERMITIR_SIN_SESION', true);
require_once 'conexion.php';
require_once 'inventario_lib.php'; // inv_ejecutar, en_transaccion, ErrorInventario

function responder($codigo, array $datos) {
    http_response_code($codigo);
    echo json_encode($datos);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['error' => 'Método no permitido']);
}

// ¿Qué empresa envía? La que tenga esa clave
$recibida = array_change_key_case(getallheaders(), CASE_LOWER)['x-clave-sincronizacion'] ?? '';
$configuraciones = file_exists(__DIR__ . '/pagina_web.php') ? require __DIR__ . '/pagina_web.php' : [];
$empresa = null;
foreach ($configuraciones as $clave_empresa => $config) {
    if ($recibida !== '' && hash_equals((string)$config['clave'], $recibida)) {
        $empresa = $clave_empresa;
    }
}
if (!$empresa || !conectar_empresa($empresa) || $conexion->connect_errno) {
    responder(401, ['error' => 'Clave de sincronización inválida']);
}
if (!modulo_activo('pagina_web')) {
    responder(403, ['error' => 'La conexión con la página web no está activa para esta empresa']);
}
$usuario_actual = ['user_id' => 0, 'nombre' => 'Página web', 'rol' => 'superadmin'];

$input = json_decode(file_get_contents('php://input'), true) ?: [];
$recurso = $_GET['recurso'] ?? 'repuesto';

function limpiar_nombre($valor) {
    return trim(preg_replace('/\s+/', ' ', (string)$valor));
}

/** Id por nombre (sin distinguir mayúsculas); si no existe se crea y si estaba inactiva se reactiva */
function id_por_nombre($conn, $tabla, $nombre) {
    $nombre = limpiar_nombre($nombre);
    $fila = inv_ejecutar($conn, "SELECT id, estado FROM $tabla WHERE LOWER(nombre) = LOWER(?) LIMIT 1", 's', $nombre)->get_result()->fetch_assoc();
    if ($fila) {
        if ($fila['estado'] === 'inactivo') inv_ejecutar($conn, "UPDATE $tabla SET estado = 'activo' WHERE id = ?", 'i', $fila['id']);
        return (int)$fila['id'];
    }
    inv_ejecutar($conn, "INSERT INTO $tabla (nombre, estado) VALUES (?, 'activo')", 's', $nombre);
    return (int)$conn->insert_id;
}

try {
    if ($recurso === 'catalogo') {
        responder(200, ['success' => true] + sincronizar_catalogo($conn, $input));
    }
    if ($recurso === 'repuesto_eliminar') {
        $sku = trim((string)($input['sku'] ?? ''));
        if ($sku === '') responder(400, ['error' => 'SKU no válido']);
        $fila = inv_ejecutar($conn, "SELECT id FROM repuestos WHERE codigo = ?", 's', $sku)->get_result()->fetch_assoc();
        if (!$fila) responder(200, ['success' => true, 'accion' => 'no_existia', 'sku' => $sku]);
        inv_ejecutar($conn, "UPDATE repuestos SET estado = 'inactivo', fecha_actualizacion = NOW(), web_sincronizado_en = NOW(), web_error = NULL WHERE id = ?", 'i', $fila['id']);
        responder(200, ['success' => true, 'accion' => 'desactivado', 'sku' => $sku]);
    }
    if ($recurso !== 'repuesto') {
        responder(400, ['error' => 'Recurso no válido']);
    }
    responder(200, ['success' => true] + sincronizar_repuesto($conn, $input));
} catch (Throwable $e) {
    inv_responder_error($e);
}

/** Categoría o marca que llega de la web */
function sincronizar_catalogo($conn, array $input) {
    $tablas = ['categoria' => 'categorias_repuestos', 'marca' => 'marcas'];
    $tipo = $input['tipo'] ?? '';
    $accion = $input['accion'] ?? '';
    $nombre = limpiar_nombre($input['nombre'] ?? '');
    $anterior = limpiar_nombre($input['nombre_anterior'] ?? '') ?: $nombre;
    if (!isset($tablas[$tipo]) || !in_array($accion, ['guardar', 'eliminar'], true) || $nombre === '' || mb_strlen($nombre) > 100) {
        throw new ErrorInventario('Datos de catálogo no válidos');
    }
    $tabla = $tablas[$tipo];
    $singular = $tipo === 'marca' ? 'marca' : 'categoría';

    return en_transaccion($conn, function () use ($conn, $tabla, $tipo, $accion, $nombre, $anterior, $singular, $input) {
        $actual = inv_ejecutar($conn, "SELECT id, nombre FROM $tabla WHERE LOWER(nombre) = LOWER(?) LIMIT 1 FOR UPDATE", 's', $anterior)
            ->get_result()->fetch_assoc();

        if ($accion === 'eliminar') {
            if (!$actual) return ['accion' => 'no_existia', 'nombre' => $nombre];
            $sql = $tipo === 'categoria'
                ? "SELECT COUNT(*) FROM repuestos WHERE categoria_id = ? AND estado = 'activo'"
                : "SELECT COUNT(*) FROM repuesto_marcas rm JOIN repuestos r ON r.id = rm.repuesto_id WHERE rm.marca_id = ? AND r.estado = 'activo'";
            $en_uso = (int)inv_ejecutar($conn, $sql, 'i', $actual['id'])->get_result()->fetch_row()[0];
            if ($en_uso > 0) {
                throw new ErrorInventario("En el sistema de proformas la $singular \"{$actual['nombre']}\" la usan $en_uso "
                    . ($en_uso === 1 ? 'repuesto activo' : 'repuestos activos'), 409);
            }
            inv_ejecutar($conn, "UPDATE $tabla SET estado = 'inactivo' WHERE id = ?", 'i', $actual['id']);
            return ['accion' => 'desactivada', 'nombre' => $actual['nombre']];
        }

        // guardar: renombrar / reactivar la existente, o crearla
        if ($actual) {
            $otra = inv_ejecutar($conn, "SELECT id FROM $tabla WHERE LOWER(nombre) = LOWER(?) AND id <> ?", 'si', $nombre, $actual['id'])
                ->get_result()->fetch_assoc();
            if ($otra) {
                throw new ErrorInventario("En el sistema de proformas ya existe otra $singular llamada \"$nombre\"", 409);
            }
            inv_ejecutar($conn, "UPDATE $tabla SET nombre = ?, estado = 'activo' WHERE id = ?", 'si', $nombre, $actual['id']);
            $id = (int)$actual['id'];
            $resultado = $actual['nombre'] === $nombre ? 'actualizada' : 'renombrada';
        } else {
            $id = id_por_nombre($conn, $tabla, $nombre); // por si ya existía con el nombre nuevo
            $resultado = 'creada';
        }
        if ($tipo === 'categoria' && array_key_exists('descripcion', $input)) {
            $descripcion = trim((string)$input['descripcion']) ?: null;
            inv_ejecutar($conn, "UPDATE categorias_repuestos SET descripcion = ? WHERE id = ?", 'si', $descripcion, $id);
        }
        return ['accion' => $resultado, 'id' => $id, 'nombre' => $nombre];
    });
}

/** Repuesto que llega de la web (creado o editado en su panel) */
function sincronizar_repuesto($conn, array $input) {
    $sku = trim((string)($input['sku'] ?? ''));
    $sku_anterior = trim((string)($input['sku_anterior'] ?? '')) ?: $sku;
    if ($sku === '' || mb_strlen($sku) > 50) {
        throw new ErrorInventario('SKU no válido');
    }

    return en_transaccion($conn, function () use ($conn, $input, $sku, $sku_anterior) {
        $existente = inv_ejecutar($conn, "SELECT id FROM repuestos WHERE codigo = ? FOR UPDATE", 's', $sku_anterior)->get_result()->fetch_assoc();

        $nombre = isset($input['nombre']) ? trim((string)$input['nombre']) : null;
        $notas = array_key_exists('descripcion', $input) ? (trim((string)$input['descripcion']) ?: null) : false;
        $precio = isset($input['precio']) && is_numeric($input['precio']) ? round((float)$input['precio'], 2) : null;
        $categoria_id = !empty($input['categoria']) ? id_por_nombre($conn, 'categorias_repuestos', $input['categoria']) : null;

        $fotos = null;
        if (isset($input['imagenes']) && is_array($input['imagenes'])) {
            $fotos = array_values(array_filter($input['imagenes'], fn($f) => is_string($f)
                && (preg_match('#^data:image/[a-z0-9.+-]+;base64,#i', $f) || preg_match('#^https?://#', $f))));
            $fotos = array_slice($fotos, 0, 10);
        }

        if ($existente) {
            $id = (int)$existente['id'];
            if ($sku !== $sku_anterior) {
                $ocupado = inv_ejecutar($conn, "SELECT 1 FROM repuestos WHERE codigo = ? AND id <> ?", 'si', $sku, $id)->get_result()->fetch_row();
                if ($ocupado) throw new ErrorInventario("Ya existe otro repuesto con el código $sku en proformas");
                inv_ejecutar($conn, "UPDATE repuestos SET codigo = ? WHERE id = ?", 'si', $sku, $id);
            }
            if ($nombre) inv_ejecutar($conn, "UPDATE repuestos SET descripcion = ? WHERE id = ?", 'si', $nombre, $id);
            if ($notas !== false) inv_ejecutar($conn, "UPDATE repuestos SET notas = ? WHERE id = ?", 'si', $notas, $id);
            if ($precio !== null) inv_ejecutar($conn, "UPDATE repuestos SET precio = ? WHERE id = ?", 'di', $precio, $id);
            if ($categoria_id) inv_ejecutar($conn, "UPDATE repuestos SET categoria_id = ? WHERE id = ?", 'ii', $categoria_id, $id);
            // Si se publica (o se edita) en la web es porque está a la venta: queda activo
            inv_ejecutar($conn, "UPDATE repuestos SET estado = 'activo' WHERE id = ?", 'i', $id);
            $accion = 'actualizado';
        } else {
            if (!$nombre || $precio === null || !$categoria_id) {
                throw new ErrorInventario("El repuesto $sku no existe en proformas: se necesita nombre, precio y categoría para crearlo");
            }
            // Proveedor por defecto: el 1 ("Proveedor general") o el primero que exista
            $prov = inv_ejecutar($conn, "SELECT id FROM proveedores ORDER BY id = 1 DESC, id LIMIT 1")->get_result()->fetch_assoc();
            if (!$prov) throw new ErrorInventario('No hay proveedores registrados en proformas');
            $notas_nuevo = $notas === false ? null : $notas;
            inv_ejecutar(
                $conn,
                "INSERT INTO repuestos (codigo, descripcion, categoria_id, proveedor_id, precio, stock, stock_minimo, estado, notas, fecha_registro, fecha_actualizacion)
                 VALUES (?, ?, ?, ?, ?, 0, 0, 'activo', ?, NOW(), NOW())",
                'ssiids', $sku, $nombre, $categoria_id, $prov['id'], $precio, $notas_nuevo
            );
            $id = (int)$conn->insert_id;
            $accion = 'creado';
        }

        if (isset($input['marcas']) && is_array($input['marcas'])) {
            inv_ejecutar($conn, "DELETE FROM repuesto_marcas WHERE repuesto_id = ?", 'i', $id);
            foreach (array_unique(array_filter(array_map('trim', $input['marcas']))) as $marca) {
                $marca_id = id_por_nombre($conn, 'marcas', $marca);
                inv_ejecutar($conn, "INSERT IGNORE INTO repuesto_marcas (repuesto_id, marca_id) VALUES (?, ?)", 'ii', $id, $marca_id);
            }
        }
        if ($fotos !== null) {
            $json = json_encode($fotos);
            inv_ejecutar($conn, "UPDATE repuestos SET imagenes = ? WHERE id = ?", 'si', $json, $id);
        }
        // Los dos sistemas quedan iguales
        inv_ejecutar($conn, "UPDATE repuestos SET fecha_actualizacion = NOW(), web_sincronizado_en = NOW(), web_error = NULL WHERE id = ?", 'i', $id);

        // Código cliente (el público): se genera aquí si no tiene y se devuelve para que la web lo guarde
        $cod_actual = inv_ejecutar($conn, "SELECT Cod_Clientes FROM repuestos WHERE id = ?", 'i', $id)->get_result()->fetch_row()[0] ?? '';
        $codigo_cliente = codigo_cliente_asegurar($conn, $id, $sku, $cod_actual);

        return ['accion' => $accion, 'id' => $id, 'sku' => $sku, 'codigo_cliente' => $codigo_cliente];
    });
}
