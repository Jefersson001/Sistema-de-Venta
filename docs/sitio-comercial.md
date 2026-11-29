# Sitio comercial de Konta

## Acceso

- Sitio público: `/conoce-konta.php`.
- Portal de interesados: `/portal-demo.php`; registro: `/portal-demo.php?view=registro`.
- El inicio `/index.php` muestra el sitio comercial a visitantes sin sesión. Los usuarios autenticados conservan su panel de módulos.
- El inicio de sesión incluye el enlace «Conoce Konta».
- Administración comercial independiente: `/admin-comercial.php`; bandeja de todas las solicitudes: `/solicitudes-demo.php`.
- El administrador comercial utiliza su propio correo y contraseña. No hereda el acceso de un administrador del ERP y no obtiene acceso a los módulos operativos. La bandeja no aparece en Ajustes.

## Solicitudes

El visitante crea una cuenta de interesado, inicia sesión y solicita la demostración desde su portal. Puede consultar únicamente sus propias solicitudes y su historial de respuestas. La cuenta no crea usuarios operativos, empresas, contactos comerciales ni suscripciones dentro del ERP. La cantidad de empresas indicada en la solicitud sirve para preparar la propuesta; no aprovisiona empresas.

El portal abre directamente Mis solicitudes, con filtro inmediato por estado, ficha e historial; no repite tarjetas de indicadores. «Solicitar demo» abre una vista de formulario independiente (`/portal-demo.php?section=solicitar`), con Enviar solicitud y Cancelar; el panel principal no incluye el formulario al pie. Los enlaces antiguos `?nueva=1` también abren esta vista. Los errores de validación se muestran en la vista de creación conservando los datos ingresados. Si el cliente tiene una solicitud sin rechazar, la vista muestra un aviso y no permite crear otra.

El espacio del cliente utiliza navegación lateral en escritorio y navegación inferior en teléfonos. Mi espacio ofrece Mis solicitudes y, cuando corresponde, Solicitar demo; Conversación es una pestaña dentro de cada solicitud. «Conocer el sistema» está dentro de Mi espacio. El nombre aparece arriba a la derecha y abre un menú con Mi cuenta y Cerrar sesión. Mi cuenta es una vista independiente (`/portal-demo.php?section=cuenta`), donde se muestran los datos de contacto y el cambio de contraseña; no aparece en el menú lateral ni en el panel de seguimiento. Cada solicitud distingue sus datos del historial de respuestas, e incluye una explicación del estado actual. La conversación se actualiza cada seis segundos mientras está visible; no hay mensajes entre clientes. Su diseño está aislado en `css/commercial-workspace.css`.

Mis solicitudes utiliza una lista tipo tree (tabla), con filtro por estado y paginación. Al pulsar una fila se abre la ficha `/portal-demo.php?request=ID`. La ficha es de consulta, muestra las fases según el historial real y ofrece las pestañas Datos de la solicitud y Conversación. Las pestañas funcionan mediante enlaces si no hay JavaScript y mediante navegación accesible con teclado cuando está disponible. El servidor comprueba el propietario de cada ficha y devuelve 404 para identificadores ajenos o inexistentes. Volver al listado conserva el filtro y la página.

Administración puede buscar solicitudes, cambiar su estado, escribir una respuesta visible para el solicitante y guardar notas internas privadas. Cada cambio de estado o respuesta se añade al historial visible en el portal. Editar solamente las notas privadas no añade actividad pública.

El flujo habitual es Solicitud enviada → Aprobar demo o Rechazar demo. Son acciones directas de la ficha administrativa: no necesitan pasar por Contactado ni Demo coordinada. Los estados anteriores se conservan para consultar su historial. Aprobar permite preparar el ambiente; no muestra por sí solo el botón de acceso. Acceder al sistema aparece únicamente dentro de la ficha del cliente cuando la solicitud está aprobada, tiene un ambiente vinculado y su licencia está activa. Si falta el ambiente o la licencia está pendiente, vencida o suspendida, el botón permanece oculto. La aprobación registra quién la realizó mediante la auditoría comercial y añade una actualización al historial.

**Preparación y activación:** después de aprobar, el responsable utiliza Preparar ambiente para crear organización, empresa, licencia pendiente y usuario inicial. Luego configura de forma manual o asistida y activa la demo cuando esté lista. Los detalles se documentan en `docs/licencias-plataforma.md`. Las credenciales del portal no se reutilizan automáticamente como credenciales del sistema. Rechazar u ocultar el enlace tampoco desactiva un usuario operativo ya creado; sus permisos y licencia se gestionan en el sistema principal.

Cada cuenta puede solicitar una demo inicialmente. Solo puede volver a solicitarla cuando todas sus solicitudes anteriores estén en estado **Rechazada**. Nueva, Aprobada, Contactado, Demo coordinada y Cerrada bloquean solicitudes adicionales. El formulario y los accesos de nueva solicitud desaparecen mientras exista ese bloqueo; la regla se valida también en el servidor, bloqueando la fila de la cuenta dentro de la transacción para impedir duplicados concurrentes. Los reintentos idénticos conservan su respuesta sin crear otra solicitud. Administración no puede reabrir una solicitud rechazada si el cliente ya tiene otra sin rechazar. Rechazar no habilita el acceso operativo al ERP.

Las solicitudes anónimas anteriores se conservan en la bandeja administrativa y no se asignan automáticamente a una cuenta que registre el mismo correo. Así se evita revelar solicitudes antiguas a alguien que solo conozca una dirección de correo.

No se envían notificaciones por correo ni WhatsApp automáticamente. Mientras no se definan los datos comerciales públicos, el portal es el medio de contacto. No utiliza el correo ni el teléfono de las empresas clientes. El registro no verifica la propiedad del correo. La recuperación de contraseña por correo requiere habilitar la configuración SMTP propia del portal. El interesado sí puede cambiar su contraseña desde una sesión abierta, indicando la actual.

Las contraseñas se almacenan mediante `password_hash`. La identidad de sesión del portal está separada de la identidad operativa. Se aplican CSRF, caducidad de sesión, renovación del identificador al entrar/salir, límite de intentos de acceso/registro y control de propietario en consultas. Cambiar la contraseña invalida las otras sesiones del portal.

Las solicitudes pertenecen a la plataforma comercial, no a una empresa operativa. Por eso sus tablas no se registran como tablas multiempresa. El acceso a la bandeja exige una cuenta activa de `commercial_admin_accounts`, con identidad de sesión separada del ERP y del portal del cliente. El seguimiento nuevo registra `updated_by_commercial_admin`; la columna anterior `updated_by` se conserva por compatibilidad y no se reutiliza para identificar al administrador comercial.

## Habilitación de la administración comercial

Tras aplicar las migraciones, ejecutar una sola vez desde la terminal del servidor:

```sh
php php/commercial-admin-setup.php
```

El comando emite una ruta de habilitación inicial. Abrirla con el dominio de esa instalación y definir nombre, correo y contraseña. El enlace dura 24 horas, es de un solo uso y únicamente permite crear el primer administrador comercial. En la base se guarda su hash, no el token original. No existe registro administrativo público sin este enlace. Generar otro enlace antes de usar el anterior lo invalida.

Después se ingresa por `/admin-comercial.php`. La bandeja permite buscar y filtrar solicitudes, ver totales por estado, cambiar el seguimiento y responder. El nombre del administrador permite acceder a su cuenta y cambiar la contraseña actual; Cerrar sesión afecta solamente al acceso comercial. Deshabilitar la cuenta o cambiar su versión de autenticación revoca sus sesiones. Las cuentas y los datos comerciales reales no se copian a las bases de pruebas.

La bandeja administrativa utiliza una vista tree (tabla). Cada fila abre `/solicitudes-demo.php?request=ID`, con fases y pestañas Datos, Seguimiento y Notas internas. La ficha mantiene los cambios escritos al cambiar de pestaña, guarda estado/respuesta/notas mediante un único formulario y conserva la pestaña activa tras guardar. La respuesta y los estados forman parte del historial del cliente; las notas internas siguen siendo privadas. El enlace de regreso conserva búsqueda, estado y página. Los conflictos de edición conservan los textos enviados y requieren recargar la ficha antes de volver a guardar.

## Diseño del portal

La ficha administrativa no muestra un selector «Estado de seguimiento». Las decisiones se realizan con «Aprobar demo» y «Rechazar demo»; «Guardar cambios» conserva el estado actual al guardar respuestas o notas. El estado y el historial siguen visibles para consultar la situación de cada solicitud.

`css/commercial-design.css` unifica exclusivamente el sitio público, el portal del cliente y la administración comercial. Toma como referencia la identidad del sistema operativo: títulos azul oscuro, acciones verdes, fondos claros, tarjetas blancas y bordes suaves. Se carga al final en las cuatro plantillas comerciales; no se carga en el ERP.

El sitio presenta el recorrido de registro, solicitud y aprobación mediante `html/commercial/demo-journey.php`. El formulario de solicitud agrupa los campos en «Tu negocio» y «Tu demostración». El portal conserva las vistas tree/form, las pestañas y el menú de cuenta; mejora contraste, estados, controles y navegación móvil. No añade una sección Seguimiento al menú Mi espacio ni habilita accesos operativos antes de la aprobación.

Validación: `php test/commercial-site.php --browser`; capturas de escritorio y teléfono en `work/commercial-site-review/`.

## Contenido y precios

`php/commercial-content.php` contiene los módulos, sectores y planes. Los precios son una propuesta comercial de referencia, sujetos a confirmación del alcance y cotización. No existe cobro automático. La captura del panel usa exclusivamente datos de demostración y el ejemplo cambiario es ilustrativo.

## Despliegue

Subir el código, estilos, JavaScript e imagen incluidos en este cambio. La migración `20261127173632_solicitudes_demo_sitio_comercial.php` crea las tablas de solicitudes y control de frecuencia. La migración `20261127182658_portal_clientes_demo.php` añade las cuentas del portal, la relación de propietario y el historial público, conservando las solicitudes existentes. La migración `20261127222824_administracion_comercial_independiente.php` añade las cuentas administrativas comerciales, la habilitación inicial y su identidad de auditoría. Dokploy las ejecuta mediante el mecanismo habitual de arranque; no requiere importar respaldos. En una instalación existente sin arranque automático, ejecutar `php php/migrate.php`.

## Validación

- `php test/commercial-site.php`: solicitudes reales sobre una base aislada, validación, permisos, CSRF, reintentos, frecuencia y migración repetida.
- `php test/commercial-site.php --browser`: añade pruebas reales de navegador en móvil y escritorio, envío del formulario y seguimiento privado.
- `node test/commercial-site-ui.js --preview-only`: revisión del sitio local sin guardar solicitudes en la base real.
- `php test/migrations.php` y `node test/deploy-startup.js`: mecanismo de migraciones y despliegue.

## Conversaciones por solicitud

La migración `20261128162513_conversaciones_portal_comercial.php` incorpora tablas globales de mensajes y lecturas comerciales, ajenas a los datos operativos de las empresas. Conserva el historial anterior como avisos del sistema y es idempotente. Se ejecuta en Dokploy con las demás migraciones de arranque.

Cliente y administración escriben desde la pestaña Conversación; las notas internas permanecen privadas. Los mensajes muestran autor y fecha de Venezuela; aprobar o rechazar agrega un aviso a esa conversación. Las listas indican los mensajes de la otra parte sin leer (por administrador en el caso de administración). Se marcan al visualizar el final de la conversación; abrir solo Datos no los marca. Las listas actualizan sus contadores al cargarse.

El chat requiere JavaScript y conexión. Consulta cada seis segundos solo con la pestaña y la página visibles; conserva borradores en la vista al cambiar de pestaña y ante errores de envío. Carga 60 mensajes por tramo y permite recuperar los anteriores. No envía correo, notificaciones fuera del navegador ni archivos adjuntos en esta versión. Los mensajes tienen un máximo de 2000 caracteres y se almacenan como texto, sin ejecutar HTML. Los reintentos idénticos no duplican mensajes.

`conversacion-demo.php` autentica explícitamente el canal cliente o administrativo, comprueba propiedad de la solicitud, valida CSRF para enviar y marcar lecturas y limita los envíos. Guardar notas ya no vacía una respuesta pública anterior cuando ese campo no forma parte del formulario.

Verificación: `php test/commercial-site.php --browser` incluye comprobaciones del chat en `test/commercial-chat-checks.php`, migración desde historial previo y ejecución repetida, controles de privacidad y mensajes sin leer, paginación y respuestas automáticas en el navegador.

### Comodidad de la conversación

Los mensajes se agrupan por fecha de Venezuela (Hoy, Ayer o fecha completa). Si llega un mensaje mientras se lee el historial, se conserva la posición y aparece un botón para ir a los nuevos. En teléfonos las fases se compactan al abrir Conversación y recuperan su distribución al volver a Datos o Notas.

El borrador se guarda en el almacenamiento de este navegador, separado por instalación, sesión comercial, rol, usuario y solicitud. Se recupera al recargar o navegar dentro de la misma sesión, y se elimina al enviar o cerrar sesión; los espacios de sesiones anteriores se descartan. El cierre de sesión y la rotación de credenciales renuevan el espacio de borradores. No sincroniza borradores con otros dispositivos. Si el almacenamiento del navegador está deshabilitado, el chat sigue funcionando sin esta persistencia.

### Campana de mensajes

El menú de cuenta incluye una campana en ambos portales. Consulta cada diez segundos los mensajes sin leer y, para el cliente, los avisos automáticos de aprobación o rechazo de sus solicitudes y muestra hasta doce solicitudes con su último mensaje y un contador total. Cada aviso abre directamente la pestaña Conversación. Consultar o desplegar avisos no marca mensajes como leídos; la lectura sigue realizándose dentro del chat. La campana se actualiza también al leer mensajes y respeta el aislamiento entre clientes y administradores comerciales. No genera notificaciones del sistema operativo.

En computadora el chat utiliza aproximadamente el 54 % del ancho del panel y una altura mayor. En tableta y teléfono ocupa el ancho disponible y conserva una distribución vertical para lectura y escritura.

## Gestión comercial y autoservicio

La migración `20261128170028_mejoras_gestion_portal_comercial.php` añade actividad, motivo de rechazo, versión de perfil y tablas globales para SMTP, recuperación y cola de correo. Preserva datos existentes y admite reintentos; no registra estas tablas como empresas del ERP.

El cliente edita nombre, empresa y teléfono desde Mi cuenta → Editar mis datos. El correo de acceso se conserva. Las solicitudes enviadas retienen su información original; el perfil tiene control de versión para evitar sobrescribir cambios concurrentes. Rechazar demo abre un diálogo con motivo obligatorio; el motivo queda en la solicitud y en la conversación del cliente. La bandeja muestra actividad y permite ordenar por antigüedad o filtrar pendientes de tres días. Los formularios administrativos y de perfil avisan antes de salir con cambios sin guardar.

Desde el menú de cuenta administrativo se accede a Correo del portal y Administradores (`administracion-portal.php`). Se pueden crear, activar o desactivar administradores comerciales. Todas estas cuentas tienen los mismos permisos comerciales; no tienen acceso implícito al ERP. Desactivar incrementa la versión de autenticación y revoca sus sesiones; no se permite desactivar la cuenta propia ni dejar la plataforma sin administradores activos.

### Configurar los avisos y la recuperación

1. Entrar como administrador comercial y abrir Mi cuenta → Correo del portal.
2. Completar remitente, URL pública con su subruta si corresponde, servidor, puerto, seguridad, usuario SMTP y contraseña de aplicación. Marcar Habilitar envíos y guardar. HTTPS es obligatorio salvo pruebas en localhost.
3. La clave `NEXO_MAIL_ENCRYPTION_KEY` debe conservarse estable en producción. Se reutiliza únicamente la infraestructura de cifrado, con un contexto criptográfico propio; los parámetros y las credenciales comerciales no pertenecen a ninguna empresa operativa.
4. Probar con una solicitud real y confirmar recepción del correo antes de ofrecer recuperación a usuarios. Las pruebas automatizadas utilizan un transporte simulado y no prueban credenciales SMTP reales.

Las solicitudes nuevas generan aviso al cliente y a los administradores activos; las decisiones generan aviso al cliente. No se envían contraseñas ni se aprovisionan usuarios del ERP. Los envíos se guardan en una cola cifrada, se intentan después de guardar y se reintentan ante fallos (cinco intentos, intervalo de diez minutos). Consultar la sección Entrega de avisos para ver pendientes o reintentarlos tras corregir SMTP. No se generan avisos retroactivos por eventos producidos mientras el correo estaba deshabilitado.

Dokploy inicia `scripts/commercial-mail-worker.sh` después de validar las migraciones y Nginx; revisa la cola cada minuto, sin depender de visitas al portal. En XAMPP se puede ejecutar `php php/process-commercial-mail.php` manualmente o programarlo con el Programador de tareas. No se ha desplegado esta versión al VPS desde esta sesión.

`recuperar-acceso.php?side=client` y `?side=admin` permiten solicitar un enlace sin revelar si existe la cuenta. Los enlaces duran treinta minutos, son de un solo uso, se almacenan mediante hash y están ligados al tipo de cuenta y a su versión de autenticación. Al usarlos se revocan sesiones anteriores. El enlace se retira de la URL después de abrirlo; el contenido de la cola que lo incluye se guarda cifrado.

Validación: `php test/commercial-site.php --browser`, `php test/migrations.php` y `node test/deploy-startup.js`. Se prueba migración desde el esquema anterior, repetición, aislamiento de perfiles y cuentas, recuperación, caducidad y reuso de enlaces, entrega simulada/reintentos y vistas de teléfono y computadora.

La campana del cliente incluye las decisiones de aprobación y rechazo aunque no exista un mensaje humano nuevo. Se identifican con un título propio y se marcan como leídas al visualizar la conversación, igual que los mensajes. No se notifican esas decisiones al administrador que las realiza. Se conservan los cursores existentes: los avisos ya leídos no reaparecen.

## Listados y formularios de correo y administradores

Correo del portal y Administradores son pantallas independientes accesibles desde el menú de cuenta, sin pestañas compartidas. Cada acceso abre un listado; Nuevo abre un formulario vacío y pulsar una fila abre el registro para editarlo. Las rutas son `administracion-portal.php?section=correo` y `?section=usuarios`, con `&new=1` o `&id=ID` para los formularios.

La migración `20261128180702_configuraciones_correo_portal_multiples.php` conserva el correo previo como Correo principal, junto con su credencial cifrada, y crea el catálogo global `commercial_mail_profiles`. Se pueden guardar varias configuraciones. Solo la marcada Activo se utiliza para recuperación y avisos. Al activar otra se desactiva la anterior dentro de la misma transacción. Un índice único sobre una columna generada impide que existan dos configuraciones activas, incluso con escrituras concurrentes. Se permite dejar todas inactivas, en cuyo caso no se envían correos.

El guardado se serializa con la fila de configuración global y controla versiones para evitar sobrescribir formularios antiguos. Los cambios de activación invalidan las versiones de las configuraciones desactivadas. El registro anterior se mantiene como espejo de la configuración activa durante la sustitución de contenedores; no se eliminan columnas ni tablas aplicadas.

La ficha del administrador permite modificar nombre y correo; conserva el estado de la cuenta y no muestra un check Activo; las contraseñas se crean en Nuevo y se cambian mediante Mi cuenta o recuperación. Guardar revoca sesiones de ese administrador; al editar la cuenta propia se renueva su sesión para poder continuar. Se impide desactivar la propia cuenta.

Verificación adicional: `test/commercial-mail-profiles-checks.php`, ejecutado dentro de la base aislada de `test/commercial-site.php`, valida activación exclusiva, restricciones de base, guardados concurrentes, conservación de credenciales, versiones y navegación list/form.

### Entrega de correos desde la cabecera

El cuadro Entrega de avisos se sustituye por un icono de sobre junto a la campana del administrador. Muestra el total pendiente y hasta doce envíos recientes, con destinatario, asunto, fecha y estado (Pendiente, Enviado o Requiere revisión). No expone cuerpos ni enlaces de recuperación. Se actualiza cada treinta segundos y al abrirse. El administrador puede reintentar desde el mismo panel, con CSRF y límite de frecuencia, sin salir de la vista actual. Los clientes y usuarios del ERP no tienen acceso a esta bandeja.

## Cierre funcional en local

### Prueba SMTP desde la ficha

Cada configuración guardada ofrece Probar configuración guardada, con destinatario explícito. Puede probarse una configuración inactiva sin cambiar la activa. La prueba envía un correo real y comprueba conexión, autenticación y aceptación por SMTP; esto no garantiza ubicación en bandeja de entrada (revisar spam). Los cambios pendientes requieren guardarse antes de probar. El servidor exige una cuenta comercial administrativa, CSRF, versión vigente y limita las pruebas a cinco por intervalo.

El diagnóstico identifica credencial cifrada, autenticación, conexión, TLS, rechazo de direcciones y limitación temporal. No muestra la respuesta cruda del servidor ni credenciales. La cola conserva un diagnóstico seguro en el sobre de entrega.

### Procesamiento en XAMPP

`scripts/install-local-commercial-mail.ps1` registra una tarea del usuario de Windows que ejecuta PHP de XAMPP una vez por minuto, sin ventanas visibles ni instancias superpuestas. Funciona con la sesión de Windows abierta, independientemente de que haya visitas al portal. En esta instalación se registró y se verificó un resultado de ejecución 0. La configuración de correo sigue bajo control del administrador; no se activaron perfiles ni se enviaron correos reales de clientes durante las pruebas.

Consultar: `powershell.exe -NoProfile -ExecutionPolicy Bypass -File scripts/install-local-commercial-mail.ps1 -Status`. Retirar: mismo comando con `-Remove`. La política de ejecución se establece solo para ese proceso, no se modifica la política de Windows. Para otra instalación, ejecutar el instalador en esa computadora.

### Estado y atención

Las fichas consultan `estado-solicitud-demo.php` cada ocho segundos mientras la página está visible, con autenticación y validación de propietario. El cliente ve las fases y el botón Acceder al sistema actualizarse al aprobar o rechazar sin recargar. En administración, si otro usuario cambia la versión, se conservan los textos y se solicita recargar antes de guardar, evitando sobrescribir cambios.

La migración `20261128183522_atencion_administrativa_solicitudes.php` añade `last_admin_activity` a la solicitud comercial. Se actualiza con respuestas del administrador y guardados/decisiones administrativas. Los mensajes del cliente actualizan la actividad general, pero no la última atención administrativa. El filtro Sin atender hace 3 días toma este campo y, cuando nunca hubo atención, la fecha de creación.

### Pruebas sin correo externo

`php test/commercial-site.php --browser` usa una base aislada y un servidor SMTP TLS en localhost que captura los mensajes y no los reenvía. Comprueba el botón de prueba, entrega real al receptor local, fallos de autenticación y destinatario, conexión, cola y reintentos. El certificado se genera temporalmente y se confía solo en el proceso de pruebas; no se desactiva la validación TLS.

La revisión de navegador abre un contexto de cliente independiente del administrador (cookies separadas), aprueba, rechaza y vuelve a aprobar mientras el cliente mantiene su ficha abierta. Comprueba que los estados y el acceso cambian sin recargar. Se mantienen las pruebas móviles, de recuperación y de aislamiento de cuentas.

## Ajustes de distribución visual del portal

La bandeja administrativa ofrece filtros desplegables en teléfono (permanecen abiertos cuando hay filtros activos) y una distribución en cuadrícula para computadora y tableta. La cabecera mantiene marca, campana, sobre y cuenta en una sola fila móvil, conservando etiquetas accesibles. Los indicadores se muestran compactos.

Mi cuenta agrupa Editar mis datos y Cambiar contraseña en una barra, manteniendo sus diálogos independientes. Los formularios de administradores y perfil tienen un ancho acotado en computadora. El correo se divide visualmente en Configuración, Remitente y portal, y Conexión SMTP; los campos relacionados se alinean según la pantalla. Los listados reducen el ancho de Abrir y formatean las fechas sin segundos, conservando su valor original en atributos semánticos y ayuda. Empresas y Usuarios comparten fila en el formulario móvil de solicitud.

El cuadro Entrega de avisos no se incluye en las vistas de configuración: su función permanece exclusivamente en el sobre de la cabecera administrativa. No se modifican estilos ni comportamientos del chat en esta revisión.

Las pruebas de navegador comprueban 320, 390, 768 y 1440 px, apertura y aplicación de filtros, ausencia de superposición entre etiquetas/controles, cabecera en una fila, acciones alineadas y adaptación de formularios. Capturas `visual-inbox-filters-*` y `visual-mail-form-*` en `work/commercial-site-review/`.
