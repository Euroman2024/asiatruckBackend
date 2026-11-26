<?php
// Empresas que usan el sistema. Cada una trabaja con SU PROPIA base de datos:
// nunca se mezclan repuestos, clientes, proformas ni usuarios entre empresas.
//
// La empresa se elige al iniciar sesión, queda guardada en el token y conexion.php
// abre la base que corresponde. Este archivo está bloqueado por web (.htaccess).
//
// 'modulos': funciones nuevas que tiene activas cada empresa. Euroman trabaja igual que siempre.
//   - ingresos_egresos: kárdex. El stock solo cambia con documentos de ingreso/egreso y las
//     proformas / órdenes de trabajo descuentan stock al pasar a facturada / facturado.
//   - control_roles: permisos estrictos por rol (superadmin, admin, vendedor), ver permisos.php.
//     Apagado = cada rol puede hacer lo mismo que hoy.
//   - marcas: cada repuesto se asocia a una o varias marcas de camión (como en la página web).
//   - pagina_web: sincronización con la página web (pendiente).
//   - mensajes: chat interno de usuario a usuario (api_mensajes.php, migración 006).
//
// COPIA DE TRABAJO: Euroman apunta a 'sistema_proformas_copia'. Al pasar a producción
// se cambia a 'sistema_proformas' (la base real de Euroman).
return [
    'euroman' => [
        // Esta instalación es la de ASIATRUK: Euroman sigue en su propio sistema.
        // Deshabilitada = no aparece en el inicio de sesión y nadie puede entrar con ella.
        'habilitada' => false,
        'nombre' => 'Euroman',
        'base' => 'sistema_proformas_copia',
        // El login de Euroman sigue completando el usuario con este dominio, como siempre
        'dominio_correo' => 'euroman.com',
        'modulos' => [
            'ingresos_egresos' => false,
            'control_roles' => false,
            'marcas' => false,
            'pagina_web' => false,
            'mensajes' => false,
        ],
    ],
    'asiatruk' => [
        'habilitada' => true,
        'nombre' => 'Asiatruk',
        // En el servidor se puede usar otro nombre de base con la variable de entorno DB_NAME
        'base' => getenv('DB_NAME') ?: 'sistema_proformas_asiatruk',
        'dominio_correo' => null,
        'modulos' => [
            'ingresos_egresos' => true,
            'control_roles' => true,
            'marcas' => true,
            'pagina_web' => true, // se construye después
            'mensajes' => true,
        ],
    ],
];
