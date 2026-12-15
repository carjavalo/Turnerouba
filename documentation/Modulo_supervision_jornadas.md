# Módulo de supervisión, jornadas y autorización de salidas

Documento técnico único del módulo (especificación + estado). Rama: `feat-autorizacion-de-salidas`.
Última revisión: 2026-12-15.

> Etiquetas: **[C]** confirmado en el código · **[I]** inferido / decisión de diseño · **[P]** pendiente de decisión o verificación.

---

## 1. Idea central

Una aplicación web no puede impedir que se cierre un navegador, se apague un equipo o se pierda la red. Por eso el
módulo **no controla la sesión web, controla la jornada**:

- La **jornada** es el periodo de trabajo de un asesor. Empieza al tomar una caja y termina solo por una causa
  registrada: salida autorizada, salida fuera del horario de control o liberación administrativa con motivo.
- Perder la conexión, que expire la sesión o entrar desde otro equipo **no cierran la jornada** (reglas 5, 6 y 9).
  Esos hechos se detectan, se registran como eventos y se relacionan con la jornada.
- El backend es la única autoridad. La interfaz solo refleja el estado.

### 1.1 Estados independientes (no equivalentes)

| Dimensión | Valores | Fuente de verdad |
|---|---|---|
| Autenticado | sí / no | fila de `sessions` cuyo id es `users.session_id` [C] |
| Conexión | conectado / desconectado | `users.last_activity` contra el umbral `supervision.umbrales.desconexion` [I] |
| Jornada | sin jornada / abierta / cerrada | `jornadas.estado` (nueva) [I] |
| Caja | ocupa caja N / sin caja | `cajas.asesor_activo_id` [C] |
| Atención | atendiendo turno / libre | `turnos.estado = 'llamado'` del día con `asesor_id` [C] |
| Operativo | disponible / descanso / canal no presencial | `users.estado_asesor`, `actividad_canal_no_presencial` [C] |
| Incidencia | ninguna / desconexión detectada / posible abandono | `jornadas.incidencia` (nueva) [I] |
| Solicitud de salida | ninguna / pendiente / aprobada / rechazada | `solicitudes_salida` (Fase 3) [I] |

El **abandono confirmado** nunca se deduce de forma automática: solo lo declara un administrador al liberar la caja
con el motivo «abandono» (sección D del requerimiento).

---

## 2. Contraste con la auditoría anterior

| Auditoría | Ahora | Por qué |
|---|---|---|
| La jornada se infería de `cajas.asesor_activo_id` | Tabla **`jornadas`** propia | Las reglas 1, 3 y E exigen ligar la solicitud a una jornada, evitar duplicados y relacionar la reconexión |
| `jornada_eventos` | Se mantiene y añade `evento_relacionado_id` | Para enlazar la reconexión con su desconexión |
| `solicitudes_salida` | Se mantiene, ligada a `jornada_id` | Regla 3: una sola solicitud viva por jornada |
| Sin horarios | `supervision_configuracion` + `supervision_horarios` | Sección F: el administrador lo edita sin tocar código |
| Correo con enlaces | URL firmada con vencimiento + **sesión de administrador obligatoria** + confirmación POST | Sección G: un correo reenviado no debe bastar para aprobar |

---

## 3. Flujos

### 3.1 Inicio de jornada
1. El asesor elige una caja (`POST /asesor/seleccionar-caja`).
2. `JornadaService::asegurarJornada()` busca su jornada abierta:
   - Si no hay, crea una (`inicio`).
   - Si la hay, la reutiliza. Si la caja cambió, registra `cambio_caja`.
3. La caja se asigna como hoy (`Caja::asignarAsesor`) [C].

### 3.2 Heartbeat y detección
- **No hay tráfico nuevo.** `UpdateUserActivity` ya actualiza `users.last_activity` como máximo cada 60 s en cada
  petición autenticada [C], y la pantalla del asesor consulta cada 5 s [C].
- `SupervisionService::evaluar()` revisa todas las jornadas abiertas. Se ejecuta:
  - dentro de `CleanExpiredBoxes`, como mucho cada 5 min, en cualquier petición [C];
  - en cada consulta del panel de supervisión (Fase 2);
  - con el comando `php artisan supervision:evaluar`, que se puede programar si hay cron [P].
- Según el tiempo sin actividad la jornada cambia de incidencia y se registra **un solo evento por cambio**:

| Tiempo sin actividad | Incidencia | Evento |
|---|---|---|
| < `desconexion` (3 min) | ninguna | — |
| ≥ `desconexion` | desconexión detectada | `desconexion` |
| ≥ `posible_abandono` (15 min) | posible abandono | `posible_abandono` |
| Vuelve la actividad | ninguna | `reconexion`, con `evento_relacionado_id` apuntando al evento que la abrió y la duración |

### 3.3 Reconexión y continuidad
1. El asesor vuelve a entrar (en el mismo equipo o en otro).
2. Si existía otra sesión viva, se borra como hoy (sesión única) [C]. Si hay jornada abierta, **la caja no se
   libera**. Se registra `sesion_reemplazada`.
3. El login lleva al asesor con jornada abierta directo a `asesor.dashboard`. Allí se restaura su caja: el
   `dashboard()` actual ya busca la caja por `asesor_activo_id` [C].
4. La primera petición con actividad cierra la incidencia y registra `reconexion`.

### 3.4 Salida (Fase 3)
`logout` de un asesor con jornada abierta = `JornadaService::intentarSalida()`. El servidor comprueba, en este orden y
dentro de una transacción con `lockForUpdate`:
1. que no tenga un turno `llamado` (regla 7);
2. una de dos condiciones:
   - hay una autorización `aprobada`, vigente, de esa jornada y de ese usuario, sin consumir (reglas 1 y 2);
   - **o** está fuera del horario de control (Fase 4).
3. Si pasa: marca la solicitud como consumida, cierra la jornada, libera la caja y cierra la sesión.
4. Si no pasa: responde 409 con la lista de lo que falta y **no toca nada**.

### 3.5 Liberación administrativa
`cleanUserSession` (y la futura acción del panel) cierra la jornada con `motivo_cierre = liberacion_admin`,
`cerrada_por` y un motivo de texto (regla 8). Las limpiezas masivas (`cleanAllSessions`, `cleanExpiredSessions`,
`sessions:clean-expired`) **no** cierran jornadas abiertas. Solo limpian sesiones.

---

## 4. Entidades

```
users 1─* jornadas 1─* jornada_eventos
                  1─* solicitudes_salida (Fase 3)
cajas 1─* jornadas                     supervision_configuracion (1 fila, Fase 4)
                                       supervision_horarios (por día, Fase 4)
```

### 4.1 `jornadas` (Fase 1)
| Columna | Tipo | Nota |
|---|---|---|
| id | bigint PK | |
| user_id | FK users | |
| caja_id | FK cajas, nula | la caja de la jornada. La ocupación viva sigue en `cajas.asesor_activo_id` |
| estado | enum(abierta, cerrada) | |
| iniciada_at / cerrada_at | timestamp | |
| motivo_cierre | varchar(40), nula | `salida_autorizada`, `fuera_horario`, `liberacion_admin`, `salida_sin_control` |
| cerrada_por | FK users, nula | |
| observacion_cierre | varchar(500), nula | |
| incidencia | enum(ninguna, desconexion, posible_abandono) | |
| incidencia_desde | timestamp, nula | |
| incidencia_evento_id | bigint, nulo | el evento que abrió la incidencia |
| ultima_notificacion_at | timestamp, nula | antispam de correo (Fase 5) |

**Una jornada abierta por asesor:** `JornadaService` abre y cierra jornadas con la fila del asesor en `users` bloqueada
(`SELECT … FOR UPDATE`), así dos peticiones simultáneas se ejecutan en orden. No se usa una columna generada `UNIQUE`
porque MySQL prohíbe `ON DELETE CASCADE` sobre la columna base de una columna generada, y borrar usuarios depende de
esa cascada.

### 4.2 `jornada_eventos` (Fase 1)
`id, jornada_id (FK, nula), user_id (FK), caja_id (nula), solicitud_id (nula, sin FK hasta la Fase 3), tipo varchar(40),
origen enum(sistema, asesor, admin, correo), actor_id (FK users, nula), evento_relacionado_id (nula), detalle json,
ocurrido_at`. Índices: (`user_id`, `ocurrido_at`), (`tipo`, `ocurrido_at`), (`jornada_id`). Solo se inserta, nunca se
actualiza.

Tipos: `inicio`, `cambio_caja`, `salida_caja`, `desconexion`, `posible_abandono`, `reconexion`, `sesion_reemplazada`,
`limpieza_sesion`, `cierre` (con su motivo); `salida_bloqueada` y `solicitud_*` llegan en la Fase 3.

### 4.3 `solicitudes_salida` (Fase 3)
`id, jornada_id FK, user_id FK, caja_id nula, motivo varchar(500), estado enum(pendiente, aprobada, rechazada,
consumida, cancelada, vencida), (unicidad de la solicitud viva por jornada: con bloqueo de la jornada, como en 4.1; una
columna generada UNIQUE no admite la FK en cascada),
decidida_por FK nula, decidida_at, canal_decision enum(panel, correo) nula, observacion varchar(500), aprobacion_vence_at,
consumida_at, timestamps`.

### 4.4 Horarios (Fase 4)
- `supervision_configuracion` (una fila):
  - `modalidad` enum(desactivado, franja, permanente), por defecto `desactivado` (10.1): solo decide si el logout
    del asesor pide permiso;
  - `zona_horaria` (por defecto `America/Bogota`, que es la `APP_TIMEZONE` actual [C]);
  - fuera de la franja el logout es directo (10.1); qué pasa con una solicitud pendiente al cerrar la franja: D4;
  - `actualizado_por`, timestamps.
- `supervision_horarios`: `dia_semana` (1 a 7), `activo`, `hora_inicio`, `hora_fin`. Es único por día, así que cada
  día puede tener su propio horario. Varias franjas por día se dejan fuera del alcance inicial [P].

### 4.5 Configuración en archivo (Fase 1)
`config/supervision.php`, leído de `.env`:
- `activo` (`SUPERVISION_ACTIVO`, por defecto **true**): freno de emergencia. En false, la aplicación se comporta
  como antes del módulo. Cuándo se pide permiso para salir no está aquí: lo configura el administrador (4.4).
- `umbrales.desconexion` = 3 min, `umbrales.posible_abandono` = 15 min, `umbrales.incidencia_prolongada` = 60 min.

---

## 5. Endpoints y permisos

Todos van en `routes/web.php` y **fuera de `/api/*`**, porque esa ruta está excluida del CSRF [C].

| Fase | Ruta | Middleware | Uso |
|---|---|---|---|
| 2 | `GET /admin/supervision` | `admin.role`, `can:supervisar` | Panel |
| 2 | `GET /admin/supervision/estado` | ídem | JSON para el polling (ejecuta `evaluar()` como mucho cada 30 s) |
| 2 | `GET /admin/supervision/eventos` | ídem | Historial filtrable |
| 2 | `POST /admin/supervision/jornadas/{id}/liberar` | ídem | Liberación con clasificación (`otro` / `abandono`) y motivo |
| 3 | `POST /asesor/salidas`, `GET /asesor/salidas/actual`, `DELETE /asesor/salidas/{id}` | `asesor.role` | Solicitud |
| 3 | `POST /asesor/salida-segura` | `asesor.role` | Consumir la autorización y salir |
| 3 | `POST /admin/salidas/{id}/aprobar`, `/rechazar` | `admin.role`, `can:aprobar-salidas` | Decisión |
| 4 | `GET/PUT /admin/supervision/horarios` | `admin.role` | Configuración |
| 5 | `GET /salidas/correo/{solicitud}/{accion}` (firmada, vence) → confirmación → `POST` | `auth`, `admin.role`, `signed` | Decisión desde el correo |

Permisos: `Gate::define('supervisar')` y `Gate::define('aprobar-salidas')` en `AppServiceProvider`. Al principio
equivalen a `esAdministrador()`. Si el negocio lo pide, se acota con una columna en `users` [P].

---

## 6. Puntos de salida actuales y qué cambia

Con `SUPERVISION_ACTIVO=false` **no cambia nada** en ninguno de ellos.

| Punto | Hoy [C] | Con el módulo activo |
|---|---|---|
| `POST /logout` (asesor) | Libera las cajas y cierra la sesión | F1: cierra la jornada con `salida_sin_control` y la registra. F3: exige autorización u horario libre |
| `GET /asesor/cambiar-caja` | Libera la caja (GET sin CSRF) | F1: la jornada sigue abierta y se registra. F3: pasa a POST [P] si requiere autorización |
| `POST /asesor/seleccionar-caja` | Libera la caja anterior y toma otra | Reutiliza la jornada abierta y registra `cambio_caja` |
| Login desde otro equipo | Borra la sesión previa y **libera las cajas** | Borra la sesión previa (sesión única) y **conserva la caja**; registra `sesion_reemplazada` |
| Expiración de sesión / `CleanExpiredBoxes` | Libera la caja con 30 min de inactividad | No libera cajas de jornadas abiertas; evalúa incidencias |
| `sessions:clean-expired`, `cleanExpiredSessions`, `cleanAllSessions` | Liberan cajas | Solo limpian sesiones; las jornadas siguen abiertas |
| `cleanUserSession` (admin, por usuario) | Libera cajas | Cierra la jornada con `liberacion_admin` y el actor |
| Cerrar el navegador o perder la red | Nada hasta la expiración | Detección: `desconexion` → `posible_abandono` |
| `Caja::estaOcupada()` | Exige `session_id` y actividad < 30 min | Además: ocupada si su asesor tiene la jornada abierta en ella (que nadie la tome) |

**Se preserva sin tocar:** `llamarSiguienteTurno`, `autoLlamarTurno`, `responderConTurno`, `marcarAtendido`,
`aplazarTurno`, `transferirTurno` y `buscarTurnoConPesoProporcional` (regla 12).

---

## 7. Tareas ordenadas por dependencias

1. **F1.1** Migraciones `jornadas` y `jornada_eventos`, modelos, `config/supervision.php`.
2. **F1.2** `JornadaService`: asegurar, registrar evento, cerrar, `tieneJornadaAbierta`.
3. **F1.3** `SupervisionService::evaluar()`: incidencias y reconexión.
4. **F1.4** Integrar los puntos de la sección 6 (detrás del interruptor).
5. **F1.5** Comando `supervision:evaluar`.
6. **F1.6** Pruebas de Fase 1 sobre MySQL de pruebas.
7. **F2** Panel de supervisión (depende de F1).
8. **F3** Solicitudes y salida segura (depende de F1; pantalla del admin en F2).
9. **F4** Horarios (depende de F3 para la regla de salida).
10. **F5** Correo (depende de F3; necesita la configuración SMTP real [P]).
11. **F6** Estabilización.

## 8. Criterios de aceptación

### Fase 1
- [x] Con el interruptor apagado, el comportamiento y las pruebas existentes no cambian.
- [x] Tomar una caja crea una jornada abierta. Tomar otra caja no crea una segunda (bloqueo de la fila del asesor).
- [x] Con más de 3 min sin actividad se registra `desconexion` una sola vez. Con más de 15 min, `posible_abandono` una
  sola vez. Si vuelve la actividad, `reconexion` enlazada al evento de origen.
- [x] `CleanExpiredBoxes`, `sessions:clean-expired`, `cleanExpiredSessions` y `cleanAllSessions` no liberan la caja de
  una jornada abierta.
- [x] Iniciar sesión desde otro equipo conserva la caja y la jornada y registra `sesion_reemplazada`.
- [x] Otra persona no puede tomar la caja de una jornada abierta.
- [x] `cleanUserSession` cierra la jornada con actor y motivo.
- [x] El logout cierra la jornada con `salida_sin_control` mientras el horario de control esté desactivado.

### Fase 2
- [x] Solo un administrador entra al panel; el menú lo muestra solo con el módulo encendido.
- [x] Cada asesor muestra por separado sesión, conexión, jornada, módulo, atención, estado operativo e incidencia.
- [x] Lo que pide atención va primero (posible abandono, luego desconexión).
- [x] Liberar exige motivo, deja responsable y clasificación, cierra la sesión del asesor y no cierra dos veces (409).
- [x] Liberar no modifica el turno en atención; el panel lo advierte antes y después.
- [x] El historial filtra por tipo y asesor.

### Fases 3 a 5
- Una autorización no se puede usar dos veces: un segundo POST concurrente da 409.
- No hay salida con un turno `llamado`.
- No pueden existir dos solicitudes vivas por jornada.
- Un administrador no aprueba su propia solicitud.
- Un enlace de correo vencido, reutilizado o abierto sin sesión de administrador no decide nada.
- Si el correo falla, la solicitud sigue funcionando.

## 9. Riesgos
- **Sin cron en producción [P]:** la detección solo ocurre cuando alguien usa la aplicación. Si nadie la usa, los
  correos de incidencia se retrasan.
- **`last_activity` tiene granularidad de 60 s y las pestañas ocultas se ralentizan** (el navegador limita los timers
  a una vez por minuto). Por eso el umbral de desconexión no debe bajar de 3 min.
- **La pantalla `seleccionar-caja` no hace polling [C].** Un asesor con jornada abierta y sin caja aparecerá
  desconectado si se queda ahí.
- **`TableroService` [C] cuenta como «abierto» un módulo con asesor ausente.** La Fase 2 debe mostrar «ausente».
- **La suite de pruebas actual falla en SQLite [C]:** las migraciones usan SQL propio de MySQL. Las pruebas del
  módulo corren sobre una base MySQL local `turnero_huvuba_test`.
- **PHP de producción sin confirmar** (el lock admite hasta 8.4; desarrollo usa 8.5).

## 10. Decisiones

### 10.1 Confirmadas por el negocio (2026-12-15)
- **Módulo activo de base**, sin configurar nada. `SUPERVISION_ACTIVO=false` queda solo como freno de emergencia.
- **El panel es para todos los administradores** (`Gate supervisar` = administrador).
- **Liberar un módulo no es cerrar sesión.** Liberar suelta el módulo y deja registro; la sesión del asesor sigue.
  Cerrar sesión es solo el logout de siempre.
- **Flujo de salida (D2):** el asesor pide permiso para cerrar sesión, con un motivo rápido opcional; un administrador
  aprueba o rechaza. Solo el logout pide permiso; cambiar de módulo no (D1).
- **Salida sin permiso:** si el asesor cierra la pestaña en lugar de pedir permiso, el sistema lo detecta, lo etiqueta
  y lo informa por correo.
- **Horario de control de salidas** (en el negocio, «jornada»): lo configura el administrador y **solo afecta la
  solicitud de salida**. Tres modos:
  - **Desactivado:** el logout es directo, sin segundo paso.
  - **Franja horaria:** el permiso se exige solo dentro de la franja definida.
  - **Permanente:** el permiso se exige 24/7.
  La detección de desconexiones y el panel funcionan siempre, en cualquier modo.
- **D10:** fuera del horario de control, cerrar la pestaña se registra igual, pero no es «salida sin permiso» ni se
  envía correo. Cada desconexión y posible abandono guarda `salida_sin_permiso` (true solo si en ese momento se exigía
  permiso y no había uno aprobado).
- **D8:** la cuenta remitente es de Gmail y está disponible (ver 10.3).

### 10.3 Correo y tareas periódicas (Fase 5)
- **Gmail por SMTP, no por Gmail API.** Laravel ya trae el envío SMTP (Symfony Mailer): no hay que instalar nada. La
  API de Gmail exigiría un paquete nuevo (`google/apiclient`), un proyecto en Google Cloud y un token OAuth que se
  renueva. Con SMTP basta una **contraseña de aplicación** de la cuenta (requiere verificación en dos pasos). Se
  configura en el `.env` del servidor (`MAIL_MAILER=smtp`, `MAIL_HOST=smtp.gmail.com`, `MAIL_PORT=587`,
  `MAIL_ENCRYPTION=tls`, usuario y contraseña de aplicación); esos valores los pone quien administra la cuenta.
  Límite de Gmail: unos 500 correos al día en cuenta personal (2.000 en Workspace), de sobra para avisos.
- **La hora no es el problema del cron:** el servidor conoce la fecha y la hora (`America/Bogota`), y con eso se
  evalúa el horario. Lo que no hay sin cron es algo que corra **cuando nadie usa la aplicación**. Hoy la detección
  corre con cualquier petición de asesores o administradores (como mucho cada 5 min) y con el panel abierto (cada
  30 s). Con asesores trabajando siempre hay peticiones, así que no hace falta cron. Los correos se enviarán al
  terminar la respuesta (`afterResponse`), sin worker de colas.

### 10.4 Ajustes tras las pruebas del negocio (2026-12-15)
- **Detección en segundos:** las pantallas del asesor mandan un latido cada 15 s (`GET asesor/salida`, guarda
  `last_activity` al instante) y, al cerrar la pestaña, un aviso `sendBeacon` (`POST asesor/salida/cierre`). Si en
  20 s no vuelve a aparecer (una recarga o un cambio de pantalla sí vuelven), se registra la desconexión con
  `pestana_cerrada`. Sin aviso (se apagó el equipo, se cayó la red) la desconexión llega a los 2 minutos (antes 3).
  La evaluación corre con el latido de cualquier asesor y con el panel, como mucho cada 10 s: sigue sin hacer falta cron.
- **Advertencia al cerrar:** si se exige permiso y no tiene uno aprobado, el navegador pregunta antes de cerrar la
  pestaña. El texto lo pone el navegador y no se puede impedir el cierre (ningún navegador lo permite); por eso existe
  la detección.
- **Banner superior:** la salida se pide solo desde «Cerrar Sesión» (pantalla de elegir módulo). El banner, en el
  tablero de turnos y en esa pantalla, está oculto mientras no haya solicitud y solo muestra su estado; el asesor sigue
  trabajando mientras espera: ámbar (esperando), verde (aprobada, con «Cerrar sesión»), rojo (rechazada, con la
  observación) y gris (venció). Rojo y gris se cierran con «Entendido».
- **Correos (Fase 5):** solicitud nueva → administradores; salida sin permiso → administradores, una sola vez por
  incidencia: al cerrar la pestaña, o al llegar al posible abandono si se fue sin aviso. Fuera del horario no hay
  correo (D10). D5 y D6 se aplicaron con su propuesta: el correo lleva al panel (decide con sesión de administrador);
  destinatarios: administradores habilitados con `correo_electronico`, más `SUPERVISION_CORREO_COPIA`.

### 10.5 Tiempos configurables, «sin módulo», historial por día y destinatarios (2026-12-15)
- **Tiempos y avisos (panel):** el administrador define desconexión, posible abandono, incidencia prolongada, conectado
  sin módulo, espera al cerrar la pestaña (segundos) y vigencia del permiso. Se guardan en `supervision_configuracion`
  (`min_*`, `seg_gracia_cierre`); vacío = valor por defecto de `config/supervision.php`. Lo combina
  `App\Services\AjustesSupervision`. Validación: posible abandono > desconexión > 1, prolongada > posible abandono.
- **Conectado sin módulo:** asesor con sesión iniciada y dando señales, sin módulo, más de `sin_modulo` minutos (10 por
  defecto) → evento `sin_modulo` y correo, una vez por racha (la racha se reinicia al tomar módulo o desconectarse).
  Como D10, el correo solo dentro del horario de control; fuera, solo el evento. El panel lo muestra en la columna
  Módulo y en el filtro «Sin módulo».
- **Destinatarios:** los correos del panel reemplazan a los administradores; vacío = administradores con
  `correo_electronico` (D6). Siempre se suma `SUPERVISION_CORREO_COPIA`.
- **Historial:** cualquier día (flechas, calendario, «Hoy»), por asesor y tipo. Con un asesor elegido se lee en orden
  del día, con resumen: entrada, salida, tiempo en servicio, cómo terminó e incidencias.

### 10.6 Control de salida solo para asesores seleccionados (2026-12-15)
- **Por defecto ningún asesor está bajo control.** El administrador los marca en Supervisión → tabla Asesores →
  «Control de salida» (tabla `supervision_asesores`, con quién lo agregó). En la tabla se ven con la marca «Bajo control».
- **Bajo control:** pide permiso para cerrar sesión (en el horario de control, que es uno solo para todos), ve el
  banner y genera correos (solicitud, salida sin permiso, sin módulo).
- **Sin control:** cierra sesión directo (`salida_sin_control`), sin banner ni correos. Sus eventos (entradas,
  desconexiones, sin módulo) se registran igual en el historial.
- Poner o quitar a alguien queda en su historial (`control_activado` / `control_desactivado`, con el administrador);
  al quitarlo se cancela su solicitud en curso. Regla en `SalidaService::exigePermiso($momento, $userId)`.
- **Su servicio empieza al iniciar sesión**, aunque no tome módulo (`SalidaService::asegurarServicio`, al entrar, en el
  latido y al salir). Corrige un hueco: entraba, no tomaba módulo y cerraba sesión sin permiso. En el historial se ve
  «Inició sesión (aún sin módulo)» y luego «Tomó el módulo N». Los asesores sin control siguen igual (el servicio
  empieza al tomar módulo).

**Vocabulario:** en el código, `jornadas` es el periodo en que un asesor está en servicio en un módulo (desde que lo
toma hasta que sale). En pantalla se dice «en servicio». «Jornada» u «horario» en el negocio es la franja de control
de salidas de la Fase 4.

### 10.2 Pendientes
| # | Decisión | Propuesta por defecto | Bloquea |
|---|---|---|---|
| D3 | ¿Cuánto dura una aprobación sin usar? | 15 min y luego `vencida` (implementado así; `SUPERVISION_MIN_VIGENCIA_APROBACION`) | — |
| D4 | ¿Qué pasa con una solicitud pendiente al terminar la franja? | Se cancela sola y el asesor puede salir sin permiso (implementado así) | — |
| D5 | ¿Aprobar desde el correo exige iniciar sesión? | Sí: el enlace abre una confirmación que requiere sesión de administrador | F5 |
| D6 | ¿Quién recibe los correos y quién aprueba? | Todos los administradores activos con `correo_electronico` | F5 |
| D7 | ¿Hay cron o worker en producción? | No hace falta (ver 10.3); sin confirmar | — |
| D11 | Gmail: ¿SMTP con contraseña de aplicación o Gmail API? | SMTP con contraseña de aplicación (ver 10.3) | F5 |
| D9 | ¿Qué pasa con un turno `llamado` de un asesor en posible abandono? | No se toca (regla 12); el panel lo resalta | — |

## 11. Estado de implementación
- **Fase 0:** este documento.
- **Fase 1 (núcleo de jornadas y trazabilidad): implementada y probada.** Todo queda detrás de `SUPERVISION_ACTIVO`
  (hoy activo de base; ver 10.1).
- **Fase 2 (panel de supervisión): implementada y probada.** Menú «Supervisión» para todos los administradores.
- **Fase 3 (permiso para cerrar sesión) y núcleo de la Fase 4 (horario de control): implementadas y probadas.**
- **Fase 5 (correo): implementada** (10.4). Para que salgan de verdad falta poner en el `.env` del servidor la cuenta
  de Gmail con contraseña de aplicación (`MAIL_*`); hasta entonces quedan en el log. **Fase 6:** estabilización.

**Cómo ponerlo en marcha:** viene activo; basta con `php artisan migrate` (sin las tablas se queda apagado solo, sin
romper el login). Para apagarlo en una emergencia: `SUPERVISION_ACTIVO=false` y `php artisan config:clear`.
Umbrales opcionales: `SUPERVISION_MIN_DESCONEXION` (mínimo 3), `SUPERVISION_MIN_POSIBLE_ABANDONO` (mínimo 5),
`SUPERVISION_MIN_INCIDENCIA_PROLONGADA` (mínimo 15). Con cron: `php artisan supervision:evaluar` cada minuto. Sin cron,
la evaluación corre como mucho cada 5 min, cuando llega cualquier petición.

**Cómo probarlo** (base MySQL local `turnero_huvuba_test`; las pruebas se niegan a correr sobre una base que no termine
en `_test`):
`DB_CONNECTION=mysql DB_DATABASE=turnero_huvuba_test php artisan test --filter=Supervision`

**Cómo verlo en local sin tocar la base de desarrollo:** cargar el escenario de demostración en la base de pruebas
(`DB_DATABASE=turnero_huvuba_test SUPERVISION_ACTIVO=true php artisan migrate:fresh --seeder=SupervisionDemoSeeder`) y
levantar la configuración `supervision-demo` de `.claude/launch.json` (puerto 8010, cookie de sesión propia). Usuario
`supervisor.demo`, contraseña la del seeder. Las pruebas reinician esa base: volver a sembrarla después.

## 12. Bitácora de fases

### Fase 1, 2026-12-15
**Archivos nuevos:** `config/supervision.php`; migraciones `2026_12_15_100000_create_jornadas_table` y
`2026_12_15_100100_create_jornada_eventos_table`; `app/Models/Jornada.php`, `app/Models/JornadaEvento.php`;
`app/Services/JornadaService.php` (abrir, cambiar o dejar caja, cerrar, registrar eventos);
`app/Services/SupervisionService.php` (evaluar incidencias, reconexión); comando `supervision:evaluar`;
`tests/Feature/SupervisionJornadasTest.php` (16 pruebas).

**Integraciones (solo actúan con el interruptor encendido):**
- `procesarSeleccionCaja` y `dashboard` abren o reutilizan la jornada. `cambiarCaja` la deja abierta sin caja.
- `logout` cierra la jornada con `salida_sin_control`.
- Login desde otro equipo: conserva caja y jornada, registra `sesion_reemplazada` y lleva al asesor a su caja.
- `UpdateUserActivity` detecta la reconexión. `CleanExpiredBoxes` evalúa incidencias antes de limpiar y no libera cajas
  de jornadas abiertas.
- `sessions:clean-expired`, `cleanExpiredSessions` y `cleanAllSessions` no liberan esas cajas. `cleanAllSessions`
  registra `limpieza_sesion`.
- `cleanUserSession` y la desactivación de cuentas cierran la jornada con `liberacion_admin`, el administrador y el
  motivo. `cleanUserSession` acepta un campo opcional `motivo`; la interfaz todavía no lo envía.
- `Caja::estaOcupada()` / `estaOcupadaPor()` consideran ocupada la caja de una jornada abierta.

**Correcciones encontradas al probar:**
- `cleanExpiredSessions` liberaba por `session_id` después de limpiarlo, es decir `WHERE session_id IS NULL`: podía
  soltar cajas ajenas. Ahora usa el id guardado antes de limpiar.
- La migración `create_tv_configs_table` no corría en MySQL estricto (DEFAULT literal en TEXT). Ahora usa una expresión
  por defecto (MySQL ≥ 8.0.13). Las bases donde la tabla ya existe no cambian.

**Resultado:** 16/16 pruebas del módulo pasan sobre MySQL. Suite completa sobre MySQL: pasa todo salvo `ExampleTest`,
que ya fallaba antes (espera 200 en `/`, que redirige al login). Con la configuración de `phpunit.xml` (SQLite) la
suite sigue fallando como antes por las migraciones propias de MySQL.

**Pendiente:** decisiones D1 a D9 (sección 10). Fase 2 (panel); se puede empezar sin decisiones de negocio.

### Fase 2, 2026-12-15
**Archivos nuevos:** `app/Services/SupervisionPanelService.php` (instantánea por asesor e historial),
`app/Http/Controllers/SupervisionController.php`, `resources/views/admin/supervision.blade.php` (Blade + Alpine,
refresco cada 10 s con la pestaña visible), `database/seeders/SupervisionDemoSeeder.php` (solo corre sobre `*_test`),
`tests/Feature/SupervisionPanelTest.php` (7 pruebas), `.claude/launch.json` (servidor de demostración).

**Cambios:** rutas `admin/supervision*` en `web.php`; `Gate supervisar` en `AppServiceProvider` (hoy = administrador);
entrada «Supervisión» en el menú; `JornadaService::cerrar()` acepta detalle extra (clasificación, turno en atención).

**Decisiones tomadas dentro del alcance (revisables):**
- Liberar también cierra la sesión del asesor liberado, para que no siga trabajando en un módulo que ya no es suyo.
- El modal propone «Abandono confirmado» cuando el asesor está en posible abandono; el administrador lo puede cambiar.
- El panel evalúa incidencias al refrescar (como mucho cada 30 s): con alguien mirando no hace falta cron.

**Resultado:** 23/23 pruebas de supervisión pasan sobre MySQL; suite completa igual que antes (solo `ExampleTest`).
Revisado en el navegador con el escenario de demostración: tabla, filtros, historial, liberación con turno en atención.

**Pendiente:** el Inicio (`TableroService`) sigue mostrando «Libre» o «Atendiendo» a un asesor desconectado (riesgo
de la sección 9); decidir si el Inicio debe marcarlo «Ausente» o si basta con el panel de supervisión. Fases 3 a 5
según las decisiones D1 a D9.

### Ajustes tras la revisión del negocio, 2026-12-15
- Módulo activo de base (`config/supervision.php`); `JornadaService::activo()` lo apaga solo si faltan las tablas.
  Se quitó `SUPERVISION_EXIGIR_AUTORIZACION`: el horario de control lo configurará el administrador (Fase 4).
- «Liberar módulo» ya no cierra la sesión del asesor; el panel dice «Liberar módulo» y «En servicio».
- Migraciones aplicadas en la base local de desarrollo (respaldo previo en `storage/backups/`).
- 25/25 pruebas de supervisión; suite completa igual que antes (solo `ExampleTest`).

### Fases 3 y 4, 2026-12-15
**Archivos nuevos:** migraciones `create_solicitudes_salida_table` y `create_supervision_horario_tables` (modo de base
`desactivado`; franja de lunes a viernes 07:00–17:00 precargada); `app/Models/SolicitudSalida.php`;
`app/Services/SalidaService.php` (todas las reglas) y `SalidaException.php`; `app/Http/Controllers/SalidaController.php`
(asesor); `resources/views/asesor/partials/permiso-salida.blade.php` (popup); `tests/Feature/SupervisionSalidasTest.php`
(13 pruebas).

**Cambios:** `AuthController::logout` exige y consume el permiso (sin permiso o con turno en atención no sale, también
si el POST se manda a mano); rutas `asesor/salida` (GET, POST, DELETE) y `admin/supervision/salidas/{id}/aprobar|rechazar`,
`admin/supervision/horario` (GET, PUT); el panel muestra «Permiso para salir» (modo y si se exige ahora, con
«Configurar horario»), las solicitudes pendientes arriba con Aprobar/Rechazar, la columna «Salida», el filtro
«Piden salir», un aviso al llegar una solicitud y el contador en el menú; `SupervisionService` etiqueta
`salida_sin_permiso` (D10).

**Cómo se ve:** el asesor pulsa «Cerrar sesión» en la pantalla de elegir módulo (la única con ese botón). Si no se
exige permiso, sale como siempre. Si se exige, el popup pide un motivo rápido opcional → amarillo «Esperando
aprobación» → verde «Permiso aprobado · vence en N min» con «Cerrar sesión ahora», o rojo con la observación del
administrador y «Pedir de nuevo». Rechazar exige observación.

**Resultado:** 38/38 pruebas de supervisión; suite completa igual que antes (solo `ExampleTest`). Revisado en el
navegador con dos sesiones (asesor y administrador): pedir, aprobar, el popup pasa a verde solo, salir; historial
completo; horario guardado. Migraciones aplicadas en la base local (respaldo previo en `storage/backups/`).

**Pendiente:** Fase 5 (correo de solicitudes, decisiones desde el correo y aviso de salida sin permiso) cuando esté la
contraseña de aplicación de Gmail; D5 y D6 siguen con su propuesta por defecto.

### Ajustes y Fase 5, 2026-12-15
**Nuevos:** `app/Services/NotificadorSupervision.php`, `app/Mail/SolicitudSalidaMail.php`, `app/Mail/SalidaSinPermisoMail.php`,
`resources/views/emails/supervision/{solicitud,sin-permiso}.blade.php`, `tests/Feature/SupervisionDeteccionCorreoTest.php`
(10 pruebas). **Cambios:** latido y aviso de cierre (`SalidaController`, `SupervisionService::latido/avisarCierre/
evaluarPronto`, `UpdateUserActivity` anula el aviso al cargar una página), umbral de desconexión 2 min,
`config/supervision.php` (`latido`, `gracia_cierre`, `correo`), banner en `asesor/partials/permiso-salida.blade.php`
incluido también en `llamar-turnos`, historial con «cerró la pestaña».

**Resultado:** todas las pruebas de supervisión pasan; suite completa igual que antes (solo `ExampleTest`). En el
navegador: pedir salida desde el tablero de turnos sin dejar el módulo, aprobar, banner verde solo, y salir de la
pantalla registrado como desconexión «cerró la pestaña» en menos de 30 s; el correo de solicitud quedó en el log.

### Tiempos configurables, sin módulo e historial, 2026-12-15
**Nuevos:** migración `2026_12_15_130000_add_ajustes_to_supervision_configuracion`, `AjustesSupervision`,
`SinModuloMail` + `emails/supervision/sin-modulo`, `PUT admin/supervision/ajustes`, `tests/Feature/
SupervisionAjustesHistorialTest.php` (10 pruebas). **Cambios:** `SupervisionService::evaluarSinModulo`,
`SupervisionPanelService::resumenDia/ajustes`, eventos por día (`fecha`, hasta 500, `orden`), banner del asesor oculto
salvo con una solicitud (se pide solo desde «Cerrar Sesión»). Base local migrada tras respaldo
`storage/backups/turnero_huvuba_pre_ajustes_*.sql`.

**Resultado:** 58 pruebas de supervisión pasan. En el navegador: guardar tiempos, «sin módulo» en la tabla e historial
del martes anterior de un asesor con su resumen.

### Control de salida por asesor, 2026-12-15
**Nuevos:** migración `2026_12_15_140000_create_supervision_asesores_table`, `PUT admin/supervision/control`,
`tests/Feature/SupervisionControlAsesoresTest.php` (5 pruebas). **Cambios:** `SalidaService` (`bajoControl`,
`controlados`, `definirControlados`, `exigePermiso` por asesor), correos y «salida sin permiso» solo para asesores bajo
control, modal «Asesores bajo control de salida», encabezado del historial en una línea. Las pruebas anteriores marcan a
sus asesores bajo control. Base local migrada tras respaldo `storage/backups/turnero_huvuba_pre_control_*.sql`.

**Resultado:** 63 pruebas de supervisión pasan; en el navegador, marcar asesores y ver la marca en la tabla.

### Corrección: salida sin módulo de un asesor bajo control, 2026-12-15
Un asesor bajo control podía iniciar sesión, no tomar módulo y cerrar sesión sin permiso (el permiso solo se exigía con
servicio abierto, y el servicio empezaba al tomar módulo). Ahora su servicio se abre sin módulo al entrar
(`JornadaService::abrirSinCaja`), en el latido y, como último cerrojo, en el logout. 3 pruebas nuevas; 66 pasan.
