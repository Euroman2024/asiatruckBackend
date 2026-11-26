<?php
// Copiar como pagina_web.php. NO subir a git: contiene la clave. Bloqueado por web (.htaccess).
// Conexión con la página web de la empresa (sincroniza repuestos, stock y fotos).
// 'url' es el backend de la página web; 'clave' debe ser igual a SYNC_API_KEY en su .env.
// Si no existe este archivo, no se sincroniza con la web.
return [
    'asiatruk' => [
        'url' => 'https://api.tu-pagina-web.com',
        'clave' => 'MISMA_CLAVE_QUE_SYNC_API_KEY',
    ],
];
