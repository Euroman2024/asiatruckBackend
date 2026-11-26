<?php
// Ajustes de seguridad de ESTA instalación. Bloqueado por web (.htaccess).
return [
    // Direcciones del frontend que pueden usar las APIs desde el navegador (CORS).
    // Vacío = cualquiera: solo para desarrollo en local. Al desplegar, poner la dirección real, p. ej.:
    //   'origenes_permitidos' => ['https://proformas.asiatruk.com'],
    // También se puede definir con la variable de entorno CORS_ORIGINS (separadas por coma).
    'origenes_permitidos' => [],
];
