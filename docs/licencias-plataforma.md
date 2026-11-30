# Organizaciones y licencias — primera entrega

Implementación local de las fases 1–8: organizaciones, contratos, controles de acceso, preparación automática desde una solicitud aprobada, configuración manual/asistida, validación final y activación integrada.

## Uso

1. Iniciar sesión con el dueño de la plataforma y abrir **Ajustes → Licencias**.
2. Crear una organización. Elegir demo, comercial o interna; límites de empresas y usuarios activos; módulos y fechas.
3. Dejarla pendiente mientras se prepara. Al seleccionar **Activa**, una demo sin fechas empieza ese día y calcula su fin con los días indicados. Una licencia comercial activa requiere fecha final. Las fechas explícitas se respetan.
4. Crear la empresa en **Ajustes → Empresa**, seleccionando la organización. Crear el usuario administrador en **Ajustes → Usuarios**, seleccionando la misma organización y sus empresas. El usuario tendrá que cambiar su contraseña temporal.
5. Para renovar, abrir la licencia, ampliar su fecha final y guardar. No se modifica la información operativa.

El rol de dueño corresponde exclusivamente al usuario de ERP marcado como `platform_owner`. La migración elige el primer administrador activo existente; en una instalación nueva lo obtiene el primer administrador creado. No se asigna por pertenecer simplemente al grupo Administrador ni se puede cambiar desde un formulario cliente. El administrador comercial del portal sigue siendo una identidad separada.

## Reglas

- Todas las empresas y cuentas existentes se conservan en **Organización de pruebas**, con licencia interna activa de 100.000 empresas y usuarios, sin vencimiento. No es un límite comercial sugerido.
- Una organización reúne empresas y usuarios. Un usuario pertenece a una sola organización, aunque trabaje con varias de sus empresas. Los administradores clientes ven las empresas de su organización; los demás usuarios, únicamente sus empresas autorizadas. El dueño puede consultar todas.
- Empresas: contador acumulado de creaciones; eliminar una no libera cupo. Usuarios: cuentas activas, sin duplicar por empresas. El dueño de plataforma no consume el cupo de usuarios cliente.
- Crear o reactivar usuarios y crear empresas verifica el cupo en una transacción con el bloqueo estable de `auth_state`. Renovaciones usan el mismo orden de bloqueo. No se pueden reducir límites por debajo del uso actual.
- La vigencia incluye todo el último día, en **America/Caracas**. Una licencia pendiente, suspendida o vencida impide iniciar sesión y bloquea la siguiente solicitud de una sesión existente. Los datos permanecen almacenados. El dueño conserva acceso para administrar y renovar.
- Los módulos de licencia limitan los permisos de grupo: habilitar un módulo no concede por sí mismo permisos. Las rutas directas y la navegación respetan la restricción. Ajustes permanece habilitado, sujeto a los permisos del usuario.
- Los grupos de sistema compartidos son de consulta para clientes. Cada organización puede crear sus grupos propios; no puede modificar grupos de otra organización ni la cuenta dueña.
- Los cambios de licencia conservan una instantánea y su responsable. Se utiliza versión para evitar sobrescribir cambios simultáneos.
- El portal comercial y los documentos públicos ya compartidos mantienen sus mecanismos independientes de autorización y caducidad.

## Migración y pruebas

Nueva migración: `20261128193257_organizaciones_licencias_plataforma.php`. Es aditiva e idempotente. Las tablas `platform_*` son globales porque un contrato abarca varias empresas; no corresponden al catálogo de tablas operativas de una empresa.

```powershell
C:\xampp\php\php.exe php/migrate.php
C:\xampp\php\php.exe test/platform-licensing.php --browser
C:\xampp\php\php.exe test/migrations.php
node test/deploy-startup.js
```

La prueba de licencias utiliza una base temporal: simula datos anteriores, repite la migración, prueba cuotas y creaciones simultáneas, separación de administradores, formularios, bloqueo por fecha/módulo/estado y renovación. La revisión de Chrome incluye 1440, 768, 390 y 320 píxeles. No modifica licencias reales ni envía correos a clientes.

No se desplegaron cambios al VPS. Al desplegar más adelante, Dokploy ejecutará la migración versionada con el mecanismo existente.

## Preparación desde el portal (fases 4 y 5)

La ficha administrativa incorpora **Preparación de ambiente** como pestaña únicamente después de aprobar. Dentro de esa pestaña se muestran el formulario de creación, la configuración manual/asistida y la validación final; al guardar se vuelve a la misma solicitud con la pestaña y el paso correspondiente seleccionados. Los formularios independientes siguen disponibles para compatibilidad, pero el botón superior de preparación se retiró de la ficha.

La barra de progreso del administrador y del cliente refleja las etapas reales: Solicitud enviada → Aprobada → Preparación de ambiente → Configuración → Validación → Demo activa. Se calcula a partir del ambiente, los pasos guardados y la licencia; no requiere mantener manualmente nuevos estados ni cambiar el estado comercial Aprobada en la base. También muestra vencimiento o suspensión cuando corresponde. El cliente puede consultar el avance, pero no ve ni modifica los formularios administrativos. En teléfono la barra permite desplazamiento horizontal sin ensanchar la página.

1. Iniciar sesión en **Administración comercial** y abrir una solicitud. Aprobarla si todavía no está aprobada.
2. Abrir la pestaña **Preparación de ambiente**. El formulario aparece dentro de la ficha, con datos sugeridos de la solicitud.
3. Revisar organización, empresa inicial, nombre y usuario del administrador cliente. Indicar una contraseña temporal y confirmarla. Esta contraseña es distinta de la contraseña de su cuenta del portal.
4. Definir días de demo, máximo de empresas creadas, usuarios activos y módulos incluidos. Los límites se sugieren según la solicitud y pueden modificarse antes de crear.
5. Pulsar **Crear ambiente de demo**. Se crean una organización, una licencia demo pendiente, una empresa con sus configuraciones básicas y un administrador del cliente, autorizado en esa empresa. Si el límite es de varias empresas o usuarios, solo se crea una empresa y un usuario inicial; el límite permite ampliarlos después.
6. El resultado muestra los registros vinculados y accesos a la empresa y licencia en el ERP. Para abrirlos se necesita iniciar sesión con el dueño de plataforma. El administrador comercial no recibe permisos de dueño por preparar una solicitud.
7. Configurar la empresa manualmente con la cuenta de dueño. Activar la licencia en **Ajustes → Licencias** cuando esté lista. Una demo sin fechas calcula su vigencia a partir de esa activación. El acceso en la solicitud del cliente se habilita al comprobar una licencia activa; si vence o se suspende vuelve a ocultarse. Una solicitud aprobada sin ambiente vinculado no muestra acceso, incluso si fue aprobada antes de incorporar la preparación automática.

La contraseña temporal solo se almacena como hash en `auth_users`; no se guarda en la solicitud, historial, sesión, chat, correo ni tabla de ambientes. No se vuelve a mostrar. Administración debe comunicarla por su medio habitual y puede restablecerla desde Usuarios. El cliente debe cambiarla en su primer ingreso.

El servicio comprueba que el administrador comercial esté activo, que la solicitud sea aprobada, que el cliente esté activo y que la versión no haya cambiado. Todo se crea en una sola transacción y bajo un bloqueo estable. La clave única por solicitud evita duplicados ante reintentos o preparaciones simultáneas. No se ejecutan instaladores antiguos ni se copian datos privados de otras empresas; únicamente se siembran los valores básicos ya previstos y tasas públicas del BCV disponibles.

La nueva tabla global `commercial_demo_environments` vincula solicitud, cuenta del portal, organización, empresa, usuario y administrador comercial responsable. Tiene claves foráneas para conservar esas referencias. La auditoría de licencia registra `demo_prepared` con el identificador comercial del responsable, sin atribuirlo a una cuenta ERP distinta. Migración aditiva e idempotente: `20261128210307_preparacion_ambientes_demo.php`.

Prueba aislada adicional:

```powershell
C:\xampp\php\php.exe test/commercial-provisioning.php --browser
```

Cubre autorización y CSRF, solicitud sin aprobar, validación, versión obsoleta, fallo forzado con rollback, configuraciones iniciales, contraseña temporal, aislamiento, licencia pendiente y activación, POST repetido, preparación simultánea, migración repetida y vistas de formulario/resultado a 1440, 768, 390 y 320 píxeles.

## Configuración manual o asistida (fases 6 y 7)

Después de crear el ambiente, **Configurar ambiente** abre `configurar-demo.php?request=ID` en la administración comercial. Se puede elegir:

- **Asistida:** crear los parámetros directamente en el portal, con formularios por sección y líneas agregables.
- **Manual:** configurar en el ERP con la cuenta de dueño y confirmar cada revisión en el portal. Los enlaces abren la sección correspondiente; se debe seleccionar la empresa correcta en la cabecera del ERP. El portal no modifica la selección de empresas ni suplanta una sesión ERP.

El avance queda guardado en base de datos. Cambiar de modalidad conserva los registros y pasos. Se puede regresar a los pasos ya revisados, salir y retomar el primer pendiente. Los pasos posteriores permanecen bloqueados hasta revisar los anteriores. En teléfono se utiliza un selector de paso; en computadora, la navegación lateral.

La modalidad elegida queda en una sección desplegable para no repetir el formulario al retomar. Los catálogos ya configurados también se muestran con contador y se despliegan al consultarlos. La revisión visual incluye cabeceras compactas, navegación lateral limitada al alto disponible y acciones alineadas en el pie de los formularios, a 320, 390, 768 y 1440 píxeles. Para capturar también el principio y final de las pantallas y comprobar dimensiones de controles, ejecutar las pruebas con `NEXO_VISUAL_REVIEW=1`; los archivos quedan en la carpeta temporal `konta-demo-visual-review`.

El recorrido se adapta a los módulos de la licencia:

| Paso | Configuración |
|---|---|
| Empresa | Nombre comercial, razón social, documento, teléfono, correo, web y dirección. |
| Monedas y tasa | Selección de las monedas activas existentes, tasa disponible y tasa manual por fecha. No reemplaza una tasa diferente ya registrada. |
| Contactos | Revisión de tipos de contacto y documento. Son catálogos compartidos, por lo que no se modifican desde este asistente. |
| Inventario | Almacenes, ubicación interna por almacén y categorías, con opción para restaurante. |
| Cajas y bancos | Cuentas por nombre, tipo y moneda. Se muestran las cuentas y métodos de pago ya disponibles. |
| Ventas | Términos de pago e impuestos adicionales. |
| Compras | Impuestos de compra; utiliza monedas, cuentas y términos compartidos con la configuración del negocio. |
| Restaurante | Áreas y mesas, capacidad y posición inicial disponible en el mapa. |
| Ventas directas | Revisión de almacenes y ubicaciones y orientación para vincular vendedores y usuarios dentro del ERP. |
| Compras directas | Revisión de la configuración de inventario compartida y permisos necesarios. |
| Usuarios y accesos | Revisión del administrador inicial, organización, límites y módulos. Los usuarios y roles adicionales se gestionan desde el ERP. |

Los formularios agregan registros. No borran ni cambian silenciosamente catálogos que ya existan: si se repite el mismo nombre y configuración, reutilizan el registro; si difiere, piden revisarlo en el ERP o usar otro nombre. Los campos de empresa y monedas tienen comprobaciones de versión. Cada paso se confirma en una transacción junto con su avance; ante error se revierte todo el paso. Cambios simultáneos desde otra ventana se rechazan por versión y no sobrescriben el avance.

Solo un administrador comercial activo, sobre una solicitud aprobada con ambiente creado y licencia todavía pendiente, puede guardar el recorrido. La empresa de destino siempre se obtiene del vínculo de la solicitud, nunca de un ID enviado por el navegador. Las claves foráneas y las comprobaciones usan el contexto explícito de esa empresa. Las dos nuevas tablas `commercial_demo_setup` y `commercial_demo_setup_steps` son metadatos globales del proceso comercial, fuera del catálogo de tablas operativas empresariales. Migración: `20261128211223_asistente_configuracion_demo.php`.

Completar los pasos **no activa por sí solo la demo**. La licencia conserva su estado pendiente hasta confirmar la activación en la validación final. Si alguien la activa o suspende desde el ERP, el asistente pasa a consulta para proteger la configuración de una empresa ya operativa.

Prueba adicional en una base aislada, con navegador:

```powershell
C:\xampp\php\php.exe test/commercial-provisioning.php --onboarding
```

Cubre ambos modos, pasos según licencia, orden, pausa y reanudación, catálogos creados, tasa manual, conflictos, rollback tras una línea inválida, reutilización sin duplicados, separación de empresas, restricción tras activación, migración repetida, todas las vistas a 1440/768/390/320 píxeles, líneas dinámicas y guardado real desde Chrome.

## Validación y activación final (fase 8)

### Responsable de la configuración

Al crear la solicitud, el cliente indica su preferencia sobre quién configurará el ambiente. Administración la confirma o cambia al preparar la empresa; también puede ajustarla desde **Preparación de ambiente** mientras no se haya guardado ningún paso. La preferencia original se conserva. Después del primer paso, el responsable queda fijado y el servidor rechaza cambios, incluso desde formularios antiguos. Si se confirma al cliente, se habilita el asistente en su solicitud; aprobar por sí solo no concede ese permiso.

El cliente completa únicamente los pasos y catálogos del ambiente vinculado a su solicitud. Puede guardar, salir y continuar; no elige modalidades, no crea otros ambientes ni cambia licencias o límites. Si él es responsable, al completar el recorrido pulsa **Validar configuración**; si no hay pendientes obligatorios, puede activar su demo. Los datos enviados por navegador nunca determinan la empresa destinataria de las escrituras.

Administración puede consultar el avance desde su ficha. La configuración y activación corresponden al responsable confirmado. El cliente solo consulta los ambientes asignados a administración, sin botones para validarlos o activarlos. Tras activar o suspender se conserva la consulta sin edición; una solicitud rechazada no habilita el asistente.

La migración `20261129130928_responsable_configuracion_demo.php` agrega las tablas globales de asignación y actividad; no altera las empresas existentes. Los ambientes anteriores quedan a cargo de administración. La bitácora registra la identidad real del cliente o administrador que guardó cada paso, separando ambas clases de cuenta.

Las pruebas del recorrido completo incluyen delegación, pertenencia de solicitudes, rechazo de accesos ajenos, CSRF, validación y activación por el cliente, auditoría de la identidad activadora, límites de duración y migración repetida con datos.

Al completar el último paso se abre **Validar y activar**. También se puede abrir desde el resumen del ambiente para consultar los pendientes.

Al llegar a **Validación**, los pasos quedan de consulta. El responsable puede pulsar **Volver a configuración** y elegir el paso que necesita corregir. Esta acción transaccional reabre únicamente su marca de revisión, conserva los catálogos y los demás pasos, aumenta la versión y registra quién la realizó. Al guardar se debe validar otra vez: una confirmación anterior deja de corresponder a la configuración actual. La activación queda bloqueada hasta completar el paso reabierto. Reabrir no permite cambiar el responsable ni editar una licencia activa, vencida o suspendida.

La revisión comprueba solicitud aprobada, cuenta del portal activa, modalidad y pasos revisados, datos de empresa, usuario administrador activo, asignaciones y grupos de su organización, cupos de licencia y permisos de lectura para los módulos contratados. Verifica monedas activas distintas y una tasa disponible para el día de activación. Según los módulos, comprueba almacén y ubicación interna, ubicaciones externas, caja/banco, métodos y términos de pago, y área/mesa activa de restaurante.

Los pendientes obligatorios bloquean la activación. Se muestran enlaces al paso correspondiente; algunos problemas de permisos, licencias o accesos se corrigen con la cuenta de dueño en el ERP. La revisión de categorías y el recordatorio para configurar vendedores son advertencias: se pueden aceptar para activar, ya que el cliente puede completar esos datos dentro de su empresa antes de operar. Esta revisión no crea ventas, productos, existencias ni usuarios vendedores ficticios.

Cuando todo lo obligatorio está listo, el responsable acepta las advertencias y confirma la activación. Se usa la duración fijada por administración al preparar el ambiente; el formulario de activación no cambia esa duración. La fecha inicial es el día de confirmación en America/Caracas; la final es inicio + días − 1, incluyendo todo el último día. La licencia pasa a activa sin cambiar límites ni módulos.

El servidor vuelve a revisar los datos al confirmar, bloquea las filas de configuración durante la transacción y compara la instantánea con la vista revisada. Si hubo cambios se pide actualizar la revisión; no basta con manipular el botón ni la confirmación en el navegador. Un reenvío o segunda activación devuelve el registro existente y no amplía ni reinicia la vigencia.

La tabla global `commercial_demo_activations` conserva una activación por solicitud, responsable, duración, fechas e instantánea de validación. La migración `20261129170302_activacion_cliente_demo.php` permite registrar tanto al administrador comercial como a la cuenta del portal que activó, sin alterar auditorías existentes. La tabla no pertenece al catálogo de tablas operativas de una empresa. La operación también registra el evento en el historial de licencia y en la conversación de la solicitud. Si existe correo del portal habilitado, encola un aviso sin contraseñas; la campanita y conversación mantienen sus mecanismos existentes. La tabla se crea en `20261129013125_activacion_final_demo.php`.

El botón de acceso del cliente aparece dentro de su solicitud al detectar la licencia activa. A su lado se ofrece **Primer ingreso**, una sección compacta con el usuario y la contraseña temporal inicialmente oculta, botones para mostrar/copiar y la explicación de que la cuenta del sistema es distinta de la cuenta del portal. Tras cambiarla desaparece la contraseña temporal. Las credenciales se entregan solo en la vista privada de su titular con licencia vigente; el sondeo de estado nunca las incluye.

La indicación del siguiente paso y las etiquetas de licencia utilizan el estado efectivo con las fechas de Venezuela. Si vence o se suspende la licencia, se ocultan el acceso y las instrucciones de primer ingreso. La renovación corresponde al dueño en **Ajustes → Licencias**; la activación comercial no renueva ni reinicia una demo ya activada. Estas mejoras reutilizan la asignación, versiones y bitácora existentes, sin cambios de esquema.

Prueba del recorrido completo en una base temporal:

```powershell
C:\xampp\php\php.exe test/commercial-provisioning.php --onboarding --activation
```

Incluye creación, configuración, revisión, pendientes, usuario inactivo, autorización, CSRF, confirmaciones, datos modificados tras revisión, fallo forzado con rollback, activación real en Chrome a cuatro anchos, fechas inclusivas, auditoría, reenvío sin extender vigencia, acceso del portal, vencimiento y renovación por el dueño.

## Avisos, vigencia y ayuda del portal

La campanita utiliza el historial de conversación con avisos dirigidos al rol correspondiente: nuevas solicitudes para administración, ambiente preparado y cambio de responsable para el cliente, configuración terminada por el cliente para revisión administrativa y activación para la otra parte. Los avisos de aprobación y rechazo existentes se conservan. Leer una conversación marca sus avisos como leídos; abrir una campanita no los borra. Los reintentos no generan avisos duplicados.

El cliente ve los días restantes de su demostración y la fecha final. El último día cuenta como un día disponible, hasta finalizar la fecha en Venezuela. Una demo futura informa cuándo comienza y una vencida muestra su fecha de vencimiento. Antes de activar, este bloque permanece oculto; la duración aprobada se consulta en Preparación del ambiente.

**Solicitar renovación** registra un mensaje del cliente en su conversación y avisa a administración. Requiere una sesión vigente, pertenencia de la solicitud y CSRF. Solo se admite para una demo con vigencia definida, activa, vencida o suspendida. Se conserva una solicitud por período de inicio/fin; repetir el envío devuelve la solicitud existente. No modifica la licencia, no cobra ni habilita acceso: el dueño procesa la renovación desde Ajustes → Licencias. Después de una nueva vigencia puede registrarse otra solicitud.

**Necesito ayuda**, disponible en los pasos del asistente del cliente y su revisión final, abre la conversación de esa misma solicitud y prepara un mensaje con el paso. Conserva el borrador que ya exista y requiere pulsar Enviar. Si el borrador no tiene espacio suficiente, se mantiene íntegro y se muestra el contexto por separado. Los enlaces directos solo aceptan pasos pertenecientes al ambiente del cliente; no aceptan texto arbitrario ni solicitudes ajenas.

La migración aditiva `20261130022443_avisos_y_renovacion_portal.php` incorpora destinatario, tipo y clave de aviso a la conversación global, con una clave única por solicitud para los reintentos y las renovaciones. No altera mensajes anteriores ni agrega tablas operativas multiempresa. Las pruebas comprueban actualización con historia previa y ejecución repetida, avisos por rol, ayuda desde el navegador, cuenta regresiva, propiedad/CSRF de renovaciones y conservación de la licencia.

## Videos Tutoriales

En el portal administrativo, **Mi espacio → Videos Tutoriales** permite crear secciones (Ventas, Inventario, etc.) y agregar videos en cada una. Cada registro tiene título, descripción, orden, **Publicado** y **Ver con demo activa**. Se puede editar o archivar sin eliminar su contenido. El acceso también está disponible en el menú de cuenta y la navegación móvil.

Las restricciones se acumulan: una sección con **Ver con demo activa** habilitado restringe todos sus videos, aunque alguno tenga ese check desmarcado. Una sección sin restricción permite mezclar videos disponibles sin demo y videos que requieren una demo vigente. «Sin demo» significa un cliente autenticado en el portal; no abre el contenido al público anónimo. Aprobar una solicitud o preparar el ambiente no equivale a tener una demo activa. El cliente debe tener una solicitud aprobada con licencia vigente; una licencia futura, vencida o suspendida no habilita contenido restringido.

Se admiten archivos **MP4/WebM de hasta 10 MB** y enlaces HTTPS de YouTube/Vimeo. Los archivos se guardan fuera de las rutas públicas, con metadatos en la base. La reproducción pasa por `video-tutorial.php`, que vuelve a comprobar identidad, visibilidad de sección/video y vigencia; admite peticiones de rango y HEAD para reproducir y adelantar. Un enlace directo al archivo no evita esos controles. Los videos externos se reproducen con el proveedor y conservan la privacidad configurada allí.

Los archivos utilizan `NEXO_TUTORIAL_UPLOAD_DIR`, por defecto `php/uploads/tutorial-videos`, excluido de Git. El arranque prepara los permisos del volumen para PHP-FPM. Consultar [persistencia de archivos](actualizaciones-dokploy.md#archivos-adjuntos-y-persistencia) antes de desplegar; un respaldo SQL no contiene los archivos.

La migración `20261130120355_videos_tutoriales_portal.php` agrega las tablas globales `commercial_tutorial_sections` y `commercial_tutorial_videos`, sin registros de ejemplo ni cambios sobre las empresas. Pruebas: `php test/commercial-tutorials.php --browser`, `php test/upload-storage.php`, `php test/migrations.php` y `node test/deploy-startup.js`. Incluyen separación de roles, restricciones heredadas, archivo privado, MIME, rangos, vencimiento, migración repetida y creación/carga/reproducción real en Chrome a 1440/768/390/320 píxeles.
