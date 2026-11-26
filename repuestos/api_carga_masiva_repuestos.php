<?php
// Capturar TODOS los errores PHP y guardarlos en el log
ini_set('display_errors', 0);
ini_set('log_errors', 1);
$log_file = __DIR__ . '/debug_import_errors.log';

set_error_handler(function($errno, $errstr, $errfile, $errline) use ($log_file) {
    $msg = date('Y-m-d H:i:s') . " [PHP ERROR $errno] $errstr en $errfile:$errline\n";
    file_put_contents($log_file, $msg, FILE_APPEND);
});

register_shutdown_function(function() use ($log_file) {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        $msg = date('Y-m-d H:i:s') . " [FATAL] {$error['message']} en {$error['file']}:{$error['line']}\n";
        file_put_contents($log_file, $msg, FILE_APPEND);
        http_response_code(500);
        echo json_encode(['error' => 'Error fatal PHP: ' . $error['message']]);
    }
});

set_exception_handler(function(Throwable $e) use ($log_file) {
    $msg = date('Y-m-d H:i:s') . " [EXCEPTION] " . $e->getMessage() . " en " . $e->getFile() . ":" . $e->getLine() . "\n";
    file_put_contents($log_file, $msg, FILE_APPEND);
    http_response_code(500);
    echo json_encode(['error' => 'Excepción no manejada: ' . $e->getMessage()]);
});

// ── CORS y preflight — SIEMPRE primero, antes de cualquier lógica ──
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, ngrok-skip-browser-warning");
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["error" => "Método no permitido"]);
    exit();
}

// ── Conexión a BD — después de CORS para que los errores tengan headers correctos ──
require_once 'conexion.php';
exigir('repuestos.carga_masiva', 'No tienes permiso para la carga masiva de repuestos');
// Con kárdex, el stock no puede entrar directo: la carga masiva se adaptará para registrar
// el saldo inicial cuando se reciba el formato del Excel de la empresa.
if (modulo_activo('ingresos_egresos')) {
    http_response_code(409);
    echo json_encode(['error' => 'La carga masiva aún no está habilitada para empresas con control de inventario (kárdex)']);
    exit();
}

if (!isset($conn) || $conn->connect_errno) {
    $errMsg = isset($conn) ? $conn->connect_error : 'No se pudo crear la conexión';
    $msg = date('Y-m-d H:i:s') . " [DB ERROR] $errMsg\n";
    file_put_contents($log_file, $msg, FILE_APPEND);
    http_response_code(500);
    echo json_encode(['error' => 'Error de conexión a la base de datos: ' . $errMsg]);
    exit();
}

// Guardar el JSON recibido para depuración
$raw_input = file_get_contents('php://input');
file_put_contents(__DIR__ . '/debug_import.log', date('Y-m-d H:i:s') . "\n" . $raw_input . "\n\n", FILE_APPEND);

$input = json_decode($raw_input, true);

if (json_last_error() !== JSON_ERROR_NONE) {
    $msg = date('Y-m-d H:i:s') . " [JSON ERROR] " . json_last_error_msg() . "\n";
    file_put_contents($log_file, $msg, FILE_APPEND);
    http_response_code(400);
    echo json_encode(['error' => 'JSON inválido: ' . json_last_error_msg()]);
    exit();
}

if (!isset($input['repuestos']) || !is_array($input['repuestos'])) {
    $msg = date('Y-m-d H:i:s') . " [INPUT ERROR] Formato incorrecto. Datos: " . print_r($input, true) . "\n";
    file_put_contents($log_file, $msg, FILE_APPEND);
    http_response_code(400);
    echo json_encode(['error' => 'Formato de datos incorrecto, se esperaba un array de repuestos.']);
    exit();
}

$inserted = 0;
$skipped = 0;
$errors = [];

// Función para limpiar valores numéricos con coma decimal (formato Excel español)
function limpiarNumero($valor) {
    if (!isset($valor) || $valor === '' || $valor === null) return 0;
    // Reemplazar coma por punto para decimales
    return str_replace(',', '.', $valor);
}

// Función para limpiar el código (quitar comas, espacios, etc.)
function limpiarCodigo($valor) {
    if (!isset($valor) || $valor === null) return null;
    // Reemplazar coma decimal por punto en caso de que Excel lo mande así
    return trim(str_replace(',', '.', $valor));
}

foreach ($input['repuestos'] as $index => $item) {
    // Limpiar código: reemplazar coma por punto (Excel español convierte 1111.1 en 1111,1)
    $codigo_raw = isset($item['codigo']) ? limpiarCodigo($item['codigo']) : null;
    $codigo = $codigo_raw !== null ? $conn->real_escape_string($codigo_raw) : null;

    $descripcion = isset($item['descripcion']) ? $conn->real_escape_string($item['descripcion']) : null;
    // categoria_id y proveedor_id: nunca 0 ni null — valor mínimo es 1
    $categoria_id_raw = isset($item['categoria_id']) ? intval($item['categoria_id']) : 0;
    $categoria_id = ($categoria_id_raw > 0) ? $categoria_id_raw : 1;
    $proveedor_id_raw = isset($item['proveedor_id']) ? intval($item['proveedor_id']) : 0;
    $proveedor_id = ($proveedor_id_raw > 0) ? $proveedor_id_raw : 1;

    // Limpiar precios con coma decimal (formato Excel español: 0,357 → 0.357)
    $precio = floatval(limpiarNumero($item['precio'] ?? 0));
    // NOTA: precio_iva es columna GENERADA en la BD — se omite del INSERT
    $stock = isset($item['stock']) ? intval($item['stock']) : 0;
    $stock_minimo = isset($item['stock_minimo']) ? intval($item['stock_minimo']) : 0;
    $ubicacion = isset($item['ubicacion']) && $item['ubicacion'] !== '' ? $conn->real_escape_string($item['ubicacion']) : null;
    $estado = isset($item['estado']) && $item['estado'] !== '' ? $conn->real_escape_string($item['estado']) : 'activo';
    $notas = isset($item['notas']) && $item['notas'] !== '' ? $conn->real_escape_string($item['notas']) : null;
    $cod_clientes = isset($item['Cod_Clientes']) && $item['Cod_Clientes'] !== '' ? $conn->real_escape_string($item['Cod_Clientes']) : null;
    $fecha_registro = date('Y-m-d H:i:s');
    $fecha_actualizacion = date('Y-m-d H:i:s');

    // Log de los valores procesados para depuración
    file_put_contents($log_file, date('Y-m-d H:i:s') . " [PROCESANDO fila " . ($index+1) . "] codigo='$codigo' descripcion='$descripcion' precio=$precio categoria_id=$categoria_id cod_clientes=" . ($cod_clientes ?? 'NULL') . "\n", FILE_APPEND);

    if (empty($codigo)) {
        $errors[] = ['fila' => $index + 1, 'codigo' => $codigo, 'error' => 'Código vacío, se omite el registro'];
        file_put_contents($log_file, date('Y-m-d H:i:s') . " [SKIP fila $index] Código vacío\n", FILE_APPEND);
        continue;
    }

    // Verificar si ya existe por codigo
    $sql_check = "SELECT id FROM repuestos WHERE LOWER(codigo) = LOWER('$codigo')";
    $result = $conn->query($sql_check);
    if ($result === false) {
        $err = $conn->error;
        $errors[] = ['fila' => $index + 1, 'codigo' => $codigo, 'error' => 'Error al consultar: ' . $err];
        file_put_contents($log_file, date('Y-m-d H:i:s') . " [DB ERROR CHECK fila $index] codigo=$codigo | $err\n", FILE_APPEND);
        continue;
    }
    
    if ($result->num_rows > 0) {
        // Ya existe, actualizar el inventario y precios
        $row = $result->fetch_assoc();
        $id_existente = $row['id'];
        
        $sql_update = "UPDATE repuestos SET 
                       descripcion = '$descripcion',
                       precio = $precio,
                       stock = $stock,
                       stock_minimo = $stock_minimo,
                       Cod_Clientes = " . ($cod_clientes === null ? "Cod_Clientes" : "'$cod_clientes'") . ",
                       fecha_actualizacion = '$fecha_actualizacion'
                       WHERE id = $id_existente";
                       
        try {
            if ($conn->query($sql_update)) {
                $inserted++; // Consideramos los actualizados como procesados exitosamente
            } else {
                $err = $conn->error;
                $errors[] = ['fila' => $index + 1, 'codigo' => $codigo, 'error' => 'Error al actualizar: ' . $err];
            }
        } catch (Exception $e) {
            $errors[] = ['fila' => $index + 1, 'codigo' => $codigo, 'error' => 'Excepción al actualizar: ' . $e->getMessage()];
        }
        continue;
    }

    // precio_iva es columna GENERADA en producción (calculada automáticamente desde precio)
    // NO incluirla en el INSERT — MySQL la calcula sola
    $sql_insert = "INSERT INTO repuestos (codigo, descripcion, categoria_id, proveedor_id, precio, stock, stock_minimo, ubicacion, estado, notas, Cod_Clientes, fecha_registro, fecha_actualizacion)
                   VALUES (
                       '$codigo',
                       '$descripcion',
                       $categoria_id,
                       $proveedor_id,
                       $precio,
                       $stock,
                       $stock_minimo,
                       " . ($ubicacion    === null ? "NULL" : "'$ubicacion'")    . ",
                       " . ($estado       === null ? "NULL" : "'$estado'")       . ",
                       " . ($notas        === null ? "NULL" : "'$notas'")        . ",
                       " . ($cod_clientes === null ? "NULL" : "'$cod_clientes'") . ",
                       '$fecha_registro',
                       '$fecha_actualizacion'
                   )";

    try {
        if ($conn->query($sql_insert)) {
            $inserted++;
        } else {
            $err = $conn->error;
            $errors[] = ['fila' => $index + 1, 'codigo' => $codigo, 'error' => 'Error al insertar: ' . $err];
            file_put_contents($log_file, date('Y-m-d H:i:s') . " [DB ERROR INSERT fila $index] codigo=$codigo | $err\nSQL: $sql_insert\n", FILE_APPEND);
        }
    } catch (Exception $e) {
        $errors[] = ['fila' => $index + 1, 'codigo' => $codigo, 'error' => 'Excepción al insertar: ' . $e->getMessage()];
        file_put_contents($log_file, date('Y-m-d H:i:s') . " [EXCEPTION INSERT fila $index] codigo=$codigo | " . $e->getMessage() . "\nSQL: $sql_insert\n", FILE_APPEND);
    }
}

// Resumen en el log
file_put_contents($log_file, date('Y-m-d H:i:s') . " [RESUMEN] inserted=$inserted | skipped=$skipped | errors=" . count($errors) . "\n\n", FILE_APPEND);

echo json_encode([
    'success' => true,
    'inserted' => $inserted,
    'skipped' => $skipped,
    'errors' => $errors
]);
$conn->close();
