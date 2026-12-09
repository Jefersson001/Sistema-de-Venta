# Producción

Fabrica productos a partir de sus componentes y actualiza el inventario. Etapa 1: listas de materiales y órdenes de producción.

## Listas de materiales

`listas.php`. Cada lista indica el producto que se fabrica, la cantidad que rinde y los componentes con su cantidad, en la unidad de cada componente. Un producto puede tener varias listas (referencia: «Receta clásica», «Tamaño grande»…).

- El producto fabricado debe ser un bien almacenable y concreto (no una plantilla de variantes ni un consumible).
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
- Confirmar bloquea la orden para edición. En esta etapa no reserva existencias. «Volver a borrador» (permiso Editar) la desbloquea para corregirla; no hay movimientos que deshacer.
- Terminar producción, en una sola transacción:
  - Comprueba que cada componente almacenable tenga existencia disponible suficiente, descontando las reservas de otras operaciones. Si falta algo, no mueve nada y lista lo que falta.
  - Consume los componentes con lote o serie por fecha de vencimiento (FEFO).
  - Crea dos operaciones de inventario realizadas, tipo `production`, enlazadas a la orden: `PRD/xxxxx-C` (ubicación de componentes → Producción) y `PRD/xxxxx-P` (Producción → ubicación del producto terminado).
  - Los consumibles suman costo pero no mueven existencias.
  - Guarda el costo real: suma de cantidad × costo de cada componente al terminar, y el costo unitario. El producto terminado toma ese costo unitario como su costo, igual que una recepción de compra.

«Producción» es una ubicación virtual por empresa (`location_type` inventory, `system_key` production), como «Pérdidas de inventario». Su saldo es trazabilidad, no existencias propias. Las operaciones aparecen en el Historial de movimientos y en la trazabilidad de lotes con enlace a la orden.

## Permisos

- `produccion.boms`: Consultar, Crear, Editar, Archivar.
- `produccion.orders`: Consultar, Crear, Editar (incluye Volver a borrador), Confirmar, Terminar producción (validate), Cancelar.
- Los costos solo se muestran con «Consultar costos» de Productos.

La migración `20261208185949_produccion.php` crea las tablas, agrega el tipo de operación y la ubicación virtual, otorga todos los permisos al grupo Administrador y Consultar a Solo consulta, y habilita el módulo en las licencias internas. `20261209125546_produccion_licencias_con_inventario.php` lo agrega a toda licencia (interna, demo o comercial) que ya incluye Inventario; el dueño de la plataforma puede quitarlo después desde la licencia.

## Pendiente (etapa 2)

- Kits del Restaurante: descontar ingredientes al cobrar un plato.
- Merma y subproductos; cantidades consumidas distintas a las planificadas.
- Reservar componentes al confirmar y producción parcial.

Prueba: `php test/production.php` (incluye `test/production-ui.js` con Chrome sin ventana).
