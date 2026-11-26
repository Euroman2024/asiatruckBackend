<?php
// Deshabilitar la salida de errores HTML para evitar problemas con JSON
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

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

try {
    require_once 'conexion.php';
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error de conexión: ' . $e->getMessage()]);
    exit();
}

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            
            try {
                // Obtener datos del cliente
                $sql = "SELECT * FROM clientes WHERE id = $id";
                $result = $conn->query($sql);
                
                if (!$result) {
                    throw new Exception("Error en la consulta del cliente: " . $conn->error);
                }
                
                if ($cliente = $result->fetch_assoc()) {
                    // Inicializar arrays vacíos por defecto
                    $vehiculos = [];
                    $proformas = [];
                    
                    // Intentar obtener vehículos del cliente (si la tabla existe)
                    $sql_vehiculos = "SHOW TABLES LIKE 'vehiculos'";
                    $table_exists = $conn->query($sql_vehiculos);
                    if ($table_exists && $table_exists->num_rows > 0) {
                        $sql_vehiculos = "SELECT * FROM vehiculos WHERE cliente_id = $id ORDER BY marca, modelo";
                        $result_vehiculos = $conn->query($sql_vehiculos);
                        if ($result_vehiculos) {
                            while ($vehiculo = $result_vehiculos->fetch_assoc()) {
                                $vehiculos[] = $vehiculo;
                            }
                        }
                    }
                    
                    // Intentar obtener proformas del cliente (si la tabla existe)
                    $sql_proformas_table = "SHOW TABLES LIKE 'proformas'";
                    $proformas_table_exists = $conn->query($sql_proformas_table);
                    if ($proformas_table_exists && $proformas_table_exists->num_rows > 0) {
                        $sql_proformas = "SELECT id, numero, fecha, total, estado 
                                         FROM proformas WHERE cliente_id = $id ORDER BY fecha_registro DESC LIMIT 10";
                        $result_proformas = $conn->query($sql_proformas);
                        if ($result_proformas) {
                            while ($proforma = $result_proformas->fetch_assoc()) {
                                $proforma['total'] = floatval($proforma['total']);
                                $proformas[] = $proforma;
                            }
                        }
                    }
                    
                    $cliente['vehiculos'] = $vehiculos;
                    $cliente['proformas'] = $proformas;
                    
                    echo json_encode([
                        'success' => true,
                        'cliente' => $cliente,
                        'message' => 'Cliente encontrado'
                    ]);
                } else {
                    http_response_code(404);
                    echo json_encode([
                        'success' => false,
                        'message' => 'Cliente no encontrado',
                        'cliente' => null
                    ]);
                }
            } catch (Exception $e) {
                error_log('api_clientes GET: ' . $e->getMessage());
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Error interno del servidor',
                    'cliente' => null
                ]);
            }
        } else {
            $sql = "SELECT * FROM clientes ORDER BY nombre";
            $result = $conn->query($sql);
            $data = [];
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
            echo json_encode($data);
        }
        break;
    case 'POST':
        try {
            $input = json_decode(file_get_contents('php://input'), true);
            if (!$input) $input = $_POST;
            
            // Validar datos requeridos
            if (empty($input['nombre']) || empty($input['ruc'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Nombre y RUC son requeridos']);
                break;
            }
            
            $stmt = $conn->prepare("INSERT INTO clientes (nombre, ruc, direccion, telefono, email, estado, notas) VALUES (?, ?, ?, ?, ?, ?, ?)");
            if (!$stmt) {
                throw new Exception("Error preparando consulta: " . $conn->error);
            }
            
            $estado = isset($input['estado']) ? $input['estado'] : 'activo';
            $notas = isset($input['notas']) ? $input['notas'] : null;
            $direccion = isset($input['direccion']) ? $input['direccion'] : '';
            $telefono = isset($input['telefono']) ? $input['telefono'] : '';
            $email = isset($input['email']) ? $input['email'] : '';
            
            $stmt->bind_param('sssssss', $input['nombre'], $input['ruc'], $direccion, $telefono, $email, $estado, $notas);
            
            if ($stmt->execute()) {
                $newId = $conn->insert_id;
                echo json_encode(['success' => true, 'id' => $newId, 'message' => 'Cliente creado correctamente']);
            } else {
                $errorMsg = $stmt->error;
                
                // Verificar si es un error de duplicado de RUC
                if (strpos($errorMsg, "Duplicate entry") !== false && strpos($errorMsg, "'ruc'") !== false) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Ya existe un cliente con este RUC', 'message' => 'Ya existe un cliente registrado con este RUC']);
                } else {
                    throw new Exception("Error ejecutando consulta: " . $errorMsg);
                }
            }
        } catch (Exception $e) {
            error_log('api_clientes POST: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'No se pudo crear el cliente', 'message' => 'No se pudo crear el cliente. Revisa los datos e inténtalo de nuevo.']);
        }
        break;
    case 'PUT':
    case 'PATCH':
        parse_str(file_get_contents('php://input'), $input);
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $campos = ['nombre','ruc','direccion','telefono','email','estado','notas'];
            $sets = [];
            foreach ($campos as $campo) {
                if (isset($input[$campo])) {
                    $valor = $conn->real_escape_string($input[$campo]);
                    $sets[] = "$campo = '$valor'";
                }
            }
            if (count($sets) > 0) {
                $sql = "UPDATE clientes SET ".implode(',', $sets)." WHERE id = $id";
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
        exigir('clientes.eliminar', 'Solo un administrador puede eliminar clientes');
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $sql = "DELETE FROM clientes WHERE id = $id";
            if ($conn->query($sql)) {
                echo json_encode(['success' => true]);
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
