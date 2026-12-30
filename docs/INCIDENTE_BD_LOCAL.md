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
