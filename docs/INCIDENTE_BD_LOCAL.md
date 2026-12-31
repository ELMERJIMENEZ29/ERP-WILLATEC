# Incidente local y recuperación controlada — 30/12/2026

## Diagnóstico

En desarrollo, 153 migraciones en un solo lote, cero usuarios, tokens, clientes, productos y comprobantes. Quedaron 4 roles web, 10 permisos, 18 vínculos, 13 categorías y 3 bancos. AuthController exige usuario activo y contraseña válida. Al faltar usuarios, el mensaje de acceso es esperable.

El 29/12 hubo creación de roles a las 16:03 y actividad física del archivo de usuarios a las 16:09 (Lima). Las estadísticas registran inserciones sin filas vivas ni eliminaciones equivalentes. Es compatible con migrate:fresh y transacciones revertidas. No demuestra el origen exacto. log_statement=none, sin evidencia de la conexión efectiva de la ejecución. Se había solicitado SQLite :memory: para CuentaPorPagarFlowTest. Una configuración Laravel cacheada o un arranque alternativo podría ignorar esa intención. No había caché de configuración durante la inspección. No se atribuye la pérdida a un comando específico.

Causa de control confirmada: desarrollo usaba postgres superusuario, faltaban aislamiento físico y verificación previa. RefreshDatabase llama migrate:fresh antes de abrir la transacción. Un rollback posterior no recupera los datos originales. El XML anterior no forzaba valores. El login no acredita un cambio de clave.

## Alcance de pruebas

19 archivos Feature con RefreshDatabase, todos sujetos al mismo riesgo. Sin DatabaseMigrations, DatabaseTruncation ni comandos de limpieza explícitos detectados en tests. Pest.php contiene una referencia comentada. Inventario (sufijo Test):

AccesoModuloContable, CompraFlow, ComprobanteFlow, CotizacionAlquiler, CotizacionDelegacionEdicion, CotizacionItemProveedores, CotizacionModificacion, CuentaPorCobrarFlow, CuentaPorPagarFlow, InventarioService, LicitacionNotification, OcAtencionFlow, OcCompraFlow, ProductoSkuService, RecepcionCompraFlow, RequerimientoCompraFlow, SunatXmlPreview, SuperadminSecurityQuestions, WooCommercePedidoFlow.

## Aislamiento

Desarrollo local: 127.0.0.1:5432/erp_willatec. Pendiente sustituir postgres por un rol local sin administración ni propiedad del esquema, con CONNECT, USAGE, DML y secuencias. Reservar DDL a un migrador separado. No reutilizar claves. No se alteraron permisos de desarrollo.

Testing: clúster PostgreSQL 18 independiente en %LOCALAPPDATA%\Willatec\testing\data, solo loopback 55432, SCRAM, HBA restringido. Iniciar tras reinicio con .\scripts\IniciarTesting.ps1. owner.key reservado al propietario, app.key solo para la conexión limitada, ACL privada. .env.testing privado ignorado, clave de aplicación propia. Reconstruirlo desde .env.testing.example con clave aleatoria y valor privado de app.key si se pierde. Nunca copiar .env. No cachear configuración para pruebas.

PHPUnit fuerza el entorno. El bootstrap bloquea caché y configuración incorrecta. En testing solo existe pgsql_testing. El proveedor y TestCase validan configuración e identidad SQL antes de los traits. Se interceptan comandos destructivos locales. No usar SQL manual, conexiones externas, --parallel, --force ni otras configuraciones de PHPUnit. Las protecciones de Laravel no interceptan herramientas externas ni un administrador PostgreSQL.

Tras autorización: validar rechazo ante caché, destino diferente, URL, rol privilegiado y conexión explícita incorrecta utilizando configuración simulada y sin apuntar a desarrollo. Confirmar identidad y permisos por lectura, luego migrar únicamente el clúster aislado y ejecutar una prueba focalizada. Comparar identidad, recuentos y lotes de desarrollo antes/después. No habilitar tareas de correo. No autorizar aún pruebas generales.

## Reconstrucción local, solo tras aprobación y validación

No usar DatabaseSeeder (cuenta genérica) ni SuperAdminSeeder (updateOrCreate y rol por ID, credencial incorporada históricamente). Revisar por separado y retirar secretos históricos antes de cualquier reutilización. DesarrolloLocalSeeder exige consola local interactiva, destino exacto y sin caché. Ejecutar únicamente tras respaldo y autorización: php artisan db:seed --class=DesarrolloLocalSeeder. Introducir los seis correos indicados por el responsable según rol y contraseñas ocultas con $ literal. No introducir secretos en comandos. Se preservan claves existentes y se aborta ante conflicto de permisos directos, rol o actividad.

RoleSeeder + LicitacionSeeder (licitacion singular confirmado por migración, tabla y guard web). Catálogo de routes/api.php antes de las consolidaciones V1–V10, después CapacitacionPermissionSeeder. Las consolidaciones tienen marcas de ejecución y nombres históricos, no reconstruyen personalizaciones perdidas. Revisar permisos efectivos contra rutas y pantallas antes de habilitar usuarios. Superadmin tiene Gate::before. Moneda, Categoria y TipoCliente usan updateOrCreate, revisar IDs personalizados. EstadoCotizacion, EstadoCotizacionItem, Plataforma y Plantilla usan insert y solo se convocan si están vacíos. Revisar catálogos parciales, secuencias de categorías y configuraciones sin seeder (incluidos bancos y parámetros propios). No asumir que se recuperan ajustes manuales. Validar seis accesos, perfiles, permisos positivos y denegaciones por API, y segunda ejecución sin duplicados en la fase autorizada.

Propuesta DatosDemostracionLocalSeeder separada: reutilizar la protección local, claves DEMO únicas y servicios de negocio. Clientes y proveedores ficticios .invalid, contado y crédito, productos con y sin serie, cotización y OC parcial, requerimiento manual, recepción con Kardex, reservas, factura PEN/USD, gastos, cuotas, cheque y abonos. Sin conectores, correos ni datos de producción.

## Respaldo Windows (preparación, sin tarea activa)

1. Crear %LOCALAPPDATA%\Willatec\backups con ACL exclusiva de la cuenta de la tarea, fuera de Git. Crear en desarrollo, previa aprobación, rol erp_backup LOGIN sin privilegios administrativos con CONNECT a erp_willatec, USAGE en public y SELECT en todas las tablas y secuencias. Configurar ALTER DEFAULT PRIVILEGES para cada creador con los mismos SELECT. Restringir en HBA a loopback y esa base. Guardar pgpass.conf privado con 127.0.0.1:5432:erp_willatec:erp_backup:CLAVE_LOCAL, escapando barras inversas y dos puntos.
2. Programador de tareas > Crear tarea, usuario propietario sin elevación, cada día a las 19:00 y al iniciar sesión, ejecutar si se omitió, reintentar tres veces cada 15 minutos, evitar instancias simultáneas. Programa powershell.exe, argumentos -NoProfile -NonInteractive -File "RUTA_ABSOLUTA_DEL_BACKEND\scripts\RespaldoLocal.ps1". Configurar el directorio de inicio del backend. Exigir salida 0 y copia reciente. Ejecutar también antes de cambios de esquema.
3. El script usa pg_dump personalizado, verifica índice con pg_restore --list y genera SHA-256. Un índice legible no acredita restaurabilidad. Investigar .partial, alertar si faltan copias por 24 h. Copia cifrada en otro dispositivo. Retener 14 diarias, 8 semanales, 6 mensuales sin purgar hasta validar recuperación. Respaldar aparte adjuntos privados y configuración cifrada. Objetivo inicial de pérdida máxima 24 h.

## Restauración solo autorizada

Verificar SHA-256 con Get-FileHash comparando con .sha256 y revisar pg_restore --list. Usar otro clúster local aislado, por ejemplo 55433, base vacía erp_willatec_restore y usuario propietario sin superusuario. Confirmar current_database(), current_user e inet_server_port() antes de continuar. Desde bin de PostgreSQL 18:

    .\pg_restore.exe -h 127.0.0.1 -p 55433 -U erp_restore -d erp_willatec_restore --exit-on-error --single-transaction --no-owner --no-privileges archivo.dump

No usar --clean ni --create. Verificar conteos, migraciones, integridad de roles, perfiles, documentos y saldos. Validar mensualmente en aislamiento, registrar duración. Cualquier sustitución de desarrollo requiere aprobación independiente. Nunca restaurar sobre producción ni usar sus copias.

## Bitácora de ejecución local del 30/12/2026

Este apartado reemplaza las instrucciones de preparación anteriores. Se conserva el diagnóstico como evidencia histórica.

- Fase 1. Destino efectivo de pruebas 127.0.0.1:55432/erp_willatec_testing, rol erp_willatec_test, SCRAM restringido por base, sin superusuario ni creación de roles o bases. Desarrollo rechazó esa combinación de usuario y clave. Simulaciones negativas de driver/conexión, base, host, puerto, rol, URL, lectura dividida y clave ausente. Validación de variables incompatibles. Laravel agregaba conexiones de fábrica, ahora se excluyen antes del arranque de los traits. Migraciones del clúster de testing y AccesoModuloContableTest (caso de permisos, 52 aserciones) pasaron. Antes/después en desarrollo: 153 migraciones, 0 usuarios, clientes, productos y comprobantes, 848 operaciones acumuladas, archivo de users 39066.
- Fase 2. Aplicación local con erp_dev, cero tablas propias, cero con TRUNCATE, sin CREATE en esquema ni base. DML salvo escritura de migrations. erp_backup SELECT en las 96 tablas y secuencias. erp_migrator separado para DDL nuevo. Los objetos históricos siguen perteneciendo a postgres. Para cambiarlos usar el propietario administrativo de forma independiente y con autorización específica. Las claves están fuera de Git. Reiniciar procesos PHP persistentes que hubieran cargado la conexión anterior. La nueva cuenta de aplicación conserva DELETE para las operaciones normales. No usar SQL de limpieza.
- Fase 3. Copia inicial y restauración real en clúster efímero independiente 127.0.0.1:55433/erp_willatec_restore, verificación SHA256, restauración transaccional y parada. Segundo respaldo tras catálogos restaurado con 153 migraciones, 7 roles, 98 permisos, 0 usuarios y 0 FK sin validar. Directorios restore_* privados independientes, no reutilizarlos. La tarea Willatec-ERP-Local-Sesion corre cada hora con sesión abierta, exclusión mutua, recuperación de inicio perdido y salida 0 verificada. Conserva todas las horarias 48 h, una diaria 14 días, semanal 8 semanas y mensual 6 meses. No toca copias sin verificación ni anteriores al esquema de nombres. S4U fue denegado por Windows. Para cubrir sesiones cerradas, en el Programador de tareas editar esa misma tarea, elegir ejecutar tanto si se inició sesión como si no, con la misma identidad local y sin elevación de la tarea, guardar con una cuenta autorizada y comprobar ejecución tras cerrar sesión. El comando registrado es una instantánea del script, actualizar al cambiarlo. No duplicar tareas.
- Fase 4. Catálogos repetidos con 7 roles web, 98 permisos, 284 asignaciones, 10 consolidaciones, 13 categorías, 3 monedas y 5 plantillas. Seis perfiles activos con rol único, sin permisos directos. Rol licitacion singular. Tres registros con last_login_at. Pendiente comprobar acceso interactivo de todas las cuentas y casos de denegación por pantalla.
- Fase 5. DemostracionLocalSeeder con identidades ficticias, integraciones simuladas y transacción. Escenario ya presente al reingresar, no se duplicó. Incluye dos productos, dos cotizaciones, OC recibida y emitida, recepción, atención, Kardex, tres comprobantes, cronograma, cobro, pago, cheque, licitación, licencia y hosting.
- Fase 6. Repetir respaldo y verificación tras cada reconstrucción. El script compara filas de migraciones, usuarios, roles, permisos y FK no validadas. No garantiza equivalencia funcional de cada pantalla.

### Operación actual desde el backend

    php artisan serve
    php vendor/bin/pest tests/Feature/AccesoModuloContableTest.php --filter="completa permisos contables"
    php artisan db:seed --class=DesarrolloLocalSeeder
    php artisan db:seed --class=DemostracionLocalSeeder
    .\scripts\RespaldoLocal.ps1
    .\scripts\VerificarRestauracionLocal.ps1

Usar el servidor existente si ya se está ejecutando. Usar consola local real para el ingreso secreto, sin redirecciones, y mantener ERP_LOCAL_CATALOGOS sin definir para las cuentas. El seeder de usuarios verifica roles y perfiles y conserva hashes previos. Mantener CONTABILIDAD_ENVIAR_CORREOS y CONTABILIDAD_CHEQUES_ENVIAR_CORREOS en false durante la recuperación, correo array y sin trabajadores de integración. Si PowerShell restringe scripts, usar la tarea registrada desde el Programador y revisar las políticas locales antes de ejecutar los archivos. Para iniciar el clúster de pruebas tras reiniciar usar scripts/IniciarTesting.ps1. No utilizar caché compartida ni ejecución paralela de pruebas.

Los respaldos están en %LOCALAPPDATA%\Willatec\backups. Para restauración de verificación utilizar exclusivamente el script VerificarRestauracionLocal.ps1, que crea una copia nueva, compara recuentos y detiene el clúster. Guardar copias de storage/app/private, storage/app/public y demás adjuntos locales con historial, ACL y cifrado en otro dispositivo, junto al hash del dump de la misma fecha. Conservar APP_KEY bajo custodia separada para los campos cifrados. Probar la recuperación de los adjuntos en otra carpeta. PostgreSQL no incluye dichos archivos.
### Último punto de control

Se verificaron 6 perfiles y 6 cuentas activas. Administrador, superadmin, contabilidad, ventas, licitacion y logistica tienen respectivamente 83, 84, 23, 45, 11 y 29 permisos por rol. Las seis comprobaciones completas de inicio de sesión con clave oculta y la matriz positiva y negativa por endpoint quedan pendientes. Tras la reconstrucción: 2 series, cero productos con stock negativo, saldo CxC 68.50 y saldos CxP 223.60. Copia erp_willatec_20261230_150322_209.dump verificada y restaurada por separado, resultado 153 migraciones, 6 usuarios, 7 roles, 98 permisos y cero FK sin validar. La segunda invocación observada de la demostración respetó el escenario existente. Falta comprobar la segunda ejecución interactiva de usuarios y verificar una cuenta de cada rol en interfaz. No recrear el escenario.

La configuración de retención vigente está en scripts/RespaldoLocal.ps1. Los permisos administrativos del Programador de Windows quedan como intervención pendiente para operar sin sesión. Mantener las copias verificadas originales. Nunca utilizar archivos o credenciales de producción.

### Verificación adicional de acceso y copia de cierre

Se consultó Gate::forUser mediante can() con conexión de solo lectura, caché en memoria y transporte de correo simulado. De los 98 permisos web por cuenta se obtuvieron los siguientes permitidos/denegados: superadmin 98/0 por Gate::before, admin 83/15, contabilidad 23/75, ventas 45/53, licitacion 11/87, logistica 29/69. Los 588 resultados coinciden con el catálogo asignado y la excepción de superadmin. Ningún permiso directo, perfiles completos y hashes reconocidos por PHP. Esto cubre la matriz de autorización de Laravel. Los accesos interactivos con contraseña y restricciones adicionales de controladores y pantallas se deben validar con las seis cuentas. Se observaron tres last_login_at informados. No registrar claves, tokens ni datos privados en esta bitácora.

Copia posterior a los datos locales verificada por SHA-256 y pg_restore con transacción única sobre instancia temporal dedicada. Última restauración observada 153|6|7|98|0 (migraciones, usuarios, roles, permisos, restricciones foráneas sin validar). La tarea de sesión funciona. Para iniciar el respaldo manual desde el Programador de tareas, ejecutar la tarea de sesión indicada y revisar resultado, archivo y hash. Queda pendiente la sesión de Windows cerrada y el almacenamiento externo cifrado.
