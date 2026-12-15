<x-mail::message>
# {{ $nombre }} pide permiso para salir

@if ($modulo)
**Módulo:** {{ $modulo }}  
@endif
**Motivo:** {{ $motivo ?: 'Sin motivo' }}  
**Pedido a las:** {{ $hora }}

@if ($turno)
Tiene el turno **{{ $turno }}** en atención: no podrá cerrar sesión hasta terminarlo.
@endif

Mientras esperas para decidir, el asesor sigue trabajando. Si apruebas, tiene {{ $vigencia }} minutos para cerrar sesión.

<x-mail::button :url="$url">
Aprobar o rechazar en Supervisión
</x-mail::button>

Se decide desde el panel, con tu sesión de administrador.
</x-mail::message>
