# Comprobantes de pago

Los formularios de pagos de clientes y proveedores, Registro de pago desde facturas, Tesorería, pagos de comisiones y cobro del restaurante permiten adjuntar fotos o PDF. El bloque Comprobante de pago es opcional y se presenta junto a la referencia. La referencia escrita y el archivo se conservan por separado.

Se admiten JPG, JPEG, PNG, WEBP, GIF y PDF, hasta 10 MB por archivo, 20 archivos y 20 MB de archivos nuevos por solicitud. El servidor verifica extensión y contenido. En restaurante cada pago de la división tiene su propio archivo. Los archivos se asocian al pago o egreso real, antes de confirmar la transacción financiera. Si falla la operación se revierten los metadatos y se retiran los archivos nuevos.

La ficha del pago o movimiento ofrece Abrir y Descargar. Las facturas también muestran los comprobantes de sus pagos relacionados; los pagos de comisiones los muestran en su propia ficha. Los archivos se conservan tras cancelaciones o reversiones. Adjuntar otro comprobante permite completar un pago ya registrado sin cambiar importes, estado ni saldos; exige permiso de edición del pago o movimiento. No se permite borrar comprobantes desde estas pantallas.

## Instalación

```powershell
C:\xampp\php\php.exe php/install-payment-proofs.php
```

La migración crea y registra la tabla `payment_proofs` con aislamiento y auditoría por empresa. No modifica movimientos existentes. Los contenidos se guardan en `php/uploads/payment-proofs/`, carpeta privada excluida de Git. Las consultas pasan por las páginas autenticadas del pago, factura o comisión y comprueban la relación con el documento solicitado. Respaldar la base de datos y la carpeta de archivos.

Si un formulario contiene errores, el navegador requiere volver a seleccionar el comprobante. Reenviar la clave de creación de un pago conserva el pago original; adjuntar nuevamente un archivo de contenido idéntico al mismo movimiento no crea otra copia.

## Si un comprobante no abre

El estado del pago no bloquea la consulta: un archivo autorizado puede abrirse y descargarse en borrador, en proceso o pagado. Los permisos y la relación entre el comprobante, el pago y la empresa se comprueban igualmente.

Los registros de `payment_proofs` contienen los metadatos; las imágenes y PDF están en el almacenamiento privado (`NEXO_PAYMENT_PROOF_DIR`, o `php/uploads/payment-proofs/` si no se configuró). Si existe el registro pero falta el archivo o no se puede leer, la pantalla informa del problema de almacenamiento y se registra el ID para diagnóstico. Los archivos con tamaño incompleto tampoco se descargan como si fueran válidos.

Revisa el volumen persistente y sus respaldos en el servidor (ver `actualizaciones-dokploy.md`). También se puede adjuntar nuevamente el mismo original desde el pago: si su archivo falta o está dañado, se recupera conservando el ID y los enlaces del comprobante, sin modificar el importe, estado o conciliación del pago. Un archivo perdido requiere el original o un respaldo; no se reconstruye desde los metadatos SQL.

La lista marca los comprobantes cuyo archivo falta con «Archivo no disponible en el servidor» y no ofrece Abrir/Descargar. Si se adjunta una copia distinta del original (reenviada por WhatsApp, convertida de HEIC a JPEG o una nueva captura), ocupa el lugar del comprobante perdido de ese pago en lugar de crear otro registro; el nombre, tamaño y huella se actualizan.

## Validación

```powershell
C:\xampp\php\php.exe test/payment-proofs.php
C:\xampp\php\php.exe test/restaurant-pos.php
```

La prueba de comprobantes usa una base, cuentas y almacenamiento temporales; prueba cargas y descargas, pagos desde facturas, Tesorería, adjuntos posteriores a la confirmación, rechazo de archivos falsos, CSRF, acceso a documentos ajenos, reintentos y la presentación móvil. Ejecuta también las pruebas existentes de pagos, Tesorería y comisiones con una tasa histórica de prueba.
