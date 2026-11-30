<script setup lang="ts">
    import { computed, onMounted, ref } from 'vue'
    import api from '@/lib/axios'

    /*
     * Adónde manda el bot a los interesados: el WhatsApp del negocio.
     *
     * Es la salida de todo el flujo de Instagram. Los botones "Mandarlo a
     * WhatsApp" responden con un enlace wa.me con el tema ya escrito ("me
     * interesa: Curso Valencia"), y el caso pasa a Interesado en el tablero.
     */
    type Ajustes = {
        whatsapp_number: string | null
        whatsapp_intro: string | null
        whatsapp_text: string | null
        ready: boolean
        example_link: string | null
    }

    const ajustes = ref<Ajustes | null>(null)
    const derivados = ref(0)
    const form = ref({ whatsapp_number: '', whatsapp_intro: '', whatsapp_text: '' })
    const cargando = ref(false)
    const guardando = ref(false)
    const error = ref<string | null>(null)
    const guardado = ref(false)

    const aplicar = (data: { settings: Ajustes; stats: { derived_total: number } }): void => {
        ajustes.value = data.settings
        derivados.value = data.stats?.derived_total ?? 0
        form.value = {
            whatsapp_number: data.settings.whatsapp_number ?? '',
            whatsapp_intro: data.settings.whatsapp_intro ?? '',
            whatsapp_text: data.settings.whatsapp_text ?? '',
        }
    }

    const cargar = async (): Promise<void> => {
        cargando.value = true

        try {
            const { data } = await api.get('/instagram/bot-settings')
            aplicar(data)
        } catch {
            error.value = 'No se pudo cargar la configuración de WhatsApp.'
        } finally {
            cargando.value = false
        }
    }

    const guardar = async (): Promise<void> => {
        guardando.value = true
        error.value = null
        guardado.value = false

        try {
            const { data } = await api.patch('/instagram/bot-settings', form.value)
            aplicar(data)
            guardado.value = true
            window.setTimeout(() => (guardado.value = false), 2500)
        } catch (e: unknown) {
            const respuesta = (e as { response?: { data?: { message?: string } } })?.response?.data
            error.value = respuesta?.message ?? 'No se pudo guardar.'
        } finally {
            guardando.value = false
        }
    }

    /** El número como lo lee una persona: +58 424 4549563. */
    const numeroLegible = computed(() => {
        const n = ajustes.value?.whatsapp_number
        if (!n) return ''

        return n.startsWith('58') ? `+58 ${n.slice(2, 5)} ${n.slice(5)}` : `+${n}`
    })

    onMounted(cargar)
</script>

<template>
    <section class="w-full max-w-3xl flex flex-col gap-3">
        <div class="flex items-end justify-between gap-4">
            <div>
                <h2 class="font-primary text-xl text-primary">WhatsApp para inscripciones</h2>
                <p class="text-xs text-primary/50 mt-0.5">
                    Adónde manda el bot a quien quiere inscribirse. Los botones «Mandarlo a WhatsApp»
                    usan este número.
                </p>
            </div>
            <p v-if="ajustes?.ready" class="text-right shrink-0">
                <span class="block font-primary text-2xl text-primary leading-none">{{ derivados }}</span>
                <span class="text-[10px] uppercase tracking-widest text-primary/45">derivados</span>
            </p>
        </div>

        <p v-if="cargando && !ajustes" class="glass-card p-4 text-sm text-primary/40">Cargando...</p>

        <form v-else class="glass-card p-4 flex flex-col gap-3" @submit.prevent="guardar">
            <label class="flex flex-col gap-1">
                <span class="text-[11px] font-semibold text-primary/60">Número de WhatsApp</span>
                <input
                    v-model="form.whatsapp_number"
                    type="tel"
                    placeholder="0424-4549563"
                    class="input-group text-sm py-2 px-3 w-full sm:w-64"
                >
                <span class="text-[10px] text-primary/40">
                    Escríbelo como quieras: se guarda en el formato que pide WhatsApp.
                    <span v-if="ajustes?.ready">Hoy: <strong>{{ numeroLegible }}</strong></span>
                </span>
            </label>

            <label class="flex flex-col gap-1">
                <span class="text-[11px] font-semibold text-primary/60">Mensaje que acompaña al enlace en Instagram</span>
                <input
                    v-model="form.whatsapp_intro"
                    type="text"
                    maxlength="500"
                    class="input-group text-sm py-2 px-3 w-full"
                >
            </label>

            <label class="flex flex-col gap-1">
                <span class="text-[11px] font-semibold text-primary/60">Lo que le llega escrito al abrir WhatsApp</span>
                <input
                    v-model="form.whatsapp_text"
                    type="text"
                    maxlength="500"
                    class="input-group text-sm py-2 px-3 w-full"
                >
                <span class="text-[10px] text-primary/40 leading-relaxed">
                    <code>{{ '{' + '{interes}' + '}' }}</code> se cambia por lo último que tocó la persona
                    (ej: «Curso Valencia»), así quien atiende el WhatsApp sabe de qué viene.
                </span>
            </label>

            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="submit"
                    :disabled="guardando"
                    class="btn-primary text-xs py-2 px-4 disabled:opacity-50 disabled:cursor-not-allowed"
                >
                    {{ guardando ? 'Guardando...' : 'Guardar' }}
                </button>
                <a
                    v-if="ajustes?.example_link"
                    :href="ajustes.example_link"
                    target="_blank"
                    rel="noopener"
                    class="text-xs font-semibold text-secondary underline"
                >Probar el enlace</a>
                <span v-if="guardado" class="text-xs text-green-700 font-semibold">Guardado</span>
                <span v-if="error" class="text-xs text-red-600">{{ error }}</span>
            </div>

            <p v-if="ajustes && !ajustes.ready" class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                Sin número, los botones de WhatsApp no pueden responder.
            </p>
        </form>
    </section>
</template>
