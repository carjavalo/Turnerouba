{{-- Permiso para salir (supervisión). Se incluye en las pantallas del asesor (elegir módulo y llamado de turnos).

     · La salida se pide SOLO desde «Cerrar Sesión» (pantalla de elegir módulo), con motivo rápido opcional.
     · Banner superior oculto mientras no haya solicitud; aparece solo para mostrar su estado y cambia solo:
       ámbar (esperando, puede seguir trabajando) → verde (aprobada, con «Cerrar sesión») / rojo (rechazada, con la
       observación) / gris (venció sin usarse). Rojo y gris se cierran con «Entendido».
     · Latido: consulta su estado cada 15 s (5 s mientras espera). Eso marca al asesor como conectado al instante.
     · Al cerrar la pestaña avisa al servidor (sendBeacon): la desconexión se registra en ~20 s, no en minutos.
     · Si se exige permiso y no tiene uno aprobado, el navegador pregunta antes de cerrar la pestaña (el texto lo pone
       el navegador; ningún navegador deja bloquear el cierre ni personalizar el mensaje).
     · «Cerrar Sesión» de la pantalla de elegir módulo dispara 'pedir-salida'.
     El servidor decide siempre (AuthController::logout + SalidaService::salir); esto solo lo muestra. --}}
<style>
    [x-cloak] { display: none !important; }
    .bs { position: fixed; inset: 0 0 auto 0; z-index: 45; height: 52px; display: flex; align-items: center; gap: .875rem;
          padding: 0 1.25rem; border-bottom: 1px solid; font-family: inherit; transition: background-color .3s, border-color .3s; }
    .bs__punto { width: .625rem; height: .625rem; border-radius: 9999px; flex: none; }
    .bs__texto { min-width: 0; flex: 1 1 auto; display: flex; align-items: baseline; gap: .625rem; overflow: hidden; white-space: nowrap; margin: 0; }
    .bs__titulo { font-size: .9rem; font-weight: 700; }
    .bs__sub { font-size: .8125rem; overflow: hidden; text-overflow: ellipsis; opacity: .9; }
    .bs__acciones { display: flex; gap: .5rem; flex: none; }
    .bs__btn { height: 2.125rem; padding: 0 .9rem; border-radius: 9999px; font-size: .8125rem; font-weight: 600; border: 1px solid transparent;
               cursor: pointer; transition: filter .15s, background-color .15s; }
    .bs__btn:disabled { opacity: .5; cursor: not-allowed; }
    .bs__btn--lleno { color: #fff; }
    .bs__btn--lleno:not(:disabled):hover { filter: brightness(.92); }
    .bs__btn--borde { background: transparent; }
    .bs__btn--borde:not(:disabled):hover { background: rgba(255,255,255,.6); }
    .bs__btn:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
    /* Tonos: azul informa, ámbar espera, verde adelante, rojo alto, gris inactivo */
    .bs--libre     { background: #f1f6fd; border-color: #cfe0f7; color: #0b3a75; } .bs--libre .bs__punto { background: #064b9e; }
    .bs--libre .bs__btn--lleno { background: #064b9e; }
    .bs--pendiente { background: #fffbeb; border-color: #fcd34d; color: #78350f; } .bs--pendiente .bs__punto { background: #f59e0b; animation: bs-latido 1.6s ease-in-out infinite; }
    .bs--pendiente .bs__btn--borde { border-color: #f5c66b; color: #78350f; }
    .bs--aprobada  { background: #ecfdf3; border-color: #86efac; color: #14532d; } .bs--aprobada .bs__punto { background: #16a34a; }
    .bs--aprobada .bs__btn--lleno { background: #15803d; }
    .bs--rechazada { background: #fef2f2; border-color: #fca5a5; color: #7f1d1d; } .bs--rechazada .bs__punto { background: #dc2626; }
    .bs--rechazada .bs__btn--lleno { background: #b91c1c; } .bs--rechazada .bs__btn--borde { border-color: #f3a5a5; color: #7f1d1d; }
    .bs--vencida   { background: #f3f4f6; border-color: #d1d5db; color: #374151; } .bs--vencida .bs__punto { background: #9ca3af; }
    .bs--vencida .bs__btn--lleno { background: #064b9e; } .bs--vencida .bs__btn--borde { border-color: #c4c8cf; color: #374151; }
    .bs--resaltar { animation: bs-resaltar .9s ease-in-out 2; }
    @keyframes bs-latido { 50% { opacity: .35; } }
    @keyframes bs-resaltar { 50% { filter: brightness(.9) saturate(1.4); } }
    @media (prefers-reduced-motion: reduce) { .bs__punto, .bs--resaltar { animation: none !important; } }
    @media (max-width: 640px) { .bs__sub { display: none; } }
    /* La página se corre hacia abajo mientras el banner está visible */
    body { padding-top: var(--banner-salida, 0px); }
</style>

<div x-data="permisoSalida()" @pedir-salida.window="pedir()" @keydown.escape.window="cerrarModal()">
    {{-- Banner --}}
    <div class="bs" :class="['bs--' + vista, resaltado ? 'bs--resaltar' : '']" x-show="visible()" x-cloak role="region" aria-label="Permiso para salir">
        <span class="bs__punto" aria-hidden="true"></span>
        <p class="bs__texto" role="status" aria-live="polite">
            <span class="bs__titulo" x-text="titulo()"></span>
            <span class="bs__sub" x-text="subtitulo()"></span>
        </p>
        <div class="bs__acciones">
            <template x-if="vista === 'pendiente'">
                <button type="button" class="bs__btn bs__btn--borde" :disabled="trabajando" @click="retirar()">Retirar solicitud</button>
            </template>
            <template x-if="vista === 'aprobada'">
                <button type="button" class="bs__btn bs__btn--lleno" :disabled="!!d.turno_en_atencion" @click="salir()"
                        :title="d.turno_en_atencion ? 'Termina o aplaza el turno ' + d.turno_en_atencion + ' para salir' : ''">Cerrar sesión</button>
            </template>
            <template x-if="vista === 'rechazada' || vista === 'vencida'">
                <button type="button" class="bs__btn bs__btn--borde" @click="entendido()">Entendido</button>
            </template>
        </div>
    </div>

    {{-- Pedir permiso: motivo rápido opcional --}}
    <div x-show="modal" x-cloak x-transition.opacity class="fixed inset-0 z-50 flex items-center justify-center p-4"
         style="background: rgba(4, 43, 89, .45);" @click.self="cerrarModal()">
        <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl" role="dialog" aria-modal="true" aria-labelledby="t-permiso-salida">
            <div class="flex items-start justify-between gap-4">
                <h2 id="t-permiso-salida" class="text-lg font-bold" style="color: #064b9e;">Solicitar salida</h2>
                <button type="button" class="rounded-lg p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-600" aria-label="Cerrar" @click="cerrarModal()">
                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                </button>
            </div>
            <p class="mt-2 text-sm text-gray-600">Un administrador debe aprobarla. Puedes seguir trabajando mientras tanto: verás la respuesta arriba.</p>

            <div class="mt-4 space-y-3">
                <p class="text-sm text-gray-600">Motivo (opcional)</p>
                <div class="flex flex-wrap gap-2">
                    <template x-for="m in MOTIVOS" :key="m">
                        <button type="button" class="rounded-full border px-3 py-1 text-sm"
                                :style="motivo === m ? 'border-color:#064b9e;background:#e6f0ff;color:#064b9e;font-weight:600' : 'border-color:#e5e7eb;color:#374151'"
                                :aria-pressed="String(motivo === m)" @click="motivo = (motivo === m ? '' : m)" x-text="m"></button>
                    </template>
                </div>
                <input type="text" maxlength="200" x-model="motivo" x-ref="motivo" placeholder="O escribe uno corto" @keydown.enter.prevent="solicitar()"
                       class="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm focus:outline-none" style="outline-color:#064b9e">
            </div>

            <p class="mt-3 rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700" role="alert" x-show="error" x-text="error"></p>

            <div class="mt-6 flex justify-end gap-2">
                <button type="button" class="rounded-full border border-gray-200 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50" @click="cerrarModal()">Cancelar</button>
                <button type="button" class="rounded-full px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" style="background:#064b9e"
                        :disabled="trabajando" @click="solicitar()" x-text="trabajando ? 'Enviando…' : 'Enviar solicitud'"></button>
            </div>
        </div>
    </div>

    <form id="salida-logout-form" action="{{ route('logout') }}" method="POST" style="display:none">@csrf</form>
</div>

<script>
function permisoSalida() {
    const URL_ESTADO = @json(route('asesor.salida.estado'));
    const URL_CIERRE = @json(route('asesor.salida.cierre'));
    const TOKEN = @json(csrf_token());
    const H = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    return {
        d: { en_servicio: false, requiere_permiso: false, solicitud: null, turno_en_atencion: null },
        vista: 'libre', modal: false, motivo: '', error: '', trabajando: false, resaltado: false,
        temporizador: null, navInterna: 0, ultimoEstado: null,
        MOTIVOS: ['Fin de mi turno', 'Almuerzo', 'Pausa activa', 'Diligencia', 'Salud'],

        init() {
            // Clic o envío de formulario dentro de la página = navegación propia (no es cerrar la pestaña).
            document.addEventListener('click', () => { this.navInterna = Date.now(); }, true);
            document.addEventListener('submit', () => { this.navInterna = Date.now(); }, true);
            window.addEventListener('beforeunload', e => {
                if (this.d.requiere_permiso && this.d.solicitud?.estado !== 'aprobada' && !this.interna()) {
                    e.preventDefault();
                    e.returnValue = 'Para salir en este horario necesitas permiso. Usa «Solicitar salida».';
                }
            });
            window.addEventListener('pagehide', () => {
                if (this.d.en_servicio && !this.interna()) {
                    const f = new FormData(); f.append('_token', TOKEN);
                    navigator.sendBeacon(URL_CIERRE, f);
                }
            });
            this.consultar();
        },
        interna() { return Date.now() - this.navInterna < 1500; },

        // Solo con una solicitud que mostrar (pendiente, aprobada, o rechazada/vencida sin «Entendido»)
        visible() { return !!this.d.requiere_permiso && this.vista !== 'libre'; },
        ajustarAlto() {
            document.documentElement.style.setProperty('--banner-salida', this.visible() ? '52px' : '0px');
        },

        consultar() {
            clearTimeout(this.temporizador);
            return fetch(URL_ESTADO, { headers: H, cache: 'no-store' })
                .then(r => {
                    if (r.status === 401 || r.status === 419 || r.redirected) { this.navInterna = Date.now(); location.reload(); throw 0; }
                    return r.json();
                })
                .then(d => { this.aplicar(d); return true; })
                .catch(() => false)
                .finally(() => {
                    // Latido: 5 s mientras espera respuesta, 15 s el resto del tiempo
                    const ms = this.d.solicitud?.estado === 'pendiente' ? 5000 : 15000;
                    this.temporizador = setTimeout(() => this.consultar(), ms);
                });
        },
        aplicar(d) {
            this.d = d;
            const s = d.solicitud, e = s?.estado;
            let vista = ['pendiente', 'aprobada', 'rechazada', 'vencida'].includes(e) ? e : 'libre';
            if ((vista === 'rechazada' || vista === 'vencida') && localStorage.getItem('salida-vista-' + s.id)) vista = 'libre';
            // Llamar la atención cuando llega una respuesta (no en la primera carga)
            const clave = s ? s.id + ':' + e : '';
            if (this.ultimoEstado !== null && clave !== this.ultimoEstado && ['aprobada', 'rechazada', 'vencida'].includes(e)) this.resaltar();
            this.ultimoEstado = clave;
            this.vista = vista;
            this.ajustarAlto();
        },
        resaltar() { this.resaltado = false; this.$nextTick(() => { this.resaltado = true; setTimeout(() => this.resaltado = false, 1900); }); },

        // «Cerrar Sesión» de la pantalla de elegir módulo
        pedir() {
            this.consultar().then(ok => {
                if (!ok) { this.abrirModal(); this.error = 'No hay conexión con el servidor. Inténtalo de nuevo.'; return; }
                if (!this.d.requiere_permiso || this.d.solicitud?.estado === 'aprobada') { this.salir(); return; }
                if (this.d.solicitud?.estado === 'pendiente') { this.resaltar(); return; }
                this.abrirModal();
            });
        },
        abrirModal() { this.error = ''; this.motivo = ''; this.modal = true; this.$nextTick(() => this.$refs.motivo?.focus()); },
        cerrarModal() { if (!this.trabajando) this.modal = false; },
        entendido() { if (this.d.solicitud) localStorage.setItem('salida-vista-' + this.d.solicitud.id, '1'); this.vista = 'libre'; this.ajustarAlto(); },

        enviar(metodo, cuerpo) {
            this.trabajando = true; this.error = '';
            return fetch(URL_ESTADO, { method: metodo, body: cuerpo, headers: { ...H, 'X-CSRF-TOKEN': TOKEN } })
                .then(async r => ({ ok: r.ok, datos: await r.json().catch(() => ({})) }))
                .then(({ ok, datos }) => {
                    this.trabajando = false;
                    if (!ok) { this.error = datos.message || (datos.errors ? Object.values(datos.errors)[0][0] : 'No se pudo enviar.'); this.consultar(); return false; }
                    this.aplicar(datos); this.consultar();
                    return true;
                })
                .catch(() => { this.trabajando = false; this.error = 'No hay conexión con el servidor. Inténtalo de nuevo.'; return false; });
        },
        solicitar() {
            if (this.trabajando) return;
            const f = new FormData(); f.append('motivo', this.motivo.trim());
            this.enviar('POST', f).then(ok => { if (ok) this.modal = false; });
        },
        retirar() { this.enviar('DELETE'); },
        salir() { this.navInterna = Date.now(); document.getElementById('salida-logout-form').submit(); },

        titulo() {
            const s = this.d.solicitud || {};
            return {
                libre: 'Horario con permiso de salida',
                pendiente: 'Solicitud de salida enviada',
                aprobada: 'Salida aprobada' + (s.decidida_por ? ' por ' + s.decidida_por : ''),
                rechazada: 'Salida rechazada' + (s.decidida_por ? ' por ' + s.decidida_por : ''),
                vencida: 'Tu permiso de salida venció',
            }[this.vista];
        },
        subtitulo() {
            const s = this.d.solicitud || {};
            if (this.vista === 'pendiente') return 'Esperando aprobación' + (s.motivo ? ' · ' + s.motivo : '') + ' · puedes seguir trabajando';
            if (this.vista === 'aprobada') {
                if (this.d.turno_en_atencion) return 'Termina o aplaza el turno ' + this.d.turno_en_atencion + ' y cierra sesión';
                const min = s.vence ? Math.max(0, Math.ceil((new Date(s.vence) - Date.now()) / 60000)) : null;
                return 'Cierra sesión cuando termines' + (min !== null ? ' · vence en ' + min + ' min' : '') + (s.observacion ? ' · «' + s.observacion + '»' : '');
            }
            if (this.vista === 'rechazada') return s.observacion ? '«' + s.observacion + '»' : 'Sin observación';
            if (this.vista === 'vencida') return 'No cerraste sesión a tiempo. Si aún necesitas salir, pídelo de nuevo desde «Cerrar Sesión».';
            return '';
        },
    };
}
</script>
