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

require_once __DIR__ . '/../vendor/autoload.php'; // Para PHPMailer
require_once 'conexion.php';

header('Content-Type: application/json; charset=utf-8');

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function getProformaData($id, $conn) {
    if (!$conn) return null;
    if ($conn->connect_error) return null;
    try {
        $stmt = $conn->prepare('SELECT * FROM proformas WHERE id = ?');
        if (!$stmt) return null;
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) return null;
        $result = $stmt->get_result();
        $proforma = $result->fetch_assoc();
        if (!$proforma) return null;
        $stmt2 = $conn->prepare('SELECT * FROM proforma_items WHERE proforma_id = ?');
        if (!$stmt2) return null;
        $stmt2->bind_param('i', $id);
        if (!$stmt2->execute()) return null;
        $result2 = $stmt2->get_result();
        $items = [];
        while ($row = $result2->fetch_assoc()) {
            $items[] = $row;
        }
        $proforma['items'] = $items;
        return $proforma;
    } catch (Exception $e) {
        return null;
    }
}

function generarPDF($proforma) {
    require_once __DIR__ . '/fpdf182/fpdf.php';
    $pdf = new FPDF();
    $pdf->AddPage();
    $pdf->SetFont('Arial','B',16);
    $pdf->Cell(40,10,'Proforma #'.$proforma['id']);
    $file = tempnam(sys_get_temp_dir(), 'proforma_') . '.pdf';
    $pdf->Output('F', $file);
    return $file;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_FILES['pdf']) || !isset($_POST['email'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Faltan datos']);
        exit;
    }
    $email = $_POST['email'];
    $pdfTmpPath = $_FILES['pdf']['tmp_name'];

    // Cada empresa envía desde su propia cuenta (correo_empresas.php, fuera de git)
    $cuentas = require __DIR__ . '/correo_empresas.php';
    $cuenta = $cuentas[$empresa_actual] ?? null;
    if (!$cuenta) {
        http_response_code(503);
        echo json_encode(['error' => 'El envío de correos de ' . $EMPRESAS[$empresa_actual]['nombre'] . ' aún no está configurado.']);
        exit;
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = $cuenta['usuario'];
        $mail->Password = $cuenta['clave'];
        $mail->SMTPSecure = 'tls';
        $mail->Port = 587;
        $sender_name = isset($_POST['sender_name']) && !empty($_POST['sender_name']) ? $_POST['sender_name'] : $cuenta['remitente'];
        $mail->setFrom($cuenta['usuario'], $sender_name);
        $mail->addAddress($email);
        $subject = isset($_POST['asunto']) && !empty($_POST['asunto']) ? $_POST['asunto'] : 'Proforma enviada desde ' . $EMPRESAS[$empresa_actual]['nombre'];
        $body = isset($_POST['mensaje']) && !empty($_POST['mensaje']) ? $_POST['mensaje'] : 'Adjunto encontrará la proforma solicitada.';
        $filename = isset($_POST['filename']) && !empty($_POST['filename']) ? $_POST['filename'] : 'proforma.pdf';

        $mail->Subject = $subject;
        $mail->Body = $body;
        $mail->addAttachment($pdfTmpPath, $filename);
        $mail->send();
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => 'No se pudo enviar el correo: ' . $mail->ErrorInfo]);
    }
    exit;
}
http_response_code(405);
echo json_encode(['error' => 'Método no permitido']);
