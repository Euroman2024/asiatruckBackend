<?php
// Sincronización con la página web (empresas con el módulo 'pagina_web').
//
// Proformas es la fuente oficial: cada vez que se crea o edita un repuesto, o cambia su stock
// por un movimiento del kárdex, se envía a la web (POST /sincronizacion/repuestos, por SKU).
//   - 'completo': código cliente, nombre, descripción, precio, categoría, marcas, fotos y stock
//                 (si el repuesto no tiene código cliente, se genera aquí: ver codigo_cliente_generar)
//   - 'stock':    solo el stock (no reenvía las fotos)
// Un repuesto inactivo, descontinuado o eliminado se quita de la página (POST /sincronizacion/repuestos/eliminar).
// Las categorías y marcas (crear, renombrar, desactivar) van por POST /sincronizacion/catalogos.
// El envío de repuestos se hace al terminar la petición, con los datos que quedaron guardados en la base.
// Si la web no responde, el repuesto queda con web_error y se puede reenviar desde Inventario.
//
// Requiere conexion.php (conectar_empresa, $empresa_actual) y permisos.php (modulo_activo).

$GLOBALS['web_pendientes'] = [];

/** Marca un repuesto para enviarlo a la web al terminar la petición */
function web_marcar_repuesto($repuesto_id, $tipo = 'completo') {
    if (!modulo_activo('pagina_web')) {
        return;
    }
    $id = (int)$repuesto_id;
    if (($GLOBALS['web_pendientes'][$id] ?? null) !== 'completo') {
        $GLOBALS['web_pendientes'][$id] = $tipo;
    }
}

function web_config() {
    global $empresa_actual;
    static $config = null;
    if ($config === null) {
        $archivo = __DIR__ . '/pagina_web.php';
        $config = file_exists($archivo) ? require $archivo : [];
    }
    return $config[$empresa_actual] ?? null;
}

/**
 * Código cliente: el que ve el público en la página (el código interno de bodega no se publica).
 * Regla: 2 primeros + 2 últimos números del código interno (1297.304.506ZF → 1206).
 * Si otro repuesto ya lo tiene, se agrega una letra: 1206, 1206B, 1206C…
 */
function codigo_cliente_generar($conn, $codigo, $repuesto_id) {
    $base_texto = preg_replace('/\D/', '', (string)$codigo);
    if ($base_texto === '') $base_texto = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$codigo));
    if ($base_texto === '') $base_texto = (string)$repuesto_id;
    $base = substr($base_texto, 0, 2) . substr($base_texto, -2);

    $stmt = $conn->prepare("SELECT 1 FROM repuestos WHERE Cod_Clientes = ? AND id <> ? LIMIT 1");
    $candidato = $base;
    for ($n = 1; ; $n++) {
        $stmt->bind_param('si', $candidato, $repuesto_id);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_row()) {
            return $candidato;
        }
        // n = 1 → B, n = 2 → C … después de la Z: 1206-26, 1206-27…
        $candidato = $n < 25 ? $base . chr(ord('A') + $n) : $base . '-' . ($n + 1);
    }
}

/** Devuelve el código cliente del repuesto; si no tiene, lo genera y lo guarda */
function codigo_cliente_asegurar($conn, $repuesto_id, $codigo, $actual) {
    $actual = trim((string)$actual);
    if ($actual !== '') {
        return $actual;
    }
    $nuevo = codigo_cliente_generar($conn, $codigo, (int)$repuesto_id);
    $stmt = $conn->prepare("UPDATE repuestos SET Cod_Clientes = ? WHERE id = ?");
    $id = (int)$repuesto_id;
    $stmt->bind_param('si', $nuevo, $id);
    $stmt->execute();
    return $nuevo;
}

/**
 * Envía un repuesto a la web y guarda el resultado en repuestos.web_sincronizado_en / web_error.
 * Devuelve ['ok' => bool, 'error' => string|null, 'sin_conexion' => bool]
 */
function web_enviar_repuesto($conn, $repuesto_id, $tipo = 'completo') {
    $config = web_config();
    if (!$config) {
        return ['ok' => false, 'error' => 'La conexión con la página web no está configurada', 'sin_conexion' => true];
    }

    $stmt = $conn->prepare(
        "SELECT r.id, r.codigo, r.Cod_Clientes, r.descripcion, r.notas, r.precio, r.stock, r.imagenes, r.estado, c.nombre AS categoria
           FROM repuestos r LEFT JOIN categorias_repuestos c ON c.id = r.categoria_id
          WHERE r.id = ?"
    );
    $stmt->bind_param('i', $repuesto_id);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    if (!$r) {
        return ['ok' => false, 'error' => 'El repuesto no existe', 'sin_conexion' => false];
    }

    // Inactivo o descontinuado: deja de mostrarse en la página (se borra allá; aquí queda con su historial)
    if (($r['estado'] ?? 'activo') !== 'activo') {
        $resultado = web_eliminar_repuesto($r['codigo']);
        web_guardar_resultado($conn, $repuesto_id, $resultado);
        return $resultado;
    }

    $datos = ['sku' => $r['codigo'], 'stock' => max(0, (int)$r['stock'])];
    if ($tipo === 'completo') {
        $marcas = [];
        $q = $conn->query("SELECT m.nombre FROM repuesto_marcas rm JOIN marcas m ON m.id = rm.marca_id WHERE rm.repuesto_id = " . (int)$repuesto_id);
        while ($q && $m = $q->fetch_assoc()) {
            $marcas[] = $m['nombre'];
        }
        $imagenes = json_decode($r['imagenes'] ?? '[]', true);
        $datos += [
            'codigo_cliente' => codigo_cliente_asegurar($conn, $r['id'], $r['codigo'], $r['Cod_Clientes']),
            'nombre' => $r['descripcion'],                     // en proformas la "descripción" es el nombre del repuesto
            'descripcion' => $r['notas'] ?: null,
            'precio' => (float)$r['precio'],                   // precio unitario sin IVA
            'categoria' => $r['categoria'] ?: 'Sin categoría',
            'marcas' => $marcas,
            'imagenes' => is_array($imagenes) ? $imagenes : [],
        ];
    }

    $resultado = web_post('/sincronizacion/repuestos', $datos, 'el repuesto');
    web_guardar_resultado($conn, $repuesto_id, $resultado);
    return $resultado;
}

/**
 * POST a la página web con la clave de sincronización.
 * Devuelve ['ok' => bool, 'error' => string|null, 'sin_conexion' => bool]
 *   sin_conexion = true: la web no respondió o no está configurada (el cambio local sigue adelante)
 *   ok = false y sin_conexion = false: la web RECHAZÓ el cambio (p. ej. la categoría está en uso allá)
 */
function web_post($ruta, array $datos, $que = 'el cambio') {
    $config = web_config();
    if (!$config) {
        return ['ok' => false, 'error' => 'La conexión con la página web no está configurada', 'sin_conexion' => true];
    }
    $curl = curl_init(rtrim($config['url'], '/') . $ruta);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($datos),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-clave-sincronizacion: ' . $config['clave']],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 20,
    ]);
    $respuesta = curl_exec($curl);
    $codigo = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error_red = curl_errno($curl) ? curl_error($curl) : null;
    curl_close($curl);

    if ($error_red || $codigo === 0 || $codigo >= 500) {
        $detalle = $error_red ?: "HTTP $codigo";
        return ['ok' => false, 'error' => "La página web no responde ($detalle)", 'sin_conexion' => true];
    }
    if ($codigo >= 200 && $codigo < 300) {
        return ['ok' => true, 'error' => null, 'sin_conexion' => false];
    }
    $cuerpo = json_decode((string)$respuesta, true);
    $mensaje = is_array($cuerpo['message'] ?? null) ? implode('. ', $cuerpo['message']) : ($cuerpo['message'] ?? "HTTP $codigo");
    return ['ok' => false, 'error' => "La página web rechazó $que: $mensaje", 'sin_conexion' => false];
}

/** Quita un repuesto de la página web (eliminado, inactivo o descontinuado en proformas) */
function web_eliminar_repuesto($codigo) {
    if (!modulo_activo('pagina_web')) {
        return ['ok' => true, 'error' => null, 'sin_conexion' => false];
    }
    return web_post('/sincronizacion/repuestos/eliminar', ['sku' => (string)$codigo], 'la eliminación del repuesto');
}

/**
 * Envía a la web una categoría o marca.
 *   $tipo:   'categoria' | 'marca'
 *   $accion: 'guardar' (crear, renombrar o reactivar) | 'eliminar' (desactivada en proformas)
 * Se llama ANTES de confirmar el cambio local: si la web lo rechaza, el cambio no se hace aquí.
 */
function web_enviar_catalogo($tipo, $accion, $nombre, $nombre_anterior = null) {
    if (!modulo_activo('pagina_web')) {
        return ['ok' => true, 'error' => null, 'sin_conexion' => false];
    }
    $datos = ['tipo' => $tipo, 'accion' => $accion, 'nombre' => (string)$nombre];
    if ($nombre_anterior !== null && $nombre_anterior !== $nombre) {
        $datos['nombre_anterior'] = (string)$nombre_anterior;
    }
    $que = $tipo === 'marca' ? 'la marca' : 'la categoría';
    return web_post('/sincronizacion/catalogos', $datos, $que);
}

function web_guardar_resultado($conn, $repuesto_id, array $resultado) {
    if ($resultado['ok']) {
        $stmt = $conn->prepare("UPDATE repuestos SET web_sincronizado_en = NOW(), web_error = NULL WHERE id = ?");
        $stmt->bind_param('i', $repuesto_id);
    } else {
        $error = mb_substr($resultado['error'], 0, 500);
        $stmt = $conn->prepare("UPDATE repuestos SET web_error = ? WHERE id = ?");
        $stmt->bind_param('si', $error, $repuesto_id);
    }
    $stmt->execute();
}

/** Envía todo lo marcado. Si la web no responde, no insiste con el resto (quedan con error para reenviar) */
function web_procesar_pendientes($conn) {
    $pendientes = $GLOBALS['web_pendientes'];
    $GLOBALS['web_pendientes'] = [];
    $sin_conexion = null;
    foreach ($pendientes as $id => $tipo) {
        if ($sin_conexion) {
            web_guardar_resultado($conn, $id, $sin_conexion);
            continue;
        }
        $resultado = web_enviar_repuesto($conn, $id, $tipo);
        if ($resultado['sin_conexion']) {
            $sin_conexion = $resultado;
        }
    }
}

// Al terminar la petición: las APIs cierran su conexión antes, así que se abre una nueva
register_shutdown_function(function () {
    global $empresa_actual, $conexion;
    if (empty($GLOBALS['web_pendientes']) || !$empresa_actual) {
        return;
    }
    if (conectar_empresa($empresa_actual) && !$conexion->connect_errno) {
        web_procesar_pendientes($conexion);
    }
});
