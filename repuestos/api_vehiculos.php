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
            // Modificar para incluir el nombre del cliente
            $sql = "SELECT v.*, c.nombre AS clienteNombre FROM vehiculos v LEFT JOIN clientes c ON v.cliente_id = c.id WHERE v.id = $id";
            $result = $conn->query($sql);
            if ($result && $row = $result->fetch_assoc()) {
                echo json_encode($row);
            } else {
                http_response_code(404);
                echo json_encode(['error' => 'Vehículo no encontrado']);
            }
        } else {
            // Modificar para incluir el nombre del cliente
            $sql = "SELECT v.*, c.nombre AS clienteNombre FROM vehiculos v LEFT JOIN clientes c ON v.cliente_id = c.id ORDER BY v.id DESC";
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
            if (empty($input['cliente_id']) || empty($input['marca']) || empty($input['modelo']) || empty($input['anio']) || empty($input['placa'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Cliente ID, marca, modelo, año y placa son requeridos']);
                break;
            }
            
            // Inserción simplificada con solo campos esenciales
            $stmt = $conn->prepare("INSERT INTO vehiculos (cliente_id, marca, modelo, anio, placa, color) VALUES (?, ?, ?, ?, ?, ?)");
            if (!$stmt) {
                throw new Exception("Error preparando consulta: " . $conn->error);
            }
            
            $color = isset($input['color']) ? $input['color'] : '';
            
            $stmt->bind_param('isssss', $input['cliente_id'], $input['marca'], $input['modelo'], $input['anio'], $input['placa'], $color);
            
            if ($stmt->execute()) {
                $newId = $conn->insert_id;
                echo json_encode(['success' => true, 'id' => $newId, 'message' => 'Vehículo creado correctamente']);
            } else {
                $errorMsg = $stmt->error;
                
                // Verificar si es un error de duplicado de placa
                if (strpos($errorMsg, "Duplicate entry") !== false && strpos($errorMsg, "'placa'") !== false) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Ya existe un vehículo con esta placa', 'message' => 'Ya existe un vehículo registrado con esta placa']);
                } else {
                    throw new Exception("Error ejecutando consulta: " . $errorMsg);
                }
            }
        } catch (Exception $e) {
            error_log('api_vehiculos POST: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'No se pudo crear el vehículo', 'message' => 'No se pudo crear el vehículo. Revisa los datos e inténtalo de nuevo.']);
        }
        break;
    case 'PUT':
    case 'PATCH':
        parse_str(file_get_contents('php://input'), $input);
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $campos = ['cliente_id','marca','modelo','anio','placa','color','vin','motor','combustible','transmision','kilometraje','estado'];
            $sets = [];
            foreach ($campos as $campo) {
                if (isset($input[$campo])) {
                    $valor = $conn->real_escape_string($input[$campo]);
                    $sets[] = "$campo = '$valor'";
                }
            }
            if (count($sets) > 0) {
                $sql = "UPDATE vehiculos SET ".implode(',', $sets)." WHERE id = $id";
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
        exigir('vehiculos.eliminar', 'Solo un administrador puede eliminar vehículos');
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $sql = "DELETE FROM vehiculos WHERE id = $id";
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
