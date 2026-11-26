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

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $sql = "SELECT * FROM entidades WHERE id = $id";
            $result = $conn->query($sql);
            if ($result && $row = $result->fetch_assoc()) {
                echo json_encode($row);
            } else {
                http_response_code(404);
                echo json_encode(['error' => 'Entidad no encontrada']);
            }
        } else {
            $sql = "SELECT * FROM entidades ORDER BY nombre";
            $result = $conn->query($sql);
            $data = [];
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
            echo json_encode($data);
        }
        break;
    case 'POST':
        exigir('entidades.editar', 'Solo el superadministrador puede modificar los datos de la empresa');
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) $input = $_POST;
        $stmt = $conn->prepare("INSERT INTO entidades (nombre, propietario, ruc, direccion, telefono, email, tipo, estado, logo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $tipo = isset($input['tipo']) ? $input['tipo'] : 'matriz';
        $estado = isset($input['estado']) ? $input['estado'] : 'activo';
        $logo = isset($input['logo']) ? $input['logo'] : null;
        $stmt->bind_param('sssssssss', $input['nombre'], $input['propietario'], $input['ruc'], $input['direccion'], $input['telefono'], $input['email'], $tipo, $estado, $logo);
        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'id' => $conn->insert_id]);
        } else {
            http_response_code(400);
            echo json_encode(['error' => $stmt->error]);
        }
        break;
    case 'PUT':
    case 'PATCH':
        exigir('entidades.editar', 'Solo el superadministrador puede modificar los datos de la empresa');
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            parse_str(file_get_contents('php://input'), $input);
        }
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $campos = ['nombre','propietario','ruc','direccion','telefono','email','tipo','estado','logo'];
            $sets = [];
            foreach ($campos as $campo) {
                if (isset($input[$campo])) {
                    $valor = $conn->real_escape_string($input[$campo]);
                    $sets[] = "$campo = '$valor'";
                }
            }
            if (count($sets) > 0) {
                $sql = "UPDATE entidades SET ".implode(',', $sets)." WHERE id = $id";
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
        exigir('entidades.editar', 'Solo el superadministrador puede modificar los datos de la empresa');
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            $sql = "DELETE FROM entidades WHERE id = $id";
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
