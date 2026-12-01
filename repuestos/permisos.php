<?php
// Qué puede hacer cada rol. Se usa después de conexion.php ($usuario_actual, $empresa_actual).
//
//   superadmin: todo, incluidos usuarios, datos legales de la empresa, ajustes y anulaciones de inventario.
//   admin:      operación completa (repuestos, compras, facturar), sin usuarios, ajustes ni anulaciones.
//   vendedor:   proformas, órdenes de trabajo, clientes y vehículos; ve el stock pero no costos.
//
// En empresas con 'control_roles' apagado (Euroman) cada rol sigue pudiendo lo mismo que hoy;
// solo se controlan los módulos nuevos (inventario y usuarios).

const PERMISOS = [
    // Repuestos
    'repuestos.editar'        => ['superadmin', 'admin'],
    'repuestos.eliminar'      => ['superadmin'],
    'repuestos.ver_costos'    => ['superadmin', 'admin'],
    'repuestos.carga_masiva'  => ['superadmin', 'admin'],
    'proveedores.crear'       => ['superadmin', 'admin'],
    'marcas.crear'            => ['superadmin', 'admin'],
    'catalogo.editar'         => ['superadmin', 'admin'], // categorías y marcas: crear, renombrar, desactivar
    // Clientes y vehículos (crear y editar: todos los roles)
    'clientes.eliminar'       => ['superadmin', 'admin'],
    'vehiculos.eliminar'      => ['superadmin', 'admin'],
    // Datos legales de la empresa (RUC, razón social, logo) que salen en las proformas
    'entidades.editar'        => ['superadmin'],
    // Proformas y órdenes de trabajo (crear y editar: todos los roles)
    'documentos.facturar'     => ['superadmin', 'admin'], // pasar a facturada / sacar de facturada
    'documentos.eliminar'     => ['superadmin', 'admin'],
    // Inventario (kárdex)
    'inventario.ver'          => ['superadmin', 'admin', 'vendedor'],
    'inventario.ingresar'     => ['superadmin', 'admin'], // compras, devoluciones
    'inventario.ajustar'      => ['superadmin'],          // ajustes y saldo inicial
    'inventario.anular'       => ['superadmin'],
    // Usuarios del sistema
    'usuarios.administrar'    => ['superadmin'],
];

function modulo_activo($modulo) {
    global $EMPRESAS, $empresa_actual;
    return !empty($EMPRESAS[$empresa_actual]['modulos'][$modulo]);
}

function puede($accion) {
    global $usuario_actual;
    $rol = $usuario_actual['rol'] ?? '';

    $modulo_nuevo = strpos($accion, 'inventario.') === 0 || strpos($accion, 'usuarios.') === 0;
    if (strpos($accion, 'inventario.') === 0 && !modulo_activo('ingresos_egresos')) {
        return false;
    }
    if (!$modulo_nuevo && !modulo_activo('control_roles')) {
        return true; // Euroman: sin cambios en lo que cada rol puede hacer
    }
    return in_array($rol, PERMISOS[$accion] ?? [], true);
}

/** Corta la petición con 403 si el usuario no tiene el permiso */
function exigir($accion, $mensaje = 'No tienes permiso para realizar esta acción') {
    if (!puede($accion)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => $mensaje, 'message' => $mensaje]);
        exit;
    }
}
