<script setup lang="ts">
    import { computed, ref, watch } from 'vue'
    import Check from '../../icons/icon.check.vue'
    import Alert from '../../icons/icon.alert.vue'
    import Info from '../../icons/icon.info.vue'
    import { useInstagramToken } from '@/hooks/useInstagramToken'

    /*
     * "¿El bot está funcionando?" — la primera pregunta de quien abre esta
     * pantalla, y la que antes no tenía respuesta: el 2026-11-02 el token de
     * Instagram se venció y durante cuatro semanas nada de lo configurado abajo
     * se envió, sin un solo aviso.
     *
     * Va ARRIBA de todo porque si el token no sirve, el resto de la pantalla
     * no importa: ninguna automatización puede enviar nada.
     *
     * El token se renueva solo (cron, dos veces al día). Lo único que no se
     * puede automatizar es el caso de un token YA vencido: Meta no deja
     * renovarlo y hay que generar otro a mano en su panel. Para eso está el
     * formulario.
     */
    const { token, caido, cargando, verificando, guardando, error, aviso, cargar, verificar, guardar } =
        useInstagramToken()

    cargar()

    const nuevoToken = ref('')
    const mostrarFormulario = ref(false)

    /** Con el bot caído, el formulario se muestra solo: es la única salida. */
    watch(caido, (valor) => {
        if (valor) mostrarFormulario.value = true
    }, { immediate: true })

    const enviar = async (): Promise<void> => {
        if (await guardar(nuevoToken.value)) {
            nuevoToken.value = ''
            mostrarFormulario.value = false
        }
    }

    const fecha = (iso: string | null): string => {
        if (!iso) return ''

        return new Date(iso).toLocaleDateString('es-VE', { day: 'numeric', month: 'long', year: 'numeric' })
    }

    const fechaHora = (iso: string | null): string => {
        if (!iso) return ''

        return new Date(iso).toLocaleString('es-VE', {
            day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit',
        })
    }

    /** Por qué está caído, en palabras del negocio. */
    const motivoCaida = computed((): string => {
        switch (token.value?.status) {
            case 'expired':
                return `El token de Instagram venció el ${fecha(token.value.expires_at)}.`
            case 'missing':
                return 'No hay ningún token de Instagram configurado.'
            default:
                return token.value?.error_at
                    ? `Meta rechazó el token de Instagram el ${fechaHora(token.value.error_at)}.`
                    : 'Meta rechazó el token de Instagram.'
        }
    })

    /** La línea de "todo bien", con el próximo vencimiento si se conoce. */
    const detalleRenovacion = computed((): string => {
        const t = token.value
        if (!t) return ''

        if (t.status === 'unverified') return 'Token del servidor, todavía sin verificar.'

        if (t.expires_at) return `Se renueva solo. Vence el ${fecha(t.expires_at)} si no se renovara.`

        return 'Se renueva solo a partir de mañana (Meta pide que tenga 24 h).'
    })
</script>

<template>
    <section class="w-full max-w-3xl flex flex-col gap-3">

        <p v-if="cargando && !token" class="glass-card p-4 text-sm text-primary/40">
            Revisando el estado del bot...
        </p>

        <!-- Caído: es lo único que importa en esta pantalla hasta arreglarlo -->
        <div
            v-else-if="caido"
            class="rounded-2xl border-2 border-red-300 bg-red-50 p-5 flex flex-col gap-4"
        >
            <div class="flex items-start gap-3">
                <Alert class="text-red-600 text-xl shrink-0 mt-0.5" />
                <div class="flex flex-col gap-1">
                    <h2 class="font-primary text-xl text-red-800">El bot de Instagram está apagado</h2>
                    <p class="text-sm text-red-900 leading-relaxed">
                        {{ motivoCaida }}
                        Mientras no se cambie, <strong>nada sale por Instagram</strong>: ni las
                        respuestas automáticas, ni las de los botones, ni el DM a quien comenta,
                        ni lo que escriben los agentes desde el chat.
                    </p>
                    <p
                        v-if="token?.error"
                        class="text-[11px] text-red-700/80 font-mono bg-red-100/70 rounded-lg px-2 py-1 mt-1 break-words"
                    >
                        Meta dice: {{ token.error }}
                    </p>
                </div>
            </div>

            <!-- Colores fijos (rojo) y no los del tema: la tarjeta es clara en
                 los dos modos, y con text-primary el modo oscuro pintaba texto
                 claro sobre fondo claro. -->
            <div class="bg-red-100/70 rounded-xl p-4 flex flex-col gap-3">
                <p class="text-xs font-bold text-red-900">Cómo volver a encenderlo (5 minutos):</p>
                <ol class="text-xs text-red-900/85 leading-relaxed list-decimal pl-4 flex flex-col gap-1">
                    <li>
                        Entra a
                        <a href="https://developers.facebook.com/apps/" target="_blank" rel="noopener"
                           class="text-red-700 font-semibold underline">developers.facebook.com/apps</a>
                        y abre la app <strong>Reino Aromas-IG</strong>.
                    </li>
                    <li>
                        En el menú de la izquierda: <strong>Instagram</strong> →
                        <strong>Configuración de la API con inicio de sesión de Instagram</strong>
                        <span class="text-red-900/60">(en inglés: "API setup with Instagram login")</span>.
                    </li>
                    <li>
                        En <strong>Generar tokens de acceso</strong>, toca <strong>Generar token</strong>
                        junto a <strong>@reinoaromas</strong> e inicia sesión con esa cuenta.
                    </li>
                    <li>Copia el token completo y pégalo acá abajo.</li>
                </ol>
            </div>
        </div>

        <!-- Funcionando -->
        <div
            v-else-if="token"
            class="glass-card px-4 py-3 flex flex-col sm:flex-row sm:items-center gap-3"
        >
            <div class="flex items-start gap-2.5 flex-1 min-w-0">
                <span
                    class="w-8 h-8 rounded-full flex items-center justify-center shrink-0"
                    :class="token.status === 'unverified' ? 'bg-primary/8 text-primary/50' : 'bg-green-100 text-green-700'"
                >
                    <Check v-if="token.status !== 'unverified'" />
                    <Info v-else />
                </span>
                <div class="min-w-0">
                    <p class="text-sm font-semibold text-primary">
                        {{ token.status === 'unverified' ? 'Bot de Instagram configurado' : 'El bot de Instagram está funcionando' }}
                        <span v-if="token.account_username" class="font-normal text-primary/50">
                            · @{{ token.account_username }}
                        </span>
                    </p>
                    <p class="text-[11px] text-primary/50 leading-relaxed">
                        {{ detalleRenovacion }}
                        <span v-if="token.checked_at"> Última revisión: {{ fechaHora(token.checked_at) }}.</span>
                    </p>
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <button
                    @click="verificar"
                    :disabled="verificando"
                    class="text-[11px] font-bold uppercase tracking-widest px-3 py-2 rounded-xl border border-primary/15 text-primary/60 hover:bg-primary/5 hover:text-primary transition-colors disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer"
                >
                    {{ verificando ? 'Revisando...' : 'Revisar ahora' }}
                </button>
                <button
                    v-if="!mostrarFormulario"
                    @click="mostrarFormulario = true"
                    class="text-[11px] font-semibold text-primary/40 hover:text-primary px-2 py-2 transition-colors cursor-pointer"
                >Cambiar token</button>
            </div>
        </div>

        <!-- Avisos que no apagan el bot pero piden atención -->
        <div
            v-if="token && !caido && token.failing"
            class="px-4 py-3 rounded-xl bg-amber-50 border border-amber-200 flex items-start gap-2.5"
        >
            <Info class="text-amber-500 shrink-0 mt-0.5" />
            <p class="text-xs text-amber-900 leading-relaxed">
                <span class="font-bold">{{ token.failures?.last_hour }} envíos fallaron en la última hora</span>
                ({{ token.failures?.today }} hoy). El token funciona, así que la causa es otra: revisa
                los «últimos intentos» de Cuando escriben y Cuando comentan para ver qué dice Meta.
            </p>
        </div>

        <div
            v-if="token && !caido && token.status === 'expiring'"
            class="px-4 py-3 rounded-xl bg-amber-50 border border-amber-200 flex items-start gap-2.5"
        >
            <Info class="text-amber-500 shrink-0 mt-0.5" />
            <p class="text-xs text-amber-900 leading-relaxed">
                <span class="font-bold">El token vence en {{ token.days_left }} días</span>
                y la renovación automática no lo está logrando. Avísale al desarrollador antes del
                {{ fecha(token.expires_at) }}: después de esa fecha el bot se apaga.
            </p>
        </div>

        <div
            v-if="token && token.scheduler_ok === false"
            class="px-4 py-3 rounded-xl bg-amber-50 border border-amber-200 flex items-start gap-2.5"
        >
            <Info class="text-amber-500 shrink-0 mt-0.5" />
            <p class="text-xs text-amber-900 leading-relaxed">
                <span class="font-bold">La revisión automática no corre desde el {{ fechaHora(token.checked_at) }}.</span>
                Sin ella el token no se renueva solo. Avísale al desarrollador: el programador de
                tareas (cron) del servidor está parado.
            </p>
        </div>

        <!-- Pegar un token nuevo -->
        <form
            v-if="mostrarFormulario"
            @submit.prevent="enviar"
            class="glass-card p-4 flex flex-col gap-2"
        >
            <label class="flex flex-col gap-1">
                <span class="text-[11px] font-semibold text-primary/60">Token nuevo de Instagram</span>
                <textarea
                    v-model="nuevoToken"
                    rows="3"
                    autocomplete="off"
                    spellcheck="false"
                    placeholder="IGAA..."
                    class="input-group text-xs py-2 px-3 w-full font-mono resize-none break-all"
                />
                <span class="text-[10px] text-primary/40 leading-relaxed">
                    Se comprueba con Meta antes de guardarlo: si no sirve o es de otra cuenta, no
                    reemplaza al actual. Queda guardado cifrado y se renueva solo.
                </span>
            </label>

            <div class="flex items-center gap-2">
                <button
                    type="submit"
                    :disabled="guardando || nuevoToken.trim().length < 20"
                    class="btn-primary text-xs py-2 px-4 disabled:opacity-50 disabled:cursor-not-allowed"
                >
                    {{ guardando ? 'Comprobando con Meta...' : 'Guardar y encender el bot' }}
                </button>
                <button
                    v-if="!caido"
                    type="button"
                    @click="mostrarFormulario = false; nuevoToken = ''"
                    class="text-xs font-semibold text-primary/50 hover:text-primary px-3 py-2 rounded-xl hover:bg-primary/5 transition-colors cursor-pointer"
                >Cancelar</button>
            </div>
        </form>

        <p v-if="error" class="text-xs text-red-600">{{ error }}</p>
        <p v-if="aviso" class="text-xs text-green-700 font-semibold">{{ aviso }}</p>
    </section>
</template>
