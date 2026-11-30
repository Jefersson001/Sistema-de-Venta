# Tasa BCV y referencia de facturas

La moneda principal y la alterna se configuran por empresa. Con USD principal y VES alterna, la tasa significa **1 USD = X VES**. Los precios y los totales originales siguen en la moneda del documento; se muestra además el equivalente del total en la otra moneda.

El encabezado muestra la tasa vigente de la empresa principal, su fuente y su fecha valor. Si corresponde a hoy dice «Tasa del día»; si proviene de una publicación anterior dice «Tasa vigente». Se consulta el estado guardado cada minuto, sin bloquear la navegación con peticiones al BCV. El indicador distingue una consulta fallida y no presenta datos antiguos como recién publicados.

`php/update-bcv.php` consulta exclusivamente `https://www.bcv.org.ve/`, con validación HTTPS. Lee USD y la **Fecha Valor** de la publicación. No toma la fecha de descarga como vigencia. Guarda la publicación, incluso futura, en el historial de cada empresa que tenga USD y VES; respeta las monedas principal/alterna invertidas. Actualiza la tasa vigente de configuración y no modifica documentos. Si existe una tasa para ese mismo par y fecha, la publicación oficial la actualiza; reintentos no duplican registros. Las ediciones manuales se identifican como Manual hasta que una nueva sincronización oficial para esa misma fecha las sustituya.

Si falla la consulta o cambia el formato del sitio, conserva la última publicación válida y registra el error. No utiliza un proveedor alternativo silenciosamente ni deshabilita TLS. La primera instalación agrega únicamente columnas de procedencia a las tasas y de fecha/fuente a las facturas. Los documentos anteriores mantienen sus importes y tasa; donde no existía procedencia se muestra «Tasa guardada».

## Empresas nuevas

Al crear una empresa, se inicializa su catálogo con la última publicación BCV vigente guardada en la base y las publicaciones futuras disponibles. Solo se reutilizan cotizaciones públicas marcadas como BCV del par USD/VES: no se copian tasas manuales, saldos ni documentos de otras empresas. Se conserva la Fecha Valor y la fecha de consulta original, sin presentar la copia como una nueva descarga. La creación no depende de una petición externa al BCV ni del archivo temporal de sincronización.

Las tasas futuras se almacenan pero no se utilizan antes de su Fecha Valor. Si el sistema no dispone de ninguna publicación BCV vigente, no se inventa una tasa ni se copia una manual de otra empresa: se puede registrar una tasa propia o esperar a una consulta oficial válida. El trabajo periódico también recupera la última cotización vigente para empresas sin tasa antes de aplicar una publicación futura.

La migración `20261113123604_inicializar_tasa_bcv_empresas` completa empresas anteriores que carezcan de tasa vigente, si hay una publicación oficial guardada. Es repetible y conserva tasas manuales existentes y todos los documentos históricos. La inicialización usa explícitamente la empresa destino y restaura el contexto y la autoría de la conexión.

## Fecha de factura

Una factura nueva consulta la tasa histórica de su fecha, por su propia empresa, independientemente de la tasa de la orden. Las fechas sin publicación propia utilizan la última tasa anterior disponible, como ocurre en fines de semana. Nunca usan una tasa futura.

Cambiar la fecha de un borrador consulta una vista previa y guardar/registrar vuelve a resolver la tasa en el servidor. La factura almacena `exchange_rate`, `exchange_rate_date` y `exchange_rate_source`. Registrar exige una tasa disponible. Una factura registrada conserva el valor guardado; las actualizaciones posteriores del BCV no la recalculan. Las notas de crédito conservan la valoración de la factura original. La importación de fechas de facturas usa el mismo cálculo.

La referencia en bolívares del documento no fija por sí misma la tasa de un pago posterior. Los pagos conservan su propia moneda y tasa, según el funcionamiento existente.

## Instalación y tarea

1. Para actualizar una instalación existente, ejecutar `php php/migrate.php` con el mecanismo de migraciones versionadas. En Dokploy se ejecuta al arrancar el contenedor. No es necesario volver a ejecutar los instaladores antiguos.
2. Ejecutar `C:\xampp\php\php.exe php/update-bcv.php --force` para la primera consulta.
3. Ejecutar `powershell.exe -NoProfile -ExecutionPolicy Bypass -File scripts/install-bcv-task.ps1`.

La tarea `Nexo-BCV-project` usa `php-win.exe`, no abre ventanas y repite cada 15 minutos. La instalación normal usa el usuario actual: requiere sesión de Windows iniciada y MariaDB disponible, aunque el navegador esté cerrado. Para ejecutar también sin sesión, un administrador puede instalarla con `-AsSystem`. Los archivos del sistema deben quedar protegidos contra modificaciones de usuarios sin confianza si se ejecuta como servicio.

En Windows, la consulta usa `C:/Windows/System32/curl.exe` con Schannel y el almacén de certificados del sistema, que resuelve también la cadena intermedia del BCV. La validación HTTPS permanece activa, sin redirecciones y con límites de tiempo y tamaño. En Linux, PHP/cURL utiliza `php/certificates/bcv-sectigo.pem`, un bundle versionado con las autoridades públicas Sectigo DV R36, OV R36 y Root R46 de la cadena verificada del BCV. Esto evita depender de la descarga automática de intermedios de Windows o del contenido de `php/runtime/`, que no se copia mediante Git. Si se configura explícitamente `NEXO_BCV_CA_FILE`, se utiliza ese archivo y se comprueba que exista y sea legible. No cambia la configuración TLS global. Procedencia y vigencias en [certificados del BCV](../php/certificates/README.md).

## Dokploy / Linux

Tras desplegar, ejecutar en **Ventas-app → Open Terminal**:

```sh
php /app/php/update-bcv.php --force
```

No requiere reinstalar la base ni ejecutar migraciones. Si existe una variable `NEXO_BCV_CA_FILE` antigua que apunte al bundle genérico del sistema, retirarla o dirigirla a `/app/php/certificates/bcv-sectigo.pem` para utilizar la cadena incluida.

Una vez confirmada la consulta, crear una tarea de aplicación en **Ventas-app → Schedules** con comando `php /app/php/update-bcv.php` y expresión cron `*/15 * * * *`. La tarea debe ejecutarse dentro de la aplicación, que tiene acceso a `DATABASE_URL`. Una migración de estructura no sustituye esta tarea periódica.

El estado de sincronización y el bloqueo están en `php/runtime/`, protegido por `.htaccess` en Apache y por `nginx.template.conf` en Dokploy, excluidos de Git y separados por base de datos. El trabajo evita ejecuciones simultáneas y limita los reintentos a 15 minutos. En otro servidor hay que configurar su tarea/cron y su confianza HTTPS. No se dispone de descarga retroactiva de históricos: las fechas anteriores necesitan tasas registradas en el catálogo.

## Validación

- `test/bcv-rates.php`: formato oficial, Fecha Valor, futuras, inversas, empresas, monedas invertidas, reintentos y fallos.
- `test/role-workflows.php`: factura independiente de la orden, fecha histórica, referencia, falta de tasa, permisos y congelación tras registrar, además del circuito habitual de ventas/compras/pagos.
- `test/run-authenticated.php currency-catalog dashboard`: catálogo, historial y vistas existentes.
- `test/bcv-live-check.php`: comprobación opcional de conexión real al BCV, sin escribir tasas.
- `test/bcv-certificates.php`: integridad del bundle, certificados CA, vigencias, firmas y selección de archivo.

La referencia consultada de Odoo 19 es su implementación oficial: `addons/account/models/account_move.py`, métodos `_get_invoice_currency_rate_date` y `_compute_invoice_currency_rate`. La fecha de factura es la referencia para el cálculo; la moneda de empresa y la del documento son conceptos distintos.
