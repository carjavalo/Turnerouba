<x-mail::message>
# {{ $nombre }} salió sin permiso

@if ($cerroPestana)
Cerró la pantalla del turnero sin cerrar sesión, en horario de control y sin un permiso aprobado.
@else
Lleva {{ $minutos }} minutos sin dar señales, en horario de control y sin un permiso aprobado. Pudo apagar el equipo o
perder la conexión.
@endif

@if ($modulo)
**Módulo:** {{ $modulo }} (sigue reservado a su nombre)  
@endif
@if ($ultima)
**Última señal:** {{ $ultima }}  
@endif
**Detectado a las:** {{ $hora }}

@if ($turno)
Dejó el turno **{{ $turno }}** en atención.
@endif

Si vuelve, el panel registra la reconexión. Si no, puedes liberar su módulo desde Supervisión.

<x-mail::button :url="$url">
Abrir Supervisión
</x-mail::button>
</x-mail::message>
