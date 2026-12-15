<?php

/*
|--------------------------------------------------------------------------
| Supervisión de asesores, jornadas y autorización de salidas
|--------------------------------------------------------------------------
|
| Especificación: documentation/Modulo_supervision_jornadas.md
|
| Activo de base: no hay que poner nada en el .env. SUPERVISION_ACTIVO=false queda solo como freno de emergencia
| (la aplicación vuelve a comportarse como antes del módulo). Si faltan las tablas (no se corrió `php artisan
| migrate`), el módulo se desactiva solo en vez de romper el login (JornadaService::activo()).
|
| Cuándo se exige permiso para cerrar sesión NO se configura aquí: lo define el administrador desde el panel
| (horario de control: desactivado, franja horaria o permanente). Fases 3 y 4.
|
*/

return [
    // Interruptor maestro: registrar jornadas, detectar desconexiones y no liberar cajas por perder la conexión.
    'activo' => (bool) env('SUPERVISION_ACTIVO', true),

    // Minutos que dura un permiso de salida aprobado sin usar; después vence y hay que pedirlo de nuevo (D3).
    'vigencia_aprobacion' => max(1, (int) env('SUPERVISION_MIN_VIGENCIA_APROBACION', 15)),

    // Las pantallas del asesor mandan un latido (GET asesor/salida) cada `latido` segundos, que guarda
    // users.last_activity al instante. Al cerrar la pestaña mandan además un aviso (sendBeacon): si en
    // `gracia_cierre` segundos no vuelve a aparecer (una recarga o un cambio de pantalla sí vuelven), se registra la
    // desconexión sin esperar el umbral.
    'latido' => 15,
    'gracia_cierre' => max(10, (int) env('SUPERVISION_SEG_GRACIA_CIERRE', 20)),

    // Minutos sin actividad (users.last_activity) para cada nivel de incidencia, cuando no hubo aviso de cierre
    // (se cayó la red, se apagó el equipo). Los navegadores frenan los timers de pestañas ocultas a uno por minuto:
    // por debajo de 2 minutos habría falsas desconexiones.
    'umbrales' => [
        'desconexion' => max(2, (int) env('SUPERVISION_MIN_DESCONEXION', 2)),
        'posible_abandono' => max(5, (int) env('SUPERVISION_MIN_POSIBLE_ABANDONO', 15)),
        'incidencia_prolongada' => max(15, (int) env('SUPERVISION_MIN_INCIDENCIA_PROLONGADA', 60)),
        // Conectado (sesión iniciada y dando señales) pero sin módulo: evento y correo al cumplirse.
        'sin_modulo' => max(1, (int) env('SUPERVISION_MIN_SIN_MODULO', 10)),
    ],

    // Todo lo anterior son valores POR DEFECTO: el administrador los cambia desde el panel («Tiempos y avisos»,
    // tabla supervision_configuracion). App\Services\AjustesSupervision los combina.

    // Correos de supervisión (Fase 5). Usan el correo de Laravel (MAIL_* del .env: con Gmail, SMTP y contraseña de
    // aplicación). Destinatarios: administradores habilitados con correo_electronico, más `copia` (separados por coma).
    'correo' => [
        'activo' => (bool) env('SUPERVISION_CORREO', true),
        'copia' => array_values(array_filter(array_map('trim', explode(',', (string) env('SUPERVISION_CORREO_COPIA', ''))))),
    ],
];
