# Producción

Fabrica productos a partir de sus componentes y actualiza el inventario: listas de materiales, órdenes de producción con reservas, merma, subproductos y producción parcial, y kits que descuentan ingredientes al vender.

## Listas de materiales

`listas.php`. Hay dos tipos: «Fabricar» (se produce con una orden y se guarda) y «Kit» (ver abajo). Cada lista indica el producto, la cantidad que rinde y los componentes con su cantidad, en la unidad de cada componente. Un producto puede tener varias listas (referencia: «Receta clásica», «Tamaño grande»…).

- El producto fabricado debe ser un bien almacenable y concreto (no una plantilla de variantes ni un consumible).
- Subproductos (solo «Fabricar»): productos almacenables sin número de serie que salen junto al principal, con su cantidad y la parte del costo que se llevan (0–100 %, la suma debe quedar por debajo de 100 %). El costo unitario estimado del producto principal descuenta esa parte.
- Los componentes pueden ser bienes almacenables o consumibles. No se admiten servicios, ni el mismo producto como componente de sí mismo, ni componentes repetidos.
- La ficha muestra el costo estimado con el costo actual de los componentes y cuántas órdenes la usan.
- Archivar oculta la lista para órdenes nuevas; las órdenes existentes la conservan.
- Un producto usado en una lista u orden no se puede eliminar: la relación lo impide y se muestra el aviso de registros relacionados.

## Órdenes de producción

`index.php`. Referencias PRD/00001. Estados: Borrador → Confirmada → Terminada, o Cancelada.

- Al elegir una lista, los componentes se escalan a la cantidad a producir (redondeo a dos decimales). Cambiar la lista o la cantidad recalcula los componentes al guardar; «Recalcular desde la lista» lo hace a pedido. Sin lista se cargan componentes a mano.
- Se eligen la ubicación de donde se toman los componentes y la ubicación donde se guarda el producto terminado (ubicaciones internas).
- Si el producto terminado usa lotes, se indica el lote producido (vacío: la referencia de la orden) y su vencimiento. Un producto con número de serie se fabrica de a una unidad por orden.
- En borrador y confirmada se muestra la cantidad disponible de cada componente (existencia menos reservas) y un aviso cuando falta.
- Los subproductos de la lista se copian a la orden escalados a la cantidad a producir.
- Confirmar bloquea la orden para edición y reserva lo disponible de cada componente almacenable en una operación pendiente `PRD/xxxxx-C` (lotes por vencimiento, FEFO). Las reservas ajenas se respetan y otras operaciones ya no pueden usar lo reservado. Si falta algo, la orden queda confirmada con lo que hubo y avisa qué falta; «Comprobar disponibilidad» (permiso Reservar) vuelve a intentar la reserva.
- «Volver a borrador» (permiso Editar) y Cancelar liberan la reserva y eliminan la operación pendiente.
- «Registrar producción» (permiso Terminar producción), en una sola transacción:
  - Cantidad producida (vacía: la planificada) y, por cada componente y subproducto, la cantidad real (vacía: la planificada escalada a lo producido).
  - Comprueba que cada componente almacenable tenga existencia disponible suficiente, descontando las reservas de otras operaciones. Si falta algo, no mueve nada y lista lo que falta.
  - Consume primero los lotes reservados y luego por vencimiento (FEFO). La operación `-C` queda realizada.
  - Crea `PRD/xxxxx-P` (Producción → ubicación del producto terminado) con el producto principal y los subproductos.
  - Los consumibles suman costo pero no mueven existencias.
  - Costo real: suma de cantidad consumida × costo de cada componente. Cada subproducto se lleva su parte y toma ese costo unitario; el producto principal toma el resto dividido entre lo producido, igual que una recepción de compra.
  - Merma: la orden terminada muestra por componente lo previsto para la cantidad producida, lo consumido y la diferencia (positiva = desperdicio).
  - Producción parcial: si se produce menos de lo planificado y se marca «crear una orden con el resto», se crea una orden confirmada por la diferencia (componentes y subproductos proporcionales), enlazada a la original, que reserva lo disponible.

## Kits

Un kit es una lista de tipo «Kit» para un producto consumible, por ejemplo un plato del Restaurante. No se fabrica por adelantado: cada vez que se valida una entrega que lo incluye (comanda cobrada, venta directa u operación de entrega), se descuentan sus ingredientes de la ubicación de salida, escalados a la cantidad vendida.

- Un producto admite un solo kit activo. Un kit no tiene subproductos ni puede llevar otro kit como ingrediente. Archivar el kit deja de descontar ingredientes.
- Los ingredientes salen en una operación realizada `<entrega>-K` (tipo `production`, campo `kit_origin_id`) hacia la ubicación Producción. El historial y la trazabilidad de lotes enlazan esa operación con la entrega.
- Se respetan las reservas de otras operaciones y no se usan lotes vencidos. La existencia nunca queda negativa.
- Si falta un ingrediente, la venta no se bloquea: se descuenta lo disponible y el resto se registra en «Faltantes de kits» (`faltantes.php`). Allí se revisa, se corrige el inventario con un ajuste o una recepción, y se marca como revisado (permiso Editar de órdenes). El listado de órdenes y la tarjeta de Producción del inicio avisan cuando hay faltantes pendientes.
- El costo del producto del kit se actualiza con el costo actual de sus ingredientes al guardar el kit y en cada venta.
- Las devoluciones de clientes no reponen ingredientes.

«Producción» es una ubicación virtual por empresa (`location_type` inventory, `system_key` production), como «Pérdidas de inventario». Su saldo es trazabilidad, no existencias propias. Las operaciones aparecen en el Historial de movimientos y en la trazabilidad de lotes con enlace a la orden.

## Permisos

- `produccion.boms`: Consultar, Crear, Editar, Archivar.
- `produccion.orders`: Consultar (incluye Faltantes de kits), Crear, Editar (incluye Volver a borrador y marcar faltantes como revisados), Confirmar, Reservar (Comprobar disponibilidad), Terminar producción (validate), Cancelar.
- Los costos solo se muestran con «Consultar costos» de Productos.

La migración `20261208185949_produccion.php` crea las tablas, agrega el tipo de operación y la ubicación virtual, otorga todos los permisos al grupo Administrador y Consultar a Solo consulta, y habilita el módulo en las licencias internas. `20261209125546_produccion_licencias_con_inventario.php` lo agrega a toda licencia (interna, demo o comercial) que ya incluye Inventario; el dueño de la plataforma puede quitarlo después desde la licencia. `20261209131412_produccion_etapa2_kits_merma_reservas.php` agrega el tipo de lista, los subproductos, la cantidad producida, las órdenes por el resto, la operación de reserva, el origen de los kits, la tabla de faltantes y el permiso Reservar (otorgado al Administrador).

Prueba: `php test/production.php` (incluye `test/production-ui.js` con Chrome sin ventana).
