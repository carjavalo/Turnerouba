@extends('layouts.admin')

@section('title', 'Supervisión')
@section('guia_pagina', 'Asesores en servicio, conexión e incidencias · se actualiza cada 10 s')

@section('content')
{{-- Panel de supervisión (Fase 2, documentation/Modulo_supervision_jornadas.md). Cada columna es una dimensión
     independiente: sesión, conexión, servicio, módulo, atención, estado operativo e incidencia. En pantalla se dice
     «en servicio» y no «jornada»: para el negocio la jornada es el horario de control de salidas (Fase 4). Ninguna se deduce de
     otra. Primera pintura con $datos y refresco de GET admin/supervision/estado cada 10 s con la pestaña visible. --}}
<div class="sup-vista" x-data="supervisionVista(@js($datos), @js($tipos), @js($asesores), @js(now()->toDateString()))">

    <template x-if="!d.activo">
        <div class="aviso aviso--info" role="status">
            <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/></svg>
            <p><b>La supervisión está apagada.</b> No se detectan desconexiones. Revisa que no esté
                <span class="codigo-tecla">SUPERVISION_ACTIVO=false</span> en el .env y que se hayan corrido las migraciones.</p>
        </div>
    </template>

    {{-- Permiso para salir: el horario de control decide si el logout del asesor pide permiso (solo eso) --}}
    <template x-if="d.control">
        <section class="superficie sup-control" aria-labelledby="t-control">
            <div class="sup-control__texto">
                <h2 id="t-control" class="titulo-seccion">Permiso para salir</h2>
                <p>
                    <span class="estado-chip" :class="d.control.exige_ahora ? 'estado-chip--ok' : 'estado-chip--neutro'"
                          x-text="d.control.exige_ahora ? 'Se exige ahora' : 'No se exige ahora'"></span>
                    <span class="texto-mudo" x-text="resumenControl()"></span>
                </p>
                <p class="texto-mudo" x-text="resumenTiempos()"></p>
            </div>
            <div class="sup-control__acciones">
                <button type="button" class="btn-secundario btn-chico" @click="$dispatch('configurar-tiempos', d.ajustes)">Tiempos y avisos</button>
                <button type="button" class="btn-secundario btn-chico" @click="$dispatch('configurar-horario', d.control)">Configurar horario</button>
            </div>
        </section>
    </template>

    {{-- Solicitudes esperando decisión: arriba de todo, con la decisión a un clic --}}
    <template x-if="pendientes().length">
        <section class="superficie" aria-labelledby="t-pendientes">
            <div class="sup-cabeza"><h2 id="t-pendientes" class="titulo-seccion">Piden permiso para salir</h2></div>
            <ul class="sup-pendientes">
                <template x-for="a in pendientes()" :key="a.solicitud.id">
                    <li class="sup-pendiente">
                        <span class="punto punto--alerta" aria-hidden="true"></span>
                        <div class="sup-pendiente__texto">
                            <span class="sup-fuerte" x-text="a.nombre + (a.caja ? ' · Módulo ' + a.caja.numero : '')"></span>
                            <span class="sup-sub" x-text="(a.solicitud.motivo || 'Sin motivo') + ' · hace ' + duracion(a.solicitud.minutos)"></span>
                            <span class="sup-sub texto-alerta" x-show="a.atencion" x-text="a.atencion ? 'Tiene el turno ' + a.atencion.codigo + ' en atención: no podrá salir hasta terminarlo.' : ''"></span>
                        </div>
                        <div class="sup-pendiente__acciones">
                            <button type="button" class="btn-secundario btn-chico" @click="$dispatch('rechazar-salida', a)">Rechazar</button>
                            <button type="button" class="btn-primario btn-chico" :disabled="decidiendo === a.solicitud.id" @click="aprobar(a)"
                                    x-text="decidiendo === a.solicitud.id ? 'Aprobando…' : 'Aprobar'"></button>
                        </div>
                    </li>
                </template>
            </ul>
        </section>
    </template>

    {{-- Resumen: cada cifra filtra la tabla --}}
    <div class="filtros-rapidos" role="group" aria-label="Filtrar asesores">
        <template x-for="f in filtros" :key="f.clave">
            <button type="button" class="filtro-rapido" :aria-pressed="String(filtro === f.clave)" @click="filtro = f.clave">
                <span class="punto" :class="'punto--' + f.tono" x-show="f.tono" aria-hidden="true"></span>
                <span x-text="f.rotulo"></span>
                <span class="filtro-rapido__n" x-text="f.n()"></span>
            </button>
        </template>
    </div>

    <section class="superficie" aria-labelledby="t-asesores">
        <div class="sup-cabeza">
            <h2 id="t-asesores" class="titulo-seccion">Asesores</h2>
            <div class="sup-cabeza__lado">
                <p class="sup-hora" :class="error ? 'texto-error' : 'texto-mudo'" aria-live="polite"
                   x-text="error ? 'Sin conexión con el servidor · se reintentará' : 'Actualizado ' + hora(d.generado)"></p>
                <button type="button" class="btn-secundario btn-chico" x-show="d.control" @click="$dispatch('control-asesores', asesores)"
                        x-text="'Control de salida · ' + asesores.filter(x => x.controlado).length"></button>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="tabla-panel tabla-sup">
                <thead>
                    <tr>
                        <th scope="col">Asesor</th>
                        <th scope="col">Módulo</th>
                        <th scope="col">Conexión</th>
                        <th scope="col">En servicio</th>
                        <th scope="col">Atención</th>
                        <th scope="col">Estado</th>
                        <th scope="col">Incidencia</th>
                        <th scope="col">Salida</th>
                        <th scope="col"><span class="sr-only">Acciones</span></th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="a in visibles()" :key="a.id">
                        <tr :class="a.incidencia ? 'fila-sup--' + a.incidencia.nivel : ''">
                            <td>
                                <span class="sup-nombre">
                                    <span x-text="a.nombre"></span>
                                    <span class="sup-marca-control" x-show="a.controlado" title="Pide permiso para salir y genera avisos por correo">Bajo control</span>
                                </span>
                                <span class="sup-sub" x-text="a.autenticado ? 'Sesión iniciada' : 'Sin sesión'"></span>
                            </td>
                            <td>
                                <template x-if="a.caja"><span class="sup-fuerte" x-text="'Módulo ' + a.caja.numero"></span></template>
                                <template x-if="!a.caja && (a.jornada || a.sin_modulo)">
                                    <span>
                                        <span class="sup-fuerte" :class="a.sin_modulo && a.sin_modulo.excedido ? 'texto-error' : 'texto-alerta'">Sin módulo</span>
                                        <span class="sup-sub" x-show="a.sin_modulo" x-text="a.sin_modulo ? 'Hace ' + duracion(a.sin_modulo.minutos) + (a.sin_modulo.excedido ? ' · avisado' : '') : ''"></span>
                                    </span>
                                </template>
                                <template x-if="!a.caja && !a.jornada && !a.sin_modulo"><span class="texto-mudo">—</span></template>
                            </td>
                            <td>
                                <span class="sup-con">
                                    <span class="punto" :class="a.conexion.conectado ? 'punto--ok' : 'punto--error'" aria-hidden="true"></span>
                                    <span x-text="a.conexion.conectado ? 'Conectado' : 'Desconectado'"></span>
                                </span>
                                <span class="sup-sub" x-text="ultimaSenal(a)"></span>
                            </td>
                            <td>
                                <template x-if="a.jornada">
                                    <span>
                                        <span class="sup-fuerte" x-text="duracion(a.jornada.minutos)"></span>
                                        <span class="sup-sub" x-text="'Desde las ' + hora(a.jornada.iniciada)"></span>
                                    </span>
                                </template>
                                <template x-if="!a.jornada"><span class="texto-mudo">No está en servicio</span></template>
                            </td>
                            <td>
                                <template x-if="a.atencion">
                                    <span><span class="sup-fuerte" x-text="a.atencion.codigo"></span>
                                        <span class="sup-sub" x-text="'En atención hace ' + duracion(a.atencion.minutos)"></span></span>
                                </template>
                                <template x-if="!a.atencion"><span class="texto-mudo">Libre</span></template>
                            </td>
                            <td><span class="estado-chip" :class="'estado-chip--' + OPERATIVO[a.operativo][1]" x-text="OPERATIVO[a.operativo][0]"></span></td>
                            <td>
                                <template x-if="a.incidencia">
                                    <span>
                                        <span class="estado-chip" :class="a.incidencia.nivel === 'posible_abandono' ? 'estado-chip--error' : 'estado-chip--alerta'"
                                              x-text="a.incidencia.nivel === 'posible_abandono' ? 'Posible abandono' : 'Desconexión detectada'"></span>
                                        <span class="sup-sub" :class="a.incidencia.prolongada ? 'texto-error' : ''"
                                              x-text="'Hace ' + duracion(a.incidencia.minutos) + (a.incidencia.prolongada ? ' · prolongada' : '')"></span>
                                    </span>
                                </template>
                                <template x-if="!a.incidencia"><span class="texto-mudo">Ninguna</span></template>
                            </td>
                            <td>
                                <template x-if="a.solicitud && SALIDA[a.solicitud.estado]">
                                    <span>
                                        <span class="estado-chip" :class="'estado-chip--' + SALIDA[a.solicitud.estado][1]" x-text="SALIDA[a.solicitud.estado][0]"></span>
                                        <span class="sup-sub" x-text="detalleSalida(a.solicitud)"></span>
                                    </span>
                                </template>
                                <template x-if="!a.solicitud || !SALIDA[a.solicitud.estado]"><span class="texto-mudo">—</span></template>
                            </td>
                            <td class="sup-acciones">
                                <button type="button" class="btn-secundario btn-chico" x-show="a.jornada" @click="$dispatch('liberar-modulo', a)">Liberar módulo</button>
                            </td>
                        </tr>
                    </template>
                    <template x-if="!visibles().length">
                        <tr class="fila-aviso"><td colspan="9"><div class="vacio">
                            <p class="vacio__titulo" x-text="d.asesores.length ? 'Ningún asesor en este filtro' : 'No hay asesores trabajando'"></p>
                            <p class="vacio__texto" x-text="d.asesores.length ? 'Elige «Todos» para ver a todos.' : 'Aparecerán aquí al iniciar sesión o tomar un módulo.'"></p>
                        </div></td></tr>
                    </template>
                </tbody>
            </table>
        </div>
    </section>

    {{-- Historial: cualquier día, filtrable por asesor y tipo. Con un asesor elegido cuenta su día en orden, con un
         resumen arriba (entrada, salida, tiempo en servicio, cómo terminó, incidencias). --}}
    <section class="superficie" aria-labelledby="t-eventos">
        <div class="sup-cabeza sup-cabeza--historial">
            <div class="sup-titulo-dia">
                <h2 id="t-eventos" class="titulo-seccion" x-text="tituloHistorial()"></h2>
                <div class="sup-dia" role="group" aria-label="Día del historial">
                    <button type="button" class="accion-icono" aria-label="Día anterior" @click="moverDia(-1)">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                    </button>
                    <label class="sr-only" for="ev-fecha">Día</label>
                    <input id="ev-fecha" type="date" class="campo" :max="hoy" x-model="evFecha" @change="cargarEventos()">
                    <button type="button" class="accion-icono" aria-label="Día siguiente" :disabled="evFecha >= hoy" @click="moverDia(1)">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                    </button>
                    <button type="button" class="btn-secundario btn-chico" x-show="evFecha !== hoy" @click="evFecha = hoy; cargarEventos()">Hoy</button>
                </div>
            </div>
            <div class="sup-filtros">
                <label class="sr-only" for="ev-asesor">Asesor</label>
                <select id="ev-asesor" class="campo" x-model="evAsesor" @change="cargarEventos()">
                    <option value="">Todos los asesores</option>
                    <template x-for="a in asesores" :key="a.id"><option :value="a.id" x-text="a.nombre"></option></template>
                </select>
                <label class="sr-only" for="ev-tipo">Tipo de evento</label>
                <select id="ev-tipo" class="campo" x-model="evTipo" @change="cargarEventos()">
                    <option value="">Todos los eventos</option>
                    <template x-for="(texto, clave) in tipos" :key="clave"><option :value="clave" x-text="texto"></option></template>
                </select>
            </div>
        </div>

        {{-- Resumen del día del asesor elegido --}}
        <template x-if="evResumen">
            <div class="sup-dia-resumen">
                <dl class="sup-cifras">
                    <div><dt>Entró</dt><dd x-text="evResumen.primera_entrada ? hora(evResumen.primera_entrada) : 'No entró en servicio'"></dd></div>
                    <div><dt>Salió</dt><dd x-text="evResumen.sigue_en_servicio ? 'Sigue en servicio' : (evResumen.ultima_salida ? hora(evResumen.ultima_salida) : '—')"></dd></div>
                    <div><dt>En servicio</dt><dd x-text="duracion(evResumen.minutos_en_servicio)"></dd></div>
                    <div><dt>Cómo terminó</dt><dd x-text="comoTermino(evResumen)"></dd></div>
                </dl>
                <ul class="sup-marcas" aria-label="Incidencias del día">
                    <template x-for="m in marcasDia(evResumen)" :key="m.t">
                        <li class="estado-chip" :class="'estado-chip--' + m.tono" x-text="m.t"></li>
                    </template>
                </ul>
            </div>
        </template>

        <p class="sup-cargando texto-mudo" x-show="evCargando" aria-live="polite">Cargando…</p>
        <ol class="sup-linea" :class="evCargando ? 'is-cargando' : ''">
            <template x-for="e in eventos" :key="e.id">
                <li class="sup-paso" :class="'sup-paso--' + tonoEvento(e)">
                    <span class="sup-paso__hora" x-text="hora(e.ocurrido)"></span>
                    <span class="sup-paso__punto" aria-hidden="true"></span>
                    <span class="sup-paso__texto">
                        <span class="sup-paso__titulo">
                            <b x-text="tituloEvento(e)"></b>
                            <span class="sup-paso__quien" x-show="!evAsesor" x-text="e.asesor || ''"></span>
                        </span>
                        <span class="sup-sub" x-text="detalleEvento(e)"></span>
                    </span>
                </li>
            </template>
            <li x-show="!eventos.length && !evCargando" class="vacio">
                <p class="vacio__texto" x-text="evAsesor ? 'Este asesor no tuvo actividad ese día.' : 'Sin eventos ese día.'"></p>
            </li>
        </ol>
    </section>

    {{-- Liberar módulo: suelta el módulo con motivo y responsable (regla 8); NO cierra la sesión del asesor (eso es
         solo su logout). Es la única vía para declarar un abandono. --}}
    <div class="envoltorio-modal" x-data="liberarModulo()" @liberar-modulo.window="abrir($event.detail)" @keydown.escape.window="cerrar()">
        <div class="modal-panel" x-show="abierto" x-cloak x-transition.opacity @click.self="cerrar()">
            <div class="modal-panel__caja modal-panel__caja--angosta" role="dialog" aria-modal="true" aria-labelledby="t-liberar">
                <div class="modal-panel__cabeza">
                    <h2 id="t-liberar" x-text="a ? 'Liberar el módulo de ' + a.nombre : ''"></h2>
                    <button type="button" class="accion-icono" aria-label="Cerrar" @click="cerrar()">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>
                <form class="form-panel" @submit.prevent="confirmar()">
                    <p class="form-ayuda">Se libera <span x-text="a && a.caja ? 'el módulo ' + a.caja.numero : 'su módulo'"></span>
                        para que otro asesor lo pueda tomar. Queda registrado con tu nombre y el motivo.
                        <b>Su sesión no se cierra:</b> si sigue frente al equipo, tendrá que elegir módulo otra vez.</p>
                    <div class="aviso aviso--alerta" role="alert" x-show="a && a.atencion">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="m21.7 18-8-14a2 2 0 0 0-3.4 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                        <p><b x-text="a && a.atencion ? 'Tiene el turno ' + a.atencion.codigo + ' en atención.' : ''"></b>
                            El turno no se modifica: revísalo en Turnos después de liberar.</p>
                    </div>
                    <fieldset class="form-campo">
                        <legend class="form-texto">Clasificación</legend>
                        <label class="form-casilla"><input type="radio" class="casilla" value="otro" x-model="clasificacion"> Liberación administrativa</label>
                        <label class="form-casilla"><input type="radio" class="casilla" value="abandono" x-model="clasificacion"> Abandono confirmado</label>
                    </fieldset>
                    <div class="form-campo">
                        <label for="liberar-motivo" class="form-texto">Motivo</label>
                        <textarea id="liberar-motivo" class="campo campo--area" rows="3" maxlength="500" x-model="motivo" x-ref="motivo"
                                  placeholder="Qué pasó y por qué se libera"></textarea>
                    </div>
                    <div class="aviso aviso--error" role="alert" x-show="error">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5"/><path d="M12 16.5h.01"/></svg>
                        <p x-text="error"></p>
                    </div>
                    <div class="modal-panel__pie">
                        <button type="button" class="btn-secundario" @click="cerrar()">Cancelar</button>
                        <button type="submit" class="btn-peligro" :disabled="trabajando || motivo.trim().length < 5"
                                :aria-busy="trabajando ? 'true' : null" x-text="trabajando ? 'Liberando…' : 'Liberar módulo'"></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

    {{-- Rechazar: la observación es obligatoria porque el asesor la ve en su pantalla --}}
    <div class="envoltorio-modal" x-data="rechazarSalida()" @rechazar-salida.window="abrir($event.detail)" @keydown.escape.window="cerrar()">
        <div class="modal-panel" x-show="abierto" x-cloak x-transition.opacity @click.self="cerrar()">
            <div class="modal-panel__caja modal-panel__caja--angosta" role="dialog" aria-modal="true" aria-labelledby="t-rechazar">
                <div class="modal-panel__cabeza">
                    <h2 id="t-rechazar" x-text="a ? 'Rechazar la salida de ' + a.nombre : ''"></h2>
                    <button type="button" class="accion-icono" aria-label="Cerrar" @click="cerrar()">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>
                <form class="form-panel" @submit.prevent="confirmar()">
                    <p class="form-ayuda" x-show="a && a.solicitud" x-text="a && a.solicitud ? 'Motivo del asesor: ' + (a.solicitud.motivo || 'sin motivo') : ''"></p>
                    <div class="form-campo">
                        <label for="rechazo-obs" class="form-texto">Observación para el asesor</label>
                        <textarea id="rechazo-obs" class="campo campo--area" rows="3" maxlength="500" x-model="observacion" x-ref="obs"
                                  placeholder="Por ejemplo: espera a que llegue tu reemplazo"></textarea>
                    </div>
                    <div class="aviso aviso--error" role="alert" x-show="error"><p x-text="error"></p></div>
                    <div class="modal-panel__pie">
                        <button type="button" class="btn-secundario" @click="cerrar()">Cancelar</button>
                        <button type="submit" class="btn-peligro" :disabled="trabajando || observacion.trim().length < 3"
                                x-text="trabajando ? 'Rechazando…' : 'Rechazar salida'"></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Horario de control: solo decide cuándo el logout del asesor pide permiso --}}
    <div class="envoltorio-modal" x-data="horarioControl()" @configurar-horario.window="abrir($event.detail)" @keydown.escape.window="cerrar()">
        <div class="modal-panel" x-show="abierto" x-cloak x-transition.opacity @click.self="cerrar()">
            <div class="modal-panel__caja" role="dialog" aria-modal="true" aria-labelledby="t-horario">
                <div class="modal-panel__cabeza">
                    <h2 id="t-horario">Horario de control de salidas</h2>
                    <button type="button" class="accion-icono" aria-label="Cerrar" @click="cerrar()">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>
                <template x-if="c"><form class="form-panel" @submit.prevent="guardar()">
                    <p class="form-ayuda">Define cuándo un asesor necesita permiso para cerrar sesión. La detección de desconexiones
                        funciona siempre; fuera de este horario se registra, pero no cuenta como salida sin permiso.</p>
                    <fieldset class="form-campo">
                        <legend class="form-texto">Modo</legend>
                        <label class="form-casilla"><input type="radio" class="casilla" value="desactivado" x-model="c.modalidad"> Desactivado: cierran sesión sin pedir permiso</label>
                        <label class="form-casilla"><input type="radio" class="casilla" value="franja" x-model="c.modalidad"> Franja horaria: piden permiso solo en estas horas</label>
                        <label class="form-casilla"><input type="radio" class="casilla" value="permanente" x-model="c.modalidad"> Permanente: piden permiso a toda hora (24/7)</label>
                    </fieldset>
                    <table class="tabla-horario" x-show="c.modalidad === 'franja'">
                        <thead><tr><th scope="col">Día</th><th scope="col">Desde</th><th scope="col">Hasta</th></tr></thead>
                        <tbody>
                            <template x-for="d in c.dias" :key="d.dia">
                                <tr>
                                    <td><label class="form-casilla"><input type="checkbox" class="casilla" x-model="d.activo"> <span x-text="d.nombre"></span></label></td>
                                    <td><input type="time" class="campo" x-model="d.inicio" :disabled="!d.activo" :aria-label="'Desde, ' + d.nombre"></td>
                                    <td><input type="time" class="campo" x-model="d.fin" :disabled="!d.activo" :aria-label="'Hasta, ' + d.nombre"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p class="form-ayuda" x-text="'Hora del servidor (' + c.zona_horaria + ').'"></p>
                    <div class="aviso aviso--error" role="alert" x-show="error"><p x-text="error"></p></div>
                    <div class="modal-panel__pie">
                        <button type="button" class="btn-secundario" @click="cerrar()">Cancelar</button>
                        <button type="submit" class="btn-primario" :disabled="trabajando" x-text="trabajando ? 'Guardando…' : 'Guardar horario'"></button>
                    </div>
                </form></template>
            </div>
        </div>
    </div>

    {{-- Control de salida: a quiénes aplica el permiso para salir y los correos (por defecto a nadie) --}}
    <div class="envoltorio-modal" x-data="controlAsesores()" @control-asesores.window="abrir($event.detail)" @keydown.escape.window="cerrar()">
        <div class="modal-panel" x-show="abierto" x-cloak x-transition.opacity @click.self="cerrar()">
            <div class="modal-panel__caja modal-panel__caja--angosta" role="dialog" aria-modal="true" aria-labelledby="t-control-asesores">
                <div class="modal-panel__cabeza">
                    <h2 id="t-control-asesores">Asesores bajo control de salida</h2>
                    <button type="button" class="accion-icono" aria-label="Cerrar" @click="cerrar()">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>
                <form class="form-panel" @submit.prevent="guardar()">
                    <p class="form-ayuda">Los marcados piden permiso para cerrar sesión (en el horario de control) y generan avisos por
                        correo. Los demás salen sin pedir permiso. El historial se guarda para todos.</p>
                    <label class="sr-only" for="ctl-buscar">Buscar asesor</label>
                    <input id="ctl-buscar" type="search" class="campo" placeholder="Buscar asesor" x-model="buscar" x-ref="buscar">
                    <ul class="sup-control-lista">
                        <template x-for="a in filtrados()" :key="a.id">
                            <li><label>
                                <input type="checkbox" class="casilla" :value="a.id" :checked="marcados.includes(a.id)" @change="alternar(a.id)">
                                <span x-text="a.nombre"></span>
                                <span class="sup-sub" x-text="a.usuario"></span>
                            </label></li>
                        </template>
                        <li x-show="!filtrados().length" class="vacio"><p class="vacio__texto">Ningún asesor coincide.</p></li>
                    </ul>
                    <p class="sup-sub" x-text="marcados.length ? marcados.length + (marcados.length === 1 ? ' asesor bajo control.' : ' asesores bajo control.') : 'Ningún asesor bajo control: nadie pide permiso para salir.'"></p>
                    <div class="aviso aviso--error" role="alert" x-show="error"><p x-text="error"></p></div>
                    <div class="modal-panel__pie">
                        <button type="button" class="btn-secundario" @click="cerrar()">Cancelar</button>
                        <button type="submit" class="btn-primario" :disabled="trabajando" x-text="trabajando ? 'Guardando…' : 'Guardar'"></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Tiempos y avisos: umbrales de la detección y a quién llegan los correos --}}
    <div class="envoltorio-modal" x-data="tiemposAvisos()" @configurar-tiempos.window="abrir($event.detail)" @keydown.escape.window="cerrar()">
        <div class="modal-panel" x-show="abierto" x-cloak x-transition.opacity @click.self="cerrar()">
            <div class="modal-panel__caja" role="dialog" aria-modal="true" aria-labelledby="t-tiempos">
                <div class="modal-panel__cabeza">
                    <h2 id="t-tiempos">Tiempos y avisos</h2>
                    <button type="button" class="accion-icono" aria-label="Cerrar" @click="cerrar()">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>
                <template x-if="a"><form class="form-panel" @submit.prevent="guardar()">
                    <p class="form-ayuda">Cuánto tiempo debe pasar para cada estado. Se aplica de inmediato a todos los asesores.</p>
                    <div class="sup-tiempos">
                        <template x-for="c in CAMPOS" :key="c.clave">
                            <div class="form-campo">
                                <label :for="'t-' + c.clave" class="form-texto" x-text="c.rotulo"></label>
                                <div class="sup-tiempo">
                                    <input :id="'t-' + c.clave" type="number" class="campo" inputmode="numeric" required
                                           :min="a.limites[c.clave].min" :max="a.limites[c.clave].max" x-model.number="a.tiempos[c.clave]">
                                    <span x-text="a.limites[c.clave].unidad === 's' ? 'segundos' : 'minutos'"></span>
                                </div>
                                <p class="sup-sub" x-text="c.ayuda + ' Por defecto: ' + a.por_defecto[c.clave] + '.'"></p>
                            </div>
                        </template>
                    </div>
                    <div class="form-campo">
                        <label for="t-correos" class="form-texto">Correos que reciben los avisos</label>
                        <textarea id="t-correos" class="campo campo--area" rows="2" maxlength="2000" x-model="a.correos"
                                  placeholder="correo@ejemplo.com, otro@ejemplo.com"></textarea>
                        <p class="sup-sub">Separados por coma. Si lo dejas vacío, se envían a los administradores que tengan correo registrado.</p>
                        <p class="sup-sub" x-text="a.destinatarios.length ? 'Hoy llegan a: ' + a.destinatarios.join(', ') : 'Hoy no hay a quién enviar: agrega al menos un correo.'"></p>
                    </div>
                    <div class="aviso aviso--error" role="alert" x-show="error"><p x-text="error"></p></div>
                    <div class="modal-panel__pie">
                        <button type="button" class="btn-secundario" @click="cerrar()">Cancelar</button>
                        <button type="submit" class="btn-primario" :disabled="trabajando" x-text="trabajando ? 'Guardando…' : 'Guardar'"></button>
                    </div>
                </form></template>
            </div>
        </div>
    </div>

<script>
document.addEventListener('alpine:init', () => {
    const ESTADO_URL = @json(route('admin.supervision.estado'));
    const EVENTOS_URL = @json(route('admin.supervision.eventos'));
    const LIBERAR_URL = id => @json(url('admin/supervision/jornadas')) + '/' + id + '/liberar';
    const TOKEN = () => document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    const JSON_HEADERS = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    const SALIDAS_URL = @json(url('admin/supervision/salidas'));
    const HORARIO_URL = @json(route('admin.supervision.horario.guardar'));
    const AJUSTES_URL = @json(route('admin.supervision.ajustes.guardar'));
    const CONTROL_URL = @json(route('admin.supervision.control.guardar'));
    const respuesta = r => r.json().catch(() => ({})).then(datos => ({ ok: r.ok, estado: r.status, datos }));
    const mensajeError = (estado, datos, porDefecto) => estado === 419 ? 'La sesión expiró. Recarga la página e inténtalo de nuevo.'
        : (datos.errors ? Object.values(datos.errors)[0][0] : (datos.message || porDefecto));
    // POST aprobar | rechazar de una solicitud
    window.decision = (id, accion, cuerpo) => fetch(SALIDAS_URL + '/' + id + '/' + accion, { method: 'POST', body: cuerpo, headers: { ...JSON_HEADERS, 'X-CSRF-TOKEN': TOKEN() } })
        .then(respuesta).catch(() => ({ ok: false, estado: 0, datos: { message: 'No hay conexión con el servidor.' } }));

    Alpine.data('rechazarSalida', () => ({
        abierto: false, a: null, observacion: '', error: '', trabajando: false,
        abrir(a) { Object.assign(this, { a, observacion: '', error: '', trabajando: false, abierto: true }); this.$nextTick(() => this.$refs.obs.focus()); },
        cerrar() { if (!this.trabajando) this.abierto = false; },
        confirmar() {
            if (this.trabajando || this.observacion.trim().length < 3) return;
            this.trabajando = true;
            const f = new FormData(); f.append('observacion', this.observacion.trim());
            decision(this.a.solicitud.id, 'rechazar', f).then(({ ok, estado, datos }) => {
                this.trabajando = false;
                if (!ok) { this.error = mensajeError(estado, datos, 'No se pudo rechazar.'); return; }
                this.abierto = false;
                sileo.success({ title: 'Salida rechazada', description: this.a.nombre + ' verá tu observación.' });
                window.dispatchEvent(new CustomEvent('supervision-refrescar'));
            });
        },
    }));

    Alpine.data('horarioControl', () => ({
        abierto: false, c: null, error: '', trabajando: false,
        abrir(c) { this.c = JSON.parse(JSON.stringify(c)); this.error = ''; this.trabajando = false; this.abierto = true; },
        cerrar() { if (!this.trabajando) this.abierto = false; },
        guardar() {
            this.trabajando = true; this.error = '';
            fetch(HORARIO_URL, { method: 'PUT', body: JSON.stringify({ modalidad: this.c.modalidad, dias: this.c.dias.map(d => ({ dia: d.dia, activo: !!d.activo, inicio: d.inicio, fin: d.fin })) }),
                                 headers: { ...JSON_HEADERS, 'Content-Type': 'application/json', 'X-CSRF-TOKEN': TOKEN() } })
                .then(respuesta)
                .then(({ ok, estado, datos }) => {
                    this.trabajando = false;
                    if (!ok) { this.error = mensajeError(estado, datos, 'No se pudo guardar.'); return; }
                    this.abierto = false;
                    sileo.success({ title: 'Horario guardado', description: datos.exige_ahora ? 'Ahora mismo se pide permiso para salir.' : 'Ahora mismo no se pide permiso para salir.' });
                    window.dispatchEvent(new CustomEvent('supervision-refrescar'));
                })
                .catch(() => { this.trabajando = false; this.error = 'No hay conexión con el servidor.'; });
        },
    }));

    Alpine.data('controlAsesores', () => ({
        abierto: false, lista: [], marcados: [], buscar: '', error: '', trabajando: false,
        abrir(lista) {
            Object.assign(this, { lista, marcados: lista.filter(a => a.controlado).map(a => a.id), buscar: '', error: '', trabajando: false, abierto: true });
            this.$nextTick(() => this.$refs.buscar.focus());
        },
        cerrar() { if (!this.trabajando) this.abierto = false; },
        filtrados() {
            const q = this.buscar.trim().toLowerCase();
            return q ? this.lista.filter(a => (a.nombre + ' ' + a.usuario).toLowerCase().includes(q)) : this.lista;
        },
        alternar(id) { this.marcados = this.marcados.includes(id) ? this.marcados.filter(x => x !== id) : [...this.marcados, id]; },
        guardar() {
            this.trabajando = true; this.error = '';
            fetch(CONTROL_URL, { method: 'PUT', body: JSON.stringify({ user_ids: this.marcados }),
                                 headers: { ...JSON_HEADERS, 'Content-Type': 'application/json', 'X-CSRF-TOKEN': TOKEN() } })
                .then(respuesta)
                .then(({ ok, estado, datos }) => {
                    this.trabajando = false;
                    if (!ok) { this.error = mensajeError(estado, datos, 'No se pudo guardar.'); return; }
                    this.abierto = false;
                    window.dispatchEvent(new CustomEvent('asesores-actualizados', { detail: datos.asesores }));
                    sileo.success({ title: 'Control de salida actualizado', description: this.marcados.length + ' bajo control.' });
                    window.dispatchEvent(new CustomEvent('supervision-refrescar'));
                })
                .catch(() => { this.trabajando = false; this.error = 'No hay conexión con el servidor.'; });
        },
    }));

    Alpine.data('tiemposAvisos', () => ({
        abierto: false, a: null, error: '', trabajando: false,
        CAMPOS: [
            { clave: 'desconexion', rotulo: 'Desconexión', ayuda: 'Sin señales del asesor (apagó el equipo, se cayó la red).' },
            { clave: 'posible_abandono', rotulo: 'Posible abandono', ayuda: 'Sin señales, contado desde la última; debe ser mayor que la desconexión.' },
            { clave: 'incidencia_prolongada', rotulo: 'Incidencia prolongada', ayuda: 'La incidencia se resalta en el panel.' },
            { clave: 'sin_modulo', rotulo: 'Conectado sin módulo', ayuda: 'Con sesión iniciada sin tomar módulo: se registra y se avisa por correo.' },
            { clave: 'gracia_cierre', rotulo: 'Cierre de pestaña', ayuda: 'Espera antes de marcarlo desconectado al cerrar la pestaña (una recarga vuelve antes).' },
            { clave: 'vigencia_aprobacion', rotulo: 'Vigencia del permiso', ayuda: 'Tiempo para cerrar sesión con un permiso aprobado.' },
        ],
        abrir(a) { this.a = JSON.parse(JSON.stringify(a)); this.error = ''; this.trabajando = false; this.abierto = true; },
        cerrar() { if (!this.trabajando) this.abierto = false; },
        guardar() {
            this.trabajando = true; this.error = '';
            fetch(AJUSTES_URL, { method: 'PUT', body: JSON.stringify({ tiempos: this.a.tiempos, correos: this.a.correos || '' }),
                                 headers: { ...JSON_HEADERS, 'Content-Type': 'application/json', 'X-CSRF-TOKEN': TOKEN() } })
                .then(respuesta)
                .then(({ ok, estado, datos }) => {
                    this.trabajando = false;
                    if (!ok) { this.error = mensajeError(estado, datos, 'No se pudo guardar.'); return; }
                    this.abierto = false;
                    sileo.success({ title: 'Tiempos guardados', description: 'Se aplican desde ahora.' });
                    window.dispatchEvent(new CustomEvent('supervision-refrescar'));
                })
                .catch(() => { this.trabajando = false; this.error = 'No hay conexión con el servidor.'; });
        },
    }));

    Alpine.data('supervisionVista', (inicial, tipos, asesores, hoy) => ({
        d: inicial,
        tipos,
        asesores,
        hoy,
        filtro: 'todos',
        error: false,
        eventos: inicial.eventos,
        evTipo: '',
        evAsesor: '',
        evFecha: hoy,
        evResumen: null,
        evCargando: false,
        OPERATIVO: { disponible: ['Disponible', 'info'], descanso: ['En descanso', 'alerta'], canal: ['Canal no presencial', 'neutro'] },
        // Solicitud de salida del servicio actual (las consumidas no aparecen: el servicio ya se cerró)
        SALIDA: { pendiente: ['Pide salir', 'alerta'], aprobada: ['Salida aprobada', 'ok'], rechazada: ['Salida rechazada', 'error'],
                  vencida: ['Permiso vencido', 'neutro'], cancelada: ['Solicitud retirada', 'neutro'] },
        decidiendo: null,
        vistas: new Set((inicial.asesores || []).filter(a => a.solicitud?.estado === 'pendiente').map(a => a.solicitud.id)),
        filtros: [],
        init() {
            const n = clave => () => this.d.resumen[clave];
            this.filtros = [
                { clave: 'todos', rotulo: 'Todos', tono: null, n: () => this.d.asesores.length },
                { clave: 'pide_salir', rotulo: 'Piden salir', tono: 'alerta', n: n('solicitudes_pendientes') },
                { clave: 'jornada', rotulo: 'En servicio', tono: 'info', n: n('jornadas_abiertas') },
                { clave: 'atendiendo', rotulo: 'Atendiendo', tono: 'ok', n: n('atendiendo') },
                { clave: 'desconexion', rotulo: 'Desconexión', tono: 'alerta', n: n('desconexiones') },
                { clave: 'posible_abandono', rotulo: 'Posible abandono', tono: 'error', n: n('posibles_abandonos') },
                { clave: 'sin_modulo', rotulo: 'Sin módulo', tono: 'alerta', n: n('sin_modulo') },
            ];
            setInterval(() => { if (!document.hidden) this.refrescar(); }, 10000);
            document.addEventListener('visibilitychange', () => { if (!document.hidden) this.refrescar(); });
            window.addEventListener('supervision-refrescar', () => this.refrescar());
            window.addEventListener('asesores-actualizados', e => { this.asesores = e.detail; });
        },
        visibles() {
            const f = this.filtro;
            return this.d.asesores.filter(a => f === 'todos'
                || (f === 'jornada' && a.jornada) || (f === 'atendiendo' && a.atencion)
                || (f === 'pide_salir' && a.solicitud?.estado === 'pendiente')
                || (f === 'sin_modulo' && a.sin_modulo)
                || (a.incidencia && a.incidencia.nivel === f));
        },
        refrescar() {
            return fetch(ESTADO_URL, { headers: JSON_HEADERS, cache: 'no-store' })
                .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                .then(d => {
                    this.avisarNuevas(d);
                    this.d = d; this.error = false;
                    this.contadorMenu(d.resumen.solicitudes_pendientes || 0);
                    // El historial de hoy se mantiene al día; un día pasado no cambia.
                    if (this.evFecha !== this.hoy) return;
                    if (!this.evTipo && !this.evAsesor) this.eventos = d.eventos; else this.cargarEventos(true);
                })
                .catch(() => { this.error = true; });
        },
        cargarEventos(silencioso = false) {
            if (!this.evFecha || this.evFecha > this.hoy) this.evFecha = this.hoy;
            const p = new URLSearchParams({ fecha: this.evFecha, limite: 500 });
            if (this.evTipo) p.set('tipo', this.evTipo);
            if (this.evAsesor) p.set('user_id', this.evAsesor);
            if (!silencioso) this.evCargando = true;
            const pedido = p.toString();
            this.evPedido = pedido;
            fetch(EVENTOS_URL + '?' + p, { headers: JSON_HEADERS, cache: 'no-store' })
                .then(r => r.ok ? r.json() : Promise.reject())
                .then(d => { if (this.evPedido !== pedido) return; this.eventos = d.eventos; this.evResumen = d.resumen; })
                .catch(() => { this.error = true; })
                .finally(() => { if (this.evPedido === pedido) this.evCargando = false; });
        },
        moverDia(n) {
            const f = new Date(this.evFecha + 'T12:00:00');
            f.setDate(f.getDate() + n);
            const iso = f.getFullYear() + '-' + String(f.getMonth() + 1).padStart(2, '0') + '-' + String(f.getDate()).padStart(2, '0');
            if (iso > this.hoy) return;
            this.evFecha = iso;
            this.cargarEventos();
        },
        tituloHistorial() {
            if (this.evFecha === this.hoy) return 'Historial de hoy';
            const f = new Date(this.evFecha + 'T12:00:00');
            const texto = f.toLocaleDateString('es-CO', { weekday: 'long', day: 'numeric', month: 'long', year: f.getFullYear() !== new Date().getFullYear() ? 'numeric' : undefined });
            return 'Historial del ' + texto;
        },
        comoTermino(r) {
            if (r.sigue_en_servicio) return 'Sigue en servicio';
            const s = r.servicios[r.servicios.length - 1];
            if (!s) return '—';
            return ({ salida_autorizada: 'Cerró sesión con permiso', salida_sin_control: 'Cerró sesión',
                      fuera_horario: 'Cerró sesión fuera del horario de control',
                      liberacion_admin: 'Módulo liberado' + (s.cerrado_por ? ' por ' + s.cerrado_por : '') }[s.motivo_cierre] || 'Cerró')
                + (s.observacion ? ' · «' + s.observacion + '»' : '');
        },
        marcasDia(r) {
            const c = r.conteos, m = [];
            const n = (k, uno, varios) => c[k] === 1 ? uno : c[k] + ' ' + varios;
            if (r.servicios.length > 1) m.push({ t: r.servicios.length + ' servicios en el día', tono: 'neutro' });
            if (c.salidas_sin_permiso) m.push({ t: n('salidas_sin_permiso', '1 salida sin permiso', 'salidas sin permiso'), tono: 'error' });
            if (c.posibles_abandonos) m.push({ t: n('posibles_abandonos', '1 posible abandono', 'posibles abandonos'), tono: 'error' });
            if (c.desconexiones) m.push({ t: n('desconexiones', '1 desconexión', 'desconexiones'), tono: 'alerta' });
            if (c.sin_modulo) m.push({ t: n('sin_modulo', '1 vez sin módulo', 'veces sin módulo'), tono: 'alerta' });
            if (c.solicitudes) m.push({ t: n('solicitudes', '1 solicitud de salida', 'solicitudes de salida')
                + (c.aprobadas || c.rechazadas ? ' (' + [c.aprobadas ? c.aprobadas + ' aprobada' + (c.aprobadas > 1 ? 's' : '') : '', c.rechazadas ? c.rechazadas + ' rechazada' + (c.rechazadas > 1 ? 's' : '') : ''].filter(Boolean).join(', ') + ')' : ''), tono: 'info' });
            if (!m.length) m.push({ t: 'Sin incidencias', tono: 'ok' });
            return m;
        },
        tituloEvento(e) {
            const x = e.detalle || {};
            if (e.tipo === 'cierre') return { salida_autorizada: 'Cerró sesión con permiso', salida_sin_control: 'Cerró sesión',
                fuera_horario: 'Cerró sesión (fuera del horario de control)', liberacion_admin: 'Le liberaron el módulo' }[x.motivo] || 'Fin del servicio';
            if (e.tipo === 'inicio') return x.sin_modulo ? 'Inició sesión (aún sin módulo)' : 'Entró en servicio' + (e.modulo || x.caja ? ' en el módulo ' + (x.caja || e.modulo) : '');
            if (e.tipo === 'cambio_caja') return (x.caja_anterior_id ? 'Se pasó al módulo ' : 'Tomó el módulo ') + (x.caja || e.modulo || '');
            if (e.tipo === 'salida_caja') return 'Dejó el módulo' + (e.modulo ? ' ' + e.modulo : '');
            if (e.tipo === 'desconexion' && x.pestana_cerrada) return 'Cerró la pantalla del turnero';
            return this.tipos[e.tipo] || e.tipo;
        },
        resumenTiempos() {
            const t = this.d.ajustes?.tiempos;
            if (!t) return '';
            return 'Desconexión a los ' + t.desconexion + ' min · posible abandono a los ' + t.posible_abandono + ' min · sin módulo a los ' + t.sin_modulo + ' min.';
        },
        // El contador del menú (solicitudes pendientes) se pinta en el servidor; aquí se mantiene al día.
        contadorMenu(n) {
            const icono = document.querySelector('.riel__item[href$="/admin/supervision"] .riel__icono');
            if (!icono) return;
            let cuenta = icono.querySelector('.riel__cuenta');
            if (!n) { cuenta?.remove(); return; }
            if (!cuenta) { cuenta = document.createElement('span'); cuenta.className = 'riel__cuenta'; icono.appendChild(cuenta); }
            cuenta.textContent = n > 99 ? '99+' : n;
            cuenta.setAttribute('aria-label', n + ' pendientes');
        },
        pendientes() { return this.d.asesores.filter(a => a.solicitud?.estado === 'pendiente'); },
        // Aviso cuando llega una solicitud nueva entre refrescos
        avisarNuevas(d) {
            (d.asesores || []).filter(a => a.solicitud?.estado === 'pendiente' && !this.vistas.has(a.solicitud.id)).forEach(a => {
                this.vistas.add(a.solicitud.id);
                sileo.warning({ title: a.nombre + ' pide salir', description: a.solicitud.motivo || 'Sin motivo' });
            });
        },
        aprobar(a) {
            this.decidiendo = a.solicitud.id;
            decision(a.solicitud.id, 'aprobar', new FormData()).then(({ ok, datos }) => {
                this.decidiendo = null;
                if (ok) sileo.success({ title: 'Salida aprobada', description: a.nombre + ' ya puede cerrar sesión.' });
                else sileo.error({ title: 'No se pudo aprobar', description: datos.message || 'Inténtalo de nuevo.' });
                this.refrescar();
            });
        },
        detalleSalida(s) {
            if (s.estado === 'pendiente') return 'hace ' + this.duracion(s.minutos);
            if (s.estado === 'aprobada') {
                const min = s.vence ? Math.max(0, Math.ceil((new Date(s.vence) - Date.now()) / 60000)) : null;
                return (s.decidida_por || '') + (min !== null ? ' · vence en ' + min + ' min' : '');
            }
            if (s.estado === 'rechazada') return (s.decidida_por || '') + (s.observacion ? ' · «' + s.observacion + '»' : '');
            return '';
        },
        resumenControl() {
            const c = this.d.control;
            const n = c.controlados || 0;
            if (c.modalidad !== 'desactivado' && !n) return 'Ningún asesor bajo control: nadie pide permiso. Márcalos en «Control de salida».';
            if (c.modalidad === 'desactivado') return 'Desactivado: los asesores cierran sesión sin pedir permiso.';
            const quienes = ' · ' + n + (n === 1 ? ' asesor bajo control' : ' asesores bajo control');
            if (c.modalidad === 'permanente') return 'Permanente: se pide permiso a toda hora' + quienes + '.';
            const dias = c.dias.filter(x => x.activo);
            if (!dias.length) return 'Franja horaria sin días activos.';
            const iguales = dias.every(x => x.inicio === dias[0].inicio && x.fin === dias[0].fin);
            return 'Franja horaria: ' + (iguales
                ? dias.map(x => x.nombre.slice(0, 3)).join(', ') + ' de ' + dias[0].inicio + ' a ' + dias[0].fin
                : dias.map(x => x.nombre.slice(0, 3) + ' ' + x.inicio + '–' + x.fin).join(' · ')) + quienes + '.';
        },
        hora(iso) { return iso ? new Date(iso).toLocaleTimeString('es-CO', { hour: 'numeric', minute: '2-digit' }) : '—'; },
        duracion(min) {
            if (min === null || min === undefined) return '—';
            if (min < 1) return 'menos de 1 min';
            return min < 60 ? min + ' min' : Math.floor(min / 60) + ' h' + (min % 60 ? ' ' + (min % 60) + ' min' : '');
        },
        ultimaSenal(a) {
            const m = a.conexion.minutos_sin_actividad;
            return m === null ? 'Sin actividad registrada' : (m < 1 ? 'Activo ahora' : 'Última señal hace ' + this.duracion(m));
        },
        tonoEvento(e) {
            return { desconexion: 'alerta', posible_abandono: 'error', reconexion: 'ok', inicio: 'info', cierre: 'neutro',
                     solicitud_creada: 'alerta', solicitud_aprobada: 'ok', solicitud_rechazada: 'error', salida_bloqueada: 'error',
                     sin_modulo: 'alerta', control_activado: 'info' }[e.tipo] || 'neutro';
        },
        detalleEvento(e) {
            const x = { ...(e.detalle || {}) }, partes = [];
            if (['inicio', 'cambio_caja', 'salida_caja'].includes(e.tipo)) delete x.caja;
            if (e.tipo === 'cierre') { delete x.motivo; if (x.duracion_minutos !== undefined) partes.push('estuvo ' + this.duracion(x.duracion_minutos) + ' en servicio'); }
            if (x.caja) partes.push('módulo ' + x.caja);
            else if (e.modulo && !['inicio', 'cambio_caja', 'salida_caja'].includes(e.tipo)) partes.push('módulo ' + e.modulo);
            if (x.minutos_sin_modulo !== undefined) partes.push(this.duracion(x.minutos_sin_modulo) + ' sin tomar módulo');
            if (x.minutos_ausente !== undefined) partes.push('ausente ' + this.duracion(x.minutos_ausente));
            if (x.minutos_sin_actividad !== undefined && !x.pestana_cerrada) partes.push(this.duracion(x.minutos_sin_actividad) + ' sin actividad');
            if (x.pestana_cerrada && e.tipo !== 'desconexion') partes.push('cerró la pestaña');
            if (x.salida_sin_permiso) partes.push('salida sin permiso');
            if (x.razon) partes.push(x.razon);
            if (e.tipo.startsWith('solicitud_') && x.motivo && !['asesor', 'fuera_horario', 'sin_control', 'servicio_cerrado'].includes(x.motivo)) { partes.push('«' + x.motivo + '»'); delete x.motivo; }
            if (x.clasificacion === 'abandono') partes.push('abandono confirmado');
            if (x.motivo) partes.push({ salida_sin_control: 'cerró sesión', liberacion_admin: 'módulo liberado', salida_autorizada: 'salida autorizada', fuera_horario: 'fuera de horario' }[x.motivo] || x.motivo);
            if (x.observacion) partes.push('«' + x.observacion + '»');
            if (e.actor) partes.push('por ' + e.actor);
            return partes.join(' · ');
        },
    }));

    Alpine.data('liberarModulo', () => ({
        abierto: false, a: null, motivo: '', clasificacion: 'otro', error: '', trabajando: false,
        abrir(a) {
            Object.assign(this, { a, motivo: '', clasificacion: a.incidencia && a.incidencia.nivel === 'posible_abandono' ? 'abandono' : 'otro', error: '', trabajando: false, abierto: true });
            this.$nextTick(() => this.$refs.motivo.focus());
        },
        cerrar() { if (!this.trabajando) this.abierto = false; },
        confirmar() {
            if (this.trabajando || this.motivo.trim().length < 5) return;
            this.trabajando = true; this.error = '';
            const cuerpo = new FormData();
            cuerpo.append('motivo', this.motivo.trim());
            cuerpo.append('clasificacion', this.clasificacion);
            fetch(LIBERAR_URL(this.a.jornada.id), { method: 'POST', body: cuerpo, headers: { ...JSON_HEADERS, 'X-CSRF-TOKEN': TOKEN() } })
                .then(async r => ({ ok: r.ok, estado: r.status, datos: await r.json().catch(() => ({})) }))
                .then(({ ok, estado, datos }) => {
                    this.trabajando = false;
                    if (!ok) {
                        this.error = estado === 419 ? 'La sesión expiró. Recarga la página e inténtalo de nuevo.'
                            : (datos.errors ? Object.values(datos.errors)[0][0] : (datos.message || 'No se pudo liberar el módulo.'));
                        if (estado === 409) window.dispatchEvent(new CustomEvent('supervision-refrescar'));
                        return;
                    }
                    this.abierto = false;
                    sileo.success({ title: 'Módulo liberado', description: datos.message
                        + (datos.turno_en_atencion ? ' El turno ' + datos.turno_en_atencion + ' sigue en atención.' : '') });
                    window.dispatchEvent(new CustomEvent('supervision-refrescar'));
                })
                .catch(() => { this.trabajando = false; this.error = 'No hay conexión con el servidor. Inténtalo de nuevo.'; });
        },
    }));
});
</script>

@push('estilos')
<style>
/* ===== Supervisión (Fase 2): mismas piezas del panel (superficie, tabla-panel, estado-chip, filtros-rapidos). ===== */
.sup-vista { display: flex; flex-direction: column; gap: 1rem; min-width: 0; font-variant-numeric: tabular-nums; }
.envoltorio-modal { display: contents; }
.sup-cabeza { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem 1rem; padding: .875rem 1rem .5rem; }
.sup-hora { margin: 0; font-size: .8125rem; }
.sup-filtros { display: flex; flex-wrap: wrap; gap: .5rem; }
.sup-filtros .campo { width: 13rem; min-width: 0; }
.sup-cabeza__lado { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .875rem; }
.sup-titulo-dia { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1rem; }
.sup-cabeza--historial .sup-filtros { flex-wrap: nowrap; }
@media (max-width: 640px) { .sup-cabeza--historial .sup-filtros { flex-wrap: wrap; } .sup-filtros .campo { width: 100%; } }
.sup-marca-control { display: inline-block; margin-left: .375rem; padding: .0625rem .4375rem; border-radius: 9999px; font-size: .6875rem; font-weight: 600;
                     vertical-align: .0625rem; color: #78350f; background: #fef3c7; border: 1px solid #fcd34d; }
.sup-control-lista { margin: 0; padding: 0; list-style: none; max-height: 22rem; overflow-y: auto; border: 1px solid var(--linea); border-radius: .75rem; }
.sup-control-lista li { border-top: 1px solid var(--linea); }
.sup-control-lista li:first-child { border-top: 0; }
.sup-control-lista label { display: flex; align-items: center; gap: .625rem; padding: .5rem .75rem; cursor: pointer; font-size: .875rem; }
.sup-control-lista label:hover { background: var(--superficie-suave, #f8fafc); }

/* relative: el texto oculto (.sr-only, absoluto) queda dentro del desplazamiento y no ensancha la página */
.sup-vista .overflow-x-auto { position: relative; }
.tabla-sup { min-width: 60rem; }
.tabla-sup td { vertical-align: top; padding-top: .625rem; padding-bottom: .625rem; }
.tabla-sup td:not(:first-child) { white-space: nowrap; }
.tabla-sup td:first-child { min-width: 11rem; }
.tabla-sup .estado-chip { white-space: nowrap; }
.sup-nombre, .sup-fuerte { display: block; font-weight: 600; color: var(--tinta); }
.sup-sub { display: block; font-size: .75rem; line-height: 1.35; color: var(--tinta-suave); }
.sup-con { display: inline-flex; align-items: center; gap: .4375rem; font-weight: 550; color: var(--tinta); }
.sup-acciones { text-align: right; white-space: nowrap; }
.btn-chico { height: 2.25rem; padding: 0 .75rem; font-size: .8125rem; }
/* La fila con incidencia se marca con una línea a la izquierda (además del chip escrito: no solo color) */
.fila-sup--desconexion > td:first-child { box-shadow: inset 3px 0 0 var(--alerta, #d97706); }
.fila-sup--posible_abandono > td:first-child { box-shadow: inset 3px 0 0 var(--error); }
.tabla-sup .fila-aviso td { padding: 0; }

.sup-control__acciones { display: flex; flex-wrap: wrap; gap: .5rem; }
.sup-control__texto > p.texto-mudo { margin-top: .25rem; font-size: .8125rem; }
.sup-dia { display: flex; align-items: center; gap: .25rem; }
.sup-dia .campo { min-width: 0; width: 10.5rem; }
.sup-dia .accion-icono:disabled { opacity: .35; cursor: not-allowed; }
.sup-dia-resumen { margin: 0 1rem .75rem; padding: .875rem 1rem; border: 1px solid var(--linea); border-radius: .875rem; background: var(--superficie-suave, #f8fafc); }
.sup-cifras { display: grid; grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); gap: .75rem 1.25rem; margin: 0; }
.sup-cifras dt { font-size: .75rem; color: var(--tinta-suave); }
.sup-cifras dd { margin: .125rem 0 0; font-weight: 650; color: var(--tinta); }
.sup-marcas { display: flex; flex-wrap: wrap; gap: .375rem; margin: .75rem 0 0; padding: 0; list-style: none; }
.sup-cargando { margin: 0 1rem .5rem; font-size: .8125rem; }
/* Línea de tiempo: hora, punto de color (con el texto del evento: no solo color) y qué pasó */
.sup-linea { margin: 0; padding: 0 1rem .75rem; list-style: none; max-height: 32rem; overflow-y: auto; transition: opacity .15s; }
.sup-linea.is-cargando { opacity: .5; }
.sup-paso { position: relative; display: grid; grid-template-columns: 4.75rem 1rem 1fr; align-items: start; column-gap: .625rem; padding: .5rem 0; font-size: .875rem; }
.sup-paso::before { content: ''; position: absolute; left: calc(4.75rem + .625rem + .5rem - 1px); top: 0; bottom: 0; width: 2px; background: var(--linea); }
.sup-paso:first-child::before { top: 1rem; }
.sup-paso:has(+ .vacio)::before { bottom: calc(100% - 1rem); }
.sup-paso__hora { color: var(--tinta-suave); padding-top: .0625rem; }
.sup-paso__punto { position: relative; z-index: 1; width: .75rem; height: .75rem; margin: .25rem auto 0; border-radius: 9999px; background: var(--tinta-suave); box-shadow: 0 0 0 3px var(--superficie, #fff); }
.sup-paso--ok .sup-paso__punto { background: var(--ok, #16a34a); }
.sup-paso--info .sup-paso__punto { background: var(--info, #064b9e); }
.sup-paso--alerta .sup-paso__punto { background: var(--alerta, #d97706); }
.sup-paso--error .sup-paso__punto { background: var(--error, #dc2626); }
.sup-paso--neutro .sup-paso__punto { background: #9ca3af; }
.sup-paso__texto { min-width: 0; color: var(--tinta); }
.sup-paso__titulo { display: flex; flex-wrap: wrap; align-items: baseline; gap: .25rem .5rem; }
.sup-paso__quien { font-size: .8125rem; color: var(--tinta-suave); }
.sup-tiempos { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: .75rem 1rem; }
.sup-tiempo { display: flex; align-items: center; gap: .5rem; font-size: .875rem; color: var(--tinta-suave); }
.sup-tiempo .campo { width: 6rem; }
.sup-eventos { margin: 0; padding: 0 1rem .75rem; list-style: none; max-height: 26rem; overflow-y: auto; }
.sup-evento { display: flex; align-items: baseline; gap: .625rem; padding: .5rem 0; border-top: 1px solid var(--linea); font-size: .875rem; }
.sup-evento:first-child { border-top: 0; }
.sup-evento__hora { flex: none; width: 4.75rem; color: var(--tinta-suave); font-variant-numeric: tabular-nums; }
.sup-evento .punto { flex: none; align-self: center; }
.sup-evento__texto { min-width: 0; color: var(--tinta); }
.sup-control { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem 1rem; padding: .875rem 1rem; }
.sup-control__texto p { margin: .375rem 0 0; display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; font-size: .875rem; }
.sup-pendientes { margin: 0; padding: 0 1rem .75rem; list-style: none; }
.sup-pendiente { display: flex; align-items: center; gap: .75rem; padding: .625rem 0; border-top: 1px solid var(--linea); }
.sup-pendiente:first-child { border-top: 0; }
.sup-pendiente__texto { flex: 1 1 auto; min-width: 0; }
.sup-pendiente__acciones { display: flex; gap: .5rem; flex: none; }
.tabla-horario { width: 100%; border-collapse: collapse; font-size: .875rem; }
.tabla-horario th { text-align: left; font-weight: 600; color: var(--tinta-suave); padding: .25rem .5rem; }
.tabla-horario td { padding: .25rem .5rem; }
.tabla-horario .campo { height: 2.25rem; }
.tabla-horario .campo:disabled { opacity: .45; }
/* Las opciones de un solo valor se ven redondas (la pieza .casilla del layout es cuadrada, de casilla de verificación) */
.sup-vista input[type="radio"].casilla { border-radius: 9999px; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; }
</style>
@endpush
@endsection
