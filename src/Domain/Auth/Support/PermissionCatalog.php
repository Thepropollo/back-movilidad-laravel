<?php

namespace Domain\Auth\Support;

/**
 * Catálogo de permisos del sistema. Cada permiso agrupa una capacidad y se
 * asigna a roles (matriz rol × permiso). Las claves son estables: las rutas
 * las referencian con el middleware `permission:<clave>`.
 */
final class PermissionCatalog
{
    public const HOJAS_RUTA_GESTIONAR = 'hojas_ruta.gestionar';

    public const TALLERES_GESTIONAR = 'talleres.gestionar';

    /**
     * @var array<string, array{label: string, description: string, group: string}>
     */
    public const DEFINITIONS = [
        'tarifas.gestionar' => [
            'label' => 'Gestionar tarifas',
            'description' => 'Consultar, crear y actualizar tarifas institucionales.',
            'group' => 'Tarifas',
        ],
        'solicitudes.ver_facultad' => [
            'label' => 'Ver solicitudes de su facultad',
            'description' => 'Consultar y seguir las solicitudes de movilización de docentes de su misma facultad.',
            'group' => 'Solicitudes',
        ],
        'solicitudes.crear' => [
            'label' => 'Crear solicitudes propias',
            'description' => 'Registrar solicitudes de movilización, agregar participantes y consultar comisiones pendientes de liquidar.',
            'group' => 'Solicitudes',
        ],
        'viajes.autorizar' => [
            'label' => 'Autorizar solicitudes (secretaría)',
            'description' => 'Autorizar solicitudes de viaje en la etapa de secretaría.',
            'group' => 'Viajes',
        ],
        'viajes.aprobar' => [
            'label' => 'Aprobar en Gerencia Administrativa',
            'description' => 'Aprobar solicitudes de viaje en la etapa de Gerencia Administrativa.',
            'group' => 'Viajes',
        ],
        'viajes.ver' => [
            'label' => 'Consultar viajes',
            'description' => 'Consultar los viajes asignados (conductor) o todos los viajes para reasignación (secretaría).',
            'group' => 'Viajes',
        ],
        'hojas_ruta.gestionar' => [
            'label' => 'Gestionar hojas de ruta',
            'description' => 'Crear hojas de ruta y reasignar conductor o vehículo.',
            'group' => 'Viajes',
        ],
        'agenda.ver' => [
            'label' => 'Ver agenda',
            'description' => 'Consultar la agenda de movilizaciones.',
            'group' => 'Viajes',
        ],
        'conductor.operar' => [
            'label' => 'Operar como conductor',
            'description' => 'Responder hojas de ruta, consultar mi vehículo, confirmar compensaciones, ver mis órdenes de combustible y registrar novedades.',
            'group' => 'Conductores',
        ],
        'invitaciones.responder' => [
            'label' => 'Responder invitaciones',
            'description' => 'Consultar y responder invitaciones a viajes académicos.',
            'group' => 'Estudiantes',
        ],
        'flota.gestionar' => [
            'label' => 'Gestionar flota',
            'description' => 'Gestionar vehículos, documentos vehiculares y choferes.',
            'group' => 'Flota',
        ],
        'combustible.gestionar' => [
            'label' => 'Gestionar combustible y convenios',
            'description' => 'Emitir y despachar órdenes de combustible; gestionar estaciones de servicio y convenios.',
            'group' => 'Combustible',
        ],
        'combustible.ver' => [
            'label' => 'Consultar estaciones de servicio',
            'description' => 'Consultar el listado de estaciones de servicio.',
            'group' => 'Combustible',
        ],
        'compensaciones.gestionar' => [
            'label' => 'Gestionar compensaciones',
            'description' => 'Calcular, liquidar y aprobar compensaciones de conductores.',
            'group' => 'Compensaciones',
        ],
        'talleres.gestionar' => [
            'label' => 'Gestionar taller y mantenimiento',
            'description' => 'Actas de entrega y recepción, inspecciones, novedades, órdenes de taller, insumos y mecánicos.',
            'group' => 'Taller',
        ],
        'informes.ver' => [
            'label' => 'Ver informes de solicitudes y viajes',
            'description' => 'Consultar los informes de solicitudes y de viajes.',
            'group' => 'Informes',
        ],
        'informes.mensual' => [
            'label' => 'Ver informe mensual',
            'description' => 'Consultar el informe mensual de movilizaciones.',
            'group' => 'Informes',
        ],
        'informes.flota' => [
            'label' => 'Ver informe de flota',
            'description' => 'Consultar el informe de uso de la flota.',
            'group' => 'Informes',
        ],
        'informes.viajes' => [
            'label' => 'Ver informe de viajes',
            'description' => 'Consultar el informe de viajes realizados (vista de secretaría y Gerencia Administrativa).',
            'group' => 'Informes',
        ],
        'informes.mensual_oficial' => [
            'label' => 'Ver informe mensual oficial',
            'description' => 'Consultar el informe mensual oficial de movilizaciones (sin acceso para docentes ni responsables de facultad).',
            'group' => 'Informes',
        ],
        'informes.kpis' => [
            'label' => 'Ver KPIs y reporte por facultad',
            'description' => 'Consultar indicadores clave y el reporte por facultad.',
            'group' => 'Informes',
        ],
        'auditoria.ver' => [
            'label' => 'Ver registros del sistema',
            'description' => 'Consultar los logs de auditoría del sistema.',
            'group' => 'Administración',
        ],
        'usuarios.gestionar' => [
            'label' => 'Gestionar usuarios',
            'description' => 'Crear, editar y bloquear cuentas de usuario. Protegido: el rol administrador siempre lo conserva.',
            'group' => 'Administración',
        ],
        'roles.gestionar' => [
            'label' => 'Gestionar roles y permisos',
            'description' => 'Consultar roles y editar la matriz de permisos por rol. Protegido: el rol administrador siempre lo conserva.',
            'group' => 'Administración',
        ],
    ];

    /**
     * Permisos que el rol administrador no puede perder.
     *
     * @var list<string>
     */
    public const PROTECTED_ADMIN_PERMISSIONS = [
        'roles.gestionar',
        'usuarios.gestionar',
    ];

    /**
     * Matriz inicial por rol canónico. Reproduce el acceso que hoy dan los
     * grupos `role:` de routes/api.php.
     *
     * @var array<string, list<string>>
     */
    public const DEFAULT_ROLE_PERMISSIONS = [
        'secretaria' => [
            'tarifas.gestionar',
            'viajes.autorizar',
            'viajes.ver',
            'hojas_ruta.gestionar',
            'agenda.ver',
            'flota.gestionar',
            'combustible.gestionar',
            'combustible.ver',
            'compensaciones.gestionar',
            'talleres.gestionar',
            'informes.ver',
            'informes.mensual',
            'informes.viajes',
            'informes.mensual_oficial',
            'informes.flota',
            'informes.kpis',
            'auditoria.ver',
        ],
        'conductor' => [
            'conductor.operar',
            'viajes.ver',
            'combustible.ver',
        ],
        'mecanico' => [
            'talleres.gestionar',
        ],
        // El electricista trabaja en el taller igual que el mecánico.
        'electricista' => [
            'talleres.gestionar',
        ],
        'docente' => [
            'solicitudes.crear',
            'informes.ver',
            'informes.mensual',
        ],
        'responsable_facultad' => [
            'solicitudes.crear',
            'solicitudes.ver_facultad',
            'informes.ver',
            'informes.mensual',
        ],
        'gerencia_administrativa' => [
            'viajes.aprobar',
            'informes.ver',
            'informes.mensual',
            'informes.viajes',
            'informes.mensual_oficial',
        ],
        'estudiante' => [
            'invitaciones.responder',
        ],
        'administrador' => [
            'usuarios.gestionar',
            'roles.gestionar',
            'auditoria.ver',
        ],
    ];

    /**
     * @return list<array{key: string, label: string, description: string, group: string}>
     */
    public static function all(): array
    {
        return array_map(
            fn (string $key, array $definition) => ['key' => $key] + $definition,
            array_keys(self::DEFINITIONS),
            array_values(self::DEFINITIONS),
        );
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::DEFINITIONS);
    }
}
