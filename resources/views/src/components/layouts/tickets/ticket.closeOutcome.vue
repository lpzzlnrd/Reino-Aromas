<script setup lang="ts">
    import { ref, watch } from 'vue'
    import { useModal } from '@/composables/useModal'

    /*
     * "¿Cómo terminó?" al cerrar un caso.
     *
     * Antes "Cerrado" mezclaba a quien se inscribió con quien se perdió, y no
     * había forma de saber qué arreglar (precio, fechas, sedes). Lo usan el
     * Tablero (al soltar una tarjeta en Cerrado) y la ficha del chat (al elegir
     * Cerrado en el estado). El backend exige el resultado, y el motivo si se
     * perdió.
     */
    export type CloseOutcome = {
        closed_outcome: 'ganado' | 'perdido'
        lost_reason: string | null
    }

    const props = defineProps<{ open: boolean; contactName?: string | null }>()

    const emit = defineEmits<{
        confirm: [resultado: CloseOutcome]
        cancel: []
    }>()

    /** Igual que Ticket::lostReasons() en el backend. */
    const MOTIVOS: { valor: string; etiqueta: string }[] = [
        { valor: 'precio', etiqueta: 'Le pareció caro' },
        { valor: 'fecha', etiqueta: 'La fecha u horario no le sirve' },
        { valor: 'sede', etiqueta: 'No hay sede cerca' },
        { valor: 'sin_respuesta', etiqueta: 'Dejó de responder' },
        { valor: 'solo_info', etiqueta: 'Solo quería información' },
        { valor: 'otro_lugar', etiqueta: 'Se inscribió en otro lado' },
        { valor: 'otro', etiqueta: 'Otro motivo' },
    ]

    const resultado = ref<'ganado' | 'perdido' | null>(null)
    const motivo = ref<string | null>(null)

    watch(() => props.open, (abierto) => {
        if (abierto) {
            resultado.value = null
            motivo.value = null
        }
    })

    const abierto = ref(false)
    watch(() => props.open, (v) => (abierto.value = v), { immediate: true })

    const panel = ref<HTMLElement | null>(null)
    useModal(abierto, () => emit('cancel'), { panel })

    const puedeConfirmar = (): boolean =>
        resultado.value === 'ganado' || (resultado.value === 'perdido' && motivo.value !== null)

    const confirmar = (): void => {
        if (!puedeConfirmar() || resultado.value === null) return

        emit('confirm', {
            closed_outcome: resultado.value,
            lost_reason: resultado.value === 'perdido' ? motivo.value : null,
        })
    }
</script>

<template>
    <Teleport to="body">
        <Transition name="fade">
            <div v-if="open" class="fixed inset-0 z-50 flex items-center justify-center p-4">
                <div class="absolute inset-0 bg-primary/30 backdrop-blur-sm" @click="emit('cancel')" />

                <div
                    ref="panel"
                    role="dialog"
                    aria-modal="true"
                    aria-label="Cómo terminó el caso"
                    class="relative w-full max-w-sm bg-surface rounded-2xl shadow-2xl p-6 flex flex-col gap-4"
                >
                    <div>
                        <h2 class="font-primary text-lg text-primary">¿Cómo terminó?</h2>
                        <p v-if="contactName" class="text-xs text-primary/50 mt-0.5">{{ contactName }}</p>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <button
                            type="button"
                            @click="resultado = 'ganado'"
                            class="px-3 py-3 rounded-xl border-2 text-sm font-semibold transition-colors cursor-pointer"
                            :class="resultado === 'ganado' ? 'border-green-500 bg-green-50 text-green-800' : 'border-primary/15 text-primary/70 hover:border-primary/30'"
                        >✓ Se inscribió</button>
                        <button
                            type="button"
                            @click="resultado = 'perdido'"
                            class="px-3 py-3 rounded-xl border-2 text-sm font-semibold transition-colors cursor-pointer"
                            :class="resultado === 'perdido' ? 'border-red-400 bg-red-50 text-red-800' : 'border-primary/15 text-primary/70 hover:border-primary/30'"
                        >✕ Se perdió</button>
                    </div>

                    <label v-if="resultado === 'perdido'" class="flex flex-col gap-1">
                        <span class="text-[11px] font-semibold text-primary/60">¿Por qué?</span>
                        <select v-model="motivo" class="input-group text-sm py-2 px-3 w-full cursor-pointer">
                            <option :value="null" disabled>Elige el motivo...</option>
                            <option v-for="m in MOTIVOS" :key="m.valor" :value="m.valor">{{ m.etiqueta }}</option>
                        </select>
                        <span class="text-[10px] text-primary/40">
                            Sirve para ver en Reportes qué es lo que más hace perder clientes.
                        </span>
                    </label>

                    <div class="flex items-center justify-end gap-2 pt-1">
                        <button
                            type="button"
                            @click="emit('cancel')"
                            class="text-xs font-semibold text-primary/50 hover:text-primary px-3 py-2 rounded-xl hover:bg-primary/5 transition-colors cursor-pointer"
                        >Cancelar</button>
                        <button
                            type="button"
                            @click="confirmar"
                            :disabled="!puedeConfirmar()"
                            class="btn-primary text-xs py-2 px-4 disabled:opacity-50 disabled:cursor-not-allowed"
                        >Cerrar caso</button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
