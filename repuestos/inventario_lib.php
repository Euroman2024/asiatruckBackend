<?php
// Kárdex: TODA variación de stock de una empresa con 'ingresos_egresos' pasa por aquí.
//
// - Cada ingreso o egreso es un documento numerado (ING-2026-0001, EGR-..., AJU-..., SI-..., ANU-...)
//   con autor, fecha y respaldo; sus líneas guardan stock y costo antes y después.
// - Costo: promedio ponderado, SIN IVA. El valor con IVA se calcula con con_iva().
// - Nada se edita ni se borra (la base lo impide con triggers): un error se corrige anulando,
//   lo que genera un documento contrario y deja ambos en el historial.
// - Proformas facturadas y órdenes de trabajo facturadas generan su egreso automáticamente.
//
// Requiere conexion.php (y por lo tanto $usuario_actual) y permisos.php.

require_once __DIR__ . '/web_sync.php';

const IVA = 0.15;

/** Valor con el 15 % de IVA aplicado, redondeado a centavos */
function con_iva($valor) {
    return round((float)$valor * (1 + IVA), 2);
}

/** Error de negocio: se muestra tal cual al usuario (stock insuficiente, documento ya anulado...) */
class ErrorInventario extends Exception {}

const TIPOS_DOCUMENTO = [
    'saldo_inicial'        => ['naturaleza' => 'ingreso', 'prefijo' => 'SI',  'permiso' => 'inventario.ajustar',  'nombre' => 'Saldo inicial'],
    'compra'               => ['naturaleza' => 'ingreso', 'prefijo' => 'ING', 'permiso' => 'inventario.ingresar', 'nombre' => 'Compra'],
    'devolucion_cliente'   => ['naturaleza' => 'ingreso', 'prefijo' => 'ING', 'permiso' => 'inventario.ingresar', 'nombre' => 'Devolución de cliente'],
    'ajuste_positivo'      => ['naturaleza' => 'ingreso', 'prefijo' => 'AJU', 'permiso' => 'inventario.ajustar',  'nombre' => 'Ajuste positivo'],
    'devolucion_proveedor' => ['naturaleza' => 'egreso',  'prefijo' => 'EGR', 'permiso' => 'inventario.ingresar', 'nombre' => 'Devolución a proveedor'],
    'ajuste_negativo'      => ['naturaleza' => 'egreso',  'prefijo' => 'AJU', 'permiso' => 'inventario.ajustar',  'nombre' => 'Ajuste negativo'],
    // Automáticos: no se registran a mano
    'venta'                => ['naturaleza' => 'egreso',  'prefijo' => 'EGR', 'permiso' => null, 'nombre' => 'Venta (proforma facturada)'],
    'orden_trabajo'        => ['naturaleza' => 'egreso',  'prefijo' => 'EGR', 'permiso' => null, 'nombre' => 'Orden de trabajo facturada'],
    'anulacion'            => ['naturaleza' => null,      'prefijo' => 'ANU', 'permiso' => 'inventario.anular', 'nombre' => 'Anulación'],
];

// Estado que dispara el egreso automático de cada documento de origen
const ESTADO_FACTURADO = ['proforma' => 'facturada', 'orden_trabajo' => 'facturado'];

/** Ejecuta una consulta preparada; si falla lanza excepción (la conexión no reporta errores sola) */
function inv_ejecutar($conn, $sql, $tipos = '', ...$params) {
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new Exception('Error de base de datos: ' . $conn->error);
    }
    if ($tipos !== '') {
        $stmt->bind_param($tipos, ...$params);
    }
    if (!$stmt->execute()) {
        throw new Exception('Error de base de datos: ' . $stmt->error);
    }
    return $stmt;
}

/** Ejecuta $fn dentro de una transacción: o se guarda todo, o nada */
function en_transaccion($conn, callable $fn) {
    $conn->begin_transaction();
    try {
        $resultado = $fn();
        $conn->commit();
        return $resultado;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** Siguiente número correlativo del año para un prefijo (seguro aunque dos usuarios guarden a la vez) */
function inv_siguiente_numero($conn, $prefijo) {
    $anio = (int)date('Y');
    $stmt = inv_ejecutar(
        $conn,
        "INSERT INTO inventario_secuencias (prefijo, anio, ultimo) VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE ultimo = LAST_INSERT_ID(ultimo + 1)",
        'si', $prefijo, $anio
    );
    $n = $stmt->affected_rows === 1 ? 1 : (int)$conn->insert_id;
    return sprintf('%s-%d-%04d', $prefijo, $anio, $n);
}

/**
 * Registra un documento con sus líneas y actualiza stock y costo promedio de cada repuesto.
 * Debe llamarse dentro de en_transaccion().
 *
 * $doc:    tipo, fecha, proveedor_id, cliente_id, documento_respaldo, observacion,
 *          origen_tipo, origen_id, anula_a_id, naturaleza (solo para 'anulacion')
 * $lineas: [ ['repuesto_id', 'cantidad', 'costo_unitario'?, 'fuera_inventario'?, 'revierte_costo'?], ... ]
 *          En ingresos el costo_unitario (sin IVA) es obligatorio; en egresos se usa el costo promedio.
 */
function inv_registrar_documento($conn, array $doc, array $lineas) {
    global $usuario_actual;

    $tipo = $doc['tipo'] ?? '';
    if (!isset(TIPOS_DOCUMENTO[$tipo])) {
        throw new ErrorInventario('Tipo de documento no válido');
    }
    $naturaleza = TIPOS_DOCUMENTO[$tipo]['naturaleza'] ?? ($doc['naturaleza'] ?? null);
    if (!in_array($naturaleza, ['ingreso', 'egreso'], true)) {
        throw new ErrorInventario('Naturaleza del documento no válida');
    }
    if (count($lineas) === 0) {
        throw new ErrorInventario('El documento debe tener al menos un repuesto');
    }

    // 1) Calcular cada línea con el repuesto bloqueado (nadie más lo modifica hasta terminar)
    $estado = [];   // repuesto_id => [stock, costo, codigo]
    $calculadas = [];
    $total = 0.0;
    foreach ($lineas as $linea) {
        $repuesto_id = (int)($linea['repuesto_id'] ?? 0);
        $cantidad = (int)($linea['cantidad'] ?? 0);
        $fuera = max(0, (int)($linea['fuera_inventario'] ?? 0));

        if (!isset($estado[$repuesto_id])) {
            $fila = inv_ejecutar($conn, "SELECT codigo, stock, costo FROM repuestos WHERE id = ? FOR UPDATE", 'i', $repuesto_id)
                ->get_result()->fetch_assoc();
            if (!$fila) {
                throw new ErrorInventario("El repuesto #$repuesto_id no existe");
            }
            $estado[$repuesto_id] = ['stock' => (int)$fila['stock'], 'costo' => (float)$fila['costo'], 'codigo' => $fila['codigo']];
        }
        $actual = $estado[$repuesto_id];

        if ($cantidad < 0 || ($cantidad === 0 && $fuera === 0)) {
            throw new ErrorInventario("Cantidad no válida para {$actual['codigo']}");
        }

        if ($naturaleza === 'ingreso') {
            if (!isset($linea['costo_unitario']) || !is_numeric($linea['costo_unitario']) || $linea['costo_unitario'] < 0) {
                throw new ErrorInventario("Falta el costo unitario (sin IVA) de {$actual['codigo']}");
            }
            $costo_u = round((float)$linea['costo_unitario'], 4);
            $stock_nuevo = $actual['stock'] + $cantidad;
            $promedio_nuevo = $actual['stock'] > 0
                ? ($actual['stock'] * $actual['costo'] + $cantidad * $costo_u) / $stock_nuevo
                : $costo_u;
        } else {
            if ($cantidad > $actual['stock']) {
                throw new ErrorInventario("Stock insuficiente de {$actual['codigo']}: hay {$actual['stock']} y se necesitan $cantidad");
            }
            $costo_u = isset($linea['costo_unitario']) ? round((float)$linea['costo_unitario'], 4) : $actual['costo'];
            $stock_nuevo = $actual['stock'] - $cantidad;
            $promedio_nuevo = $actual['costo'];
            // Al anular un ingreso se retira también su efecto en el costo promedio
            if (!empty($linea['revierte_costo']) && $stock_nuevo > 0) {
                $promedio_nuevo = max(0, ($actual['stock'] * $actual['costo'] - $cantidad * $costo_u) / $stock_nuevo);
            }
        }
        $promedio_nuevo = round($promedio_nuevo, 4);

        $calculadas[] = [
            'repuesto_id' => $repuesto_id,
            'cantidad' => $cantidad,
            'costo_unitario' => $costo_u,
            'costo_total' => round($cantidad * $costo_u, 4),
            'stock_anterior' => $actual['stock'],
            'stock_nuevo' => $stock_nuevo,
            'promedio_anterior' => $actual['costo'],
            'promedio_nuevo' => $promedio_nuevo,
            'fuera' => $fuera,
        ];
        $total += $cantidad * $costo_u;
        $estado[$repuesto_id]['stock'] = $stock_nuevo;
        $estado[$repuesto_id]['costo'] = $promedio_nuevo;
    }

    // 2) Guardar el documento, sus líneas y el stock/costo final de cada repuesto
    $numero = inv_siguiente_numero($conn, TIPOS_DOCUMENTO[$tipo]['prefijo']);
    $fecha = !empty($doc['fecha']) ? $doc['fecha'] : date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
        throw new ErrorInventario('Fecha no válida');
    }
    $proveedor_id = !empty($doc['proveedor_id']) ? (int)$doc['proveedor_id'] : null;
    $cliente_id = !empty($doc['cliente_id']) ? (int)$doc['cliente_id'] : null;
    $respaldo = isset($doc['documento_respaldo']) && trim($doc['documento_respaldo']) !== '' ? trim($doc['documento_respaldo']) : null;
    $origen_tipo = $doc['origen_tipo'] ?? null;
    $origen_id = isset($doc['origen_id']) ? (int)$doc['origen_id'] : null;
    $anula_a_id = isset($doc['anula_a_id']) ? (int)$doc['anula_a_id'] : null;
    $observacion = isset($doc['observacion']) && trim($doc['observacion']) !== '' ? trim($doc['observacion']) : null;
    $total = round($total, 4);
    $usuario_id = (int)($usuario_actual['user_id'] ?? 0);
    $usuario_nombre = $usuario_actual['nombre'] ?? 'sistema';

    if ($proveedor_id) {
        $existe = inv_ejecutar($conn, "SELECT 1 FROM proveedores WHERE id = ?", 'i', $proveedor_id)->get_result()->fetch_row();
        if (!$existe) {
            throw new ErrorInventario('El proveedor no existe');
        }
    }

    inv_ejecutar(
        $conn,
        "INSERT INTO inventario_documentos
           (numero, tipo, naturaleza, fecha, proveedor_id, cliente_id, documento_respaldo,
            origen_tipo, origen_id, anula_a_id, observacion, total_costo, usuario_id, usuario_nombre)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        'ssssiissiisdis',
        $numero, $tipo, $naturaleza, $fecha, $proveedor_id, $cliente_id, $respaldo,
        $origen_tipo, $origen_id, $anula_a_id, $observacion, $total, $usuario_id, $usuario_nombre
    );
    $documento_id = (int)$conn->insert_id;

    foreach ($calculadas as $c) {
        inv_ejecutar(
            $conn,
            "INSERT INTO inventario_movimientos
               (documento_id, repuesto_id, naturaleza, cantidad, costo_unitario, costo_total,
                stock_anterior, stock_nuevo, costo_promedio_anterior, costo_promedio_nuevo, cantidad_fuera_inventario)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            'iisiddiiddi',
            $documento_id, $c['repuesto_id'], $naturaleza, $c['cantidad'], $c['costo_unitario'], $c['costo_total'],
            $c['stock_anterior'], $c['stock_nuevo'], $c['promedio_anterior'], $c['promedio_nuevo'], $c['fuera']
        );
    }
    foreach ($estado as $repuesto_id => $final) {
        inv_ejecutar($conn, "UPDATE repuestos SET stock = ?, costo = ? WHERE id = ?", 'idi', $final['stock'], $final['costo'], $repuesto_id);
        web_marcar_repuesto($repuesto_id, 'stock'); // la página web recibe el stock nuevo
    }

    return ['id' => $documento_id, 'numero' => $numero, 'total_costo' => $total];
}

/**
 * Anula un documento: registra uno contrario (ANU-...) que revierte stock y costo,
 * y marca el original como anulado. Debe llamarse dentro de en_transaccion().
 * Los egresos automáticos de proformas / órdenes de trabajo solo se anulan cambiando el
 * estado del documento de origen ($desde_origen = true).
 */
function inv_anular_documento($conn, $documento_id, $motivo, $desde_origen = false) {
    global $usuario_actual;

    $motivo = trim((string)$motivo);
    if ($motivo === '') {
        throw new ErrorInventario('Escribe el motivo de la anulación');
    }
    $doc = inv_ejecutar($conn, "SELECT * FROM inventario_documentos WHERE id = ? FOR UPDATE", 'i', $documento_id)
        ->get_result()->fetch_assoc();
    if (!$doc) {
        throw new ErrorInventario('El documento no existe');
    }
    if ($doc['estado'] !== 'vigente') {
        throw new ErrorInventario("El documento {$doc['numero']} ya está anulado");
    }
    if ($doc['tipo'] === 'anulacion') {
        throw new ErrorInventario('Una anulación no se puede anular');
    }
    if ($doc['origen_tipo'] && !$desde_origen) {
        $origen = $doc['origen_tipo'] === 'proforma' ? 'la proforma' : 'la orden de trabajo';
        throw new ErrorInventario("Este egreso lo generó $origen {$doc['documento_respaldo']}: cámbiala de estado para revertirlo");
    }

    $movimientos = inv_ejecutar($conn, "SELECT repuesto_id, cantidad, costo_unitario FROM inventario_movimientos WHERE documento_id = ? AND cantidad > 0", 'i', $documento_id)
        ->get_result()->fetch_all(MYSQLI_ASSOC);
    $lineas = array_map(function ($m) use ($doc) {
        return [
            'repuesto_id' => $m['repuesto_id'],
            'cantidad' => (int)$m['cantidad'],
            'costo_unitario' => (float)$m['costo_unitario'],
            'revierte_costo' => $doc['naturaleza'] === 'ingreso',
        ];
    }, $movimientos);

    $anulacion = null;
    if (count($lineas) > 0) {
        try {
            $anulacion = inv_registrar_documento($conn, [
                'tipo' => 'anulacion',
                'naturaleza' => $doc['naturaleza'] === 'ingreso' ? 'egreso' : 'ingreso',
                'fecha' => date('Y-m-d'),
                'proveedor_id' => $doc['proveedor_id'],
                'cliente_id' => $doc['cliente_id'],
                'documento_respaldo' => $doc['numero'],
                'origen_tipo' => $doc['origen_tipo'],
                'origen_id' => $doc['origen_id'],
                'anula_a_id' => $doc['id'],
                'observacion' => "Anula {$doc['numero']}: $motivo",
            ], $lineas);
        } catch (ErrorInventario $e) {
            throw new ErrorInventario("No se puede anular {$doc['numero']}: " . $e->getMessage() . ' (parte de esa mercadería ya salió)');
        }
    }

    $usuario_id = (int)($usuario_actual['user_id'] ?? 0);
    $usuario_nombre = $usuario_actual['nombre'] ?? 'sistema';
    inv_ejecutar(
        $conn,
        "UPDATE inventario_documentos
            SET estado = 'anulado', anulado_por_id = ?, anulado_por_nombre = ?, anulado_en = NOW(), motivo_anulacion = ?
          WHERE id = ?",
        'issi', $usuario_id, $usuario_nombre, $motivo, $documento_id
    );

    return $anulacion;
}

/** Egresos vigentes generados por una proforma u orden de trabajo */
function inv_egresos_de_origen($conn, $origen_tipo, $origen_id) {
    return inv_ejecutar(
        $conn,
        "SELECT id, numero FROM inventario_documentos
          WHERE origen_tipo = ? AND origen_id = ? AND tipo IN ('venta', 'orden_trabajo') AND estado = 'vigente'",
        'si', $origen_tipo, $origen_id
    )->get_result()->fetch_all(MYSQLI_ASSOC);
}

/**
 * Egreso automático al facturar. Proforma: exige stock suficiente de todo.
 * Orden de trabajo: descuenta lo que haya; lo que falte queda como "fuera de inventario"
 * (repuestos conseguidos aparte, como se maneja hoy). Devuelve null si no hay nada que descontar.
 */
function inv_egreso_por_origen($conn, $origen_tipo, $origen_id) {
    if (count(inv_egresos_de_origen($conn, $origen_tipo, $origen_id)) > 0) {
        return null; // ya tiene su egreso vigente
    }

    if ($origen_tipo === 'proforma') {
        $origen = inv_ejecutar($conn, "SELECT numero, cliente_id FROM proformas WHERE id = ?", 'i', $origen_id)->get_result()->fetch_assoc();
        $items = inv_ejecutar(
            $conn,
            "SELECT repuesto_id, SUM(cantidad) AS cantidad FROM proforma_items
              WHERE proforma_id = ? AND repuesto_id IS NOT NULL GROUP BY repuesto_id",
            'i', $origen_id
        )->get_result()->fetch_all(MYSQLI_ASSOC);
        $tipo = 'venta';
        $respaldo = $origen['numero'] ?? null;
        $lineas = array_map(fn($i) => ['repuesto_id' => $i['repuesto_id'], 'cantidad' => (int)$i['cantidad']], $items);
        $observacion = 'Proforma facturada';
    } else {
        $origen = inv_ejecutar($conn, "SELECT numero, cliente_id, factura_ne_nro FROM ordenes_trabajo WHERE id = ?", 'i', $origen_id)->get_result()->fetch_assoc();
        $items = inv_ejecutar(
            $conn,
            "SELECT repuesto_id, SUM(cantidad) AS cantidad FROM orden_trabajo_items
              WHERE orden_id = ? AND tipo = 'repuesto' AND repuesto_id IS NOT NULL GROUP BY repuesto_id",
            'i', $origen_id
        )->get_result()->fetch_all(MYSQLI_ASSOC);
        $tipo = 'orden_trabajo';
        $respaldo = $origen['numero'] ?? null;
        $lineas = [];
        $fuera_total = 0;
        foreach ($items as $i) {
            $necesita = (int)round((float)$i['cantidad']);
            if ($necesita <= 0) {
                continue;
            }
            $fila = inv_ejecutar($conn, "SELECT stock FROM repuestos WHERE id = ? FOR UPDATE", 'i', $i['repuesto_id'])->get_result()->fetch_assoc();
            if (!$fila) {
                continue; // repuesto eliminado del catálogo: se trata como trabajo aparte
            }
            $usar = min($necesita, max(0, (int)$fila['stock']));
            $fuera = $necesita - $usar;
            $fuera_total += $fuera;
            $lineas[] = ['repuesto_id' => $i['repuesto_id'], 'cantidad' => $usar, 'fuera_inventario' => $fuera];
        }
        $observacion = 'Orden de trabajo facturada'
            . (!empty($origen['factura_ne_nro']) ? " · Factura {$origen['factura_ne_nro']}" : '')
            . ($fuera_total > 0 ? " · $fuera_total unidad(es) fuera de inventario" : '');
    }

    if (!$origen) {
        throw new ErrorInventario('El documento de origen no existe');
    }
    if (count($lineas) === 0) {
        return null; // solo mano de obra o ítems sin repuesto del inventario
    }

    return inv_registrar_documento($conn, [
        'tipo' => $tipo,
        'fecha' => date('Y-m-d'),
        'cliente_id' => $origen['cliente_id'],
        'documento_respaldo' => $respaldo,
        'origen_tipo' => $origen_tipo,
        'origen_id' => $origen_id,
        'observacion' => $observacion,
    ], $lineas);
}

/** Revierte (anula) los egresos de una proforma u orden de trabajo que deja de estar facturada */
function inv_reversar_origen($conn, $origen_tipo, $origen_id, $motivo) {
    $anulaciones = [];
    foreach (inv_egresos_de_origen($conn, $origen_tipo, $origen_id) as $egreso) {
        $anulaciones[] = inv_anular_documento($conn, $egreso['id'], $motivo, true);
    }
    return $anulaciones;
}

/** Responde un error del kárdex: los de negocio con 409 y su mensaje, el resto con 500 */
function inv_responder_error(Throwable $e) {
    $negocio = $e instanceof ErrorInventario;
    http_response_code($negocio ? 409 : 500);
    $mensaje = $negocio ? $e->getMessage() : 'No se pudo completar la operación de inventario';
    echo json_encode(['success' => false, 'error' => $mensaje, 'message' => $mensaje]);
}

/** ¿El documento de origen tiene bloqueados sus ítems? (facturado en una empresa con kárdex) */
function inv_origen_bloqueado($conn, $origen_tipo, $origen_id) {
    if (!modulo_activo('ingresos_egresos')) {
        return false;
    }
    $sql = $origen_tipo === 'proforma'
        ? "SELECT estado FROM proformas WHERE id = ?"
        : "SELECT estado FROM ordenes_trabajo WHERE id = ?";
    $fila = inv_ejecutar($conn, $sql, 'i', $origen_id)->get_result()->fetch_assoc();
    return $fila && $fila['estado'] === ESTADO_FACTURADO[$origen_tipo];
}
