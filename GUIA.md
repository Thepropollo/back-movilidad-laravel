# Guía del código

## Cómo viaja una petición

Pantalla (React) → `routes/api/<modulo>.php` → Controlador → Acción (`Domain`) → Modelo → PostgreSQL

- **Ruta:** dice la URL y qué permiso hace falta.
- **Controlador:** recibe la petición, valida y responde.
- **Acción:** la regla de negocio (cuando es más que leer o guardar).
- **Modelo:** representa una tabla.

## Módulos

Cada módulo usa el mismo nombre en las tres capas:

- Rutas: `routes/api/<modulo>.php`
- Controladores: `src/App/Http/Controllers/<Modulo>/`
- Front: `front-movilidad-react/src/features/<modulo>/`

| Módulo | Qué hace | Lógica y modelos (`src/Domain/`) |
|---|---|---|
| auth | Inicio de sesión y registro | `Auth` |
| solicitudes | Pedir un viaje, pasajeros, aprobaciones | `Solicitudes` |
| trips | Hojas de ruta, agenda, paradas, mapas, evaluaciones | `Trips` |
| vehicles | Vehículos y choferes | `Vehicles` (chofer: `Auth`) |
| fuel | Órdenes de combustible y gasolineras | `Fuel` |
| compensations | Viáticos de conductores | `Compensations` |
| workshop | Actas, inspecciones, novedades, órdenes de taller | `Workshop` |
| documents | Documentos institucionales y firmas | `Documents` |
| reports | Reportes, indicadores, tablero | usa los de los demás |
| admin | Usuarios, roles, tarifas, auditoría | `Auth` (tarifas: `Compensations`) |
| alerts | Notificaciones | `Alerts` |

Los paneles por rol del front están en `features/rector`, `features/transport` y `features/shared`.

## Flujo principal de un viaje

1. El docente crea la solicitud (`solicitudes`).
2. Secretaría autoriza y rectorado aprueba (`solicitudes`).
3. Se genera la hoja de ruta con vehículo y chofer (`trips`), y el chofer responde.
4. Orden de combustible (`fuel`) y acta de entrega del vehículo (`workshop`).
5. Al volver: acta de llegada (`workshop`; existe en la API pero el front no tiene pantalla), viáticos (`compensations`) y evaluación (`trips`).

## Seguridad

- `auth:sanctum`: hay que iniciar sesión (ver `routes/api.php`).
- `permission:...` y `role:...`: qué puede hacer cada rol (`src/App/Http/Middleware/`).

## Probar

`php artisan test` (usa una base PostgreSQL aparte, `tesis_test`).
