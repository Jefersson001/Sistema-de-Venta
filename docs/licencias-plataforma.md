# Organizaciones y licencias — primera entrega

Implementación local de las fases 1–3: organizaciones, contratos y controles de acceso. La preparación automática desde solicitudes del portal y el asistente por módulos corresponden a las siguientes fases y aún no se conectan.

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
