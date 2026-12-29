# Versión amigable con el usuario

La API devuelve los responsables y recursos asociados a cada movilización para
que la interfaz explique a quién corresponde una asignación y por qué un recurso
no está disponible. La consulta conserva los controles de rol y permisos.

## Cambios

- Consulta paginada `GET /api/admin/movilizaciones`, con solicitante, conductor,
  placa, emisor de la hoja y autor de la última asignación.
- Asignaciones activas en los catálogos de vehículos y conductores; documentación
  OpenAPI actualizada para estos contratos.
- Restricciones de consulta cuando un responsable no tiene facultad registrada,
  validación de ocupantes y respuestas JSON para invitados de la API.
- Observación de disputa independiente del comprobante; conservación de las horas
  reales al calcular compensaciones y recuperación del flujo de revisión.
- Mensajes en español para novedades y encabezados legibles para informes.
- Conversión PDF con temporales aislados, presupuesto de espera controlado y
  errores recuperables; DOCX con archivos temporales exclusivos.
- Horas completas y reutilización de las cinco filas de la plantilla de ruta
  antes de agregar más; no se eliminan paradas ni firmas.
- Arranque local opcional con OPcache y detección de cambios de archivos.

## Actualización del entorno

1. Conservar un respaldo de la base y documentos del entorno de destino.
2. Instalar dependencias con `composer install` según el procedimiento del entorno.
3. Revisar las variables de conexión del destino y ejecutar `php artisan migrate`
   (en producción, mediante su procedimiento habitual con `--force`). La nueva
   migración añade `driver_compensations.dispute_observation`, nullable.
4. Confirmar `LIBREOFFICE_BIN` para el sistema operativo del servidor. No copiar
   contraseñas ni rutas de otro equipo; conservar la `APP_KEY` existente.
5. Actualizar el frontend correspondiente y comprobar consulta de asignaciones,
   liquidación, novedades y descarga de un documento.

No ejecutar seeders ni `migrate:fresh` contra la base habitual o producción para
actualizar esta versión. Las pruebas funcionales deben usar una base desechable.

## Validación y límites

Se incluyen regresiones de consulta, permisos, asignaciones, compensaciones,
documentos y casos de uso. Las pruebas de filas de la hoja cubren 0, 1, 2, 5 y 7
paradas; la muestra institucional se comprobó en PDF. Las pruebas locales y los
datos ficticios no sustituyen un piloto de usabilidad ni una carga de producción.

Comprobación previa al commit: 50 pruebas seleccionadas del backend pasaron con
519 aserciones en PostgreSQL aislado. Otras 7 pruebas de documentación pasaron
con 341 aserciones; YAML y ambas copias JSON contienen los mismos contratos.
