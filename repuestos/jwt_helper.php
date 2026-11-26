<?php

class JWTHelper {
    private static $secret_key = null;
    private static $algorithm = "HS256";
    private static $expiry_time = 604800; // 7 días: después hay que volver a iniciar sesión

    /**
     * La clave se lee de secreto_jwt.php (fuera de git) o de la variable de entorno JWT_SECRET
     */
    private static function secret() {
        if (self::$secret_key === null) {
            $archivo = __DIR__ . '/secreto_jwt.php';
            self::$secret_key = getenv('JWT_SECRET') ?: (file_exists($archivo) ? require $archivo : '');
            if (strlen(self::$secret_key) < 32) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Falta configurar la clave de sesión (secreto_jwt.php)']);
                exit;
            }
        }
        return self::$secret_key;
    }

    /**
     * Genera un JWT token
     */
    public static function generateToken($user_data) {
        $header = json_encode(['typ' => 'JWT', 'alg' => self::$algorithm]);
        
        $payload = json_encode([
            'user_id' => $user_data['id'],
            'email' => $user_data['email'],
            'nombre' => $user_data['nombre'],
            'rol' => $user_data['rol'],
            // Empresa de la sesión: define a qué base de datos accede (ver empresas.php)
            'empresa' => $user_data['empresa'],
            'iat' => time(),
            'exp' => time() + self::$expiry_time
        ]);

        $headerEncoded = self::base64UrlEncode($header);
        $payloadEncoded = self::base64UrlEncode($payload);
        
        $signature = hash_hmac('sha256', $headerEncoded . "." . $payloadEncoded, self::secret(), true);
        $signatureEncoded = self::base64UrlEncode($signature);

        return $headerEncoded . "." . $payloadEncoded . "." . $signatureEncoded;
    }

    /**
     * Valida un JWT token
     */
    public static function validateToken($token) {
        if (empty($token)) {
            return false;
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }

        list($headerEncoded, $payloadEncoded, $signatureEncoded) = $parts;

        // Verificar la firma
        $signature = self::base64UrlDecode($signatureEncoded);
        $expectedSignature = hash_hmac('sha256', $headerEncoded . "." . $payloadEncoded, self::secret(), true);

        if (!is_string($signature) || !hash_equals($expectedSignature, $signature)) {
            return false;
        }

        // Decodificar el payload
        $payload = json_decode(self::base64UrlDecode($payloadEncoded), true);
        if (!is_array($payload)) {
            return false;
        }

        // Verificar expiración: un token vencido (o sin fecha de vencimiento) ya no sirve
        if (!isset($payload['exp']) || $payload['exp'] < time()) {
            return false;
        }

        return $payload;
    }

    /**
     * Obtiene el payload del token sin validar la firma (solo para debugging)
     */
    public static function getPayload($token) {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }

        return json_decode(self::base64UrlDecode($parts[1]), true);
    }

    /**
     * Codifica en base64 URL-safe
     */
    private static function base64UrlEncode($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Decodifica de base64 URL-safe
     */
    private static function base64UrlDecode($data) {
        return base64_decode(str_pad(strtr($data, '-_', '+/'), strlen($data) % 4, '=', STR_PAD_RIGHT));
    }

    /**
     * Extrae el token del header Authorization
     */
    public static function extractTokenFromHeader() {
        // Sin distinguir mayúsculas: a través de ngrok el header puede llegar como "authorization"
        $headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
        $authHeader = $headers['authorization']
            ?? $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';

        if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Middleware para validar token en las APIs
     */
    public static function requireAuth() {
        $token = self::extractTokenFromHeader();
        $payload = self::validateToken($token);

        if (!$payload) {
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'message' => 'Token de acceso inválido o expirado'
            ]);
            exit;
        }

        return $payload;
    }
}

?>