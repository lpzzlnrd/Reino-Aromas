<script setup lang="ts">
    import { computed, onMounted, ref } from 'vue'
    import api from '@/lib/axios'
    import { useInstagramQuickReplyMenus } from '@/hooks/useInstagramQuickReplyMenus'

    /*
     * Seguimiento automático: un recordatorio a quien recibió la información y
     * no contestó, ANTES de que se cierre su ventana de 24 h.
     *
     * En Instagram, pasadas 24 h desde el último mensaje del cliente ya no se le
     * puede escribir. En prod (2026-11-30): 396 clientes recibieron respuesta y
     * solo 4 mostraron interés. Este recordatorio es la última oportunidad.
     *
     * Arranca apagado: manda mensajes solo, así que lo enciende el negocio
     * cuando revisó el texto.
     */
    type Ajustes = {
        followup_active: boolean
        followup_hours: number
        followup_text: string | null
        followup_menu_id: number | null
    }

    const { menus } = useInstagramQuickReplyMenus()
    const menusDisponibles = computed(() => menus.value.filter((m) => m.is_complete))

    const form = ref<Ajustes>({ followup_active: false, followup_hours: 20, followup_text: '', followup_menu_id: null })
    const stats = ref({ sent: 0, replied: 0 })
    const cargando = ref(false)
    const guardando = ref(false)
    const guardado = ref(false)
    const error = ref<string | null>(null)

    const HORAS = Array.from({ length: 19 }, (_, i) => i + 4) // 4..22

    const aplicar = (data: { settings: Ajustes; stats: { followup_sent_30d?: number; followup_replied_30d?: number } }) => {
        form.value = {
            followup_active: data.settings.followup_active,
            followup_hours: data.settings.followup_hours ?? 20,
            followup_text: data.settings.followup_text ?? '',
            followup_menu_id: data.settings.followup_menu_id,
        }
        stats.value = { sent: data.stats.followup_sent_30d ?? 0, replied: data.stats.followup_replied_30d ?? 0 }
    }

    const cargar = async (): Promise<void> => {
        cargando.value = true

        try {
            const { data } = await api.get('/instagram/bot-settings')
            aplicar(data)
        } catch {
            error.value = 'No se pudo cargar el seguimiento.'
        } finally {
            cargando.value = false
        }
    }

    const guardar = async (cambios: Partial<Ajustes> = {}): Promise<void> => {
        guardando.value = true
        error.value = null
        guardado.value = false

        try {
            const { data } = await api.patch('/instagram/bot-settings', { ...form.value, ...cambios })
            aplicar(data)
            guardado.value = true
            window.setTimeout(() => (guardado.value = false), 2500)
        } catch (e: unknown) {
            const r = (e as { response?: { data?: { message?: string } } })?.response?.data
            error.value = r?.message ?? 'No se pudo guardar.'
        } finally {
            guardando.value = false
        }
    }

    const tasa = computed(() => (stats.value.sent > 0 ? Math.round((stats.value.replied / stats.value.sent) * 100) : 0))

    onMounted(cargar)
</script>

<template>
    <section class="w-full max-w-3xl flex flex-col gap-3">
        <div class="flex items-end justify-between gap-4">
            <div>
                <h2 class="font-primary text-xl text-primary">Seguimiento automático</h2>
                <p class="text-xs text-primary/50 mt-0.5">
                    Un recordatorio a quien recibió la información y no contestó, antes de que Instagram
                    deje de permitir escribirle.
                </p>
            </div>
            <button
                type="button"
                @click="guardar({ followup_active: !form.followup_active })"
                :disabled="guardando || cargando"
                class="text-[11px] font-bold uppercase tracking-widest px-4 py-2 rounded-xl transition-colors shrink-0 cursor-pointer disabled:opacity-50"
                :class="form.followup_active ? 'bg-green-500 text-white hover:bg-green-600' : 'border border-primary/20 text-primary/60 hover:bg-primary/5'"
            >{{ form.followup_active ? 'Activo' : 'Inactivo' }}</button>
        </div>

        <div class="glass-card p-4 flex flex-col gap-3">
            <p class="text-[11px] text-primary/55 leading-relaxed bg-primary/5 rounded-lg px-3 py-2">
                <strong>Cuándo sale:</strong> una sola vez, si el bot le respondió y el cliente no volvió a
                escribir. No sale si un agente ya le escribió, si el caso ya avanzó (reservado,
                en seguimiento) o está asignado. Instagram solo deja escribir hasta 24 h después del último
                mensaje del cliente.
            </p>

            <label class="flex flex-col gap-1">
                <span class="text-[11px] font-semibold text-primary/60">Mandarlo si no contesta en</span>
                <select v-model.number="form.followup_hours" class="input-group text-sm py-2 px-3 w-full sm:w-48 cursor-pointer">
                    <option v-for="h in HORAS" :key="h" :value="h">{{ h }} horas</option>
                </select>
            </label>

            <label class="flex flex-col gap-1">
                <span class="text-[11px] font-semibold text-primary/60">Mensaje</span>
                <textarea
                    v-model="form.followup_text"
                    rows="3"
                    maxlength="1000"
                    class="input-group text-sm py-2 px-3 w-full resize-y"
                    placeholder="¡Hola {{nombre}}! ¿Pudiste ver la información?"
                />
                <span class="text-[10px] text-primary/40">
                    Puedes usar <code>{{ '{' + '{nombre}' + '}' }}</code>: se cambia por el nombre del cliente.
                </span>
            </label>

            <label class="flex flex-col gap-1">
                <span class="text-[11px] font-semibold text-primary/60">Con las burbujas de</span>
                <select v-model="form.followup_menu_id" class="input-group text-sm py-2 px-3 w-full cursor-pointer">
                    <option :value="null">Ninguno (solo el texto)</option>
                    <option v-for="m in menusDisponibles" :key="m.id" :value="m.id">{{ m.name }}</option>
                </select>
                <span class="text-[10px] text-primary/40">
                    Recomendado: el menú con «Inscribirme» y «Otras sedes», para que conteste con un toque.
                </span>
            </label>

            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="button"
                    @click="guardar()"
                    :disabled="guardando"
                    class="btn-primary text-xs py-2 px-4 disabled:opacity-50 disabled:cursor-not-allowed"
                >{{ guardando ? 'Guardando...' : 'Guardar' }}</button>
                <span v-if="guardado" class="text-xs text-green-700 font-semibold">Guardado</span>
                <span v-if="error" class="text-xs text-red-600">{{ error }}</span>
            </div>

            <p class="text-[11px] text-primary/50 border-t border-primary/8 pt-3">
                Últimos 30 días: <strong>{{ stats.sent }}</strong> recordatorios enviados ·
                <strong>{{ stats.replied }}</strong> clientes contestaron después
                <span v-if="stats.sent > 0">({{ tasa }}%)</span>.
            </p>
        </div>
    </section>
</template>
