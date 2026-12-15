<?php

namespace App\Services;

/** Una regla del permiso de salida impide la acción. El mensaje es para mostrarlo tal cual. */
class SalidaException extends \RuntimeException
{
    public function __construct(string $mensaje, public readonly int $estadoHttp = 409, public readonly string $clave = 'regla')
    {
        parent::__construct($mensaje);
    }
}
