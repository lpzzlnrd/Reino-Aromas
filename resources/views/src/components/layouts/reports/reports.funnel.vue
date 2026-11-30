<script setup lang="ts">
    import { computed, ref, watch } from 'vue'
    import api from '@/lib/axios'

    /*
     * Embudo de clientes potenciales: cuántos casos ALCANZARON cada paso, no
     * dónde están hoy. Lo alimenta GET /api/reports/funnel (cohorte = casos
     * creados en el periodo que eligió la página).
     *
     * Forma: barras horizontales proporcionales, una por etapa, con el número y
     * el porcentaje escritos al lado (nada depende solo del color). Color: rampa
     * ORDINAL de un solo tono (el magenta de la marca), clara→oscura según el
     * orden de las etapas; validada con el validador de dataviz (2026-11-30):
     * claro 3,09:1 y oscuro 4,06:1 en el paso más tenue contra la superficie.
     */
    type Etapa = { key: string; label: string; count: number; pct_of_total: number; pct_of_prev: number | null }

    type Fila = {
        key: string
        label: string
        example: string | null
        leads: number
        qualified: number
        reserved: number
        won: number
        conversion: number
    }

    type Embudo = {
        stages: Etapa[]
        lost: number
        times: {
            hours_to_first_human_response: number | null
            days_to_qualify: number | null
            days_to_reserve: number | null
        }
        by_source: Fila[]
        by_city: Fila[]
        by_channel: Fila[]
        top_posts: Fila[]
        lost_reasons: { key: string; label: string; count: number }[]
    }

    const props = defineProps<{ params: Record<string, string> }>()
    const emit = defineEmits<{ cargado: [embudo: Embudo] }>()

    const embudo = ref<Embudo | null>(null)
    const cargando = ref(false)
    const error = ref<string | null>(null)

    const cargar = async (): Promise<void> => {
        cargando.value = true
        error.value = null

        try {
            const { data } = await api.get<Embudo>('/reports/funnel', { params: props.params })
            embudo.value = data
            emit('cargado', data)
        } catch {
            error.value = 'No se pudo cargar el embudo.'
        } finally {
            cargando.value = false
        }
    }

    watch(() => props.params, cargar, { immediate: true, deep: true })

    const maximo = computed(() => Math.max(1, embudo.value?.stages[0]?.count ?? 0))

    /** El paso donde más gente se cae: es lo primero que hay que mirar. */
    const peorPaso = computed((): string | null => {
        const etapas = embudo.value?.stages ?? []
        let peor: Etapa | null = null

        for (const e of etapas) {
            if (e.pct_of_prev === null) continue
            if (peor === null || e.pct_of_prev < (peor.pct_of_prev ?? 101)) peor = e
        }

        return peor !== null && (peor.pct_of_prev ?? 100) < 100 ? peor.key : null
    })

    const horas = (h: number | null): string => {
        if (h === null) return 'sin datos'
        if (h < 1) return `${Math.round(h * 60)} min`

        return h < 48 ? `${h.toFixed(1)} h` : `${(h / 24).toFixed(1)} días`
    }

    const dias = (d: number | null): string => (d === null ? 'sin datos' : `${d.toFixed(1)} días`)

    const tablas = computed(() => [
        { titulo: 'Por dónde llegaron', filas: embudo.value?.by_source ?? [] },
        { titulo: 'Por sede', filas: embudo.value?.by_city ?? [] },
    ])
</script>

<template>
    <section class="bg-surface rounded-2xl shadow-sm border border-primary/8 p-5 flex flex-col gap-5 mb-6">
        <div>
            <h2 class="font-primary text-xl text-primary">Embudo de clientes potenciales</h2>
            <p class="text-xs text-primary/50 mt-0.5">
                De los casos que entraron en el periodo, cuántos llegaron a cada paso.
            </p>
        </div>

        <p v-if="cargando && !embudo" class="text-sm text-primary/40">Cargando...</p>
        <p v-else-if="error" class="text-sm text-red-600">{{ error }}</p>

        <template v-else-if="embudo">
            <!-- Las barras -->
            <ol class="flex flex-col gap-2" aria-label="Etapas del embudo">
                <li
                    v-for="(e, i) in embudo.stages"
                    :key="e.key"
                    class="grid grid-cols-[minmax(7rem,10rem)_1fr] sm:grid-cols-[12rem_1fr_9rem] items-center gap-x-3 gap-y-1"
                >
                    <span class="text-xs font-semibold text-primary truncate">{{ e.label }}</span>

                    <!-- El número va FUERA de la barra, en tinta de texto: sobre
                         el tramo más claro de la rampa el blanco no llega al
                         contraste de texto chico. -->
                    <div
                        class="h-7 flex items-center gap-2 min-w-0"
                        :title="`${e.label}: ${e.count} (${e.pct_of_total}% del total)`"
                    >
                        <div
                            class="h-full rounded-r transition-[width] duration-500 shrink-0"
                            :class="`embudo-paso-${i + 1}`"
                            :style="{ width: `calc(${Math.max(1, (e.count / maximo) * 100)}% - 3rem)`, minWidth: '4px' }"
                        ></div>
                        <span class="text-xs font-bold text-primary tabular-nums">{{ e.count }}</span>
                    </div>

                    <span class="col-start-2 sm:col-start-auto text-[11px] text-primary/55 tabular-nums">
                        {{ e.pct_of_total }}% del total
                        <template v-if="e.pct_of_prev !== null">
                            ·
                            <span
                                :class="peorPaso === e.key ? 'text-red-600 font-bold' : ''"
                            >{{ peorPaso === e.key ? '▼ ' : '' }}{{ e.pct_of_prev }}% pasó</span>
                        </template>
                    </span>
                </li>
            </ol>

            <p v-if="peorPaso" class="text-xs text-primary/60 -mt-2">
                <span class="text-red-600 font-bold">▼ El paso donde más clientes se pierden</span>
                es «{{ embudo.stages.find((e) => e.key === peorPaso)?.label }}».
                <template v-if="embudo.lost > 0"> {{ embudo.lost }} casos se cerraron como perdidos.</template>
            </p>

            <!-- Tiempos -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                <div class="rounded-xl bg-primary/5 px-3 py-2.5">
                    <p class="text-[10px] font-bold uppercase tracking-widest text-primary/45">Primera respuesta de una persona</p>
                    <p class="text-lg font-primary text-primary tabular-nums">{{ horas(embudo.times.hours_to_first_human_response) }}</p>
                </div>
                <div class="rounded-xl bg-primary/5 px-3 py-2.5">
                    <p class="text-[10px] font-bold uppercase tracking-widest text-primary/45">Hasta mostrar interés</p>
                    <p class="text-lg font-primary text-primary tabular-nums">{{ dias(embudo.times.days_to_qualify) }}</p>
                </div>
                <div class="rounded-xl bg-primary/5 px-3 py-2.5">
                    <p class="text-[10px] font-bold uppercase tracking-widest text-primary/45">Hasta reservar</p>
                    <p class="text-lg font-primary text-primary tabular-nums">{{ dias(embudo.times.days_to_reserve) }}</p>
                </div>
            </div>
            <p class="text-[10px] text-primary/40 -mt-3">Medianas: el caso típico, sin que uno de meses arrastre el número.</p>

            <!-- Desgloses -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div v-for="t in tablas" :key="t.titulo" class="flex flex-col gap-2 min-w-0">
                    <h3 class="text-sm font-semibold text-primary">{{ t.titulo }}</h3>
                    <div class="overflow-x-auto">
                        <table class="w-full text-xs">
                            <thead>
                                <tr class="text-left text-[10px] uppercase tracking-widest text-primary/45">
                                    <th class="py-1.5 pr-2 font-bold"></th>
                                    <th class="py-1.5 px-2 font-bold text-right">Entraron</th>
                                    <th class="py-1.5 px-2 font-bold text-right">Interés</th>
                                    <th class="py-1.5 px-2 font-bold text-right">Reservaron</th>
                                    <th class="py-1.5 pl-2 font-bold text-right">Conversión</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="f in t.filas" :key="f.key" class="border-t border-primary/8">
                                    <td class="py-1.5 pr-2 text-primary truncate max-w-[12rem]">{{ f.label }}</td>
                                    <td class="py-1.5 px-2 text-right tabular-nums text-primary/70">{{ f.leads }}</td>
                                    <td class="py-1.5 px-2 text-right tabular-nums text-primary/70">{{ f.qualified }}</td>
                                    <td class="py-1.5 px-2 text-right tabular-nums text-primary/70">{{ f.reserved }}</td>
                                    <td class="py-1.5 pl-2 text-right tabular-nums font-semibold text-primary">{{ f.conversion }}%</td>
                                </tr>
                                <tr v-if="t.filas.length === 0">
                                    <td colspan="5" class="py-3 text-center text-primary/40">Sin datos en el periodo.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-[2fr_1fr] gap-4">
                <!-- Publicaciones que traen clientes -->
                <div class="flex flex-col gap-2 min-w-0">
                    <h3 class="text-sm font-semibold text-primary">Publicaciones que traen clientes</h3>
                    <p class="text-[10px] text-primary/40 -mt-1">Por comentarios. El texto es un comentario de ejemplo para reconocer el post.</p>
                    <ol v-if="embudo.top_posts.length" class="flex flex-col divide-y divide-primary/8">
                        <li v-for="(p, i) in embudo.top_posts" :key="p.key" class="py-2 flex items-center gap-3 text-xs">
                            <span class="w-5 text-primary/40 tabular-nums">{{ i + 1 }}</span>
                            <span class="flex-1 min-w-0">
                                <span class="block text-primary truncate">«{{ p.example || 'sin texto' }}»</span>
                                <span class="block text-[10px] text-primary/40 font-mono truncate">post {{ p.key.slice(-8) }}</span>
                            </span>
                            <span class="text-right tabular-nums text-primary/70 shrink-0">
                                {{ p.leads }} entraron · {{ p.reserved }} reservaron
                            </span>
                        </li>
                    </ol>
                    <p v-else class="text-xs text-primary/40">Sin comentarios en el periodo.</p>
                </div>

                <!-- Por qué se pierden -->
                <div class="flex flex-col gap-2">
                    <h3 class="text-sm font-semibold text-primary">Por qué se pierden</h3>
                    <ul v-if="embudo.lost_reasons.length" class="flex flex-col gap-1.5">
                        <li v-for="m in embudo.lost_reasons" :key="m.key" class="flex items-center justify-between text-xs">
                            <span class="text-primary">{{ m.label }}</span>
                            <span class="tabular-nums font-semibold text-primary">{{ m.count }}</span>
                        </li>
                    </ul>
                    <p v-else class="text-xs text-primary/40 leading-relaxed">
                        Todavía no hay casos cerrados como perdidos. Al cerrar un caso en el Tablero o en el
                        chat se pide el motivo, y aparece acá.
                    </p>
                </div>
            </div>
        </template>
    </section>
</template>

<style scoped>
    /* Rampa ordinal de un solo tono (magenta de la marca), validada con el
       validador de dataviz. Claro: oscuro→claro según la etapa. */
    .embudo-paso-1 { background: #6D123F; }
    .embudo-paso-2 { background: #94195A; }
    .embudo-paso-3 { background: #BC1C76; }
    .embudo-paso-4 { background: #E61F93; }
    .embudo-paso-5 { background: #F05BAB; }

    /* Oscuro: su propia rampa contra la superficie oscura (no una inversión
       automática), del más claro al más saturado. */
    :global([data-theme='dark']) .embudo-paso-1 { background: #FFD1E6; }
    :global([data-theme='dark']) .embudo-paso-2 { background: #FFA6CF; }
    :global([data-theme='dark']) .embudo-paso-3 { background: #FF7DBB; }
    :global([data-theme='dark']) .embudo-paso-4 { background: #F054A3; }
    :global([data-theme='dark']) .embudo-paso-5 { background: #D6338A; }
</style>
