<script setup lang="ts">
    import { ref, computed, watch, onMounted } from 'vue'
    import { useInbox, type TicketPriority, type TicketStatus } from '@/hooks/useInbox'
    import { useStates } from '@/hooks/useStates'
    import { useAssignableUsers } from '@/hooks/useAssignableUsers'
    import { useAuth } from '@/composables/useAuth'
    import { CaseStatus } from '@/hooks/caseStatus'
    import CloseOutcome, { type CloseOutcome as Resultado } from '../tickets/ticket.closeOutcome.vue'

    import Mail from '../../icons/icon.mail.vue'
    import Calendar from '../../icons/icon.calendar.vue'
    import Phone from '../../icons/icon.phone.vue'
    import At from '../../icons/icon.at.vue'
    import Location from '../../icons/icon.location.vue'

    /**
     * Panel lateral del chat: contacto, ticket, notas y etiquetas.
     *
     * Antes era 100% estático — el email, el teléfono 0424-4445210, "Cliente
     * desde 2024" y el "Ticket #RE-8921" estaban literales en el template, así
     * que mostraban lo mismo para cualquier contacto que abrieras.
     */

    const { detail, updateTicket, updateContact } = useInbox()

    const ESTADOS: { valor: TicketStatus; etiqueta: CaseStatus }[] = [
        { valor: 'nuevo',          etiqueta: CaseStatus.New },
        { valor: 'interesado',     etiqueta: CaseStatus.Interested },
        { valor: 'alta_prioridad', etiqueta: CaseStatus.HighPriority },
        { valor: 'en_seguimiento', etiqueta: CaseStatus.Following },
        { valor: 'reservado',      etiqueta: CaseStatus.Reserved },
        { valor: 'cerrado',        etiqueta: CaseStatus.Closed },
    ]

    const PRIORIDADES: { valor: TicketPriority; etiqueta: string }[] = [
        { valor: 'baja',     etiqueta: 'Baja' },
        { valor: 'media',    etiqueta: 'Media' },
        { valor: 'alta',     etiqueta: 'Alta' },
        { valor: 'muy_alta', etiqueta: 'Muy alta' },
    ]

    const notes = ref('')
    const savingNotes = ref(false)
    const notesSaved = ref(false)

    const contact = computed(() => detail.value?.contact ?? null)
    const ticket = computed(() => detail.value?.ticket ?? null)

    /**
     * Notas que cambió otro agente mientras este escribía.
     *
     * El watch de abajo solo mira el id de la conversación, así que un
     * `ticket.updated` de otro agente reemplazaba `ticket.notes` en el store sin
     * disparar nada aquí: al guardar, este agente pisaba silenciosamente lo que
     * escribió el otro. Ahora se detecta y se avisa antes de sobrescribir.
     *
     * Declarada ANTES del watch inmediato que la limpia: ese watch corre en el
     * setup, y si esta línea iba después daba "Cannot access before
     * initialization" cada vez que se abría un chat.
     */
    const notasDeOtroAgente = ref<string | null>(null)

    // Las notas se editan en un textarea local y se guardan con un botón: sin
    // esto, cambiar de chat pisaría lo que el agente estaba escribiendo.
    watch(
        () => detail.value?.id,
        () => {
            notes.value = ticket.value?.notes ?? ''
            notesSaved.value = false
            notasDeOtroAgente.value = null
        },
        { immediate: true },
    )

    watch(
        () => ticket.value?.notes,
        (remotas, previas) => {
            // Solo interesa si el agente tiene cambios sin guardar: sin eso, la
            // versión del servidor entra sin ruido.
            if (remotas === previas) return

            if (notes.value !== (previas ?? '') && notes.value !== (remotas ?? '')) {
                notasDeOtroAgente.value = remotas ?? ''

                return
            }

            notes.value = remotas ?? ''
        },
    )

    /** Descarta lo escrito y se queda con la versión del otro agente. */
    const usarNotasDeOtroAgente = (): void => {
        if (notasDeOtroAgente.value === null) return

        notes.value = notasDeOtroAgente.value
        notasDeOtroAgente.value = null
    }

    const notesChanged = computed(() => notes.value !== (ticket.value?.notes ?? ''))

    const saveNotes = async () => {
        savingNotes.value = true
        notesSaved.value = await updateTicket({ notes: notes.value })
        savingNotes.value = false
    }

    /**
     * Devuelve el <select> a lo que dice el store si el PATCH falló.
     *
     * El DOM ya muestra lo que eligió el usuario, y como el valor vinculado no
     * cambió, Vue no vuelve a pintar: el desplegable se quedaba mintiendo
     * indefinidamente. El agente creía haber marcado "Reservado" y el ticket
     * seguía en "Nuevo", sin ningún aviso.
     */
    const revertirSelect = (event: Event, valorReal: string): void => {
        const select = event.target as HTMLSelectElement

        // nextTick no alcanza: hay que forzarlo sobre el elemento, porque el
        // binding reactivo no cambió y Vue no tiene nada que re-renderizar.
        select.value = valorReal
    }

    /** Cerrar pide antes cómo terminó; mientras, el <select> espera aquí. */
    const cierrePendiente = ref<{ event: Event; previo: string } | null>(null)

    const changeStatus = async (event: Event) => {
        const previo = ticket.value?.status ?? ''
        const valor = (event.target as HTMLSelectElement).value as TicketStatus

        if (valor === 'cerrado') {
            cierrePendiente.value = { event, previo }

            return
        }

        const ok = await updateTicket({ status: valor })

        if (!ok) revertirSelect(event, previo)
    }

    const confirmarCierre = async (resultado: Resultado): Promise<void> => {
        const pendiente = cierrePendiente.value
        cierrePendiente.value = null
        if (!pendiente) return

        const ok = await updateTicket({ status: 'cerrado', ...resultado })

        if (!ok) revertirSelect(pendiente.event, pendiente.previo)
    }

    const cancelarCierre = (): void => {
        const pendiente = cierrePendiente.value
        cierrePendiente.value = null
        if (pendiente) revertirSelect(pendiente.event, pendiente.previo)
    }

    const changePriority = async (event: Event) => {
        const previo = ticket.value?.priority ?? ''
        const valor = (event.target as HTMLSelectElement).value as TicketPriority

        const ok = await updateTicket({ priority: valor })

        if (!ok) revertirSelect(event, previo)
    }

    /* ── Estado del país ─────────────────────────────────────────────── */

    /*
     * De qué estado escribe el cliente. Es dato del CONTACTO, no del ticket:
     * un cliente que escribe tres veces tiene tres tickets y un solo estado.
     *
     * El desplegable existe porque ningún webhook de Meta trae ubicación —
     * WhatsApp da el número y el prefijo venezolano es el mismo para todo el
     * país, e Instagram y Messenger no dan nada. El único que puede saberlo
     * es el agente que está conversando, y este es el momento en que lo sabe.
     */
    const { estados, error: errorEstados, loadStates } = useStates()

    const guardandoEstado = ref(false)

    const changeState = async (event: Event): Promise<void> => {
        const previo = contact.value?.state ?? ''
        const valor = (event.target as HTMLSelectElement).value

        guardandoEstado.value = true

        try {
            const ok = await updateContact({ state: valor === '' ? null : valor })

            // Misma defensa que en los otros <select> del panel: el DOM ya
            // muestra lo elegido y el binding no cambió, así que Vue no
            // re-renderiza y el desplegable se queda mintiendo.
            if (!ok) revertirSelect(event, previo)
        } finally {
            guardandoEstado.value = false
        }
    }

    /* ── Asignación de agentes ───────────────────────────────────────────── */

    const { activos: agentes, error: errorAgentes, loadUsers } = useAssignableUsers()
    const { user: usuarioActual } = useAuth()

    const asignando = ref(false)

    /** El botón "Tomar el caso" solo tiene sentido si no es ya suyo. */
    const puedeTomarlo = computed(
        () =>
            usuarioActual.value !== null
            && ticket.value?.assigned_user?.id !== usuarioActual.value.id,
    )

    const asignar = async (usuarioId: number | null, event?: Event): Promise<void> => {
        const previo = String(ticket.value?.assigned_user?.id ?? '')

        asignando.value = true

        try {
            const ok = await updateTicket({ assigned_user_id: usuarioId })

            if (!ok && event) revertirSelect(event, previo)
        } finally {
            asignando.value = false
        }
    }

    const changeAssignee = (event: Event) => {
        const valor = (event.target as HTMLSelectElement).value

        void asignar(valor === '' ? null : Number(valor), event)
    }

    const tomarElCaso = () => {
        if (usuarioActual.value === null) return

        void asignar(usuarioActual.value.id)
    }

    // Se piden al montar: los dos selectores tienen que estar poblados antes
    // de que el agente los abra, no al primer clic. Los dos hooks cachean, así
    // que abrir diez chats no son veinte requests.
    onMounted(() => {
        void loadUsers()
        void loadStates()
    })

    const channelLabel = computed(() => {
        const canal = contact.value?.channel
        if (canal === 'whatsapp') return 'WhatsApp'
        if (canal === 'instagram') return 'Instagram'
        if (canal === 'facebook') return 'Facebook'
        return 'Sin canal'
    })

    const channelClass = computed(() => {
        const canal = contact.value?.channel
        if (canal === 'whatsapp') return 'bg-green-100 text-green-700 border-green-200'
        if (canal === 'instagram') return 'bg-pink-100 text-pink-700 border-pink-200'
        if (canal === 'facebook') return 'bg-sky-100 text-sky-700 border-sky-200'
        return 'bg-primary/5 text-primary/50 border-primary/10'
    })

    const relativeTime = (iso: string | null | undefined): string => {
        if (!iso) return 'Nunca'

        const mins = Math.floor((Date.now() - new Date(iso).getTime()) / 60000)
        if (mins < 1) return 'Hace un momento'
        if (mins < 60) return `Hace ${mins} min`

        const hours = Math.floor(mins / 60)
        if (hours < 24) return `Hace ${hours} h`

        const days = Math.floor(hours / 24)
        if (days === 1) return 'Ayer'
        if (days < 30) return `Hace ${days} días`

        return new Date(iso).toLocaleDateString('es-VE', { day: '2-digit', month: 'short', year: 'numeric' })
    }

    const clientSince = computed(() => {
        const iso = contact.value?.first_seen_at
        if (!iso) return 'Sin registro'

        return `Cliente desde ${new Date(iso).getFullYear()}`
    })
</script>

<template>
    <div class="h-full border-l border-primary/10 bg-surface/50 flex flex-col overflow-y-auto scroll">
        <!-- Header -->
        <div class="px-4 py-4 border-b border-primary/8">
            <p class="text-xs font-bold text-primary/40 uppercase tracking-widest">Información del contacto</p>
        </div>

        <template v-if="contact">
            <!-- Datos del contacto -->
            <div class="px-4 py-4 border-b border-primary/8 flex flex-col gap-2.5">
                <p v-if="contact.phone" class="flex items-center gap-2 text-sm text-primary/70">
                    <Phone class="text-secondary shrink-0"/>
                    {{ contact.phone }}
                </p>
                <p v-if="contact.instagram_handle" class="flex items-center gap-2 text-sm text-primary/70">
                    <At class="text-secondary shrink-0"/>
                    <span class="truncate">{{ contact.instagram_handle }}</span>
                </p>
                <p v-if="!contact.phone && !contact.instagram_handle" class="flex items-center gap-2 text-sm text-primary/50">
                    <Mail class="text-secondary shrink-0"/>
                    <span class="truncate">{{ contact.channel_id }}</span>
                </p>
                <p class="flex items-center gap-2 text-sm text-primary/70">
                    <Calendar class="text-secondary shrink-0"/>
                    {{ clientSince }}
                </p>

                <!-- Estado del país. Es dato del contacto y no del ticket: el
                     cliente vive en un solo estado aunque abra diez casos.
                     Ningún webhook de Meta trae ubicación, así que el único que
                     puede llenarlo es el agente que está conversando. -->
                <label class="flex flex-col gap-1 mt-1">
                    <span class="flex items-center gap-2 text-xs font-semibold text-primary/50">
                        <Location class="text-secondary shrink-0" aria-hidden="true"/>
                        Estado
                    </span>
                    <select
                        :value="contact.state ?? ''"
                        @change="changeState"
                        :disabled="guardandoEstado"
                        aria-label="Estado del país del cliente"
                        class="input-group text-xs py-1.5 px-2 w-full cursor-pointer disabled:opacity-50 disabled:cursor-wait"
                    >
                        <option value="">Sin determinar</option>
                        <option v-for="e in estados" :key="e.value" :value="e.value">
                            {{ e.label }}
                        </option>
                    </select>
                    <!-- El desplegable vacío sin explicación se lee como "este
                         CRM no tiene estados", que es falso. -->
                    <span v-if="errorEstados" role="alert" class="text-[11px] text-red-600 leading-relaxed">
                        {{ errorEstados }}
                    </span>
                </label>
            </div>

            <!-- Datos del ticket -->
            <div class="px-4 py-4 border-b border-primary/8 flex flex-col gap-2.5">
                <p class="text-xs font-bold text-primary/40 uppercase tracking-widest mb-1">
                    {{ ticket ? `Ticket #${ticket.id}` : 'Sin ticket' }}
                </p>

                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold text-primary/50">Canal</span>
                    <span class="text-xs font-bold px-2 py-0.5 rounded-full border" :class="channelClass">
                        {{ channelLabel }}
                    </span>
                </div>

                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold text-primary/50">Última act.</span>
                    <span class="text-xs text-primary/60">{{ relativeTime(detail?.last_message_at) }}</span>
                </div>

                <template v-if="ticket">
                    <label class="flex flex-col gap-1 mt-1">
                        <span class="text-xs font-semibold text-primary/50">Estado</span>
                        <select
                            :value="ticket.status"
                            @change="changeStatus"
                            class="input-group text-xs py-1.5 px-2 w-full cursor-pointer"
                        >
                            <option v-for="e in ESTADOS" :key="e.valor" :value="e.valor">{{ e.etiqueta }}</option>
                        </select>
                    </label>

                    <label class="flex flex-col gap-1">
                        <span class="text-xs font-semibold text-primary/50">Prioridad</span>
                        <select
                            :value="ticket.priority"
                            @change="changePriority"
                            class="input-group text-xs py-1.5 px-2 w-full cursor-pointer"
                        >
                            <option v-for="p in PRIORIDADES" :key="p.valor" :value="p.valor">{{ p.etiqueta }}</option>
                        </select>
                    </label>

                    <div v-if="ticket.course_interest" class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-primary/50 shrink-0">Curso</span>
                        <span class="text-xs text-primary/60 truncate">{{ ticket.course_interest }}</span>
                    </div>

                    <!-- Por dónde llegó: dice qué publicación o qué botón lo trajo. -->
                    <div v-if="ticket.source_label" class="flex items-start justify-between gap-2">
                        <span class="text-xs font-semibold text-primary/50 shrink-0">Llegó por</span>
                        <span class="text-xs text-primary/60 text-right min-w-0">
                            {{ ticket.source_label }}
                            <span v-if="ticket.source_detail" class="block text-[10px] text-primary/40 truncate">«{{ ticket.source_detail }}»</span>
                        </span>
                    </div>

                    <div v-if="ticket.closed_outcome" class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-primary/50 shrink-0">Resultado</span>
                        <span
                            class="text-xs font-semibold"
                            :class="ticket.closed_outcome === 'ganado' ? 'text-green-700' : 'text-red-600'"
                        >
                            {{ ticket.closed_outcome === 'ganado' ? 'Se inscribió' : `Se perdió · ${ticket.lost_reason_label ?? ''}` }}
                        </span>
                    </div>

                    <CloseOutcome
                        :open="cierrePendiente !== null"
                        :contact-name="detail?.contact?.display_name"
                        @confirm="confirmarCierre"
                        @cancel="cancelarCierre"
                    />

                    <!-- Asignación. Antes era un <span> de solo lectura: el
                         backend aceptaba assigned_user_id desde el principio,
                         pero no había nada en la app que lo mandara, así que el
                         filtro "Asignados a mí" y la alerta de casos sin asignar
                         del dashboard no tenían forma de resolverse. -->
                    <label class="flex flex-col gap-1">
                        <span class="text-xs font-semibold text-primary/50">Asignado a</span>
                        <select
                            :value="ticket.assigned_user?.id ?? ''"
                            @change="changeAssignee"
                            :disabled="asignando"
                            class="input-group text-xs py-1.5 px-2 w-full cursor-pointer disabled:opacity-50 disabled:cursor-wait"
                        >
                            <option value="">Sin asignar</option>
                            <option v-for="u in agentes" :key="u.id" :value="u.id">
                                {{ u.name }}
                            </option>
                        </select>
                    </label>

                    <!-- Atajo para el caso más común: el agente que está leyendo
                         la conversación se la queda. Evita buscar su propio
                         nombre en el desplegable. -->
                    <button
                        v-if="puedeTomarlo"
                        type="button"
                        @click="tomarElCaso"
                        :disabled="asignando"
                        class="text-[10px] font-bold uppercase tracking-widest px-3 py-1.5 rounded-lg border-2 border-secondary/40 text-primary/60 hover:border-primary hover:bg-primary hover:text-white transition-all cursor-pointer disabled:opacity-50 disabled:cursor-wait"
                    >
                        Tomar el caso
                    </button>

                    <p v-if="errorAgentes" role="alert" class="text-[11px] text-red-600 leading-relaxed">
                        {{ errorAgentes }}
                    </p>
                </template>
            </div>

            <!-- Notas internas -->
            <div class="px-4 py-4 border-b border-primary/8 flex flex-col gap-2">
                <div class="flex items-center justify-between">
                    <p class="text-xs font-bold text-primary/40 uppercase tracking-widest">Notas internas</p>
                    <button
                        v-if="ticket && notesChanged"
                        type="button"
                        @click="saveNotes"
                        :disabled="savingNotes"
                        class="text-[10px] font-bold uppercase tracking-widest text-secondary hover:text-accent-hover transition-colors cursor-pointer disabled:opacity-50"
                    >
                        {{ savingNotes ? 'Guardando...' : 'Guardar' }}
                    </button>
                    <span v-else-if="notesSaved" class="text-[10px] font-bold uppercase tracking-widest text-green-600">
                        Guardado
                    </span>
                </div>
                <textarea
                    v-model="notes"
                    :disabled="!ticket"
                    aria-label="Notas internas del caso"
                    class="w-full h-20 text-xs text-primary p-2.5 bg-surface/70 border border-primary/12 rounded-xl resize-none focus:outline-none focus:border-secondary/50 transition-colors placeholder:text-primary/25 disabled:opacity-50"
                    :placeholder="ticket ? 'Escribe una nota...' : 'Esta conversación no tiene ticket'"
                />

                <!-- Otro agente cambió las notas mientras este escribía.
                     Guardar sin avisar pisaba su trabajo en silencio. -->
                <div
                    v-if="notasDeOtroAgente !== null"
                    role="alert"
                    class="px-2.5 py-2 rounded-lg bg-amber-50 border border-amber-200 flex flex-col gap-1.5"
                >
                    <p class="text-[11px] text-amber-800 leading-relaxed">
                        Otro agente cambió estas notas. Si guardas, se perderá su versión.
                    </p>
                    <button
                        type="button"
                        @click="usarNotasDeOtroAgente"
                        class="self-start text-[10px] font-bold uppercase tracking-widest text-amber-800 hover:text-amber-950 cursor-pointer underline"
                    >
                        Ver la suya y descartar lo mío
                    </button>
                </div>
            </div>

            <!-- Etiquetas -->
            <div class="px-4 py-4 flex flex-col gap-2">
                <p class="text-xs font-bold text-primary/40 uppercase tracking-widest">Etiquetas</p>
                <div class="flex flex-wrap gap-1.5 min-h-6">
                    <span
                        v-for="tag in ticket?.tags ?? []"
                        :key="tag.id"
                        class="text-[10px] font-bold uppercase tracking-widest px-2 py-1 rounded-full border"
                        :style="tag.color ? { backgroundColor: tag.color + '20', borderColor: tag.color + '40', color: tag.color } : undefined"
                        :class="tag.color ? '' : 'bg-primary/5 text-primary/60 border-primary/15'"
                    >
                        {{ tag.name }}
                    </span>
                    <span v-if="!ticket?.tags?.length" class="text-[11px] text-primary/35">
                        Sin etiquetas
                    </span>
                </div>
            </div>
        </template>

        <p v-else class="px-4 py-6 text-sm text-primary/40">
            Esta conversación no tiene un contacto asociado.
        </p>
    </div>
</template>
