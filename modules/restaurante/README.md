# Restaurante — mesas, productos y facturación rápida

## Flujo principal

1. Abrir Restaurante. Si no hay mesas, indicar cuántas se necesitan y pulsar **Crear mis mesas**.
2. Tocar una mesa libre muestra la carta sin crear una cuenta ni ocupar la mesa. El primer producto abre la cuenta a nombre del usuario y guarda el artículo en una sola transacción. Salir sin agregar productos deja la mesa libre. Tocar una ocupada abre su pedido.
3. Agregar productos desde la carta, buscar por nombre o filtrar categorías. Ajustar cantidades con −/+, quitar artículos o añadir observaciones. El pedido se guarda sin salir de la pantalla.
4. Pulsar **Facturar y cobrar**: revisar el total y los productos, elegir cliente y ubicación, registrar uno o varios pagos y confirmar. La caja, medio y ubicación elegidos se recuerdan durante la sesión. La casilla **Usar este cliente por defecto en este dispositivo** guarda una preferencia por usuario y empresa en el navegador; desmarcarla elimina la preferencia. Solo se recuperan clientes que siguen disponibles en el selector y el servidor valida el cliente de cada venta.

El cierre registra el cobro completo con uno o varios medios. La mesa queda pendiente de limpieza y se abre su comprobante, con accesos a **Imprimir / Guardar PDF** y **Volver a las mesas**. Guardar como PDF utiliza la ventana de impresión del navegador. La factura también se consulta en Contabilidad según los permisos. El botón **Opciones de mesa**, arriba del pedido, reúne el detalle de la atención, traslado, unión, separación, historial y cierre sin consumo. Cada cambio abre un asistente de dos pasos: seleccionar la mesa y registrar el motivo, luego revisar y confirmar. Separar solo aparece cuando hay varias mesas unidas; las acciones respetan los permisos del usuario. El historial se consulta en su propia ventana, sin desplegar formularios debajo de los productos.

### Cobro combinado y reparto

- **Un pago o varios medios:** agregar filas con su medio, caja/banco e importe. Todos los importes deben sumar el total de la mesa.
- **Dividir por importe / persona:** identificar cada parte y su pago. **Repartir en partes iguales** distribuye también los céntimos restantes.
- **Dividir por productos:** indicar las cantidades de cada artículo que paga cada persona. El servidor comprueba que se repartan todas las unidades y calcula sus importes con el precio e impuesto originales. El redondeo acumulado asigna cada céntimo una sola vez, incluso con cantidades fraccionadas.
- **Efectivo y cambio:** cuando el medio tiene **Permitir vuelto** y la cuenta es de tipo **Caja**, indicar el efectivo recibido. El cambio se calcula y registra con el mecanismo existente de pagos y tesorería; solo el neto se aplica a la factura.

El reparto genera una factura para el cliente seleccionado y varios pagos vinculados, no una factura por persona. Confirmar significa que se recibieron todos los pagos: no se permite cerrar con diferencias ni guardar anticipos en este flujo. Los pagos, referencias de las personas y reparto de productos quedan auditados. Si falla cualquier pago o su vuelto, se revierten también los demás pagos, la venta, factura, entrega y cierre. Reintentar la misma solicitud devuelve el resultado original. No se necesitan cambios de esquema para estas mejoras.

Los precios e impuestos aplicados se conservan en el pedido. En este flujo sin envío a cocina, cargar productos guarda un borrador: el punto único de salida de inventario es confirmar la facturación y cobro. La venta, entrega, factura, pago y liberación de mesa se coordinan en una transacción; una falta de existencias revierte todo. Los reintentos devuelven el documento original.

### Categorías y subcategorías de la carta

En **Inventario → Configuración → Categorías**, marcar **Es para restaurante** únicamente en las categorías principales que se quieran usar en la carta. Por ejemplo, marcar `Restaurante` y elegirlo como **Categoría superior** de `Cocina`, `Pollo` o `Bebidas`. Las subcategorías heredan automáticamente esta selección y no necesitan su propia casilla. Nombrar una categoría `Restaurante - Pollo` por sí solo no establece esa relación; debe configurarse su categoría superior.

La primera fila muestra exclusivamente las principales marcadas, incluso si todavía no tienen productos. Al elegir una aparecen sus subcategorías; si tienen más niveles, se despliegan al seleccionarlas. Una categoría incluye sus productos directos y los de todas sus descendientes. **Todos** se limita a estas familias: las categorías principales sin marcar y los productos sin categoría no se ofrecen en Restaurante. El servidor también rechaza agregar productos ajenos a las familias habilitadas. Desmarcar una principal retira su familia de la carta sin borrar pedidos que ya estuvieran guardados.

La instalación agrega `inventory_categories.restaurant_enabled` con valor inicial cero, sin marcar categorías existentes automáticamente. Forma parte del esquema que crean la instalación inicial y las migraciones; no usar el instalador antiguo de Inventario para resembrar una base multiempresa. La casilla también se conserva en la importación/exportación de categorías. Reubicar una categoría como subcategoría elimina su marca propia y pasa a depender de la principal.

La búsqueda por nombre se combina con la categoría elegida. La selección se conserva al cambiar de mesa durante la sesión y dentro de la misma selección de empresas. El filtro no modifica productos ni existencias.

Se conservan como ampliaciones pendientes la cocina y sus comandas, anticipos/pagos parciales durante el servicio y facturas independientes por comensal. El reparto de pagos sobre una factura compartida ya está disponible. Al incorporar cocina deberá revisarse el punto de confirmación del consumo, sin descontar dos veces.

Permisos para facturar y cobrar desde Restaurante: **Facturar** y **Cobrar** en Cuentas del restaurante. Los permisos se validan en servidor, además de ocultar los botones. Un mesero con Crear/Editar propios puede tomar pedidos sin recibir acceso de cobro.

Prueba del circuito rápido: `php test/restaurant-pos.php`. Cubre precio histórico, reintentos, borradores sin movimientos, pagos combinados y vuelto, reparto por productos con impuestos y cantidades fraccionadas, protección de comprobantes, existencias y rollback completo. Con navegador CDP temporal, `php test/restaurant-pos.php <carpeta-de-capturas>` también comprueba el cobro en escritorio y móvil y genera un PDF de prueba.

## Meseros

Los meseros son contactos de tipo **Mesero** (Contactos → Nuevo → Tipo: Mesero). No necesitan usuario ni clave: la cajera puede tomar el pedido y asignarlo a cualquier mesero activo.

- **Al abrir una mesa:** en la carta de una mesa libre aparece el selector **Mesero**. Si el usuario está enlazado a un contacto Mesero (Ajustes → Usuarios → Contacto), se propone ese. «Sin mesero» deja la cuenta a nombre del usuario que la abrió, como antes.
- **Cambiar mesero:** Opciones de mesa → **Asignar mesero** o **Cambiar mesero**, con motivo opcional. El cambio queda en el historial.
- **Venta y factura:** al cobrar, el mesero queda como vendedor de la venta y la factura. Así aparece en Ventas, en las comisiones y en los informes por vendedor.
- **Mapa y cuentas:** la mesa muestra el nombre del mesero, o el del usuario si no tiene mesero.
- **Permisos «Propios»:** un usuario enlazado a un contacto Mesero ve y atiende las mesas que abrió y también las asignadas a su contacto. Con ese alcance solo puede elegirse a sí mismo.

La migración `20261208150249_mesero_restaurante.php` agrega el tipo de contacto Mesero y la columna opcional `restaurant_accounts.waiter_contact_id`. Las cuentas anteriores quedan sin mesero de contactos. Prueba: `php test/restaurant-waiters.php`.

## Base de mesas y cuentas

Disponible: configuración de áreas y mesas, mapa por áreas, estados libre/ocupada/reservada/por limpiar, apertura de cuentas con mesero y comensales, traslado de cuenta, unión de mesas libres, separación, cierre sin consumo e historial con usuario y motivo. El mapa y los formularios se adaptan a dispositivos móviles.

El cierre sin consumo descarta los productos del borrador y cierra la atención en una sola operación, sin generar ventas, cobros ni movimientos de inventario. Conserva los artículos descartados y el motivo en auditoría. Se bloquea si existen ventas, facturas, pedidos confirmados o pagos relacionados. Unir mesas libres no fusiona cuentas ocupadas.

## Instalación

Las tablas del restaurante forman parte del esquema inicial (`php/install-fresh.php`) y de la migración base. Los cambios posteriores llegan como migraciones versionadas en `php/migrations/versioned/`, que Dokploy aplica al arrancar el contenedor (`scripts/start-dokploy.sh`). No se necesita un instalador aparte ni reconstruir la base.

La instalación no inserta áreas, mesas, cuentas ni usuarios de ejemplo. Registra las tablas empresariales y sus restricciones de aislamiento, incluidos el pedido editable y su enlace a venta/factura. Los permisos del restaurante se agregan al grupo de sistema Administrador cuando se instalan por primera vez.

La configuración detallada de áreas y mesas sigue disponible para distribuirlas por salones o terrazas. Las columnas 1–6 y filas 1–20 indican la distribución del mapa en escritorio; en pantallas pequeñas las mesas se reorganizan en tarjetas legibles. No se permite superponer mesas activas en una posición.

## Permisos

Los permisos se gestionan en Ajustes → Grupos de acceso:

- Mapa y estado de mesas: Consultar; Editar permite marcar reserva, limpieza o disponibilidad sin solicitar motivo. El cambio conserva su registro de auditoría.
- Cuentas del restaurante: Consultar, Crear, Editar y Cancelar. Cancelar autoriza el cierre de una cuenta sin consumo. Editar permite trasladar, unir mesas libres y separarlas.
- Áreas y mesas del restaurante: Consultar y Configurar.

Para un mesero, asignar Consultar mapa y Consultar/Crear/Editar cuentas con alcance **Propios**. No necesita asociarse a un contacto vendedor: la propiedad se basa en el usuario responsable de la cuenta. El permiso de Crear con alcance Propios solo permite asignarse a sí mismo. Un administrador puede asignar otro usuario activo con acceso a la empresa.

El listado y mapa muestran la empresa principal. Las fichas, permisos, firma de contexto y relaciones respetan el mecanismo multiempresa existente. Las cuentas ajenas no se consultan mediante enlaces directos cuando el alcance es Propios.

## Integridad y funcionamiento

La ocupación activa usa una clave primaria por mesa. La apertura se realiza bajo bloqueo de área y mesa, comprobando su versión y disponibilidad; las solicitudes repetidas conservan su resultado mediante una clave de 64 caracteres y un hash de los datos. Una clave reutilizada con otro contenido devuelve conflicto.

Las acciones sobre cuentas bloquean la cuenta y las áreas/mesas en orden, comprueban versión y permiso y guardan el historial en la misma transacción. Una mesa ocupada no se edita ni desactiva. No se desactiva un área con cuentas activas. Al trasladar, separar o cerrar, las mesas liberadas quedan por limpiar; deben marcarse libres antes de otra apertura.

La gestión de mesas por sí sola no modifica precios, inventario, facturas ni pagos. Facturar sí registra los documentos y movimientos indicados en el flujo principal. No se muestran importes ficticios. Las observaciones son texto escapado al renderizar.

## Pruebas

```powershell
& C:\xampp\php\php.exe test/restaurant-pos.php
& C:\xampp\php\php.exe test/restaurant-waiters.php
& C:\xampp\php\php.exe test/role-workflows.php
& C:\xampp\php\php.exe test/multi-company.php
```

Las pruebas usan una base y cuentas temporales. `restaurant-pos.php` cubre el circuito de pedido y cobro; `restaurant-waiters.php`, los meseros (tipo de contacto, asignación, cambio, venta/factura, alcance «Propios» y pantallas).

Para revisar también escritorio y móvil, iniciar Chrome con un perfil temporal y puerto de depuración 9337 y ejecutar:

```powershell
& C:\xampp\php\php.exe test/restaurant-pos.php "$env:TEMP/nexo-restaurant-review/screenshots"
```

`test/restaurant-ui.js` utiliza las vistas reales generadas por HTTP en la base temporal, con recursos locales incrustados. Comprueba controles y ausencia de desbordamiento horizontal a 1440 y 390 píxeles, y guarda capturas. `NEXO_CDP_PORT` permite elegir otro puerto.

## Recuperación

MariaDB no revierte DDL mediante una transacción. Las migraciones del restaurante son repetibles: ante un fallo, corregir la causa y volver a arrancar, sin restaurar respaldos para cambios ordinarios. Ensayar cualquier restauración en una base separada antes de sustituir la base operativa.
