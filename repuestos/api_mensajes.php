<?php
// Chat interno de usuario a usuario (empresas con el módulo 'mensajes'). Cualquier usuario activo
// puede escribir a otro usuario activo de SU empresa; cada uno ve solo sus conversaciones.
//
//   GET  ?vista=contador                                   {no_leidos, ultimo_recibido_id}  (se consulta cada pocos segundos)
//   GET  ?vista=usuarios                                   con quién se puede chatear
//   GET  ?vista=conversaciones                             mis chats, el más reciente primero, con no leídos
//   GET  ?vista=mensajes&conversacion_id=[&antes_de=][&despues_de=]   mensajes de un chat (de 50 en 50)
//   GET  ?vista=adjunto&mensaje_id=                        descarga el archivo de un mensaje (solo participantes)
//   POST ?accion=enviar   {para_usuario_id | conversacion_id, texto, referencia_tipo?, referencia_id?}
//                         (una proforma solo si está aprobada o facturada: es para que bodega la despache)
//                         Con archivo: multipart/form-data con los mismos campos + "archivo"
//                         (PDF, imagen, Excel o Word; máximo 10 MB; migración 007)
//   POST ?accion=leer     {conversacion_id, hasta_id?}     marca como leído
//
// Los mensajes no se editan ni se borran (la base lo impide, migración 006).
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
require_once 'inventario_lib.php'; // inv_ejecutar, en_transaccion, ErrorInventario, inv_responder_error

if ($conn->connect_errno) {
    http_response_code(500);
    echo json_encode(['error' => 'No se pudo conectar con la base de datos']);
    exit();
}
if (!modulo_activo('mensajes')) {
    http_response_code(404);
    echo json_encode(['error' => 'Los mensajes internos no están activos para esta empresa']);
    exit();
}

const MAX_TEXTO = 2000;
const POR_PAGINA = 50;
const TIPOS_REFERENCIA = ['proforma', 'orden_trabajo', 'repuesto'];
const MAX_ADJUNTO = 10 * 1024 * 1024;
// Archivos permitidos: tipo real (lo detecta el servidor, no el navegador) => extensiones aceptadas
const TIPOS_ADJUNTO = [
    'application/pdf' => ['pdf'],
    'image/jpeg' => ['jpg', 'jpeg'],
    'image/png' => ['png'],
    'image/webp' => ['webp'],
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
    'application/vnd.ms-excel' => ['xls'],
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
    'application/msword' => ['doc'],
    // Algunos Office modernos se detectan como ZIP genérico: se acepta solo con su extensión
    'application/zip' => ['xlsx', 'docx'],
    'application/octet-stream' => ['xls', 'doc'],
    'application/CDFV2' => ['xls', 'doc'],
];

/**
 * Archivo subido y validado, o null si no vino ninguno.
 * ['nombre', 'tipo_mime', 'tamano', 'contenido']
 */
function leer_adjunto() {
    if (!isset($_FILES['archivo']) || $_FILES['archivo']['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $f = $_FILES['archivo'];
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > MAX_ADJUNTO) {
        throw new ErrorInventario('El archivo pesa más de 10 MB');
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        throw new ErrorInventario('No se pudo recibir el archivo: vuelve a intentarlo');
    }
    if ($f['size'] === 0) throw new ErrorInventario('El archivo está vacío');

    // Nombre limpio: sin rutas ni caracteres de control
    $nombre = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', basename((string)$f['name'])));
    $nombre = mb_substr($nombre !== '' ? $nombre : 'archivo', 0, 200);
    $extension = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));

    $tipo = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: '';
    if (!isset(TIPOS_ADJUNTO[$tipo]) || !in_array($extension, TIPOS_ADJUNTO[$tipo], true)) {
        throw new ErrorInventario('Tipo de archivo no permitido: envía PDF, imágenes (JPG, PNG, WEBP), Excel o Word');
    }
    // Para descargarlo se usa el tipo correcto según la extensión
    $tipo_final = [
        'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xls' => 'application/vnd.ms-excel',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'doc' => 'application/msword',
    ][$extension];

    return ['nombre' => $nombre, 'tipo_mime' => $tipo_final, 'tamano' => (int)$f['size'], 'contenido' => file_get_contents($f['tmp_name'])];
}

/** Datos del adjunto para la pantalla (sin el contenido) */
function adjunto_de_fila(array $m) {
    return $m['adj_nombre'] !== null
        ? ['nombre' => $m['adj_nombre'], 'tipo' => $m['adj_tipo'], 'tamano' => (int)$m['adj_tamano']]
        : null;
}

const SELECT_MENSAJES = "SELECT m.*, a.nombre AS adj_nombre, a.tipo_mime AS adj_tipo, a.tamano AS adj_tamano
                           FROM mensajes m LEFT JOIN mensajes_adjuntos a ON a.mensaje_id = m.id";

$yo = (int)($usuario_actual['user_id'] ?? 0);

/** La conversación si existe y el usuario actual participa en ella; si no, error */
function mi_conversacion($conn, $conversacion_id, $yo) {
    $c = inv_ejecutar(
        $conn,
        "SELECT id, usuario_menor_id, usuario_mayor_id FROM conversaciones
          WHERE id = ? AND (usuario_menor_id = ? OR usuario_mayor_id = ?)",
        'iii', $conversacion_id, $yo, $yo
    )->get_result()->fetch_assoc();
    if (!$c) {
        // Mismo mensaje exista o no: no se revela qué conversaciones tienen otros
        http_response_code(404);
        throw new ErrorInventario('La conversación no existe');
    }
    $c['otro_id'] = (int)$c['usuario_menor_id'] === $yo ? (int)$c['usuario_mayor_id'] : (int)$c['usuario_menor_id'];
    return $c;
}

/** Datos para mostrar cada documento vinculado como tarjeta: [tipo][id] => {...} (null si ya no existe) */
function resolver_referencias($conn, array $mensajes) {
    $ids = [];
    foreach ($mensajes as $m) {
        if ($m['referencia_tipo']) $ids[$m['referencia_tipo']][(int)$m['referencia_id']] = true;
    }
    $datos = [];
    foreach ($ids as $tipo => $lista) {
        $in = implode(',', array_map('intval', array_keys($lista)));
        if ($tipo === 'proforma') {
            $sql = "SELECT p.id, p.numero, p.total, p.estado, cl.nombre AS cliente
                      FROM proformas p LEFT JOIN clientes cl ON cl.id = p.cliente_id WHERE p.id IN ($in)";
        } elseif ($tipo === 'orden_trabajo') {
            $sql = "SELECT o.id, o.numero, o.total, o.estado, cl.nombre AS cliente
                      FROM ordenes_trabajo o LEFT JOIN clientes cl ON cl.id = o.cliente_id WHERE o.id IN ($in)";
        } else {
            $sql = "SELECT id, codigo AS numero, descripcion, precio, stock FROM repuestos WHERE id IN ($in)";
        }
        $q = $conn->query($sql);
        while ($q && $f = $q->fetch_assoc()) {
            $datos[$tipo][(int)$f['id']] = $f;
        }
        // Proformas: lo que bodega tiene que sacar, con la ubicación de cada repuesto
        if ($tipo === 'proforma' && !empty($datos['proforma'])) {
            foreach ($datos['proforma'] as $id => $_) $datos['proforma'][$id]['items'] = [];
            $q = $conn->query(
                "SELECT pi.proforma_id, pi.codigo, pi.descripcion, pi.cantidad, r.ubicacion
                   FROM proforma_items pi LEFT JOIN repuestos r ON r.id = pi.repuesto_id
                  WHERE pi.proforma_id IN ($in) ORDER BY pi.id"
            );
            while ($q && $f = $q->fetch_assoc()) {
                $datos['proforma'][(int)$f['proforma_id']]['items'][] = [
                    'codigo' => $f['codigo'],
                    'descripcion' => $f['descripcion'],
                    'cantidad' => (int)$f['cantidad'],
                    'ubicacion' => $f['ubicacion'],
                ];
            }
        }
    }
    return $datos;
}

// Proformas que se pueden enviar por mensaje: las listas para despachar desde bodega
const ESTADOS_PROFORMA_ENVIABLE = ['aprobada', 'facturada'];

/** Datos del POST: JSON, o los campos del formulario cuando viene un archivo */
function leer_entrada() {
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') !== false) {
        return $_POST;
    }
    $input = json_decode(file_get_contents('php://input'), true);
    return is_array($input) ? $input : [];
}

try {
    $metodo = $_SERVER['REQUEST_METHOD'];

    if ($metodo === 'GET') {
        $vista = $_GET['vista'] ?? '';

        if ($vista === 'contador') {
            // Mensajes de otros, posteriores a lo último que leí en cada conversación
            $f = inv_ejecutar(
                $conn,
                "SELECT COUNT(*) AS no_leidos, COALESCE(MAX(m.id), 0) AS ultimo_recibido_id
                   FROM mensajes m
                   JOIN conversaciones c ON c.id = m.conversacion_id
                   LEFT JOIN mensajes_leidos l ON l.conversacion_id = m.conversacion_id AND l.usuario_id = ?
                  WHERE (c.usuario_menor_id = ? OR c.usuario_mayor_id = ?)
                    AND m.remitente_id <> ?
                    AND m.id > COALESCE(l.ultimo_leido_id, 0)",
                'iiii', $yo, $yo, $yo, $yo
            )->get_result()->fetch_assoc();
            echo json_encode(['no_leidos' => (int)$f['no_leidos'], 'ultimo_recibido_id' => (int)$f['ultimo_recibido_id']]);

        } elseif ($vista === 'usuarios') {
            $filas = inv_ejecutar(
                $conn,
                "SELECT id, nombre, rol FROM usuarios WHERE estado = 'activo' AND id <> ? ORDER BY nombre",
                'i', $yo
            )->get_result()->fetch_all(MYSQLI_ASSOC);
            echo json_encode(array_map(fn($u) => ['id' => (int)$u['id'], 'nombre' => $u['nombre'], 'rol' => $u['rol']], $filas));

        } elseif ($vista === 'conversaciones') {
            $filas = inv_ejecutar(
                $conn,
                "SELECT c.id, c.ultimo_mensaje_en,
                        u.id AS otro_id, u.nombre AS otro_nombre, u.rol AS otro_rol, u.estado AS otro_estado,
                        m.texto AS ultimo_texto, m.remitente_id AS ultimo_remitente_id, m.referencia_tipo AS ultimo_referencia_tipo,
                        (SELECT a.nombre FROM mensajes_adjuntos a WHERE a.mensaje_id = c.ultimo_mensaje_id) AS ultimo_adjunto,
                        (SELECT COUNT(*) FROM mensajes x
                          WHERE x.conversacion_id = c.id AND x.remitente_id <> ? AND x.id > COALESCE(l.ultimo_leido_id, 0)) AS no_leidos
                   FROM conversaciones c
                   JOIN usuarios u ON u.id = IF(c.usuario_menor_id = ?, c.usuario_mayor_id, c.usuario_menor_id)
                   LEFT JOIN mensajes m ON m.id = c.ultimo_mensaje_id
                   LEFT JOIN mensajes_leidos l ON l.conversacion_id = c.id AND l.usuario_id = ?
                  WHERE (c.usuario_menor_id = ? OR c.usuario_mayor_id = ?)
                    AND c.ultimo_mensaje_id IS NOT NULL
                  ORDER BY c.ultimo_mensaje_en DESC",
                'iiiii', $yo, $yo, $yo, $yo, $yo
            )->get_result()->fetch_all(MYSQLI_ASSOC);
            echo json_encode(array_map(fn($c) => [
                'id' => (int)$c['id'],
                'otro' => ['id' => (int)$c['otro_id'], 'nombre' => $c['otro_nombre'], 'rol' => $c['otro_rol'], 'activo' => $c['otro_estado'] === 'activo'],
                'ultimo' => [
                    'texto' => mb_substr($c['ultimo_texto'] ?? '', 0, 120),
                    'mio' => (int)$c['ultimo_remitente_id'] === $yo,
                    'referencia_tipo' => $c['ultimo_referencia_tipo'],
                    'adjunto' => $c['ultimo_adjunto'],
                    'enviado_en' => $c['ultimo_mensaje_en'],
                ],
                'no_leidos' => (int)$c['no_leidos'],
            ], $filas));

        } elseif ($vista === 'mensajes') {
            $c = mi_conversacion($conn, (int)($_GET['conversacion_id'] ?? 0), $yo);
            $antes_de = (int)($_GET['antes_de'] ?? 0);   // para cargar mensajes más antiguos
            $despues_de = (int)($_GET['despues_de'] ?? 0); // para traer solo los nuevos

            if ($despues_de > 0) {
                $stmt = inv_ejecutar($conn,
                    SELECT_MENSAJES . " WHERE m.conversacion_id = ? AND m.id > ? ORDER BY m.id ASC LIMIT " . POR_PAGINA,
                    'ii', $c['id'], $despues_de);
                $mensajes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            } else {
                $stmt = $antes_de > 0
                    ? inv_ejecutar($conn, SELECT_MENSAJES . " WHERE m.conversacion_id = ? AND m.id < ? ORDER BY m.id DESC LIMIT " . POR_PAGINA, 'ii', $c['id'], $antes_de)
                    : inv_ejecutar($conn, SELECT_MENSAJES . " WHERE m.conversacion_id = ? ORDER BY m.id DESC LIMIT " . POR_PAGINA, 'i', $c['id']);
                $mensajes = array_reverse($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
            }

            $referencias = resolver_referencias($conn, $mensajes);
            $otro = inv_ejecutar($conn, "SELECT id, nombre, rol, estado FROM usuarios WHERE id = ?", 'i', $c['otro_id'])->get_result()->fetch_assoc();
            // Hasta dónde leyó el otro: mis mensajes con id <= a esto se muestran con ✓✓
            $leido_otro = inv_ejecutar($conn, "SELECT ultimo_leido_id FROM mensajes_leidos WHERE conversacion_id = ? AND usuario_id = ?", 'ii', $c['id'], $c['otro_id'])
                ->get_result()->fetch_row();

            echo json_encode([
                'conversacion_id' => (int)$c['id'],
                'otro' => ['id' => (int)$otro['id'], 'nombre' => $otro['nombre'], 'rol' => $otro['rol'], 'activo' => $otro['estado'] === 'activo'],
                'leido_por_otro_hasta' => $leido_otro ? (int)$leido_otro[0] : 0,
                'hay_mas_antiguos' => $despues_de === 0 && count($mensajes) === POR_PAGINA,
                'mensajes' => array_map(fn($m) => [
                    'id' => (int)$m['id'],
                    'mio' => (int)$m['remitente_id'] === $yo,
                    'texto' => $m['texto'],
                    'enviado_en' => $m['enviado_en'],
                    'adjunto' => adjunto_de_fila($m),
                    'referencia' => $m['referencia_tipo'] ? [
                        'tipo' => $m['referencia_tipo'],
                        'id' => (int)$m['referencia_id'],
                        // null si el documento ya no existe
                        'datos' => $referencias[$m['referencia_tipo']][(int)$m['referencia_id']] ?? null,
                    ] : null,
                ], $mensajes),
            ]);

        } elseif ($vista === 'adjunto') {
            // Solo quien participa en la conversación puede descargar el archivo
            $a = inv_ejecutar(
                $conn,
                "SELECT a.nombre, a.tipo_mime, a.tamano, a.contenido
                   FROM mensajes_adjuntos a
                   JOIN mensajes m ON m.id = a.mensaje_id
                   JOIN conversaciones c ON c.id = m.conversacion_id
                  WHERE a.mensaje_id = ? AND (c.usuario_menor_id = ? OR c.usuario_mayor_id = ?)",
                'iii', (int)($_GET['mensaje_id'] ?? 0), $yo, $yo
            )->get_result()->fetch_assoc();
            if (!$a) {
                http_response_code(404);
                echo json_encode(['error' => 'El archivo no existe']);
            } else {
                $en_linea = $a['tipo_mime'] === 'application/pdf' || strpos($a['tipo_mime'], 'image/') === 0;
                $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $a['nombre']);
                header('Content-Type: ' . $a['tipo_mime']);
                header('Content-Length: ' . strlen($a['contenido']));
                header('Content-Disposition: ' . ($en_linea ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($a['nombre']));
                header('X-Content-Type-Options: nosniff');
                header('Content-Security-Policy: sandbox');
                header('Cache-Control: private, max-age=3600');
                echo $a['contenido'];
            }

        } else {
            http_response_code(400);
            echo json_encode(['error' => 'Vista no válida']);
        }

    } elseif ($metodo === 'POST') {
        $accion = $_GET['accion'] ?? '';
        $input = leer_entrada();

        if ($accion === 'enviar') {
            $texto = trim(str_replace("\r\n", "\n", (string)($input['texto'] ?? '')));
            $ref_tipo = ($input['referencia_tipo'] ?? '') !== '' ? $input['referencia_tipo'] : null; // en un formulario llega como ""
            $ref_id = !empty($input['referencia_id']) ? (int)$input['referencia_id'] : null;
            $adjunto = leer_adjunto();

            if (mb_strlen($texto) > MAX_TEXTO) throw new ErrorInventario('El mensaje tiene más de ' . MAX_TEXTO . ' caracteres');
            if ($ref_tipo !== null) {
                if (!in_array($ref_tipo, TIPOS_REFERENCIA, true) || !$ref_id) throw new ErrorInventario('Documento vinculado no válido');
                $tabla = ['proforma' => 'proformas', 'orden_trabajo' => 'ordenes_trabajo', 'repuesto' => 'repuestos'][$ref_tipo];
                $columna_estado = $ref_tipo === 'repuesto' ? "''" : 'estado';
                $doc = inv_ejecutar($conn, "SELECT $columna_estado AS estado FROM $tabla WHERE id = ?", 'i', $ref_id)->get_result()->fetch_assoc();
                if (!$doc) throw new ErrorInventario('El documento que quieres enviar no existe');
                if ($ref_tipo === 'proforma' && !in_array($doc['estado'], ESTADOS_PROFORMA_ENVIABLE, true)) {
                    throw new ErrorInventario('Solo se pueden enviar proformas aprobadas o facturadas');
                }
            } else {
                $ref_id = null;
                if ($texto === '' && !$adjunto) throw new ErrorInventario('Escribe un mensaje');
            }

            $resultado = en_transaccion($conn, function () use ($conn, $input, $yo, $texto, $ref_tipo, $ref_id, $adjunto) {
                if (!empty($input['conversacion_id'])) {
                    $c = mi_conversacion($conn, (int)$input['conversacion_id'], $yo);
                    $otro_id = $c['otro_id'];
                } else {
                    $otro_id = (int)($input['para_usuario_id'] ?? 0);
                    if ($otro_id === $yo) throw new ErrorInventario('No puedes enviarte mensajes a ti mismo');
                }
                $otro = inv_ejecutar($conn, "SELECT estado FROM usuarios WHERE id = ?", 'i', $otro_id)->get_result()->fetch_assoc();
                if (!$otro) throw new ErrorInventario('El usuario no existe');
                if ($otro['estado'] !== 'activo') throw new ErrorInventario('Ese usuario está desactivado: no puede recibir mensajes');

                // Una sola conversación por pareja (guardada en orden menor-mayor)
                $menor = min($yo, $otro_id);
                $mayor = max($yo, $otro_id);
                inv_ejecutar($conn, "INSERT IGNORE INTO conversaciones (usuario_menor_id, usuario_mayor_id) VALUES (?, ?)", 'ii', $menor, $mayor);
                $conversacion_id = (int)inv_ejecutar($conn,
                    "SELECT id FROM conversaciones WHERE usuario_menor_id = ? AND usuario_mayor_id = ? FOR UPDATE", 'ii', $menor, $mayor)
                    ->get_result()->fetch_row()[0];

                inv_ejecutar($conn,
                    "INSERT INTO mensajes (conversacion_id, remitente_id, texto, referencia_tipo, referencia_id) VALUES (?, ?, ?, ?, ?)",
                    'iissi', $conversacion_id, $yo, $texto, $ref_tipo, $ref_id);
                $mensaje_id = (int)$conn->insert_id;
                if ($adjunto) {
                    inv_ejecutar($conn,
                        "INSERT INTO mensajes_adjuntos (mensaje_id, nombre, tipo_mime, tamano, contenido) VALUES (?, ?, ?, ?, ?)",
                        'issis', $mensaje_id, $adjunto['nombre'], $adjunto['tipo_mime'], $adjunto['tamano'], $adjunto['contenido']);
                }
                $enviado_en = inv_ejecutar($conn, "SELECT enviado_en FROM mensajes WHERE id = ?", 'i', $mensaje_id)->get_result()->fetch_row()[0];

                inv_ejecutar($conn, "UPDATE conversaciones SET ultimo_mensaje_id = ?, ultimo_mensaje_en = ? WHERE id = ?",
                    'isi', $mensaje_id, $enviado_en, $conversacion_id);
                // Lo que yo envío, lo tengo leído
                inv_ejecutar($conn,
                    "INSERT INTO mensajes_leidos (conversacion_id, usuario_id, ultimo_leido_id) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE ultimo_leido_id = GREATEST(ultimo_leido_id, VALUES(ultimo_leido_id))",
                    'iii', $conversacion_id, $yo, $mensaje_id);

                return ['conversacion_id' => $conversacion_id, 'mensaje_id' => $mensaje_id, 'enviado_en' => $enviado_en];
            });
            http_response_code(201);
            echo json_encode(['success' => true] + $resultado);

        } elseif ($accion === 'leer') {
            $c = mi_conversacion($conn, (int)($input['conversacion_id'] ?? 0), $yo);
            // Hasta el último mensaje que existe (o hasta el indicado, si es menor)
            $ultimo = (int)inv_ejecutar($conn, "SELECT COALESCE(MAX(id), 0) FROM mensajes WHERE conversacion_id = ?", 'i', $c['id'])
                ->get_result()->fetch_row()[0];
            $hasta = isset($input['hasta_id']) ? min((int)$input['hasta_id'], $ultimo) : $ultimo;
            inv_ejecutar($conn,
                "INSERT INTO mensajes_leidos (conversacion_id, usuario_id, ultimo_leido_id) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE ultimo_leido_id = GREATEST(ultimo_leido_id, VALUES(ultimo_leido_id))",
                'iii', $c['id'], $yo, $hasta);
            echo json_encode(['success' => true, 'leido_hasta' => $hasta]);

        } else {
            http_response_code(400);
            echo json_encode(['error' => 'Acción no válida']);
        }

    } else {
        http_response_code(405);
        echo json_encode(['error' => 'Método no permitido']);
    }
} catch (Throwable $e) {
    // mi_conversacion ya dejó 404 cuando no es tuya; el resto de errores de negocio van con 409
    if ($e instanceof ErrorInventario && http_response_code() === 404) {
        echo json_encode(['success' => false, 'error' => $e->getMessage(), 'message' => $e->getMessage()]);
    } else {
        inv_responder_error($e);
    }
}
$conn->close();
