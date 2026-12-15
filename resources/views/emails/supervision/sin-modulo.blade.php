<x-mail::message>
# {{ $nombre }} está conectado sin módulo

Lleva {{ $minutos }} minutos con sesión iniciada en el turnero sin tomar un módulo, así que no está atendiendo turnos.

@if ($desde)
**Sin módulo desde:** {{ $desde }}  
@endif
**Detectado a las:** {{ $hora }}

Si toma un módulo, el panel lo registra. Puedes ver lo que hizo en el historial de Supervisión.

<x-mail::button :url="$url">
Abrir Supervisión
</x-mail::button>
</x-mail::message>
