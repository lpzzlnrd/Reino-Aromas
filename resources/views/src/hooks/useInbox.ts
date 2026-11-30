import { computed, ref } from 'vue'
import api from '@/lib/axios'
import { useDesktopNotification } from '@/composables/useDesktopNotification'
import { useNotificationSound } from '@/composables/useNotificationSound'
import {
    CaseStatus,
    STATUS_POR_ETIQUETA,
    useCaseStatus,
    type TicketStatus,
} from './caseStatus'

/**
 * Bandeja de mensajes: lista de chats, conversación abierta y envío.
 *
 * Reemplaza a useMetaData.ts, que quedó sin uso: su tipo MetaChat solo cubría
 * la línea de preview (nombre, último mensaje, hora) y la bandeja necesita
 * además el canal, el ticket, el contacto y el historial completo.
 *
 * El estado vive fuera de la función a propósito — es un singleton, igual que
 * useDashboard.ts. La lista de chats la pinta el layout y el chat abierto lo
 * pinta un componente hijo distinto; sin estado compartido habría que pasar
 * todo por props (que es justo de donde venimos) o pedir los mismos datos dos
 * veces.
 */

export type Channel = 'whatsapp' | 'instagram' | 'facebook'

/** Estados que puede tener un mensaje saliente. Ver App\Models\Message. */
export type MessageStatus = 'pending' | 'sent' | 'delivered' | 'read' | 'failed'

/**
 * El status crudo y el mapa de traducción viven en caseStatus.ts: el Kanban
 * necesita lo mismo. Se re-exporta el tipo porque varios componentes de la
 * bandeja lo importan desde aquí.
 */
export type { TicketStatus }

export type TicketPriority = 'baja' | 'media' | 'alta' | 'muy_alta'

/** Una fila de la lista. Forma de ConversationController::serializarResumen. */
export type ChatSummary = {
    id: number
    contact_name: string
    contact_avatar: string | null
    last_message: string
    message_time: string | null
    location: string | null
    /** Etiqueta del enum, no el status crudo: el backend ya traduce. */
    case_status: CaseStatus
    channel: Channel | null
    /** Desde cuándo espera respuesta (último mensaje del cliente); null si no espera. */
    awaiting_since: string | null
}

export type MessageSender = {
    id: number
    name: string
    avatar: string | null
}

export type ChatMessage = {
    id: number
    direction: 'inbound' | 'outbound'
    channel: Channel
    type: string
    body: string | null
    media_url: string | null
    status: MessageStatus
    /** Por qué falló el envío. Solo viene con status 'failed'. */
    failed_reason: string | null
    sender: MessageSender | null
    sent_at: string | null
    delivered_at: string | null
    read_at: string | null
    created_at: string
}

export type ChatContact = {
    id: number
    display_name: string | null
    profile_picture_url: string | null
    channel: Channel
    channel_id: string
    city: string | null
    /** Slug del estado del pais (ej: 'zulia'). Lo llena el agente a mano. */
    state: string | null
    /** Nombre legible que ya sirve el backend; no se deriva en el front. */
    state_label: string | null
    phone: string | null
    instagram_handle: string | null
    first_seen_at: string | null
}

export type ChatTag = {
    id: number
    name: string
    color: string | null
}

export type ChatTicket = {
    id: number
    status: TicketStatus
    status_label: CaseStatus
    priority: TicketPriority
    city: string | null
    state: string | null
    state_label: string | null
    course_interest: string | null
    notes: string | null
    /** Por dónde entró el cliente ("Comentario en un post") y el detalle. */
    source_label?: string | null
    source_detail?: string | null
    /** Cómo terminó un caso cerrado. */
    closed_outcome?: 'ganado' | 'perdido' | null
    lost_reason_label?: string | null
    assigned_user: MessageSender | null
    tags: ChatTag[]
}

/** Forma de ConversationController::show. */
export type ChatDetail = {
    id: number
    status: 'open' | 'closed'
    /**
     * Fuera de esta ventana Meta solo acepta plantillas aprobadas, no texto
     * libre. El chat lo usa para avisar antes de que el envío falle.
     */
    within_24h_window: boolean
    last_message_at: string | null
    contact: ChatContact | null
    ticket: ChatTicket | null
    messages: ChatMessage[]
}

export type ChatTemplate = {
    id: number
    name: string
    category: string | null
    body: string
    /** El cuerpo con los datos del contacto ya sustituidos. */
    rendered_body: string
}

export type InboxFilters = {
    search: string
    channel: Channel | ''
    case: CaseStatus | null
    mine: boolean
    /** Solo las conversaciones cuyo último mensaje es del cliente. */
    awaiting: boolean
}

const chats = ref<ChatSummary[]>([])
const detail = ref<ChatDetail | null>(null)
const templates = ref<ChatTemplate[]>([])

/**
 * Las plantillas marcadas de acceso rápido, que se pintan como botones sobre
 * la barra de escritura.
 *
 * Van en su propio ref y no filtrando `templates` en cliente porque el backend
 * ya aplica el tope de ocho y el orden del negocio (`sort_order`): replicar ese
 * criterio en el front sería una segunda fuente de verdad para el mismo dato.
 */
const quickReplies = ref<ChatTemplate[]>([])

const loadingChats = ref(false)
const loadingDetail = ref(false)
const sending = ref(false)

/** Id del mensaje que se esta reintentando, para deshabilitar su boton. */
const retrying = ref<number | null>(null)

const chatsError = ref<string | null>(null)
const detailError = ref<string | null>(null)
const sendError = ref<string | null>(null)

/**
 * Por qué no se pudieron cargar las plantillas.
 *
 * Aparte de templates=[]: fuera de la ventana de 24h las plantillas son el
 * único envío posible, así que un fallo de red no puede mostrarse como "este
 * chat no tiene plantillas".
 */
const templatesError = ref<string | null>(null)

/**
 * Ids de mensajes ya procesados por onMessageCreated.
 *
 * MessageCreated se emite al canal del chat Y al de la bandeja, y las dos
 * vistas escuchan el mismo handler: sin esto cada mensaje se procesa dos veces.
 */
const procesados = new Set<number>()

/** Cuántos ids se recuerdan antes de podar el Set. */
const LIMITE_PROCESADOS = 200

/*
 * Avisos de mensaje entrante.
 *
 * Van a nivel de módulo, como el resto del estado de este singleton: el
 * antirrebote del sonido y el mapa de notificaciones vivas tienen que ser
 * compartidos. Si cada componente creara su propia instancia, la bandeja y el
 * chat abierto sonarían cada uno por su lado.
 */
const sonido = useNotificationSound()
const avisoEscritorio = useDesktopNotification()

const filters = ref<InboxFilters>({
    search: '',
    channel: '',
    case: null,
    mine: false,
    awaiting: false,
})

/**
 * Id de la conversación abierta. Se guarda aparte de `detail` para poder
 * marcar la fila seleccionada mientras el detalle todavía está cargando.
 */
const selectedId = ref<number | null>(null)

/**
 * Completa el mensaje que devuelve el POST.
 *
 * La respuesta del envío trae solo 7 campos (id, direction, channel, type,
 * body, status, created_at), no los 13 de la conversación: le faltan
 * failed_reason, sender, media_url y las marcas de tiempo de entrega. Sin
 * rellenarlos, el hilo leería undefined en las plantillas que pintan el
 * estado de entrega.
 */
const normalizarMensaje = (raw: Record<string, any>): ChatMessage => ({
    media_url: null,
    failed_reason: null,
    sender: null,
    sent_at: null,
    delivered_at: null,
    read_at: null,
    ...raw,
} as ChatMessage)

export function useInbox() {
    const { setCounts } = useCaseStatus()

    const selectedChat = computed(
        () => chats.value.find((c) => c.id === selectedId.value) ?? null,
    )

    const hasFilters = computed(
        () =>
            filters.value.search !== '' ||
            filters.value.channel !== '' ||
            filters.value.case !== null ||
            filters.value.mine ||
            filters.value.awaiting,
    )

    const loadChats = async () => {
        loadingChats.value = true
        chatsError.value = null

        try {
            const { data } = await api.get<ChatSummary[]>('/meta/chats', {
                params: {
                    // 'all' y no el default 'open': la bandeja filtra por estado
                    // de ticket, y esconder los chats cerrados haría que el
                    // filtro "Cerrado" no devolviera nunca nada.
                    status: 'all',
                    search: filters.value.search || undefined,
                    channel: filters.value.channel || undefined,
                    case: filters.value.case
                        ? STATUS_POR_ETIQUETA[filters.value.case]
                        : undefined,
                    mine: filters.value.mine ? 1 : undefined,
                    awaiting: filters.value.awaiting ? 1 : undefined,
                },
            })

            chats.value = data ?? []
        } catch {
            chats.value = []
            chatsError.value = 'No se pudieron cargar las conversaciones'
        } finally {
            loadingChats.value = false
        }
    }

    /** Alimenta los contadores de los botones de filtro. */
    const loadCounts = async () => {
        try {
            const { data } = await api.get<Record<string, number>>('/tickets/counts')
            setCounts(data ?? {})
        } catch {
            // Los contadores son decorativos: si fallan, los filtros siguen
            // funcionando. No se pisa el error de la lista.
        }
    }

    const openChat = async (id: number) => {
        selectedId.value = id
        loadingDetail.value = true
        detailError.value = null
        sendError.value = null
        // Se limpia el detalle anterior para que no se vea la conversación de
        // otro contacto mientras carga la nueva.
        detail.value = null
        templates.value = []
        quickReplies.value = []

        try {
            const { data } = await api.get<ChatDetail>(`/meta/conversations/${id}`)

            // Solo se pinta si este sigue siendo el chat abierto. Sin esto,
            // abrir un chat lento y clickear otro rápido dejaba que la respuesta
            // tardía del primero sobrescribiera al segundo: se veía la
            // conversación equivocada con la fila correcta resaltada en la
            // lista. sendMessage ya se protegía así; openChat no.
            if (selectedId.value !== id) return

            detail.value = data
        } catch {
            if (selectedId.value !== id) return

            detailError.value = 'No se pudo abrir la conversación'
        } finally {
            if (selectedId.value === id) loadingDetail.value = false
        }

        // Las plantillas son secundarias y van aparte: si fallan, el agente
        // igual puede escribir a mano. Las dos listas se piden en paralelo
        // porque no dependen entre sí.
        void loadTemplates(id)
        void loadQuickReplies(id)
    }

    const closeChat = () => {
        selectedId.value = null
        detail.value = null
        templates.value = []
        quickReplies.value = []
    }

    const loadTemplates = async (id: number) => {
        templatesError.value = null

        try {
            const { data } = await api.get<ChatTemplate[]>(`/conversations/${id}/templates`)

            if (selectedId.value !== id) return

            templates.value = data ?? []
        } catch {
            if (selectedId.value !== id) return

            templates.value = []

            // Fuera de la ventana de 24h las plantillas son el ÚNICO canal de
            // envío. Decir "no hay plantillas" cuando lo que falló fue la red
            // afirma un hecho de negocio falso y deja al agente sin saber que
            // puede reintentar.
            templatesError.value = 'No se pudieron cargar las plantillas. Reintenta.'
        }
    }

    /**
     * Carga los botones de respuesta rápida de una conversación.
     *
     * Un fallo aquí se traga a propósito y NO se refleja en templatesError: la
     * barra de botones es un atajo, y si no carga el agente tiene el
     * desplegable completo y el campo de texto. Pintar un error rojo por un
     * atajo que falla sería alarmar por algo que no bloquea nada.
     *
     * El desplegable SÍ avisa cuando falla, porque fuera de la ventana de 24h
     * las plantillas son el único envío posible.
     */
    const loadQuickReplies = async (id: number) => {
        try {
            const { data } = await api.get<ChatTemplate[]>(`/conversations/${id}/quick-replies`)

            // Igual que en loadTemplates: si el agente ya cambió de chat, esta
            // respuesta es de otra conversación y pintaría botones con el
            // nombre del contacto equivocado.
            if (selectedId.value !== id) return

            quickReplies.value = data ?? []
        } catch {
            if (selectedId.value !== id) return

            quickReplies.value = []
        }
    }

    /**
     * Encola un mensaje de texto.
     *
     * El backend responde 202, no 200: el envío real lo hace la cola y el
     * mensaje nace en 'pending'. Se inserta tal cual en el historial para que
     * el agente vea que salió; el paso a 'sent' llega al refrescar (en Semana 4
     * lo hará el broadcasting).
     */
    const sendMessage = async (body: string): Promise<boolean> => {
        const texto = body.trim()
        if (texto === '' || detail.value === null) return false

        sending.value = true
        sendError.value = null

        const conversationId = detail.value.id

        try {
            const { data } = await api.post(
                `/meta/conversations/${conversationId}/messages`,
                { body: texto },
            )

            if (data.message && detail.value?.id === conversationId) {
                detail.value.messages.push(normalizarMensaje(data.message))
            }

            // La fila de la lista muestra el último mensaje: sin esto el
            // preview seguiría mostrando el mensaje del cliente.
            const fila = chats.value.find((c) => c.id === conversationId)
            if (fila) {
                fila.last_message = texto
                fila.message_time = new Date().toISOString()
            }

            return true
        } catch (e: any) {
            // 422 = canal no soportado o conversación sin contacto. El mensaje
            // del backend explica cuál de los dos, así que se muestra tal cual.
            sendError.value =
                e?.response?.data?.message ?? 'No se pudo enviar el mensaje'
            return false
        } finally {
            sending.value = false
        }
    }

    /** Envía una plantilla. El servidor la renderiza; el front solo manda el id. */
    const sendTemplate = async (templateId: number): Promise<boolean> => {
        if (detail.value === null) return false

        sending.value = true
        sendError.value = null

        const conversationId = detail.value.id

        try {
            const { data } = await api.post(
                `/meta/conversations/${conversationId}/messages/template/${templateId}`,
            )

            if (data.message && detail.value?.id === conversationId) {
                const mensaje = normalizarMensaje(data.message)
                detail.value.messages.push(mensaje)

                const fila = chats.value.find((c) => c.id === conversationId)
                if (fila) {
                    fila.last_message = mensaje.body ?? ''
                    fila.message_time = mensaje.created_at
                }
            }

            return true
        } catch (e: any) {
            sendError.value =
                e?.response?.data?.message ?? 'No se pudo enviar la plantilla'
            return false
        } finally {
            sending.value = false
        }
    }

    /**
     * Cierra o reabre la conversación.
     *
     * Ojo: no toca el ticket. Son ciclos de vida distintos — el chat puede
     * cerrarse con el ticket todavía en seguimiento.
     */
    const setConversationStatus = async (
        id: number,
        accion: 'close' | 'reopen',
    ): Promise<boolean> => {
        try {
            await api.patch(`/meta/conversations/${id}/${accion}`)

            if (detail.value?.id === id) {
                detail.value.status = accion === 'close' ? 'closed' : 'open'
            }

            return true
        } catch {
            detailError.value =
                accion === 'close'
                    ? 'No se pudo cerrar la conversación'
                    : 'No se pudo reabrir la conversación'
            return false
        }
    }

    /**
     * Actualización parcial del ticket (estado, prioridad, notas, asignación).
     *
     * `assigned_user_id` va aparte de los campos de ChatTicket porque el tipo
     * expone `assigned_user` (el objeto que devuelve el backend) y la API espera
     * el id. Estaba excluido de esta firma, así que TypeScript rechazaba en
     * compilación cualquier intento de asignar desde el chat: el backend lo
     * aceptaba desde el principio y no había forma de mandarlo.
     */
    const updateTicket = async (
        payload: Partial<Pick<ChatTicket, 'status' | 'priority' | 'notes' | 'city' | 'state' | 'course_interest'>>
            & { assigned_user_id?: number | null; closed_outcome?: 'ganado' | 'perdido' | null; lost_reason?: string | null },
    ): Promise<boolean> => {
        const ticket = detail.value?.ticket
        if (!ticket) return false

        try {
            const { data } = await api.patch(`/tickets/${ticket.id}`, payload)
            const actualizado = data.ticket

            if (actualizado && detail.value?.ticket) {
                detail.value.ticket = { ...detail.value.ticket, ...actualizado }

                // El badge de la lista lee case_status, no el ticket.
                const fila = chats.value.find((c) => c.id === detail.value?.id)
                if (fila && actualizado.status_label) {
                    fila.case_status = actualizado.status_label
                }
            }

            // El estado del ticket cambió: los contadores quedaron viejos.
            void loadCounts()

            return true
        } catch (e: any) {
            // El mensaje del servidor primero: un 422 de validación y una caída
            // de red mostraban el mismo texto genérico.
            detailError.value =
                e?.response?.data?.message ?? 'No se pudo actualizar el ticket'

            return false
        }
    }

    /**
     * Actualiza la ficha del contacto desde el panel del chat.
     *
     * Va contra PATCH /api/contacts/{id}, no contra el ticket: el estado del
     * pais y el telefono son del cliente, no del caso. Un cliente que escribe
     * tres veces tiene tres tickets y un solo estado — guardarlo en el ticket
     * obligaria a repetirlo en cada caso nuevo.
     *
     * El ticket TAMBIEN tiene una columna `state`, pero es una copia
     * historica que se llena al crearlo: sirve para que el reporte no necesite
     * un JOIN y para conservar de donde venia el cliente. No se edita desde
     * aqui.
     */
    const updateContact = async (
        payload: Partial<Pick<ChatContact, 'display_name' | 'city' | 'state' | 'phone' | 'instagram_handle'>>,
    ): Promise<boolean> => {
        const contacto = detail.value?.contact
        if (!contacto) return false

        const conversationId = detail.value?.id

        try {
            const { data } = await api.patch(`/contacts/${contacto.id}`, payload)
            const actualizado = data.contact

            // Solo se aplica si el agente sigue en el mismo chat: con una red
            // lenta, cambiar de conversacion mientras el PATCH viaja pintaba
            // el dato en la ficha del contacto equivocado.
            if (actualizado && detail.value?.contact && detail.value?.id === conversationId) {
                detail.value.contact = { ...detail.value.contact, ...actualizado }
            }

            return true
        } catch (e: any) {
            detailError.value =
                e?.response?.data?.message ?? 'No se pudo actualizar el contacto'

            return false
        }
    }

    /**
     * Reintenta un mensaje que fallo.
     *
     * Antes de esto un fallo no tenia salida: el agente veia la burbuja roja y
     * su unica opcion era escribir el texto otra vez a mano.
     *
     * Se actualiza el estado local a 'pending' de inmediato para que la burbuja
     * pase de roja a "Enviando..." sin esperar el 202. El resultado real llega
     * por el evento message.status del WebSocket.
     */
    const retryMessage = async (id: number): Promise<boolean> => {
        retrying.value = id
        sendError.value = null

        const mensaje = detail.value?.messages.find((m) => m.id === id)

        // Se guarda para revertir: si el reintento se rechaza, la burbuja debe
        // volver a mostrar el fallo original y no quedarse en "Enviando...".
        const estadoAnterior = mensaje?.status
        const razonAnterior = mensaje?.failed_reason

        if (mensaje) {
            mensaje.status = 'pending'
            mensaje.failed_reason = null
        }

        try {
            await api.post(`/meta/messages/${id}/retry`)

            return true
        } catch (e: any) {
            if (mensaje && estadoAnterior) {
                mensaje.status = estadoAnterior
                mensaje.failed_reason = razonAnterior ?? null
            }

            sendError.value =
                e?.response?.data?.message ?? 'No se pudo reintentar el mensaje'

            return false
        } finally {
            retrying.value = null
        }
    }

    const clearFilters = () => {
        filters.value = { search: '', channel: '', case: null, mine: false, awaiting: false }
    }

    /*
    |-------------------------------------------------------------------------
    | Entrada de eventos en tiempo real
    |
    | Los llaman los componentes desde useRealtime(). El hook no se suscribe
    | por su cuenta: la suscripción tiene que morir con el componente que la
    | abrió, y este hook es un singleton que nunca se desmonta.
    |-------------------------------------------------------------------------
    */

    /**
     * Llegó un mensaje (evento 'message.created').
     *
     * Cubre los dos casos: uno entrante del cliente y uno saliente enviado por
     * OTRO agente desde otra pestaña.
     */
    const onMessageCreated = (payload: {
        conversation_id: number
        message: ChatMessage
    }): void => {
        const { conversation_id: conversationId, message } = payload

        // MessageCreated se emite a DOS canales (conversations.{id} y inbox) y
        // las dos vistas registran este mismo handler, así que con el chat
        // abierto cada mensaje llega dos veces. La dedup de más abajo salvaba la
        // burbuja, pero no el reordenamiento de la lista ni el loadChats() de la
        // rama else: una conversación nueva disparaba DOS GET /meta/chats
        // simultáneos, y con varios agentes eso es una tormenta de requests.
        if (procesados.has(message.id)) return

        procesados.add(message.id)

        // La ventana se poda para que el Set no crezca sin límite en una sesión
        // larga: solo interesa descartar el eco inmediato del otro canal.
        if (procesados.size > LIMITE_PROCESADOS) {
            const sobran = procesados.size - LIMITE_PROCESADOS
            let quitados = 0

            for (const id of procesados) {
                procesados.delete(id)
                if (++quitados >= sobran) break
            }
        }

        /*
         * Avisar SOLO de los entrantes.
         *
         * Un 'outbound' por el socket es un mensaje que envió otro agente (o
         * este mismo desde otra pestaña): avisarlo haría que el CRM suene cada
         * vez que alguien del equipo responde, que es la mitad del tráfico.
         *
         * Va después de la dedup para que el eco del segundo canal no suene dos
         * veces, y antes de tocar el estado para que el aviso no dependa de que
         * el chat esté abierto — el caso que importa es justo el contrario.
         */
        if (message.direction === 'inbound') {
            sonido.reproducir()

            // El nombre sale de la fila de la bandeja; el payload del mensaje no
            // lo trae. Si la conversación es nueva y no está en la lista, se
            // avisa sin nombre en vez de callarse.
            const nombre =
                chats.value.find((c) => c.id === conversationId)?.contact_name ??
                'Mensaje nuevo'

            avisoEscritorio.mostrar(
                conversationId,
                nombre,
                message.body ?? 'Envió un archivo',
                () => { void openChat(conversationId) },
            )
        }

        // Al chat abierto, si es el suyo.
        if (detail.value?.id === conversationId) {
            // El que envía ya insertó su mensaje al recibir el 202, así que
            // cuando el socket lo devuelve ya está en la lista. Sin esta
            // comprobación la burbuja saldría dos veces.
            const yaEsta = detail.value.messages.some((m) => m.id === message.id)

            if (!yaEsta) {
                detail.value.messages.push(message)
            } else {
                // Puede traer datos que el 202 no tenía (sender resuelto,
                // sent_at), así que se completa en vez de ignorarlo.
                const i = detail.value.messages.findIndex((m) => m.id === message.id)
                if (i !== -1) detail.value.messages[i] = message
            }
        }

        // A la fila de la bandeja, que muestra el último mensaje.
        const fila = chats.value.find((c) => c.id === conversationId)

        if (fila) {
            fila.last_message = message.body ?? ''
            fila.message_time = message.created_at

            // Un mensaje del cliente lo pone a esperar (si no esperaba ya); uno
            // nuestro, sea del CRM o desde el teléfono, lo saca de la espera.
            fila.awaiting_since = message.direction === 'inbound'
                ? (fila.awaiting_since ?? message.created_at)
                : null

            // La lista va ordenada por actividad: el chat que acaba de recibir
            // sube al principio, como en cualquier bandeja.
            const i = chats.value.indexOf(fila)
            if (i > 0) {
                chats.value.splice(i, 1)
                chats.value.unshift(fila)
            }
        } else {
            // Conversación que no estaba en la lista: un contacto nuevo escribió
            // por primera vez. No se puede construir la fila desde el payload
            // del mensaje (falta el nombre, el canal, la ciudad), así que se
            // recarga. Es el único caso que necesita ir al servidor.
            void loadChats()
        }
    }

    /**
     * Cambió el estado de entrega de un mensaje (evento 'message.status').
     *
     * Es lo que cierra el círculo del envío: el mensaje nace 'pending' y esto
     * lo pasa a 'sent' o 'failed' sin que el agente recargue.
     */
    const onMessageStatus = (payload: {
        conversation_id: number
        id: number
        status: MessageStatus
        failed_reason: string | null
        sent_at: string | null
        delivered_at: string | null
        read_at: string | null
    }): void => {
        if (detail.value?.id !== payload.conversation_id) return

        const mensaje = detail.value.messages.find((m) => m.id === payload.id)
        if (!mensaje) return

        mensaje.status = payload.status
        mensaje.failed_reason = payload.failed_reason
        mensaje.sent_at = payload.sent_at
        mensaje.delivered_at = payload.delivered_at
        mensaje.read_at = payload.read_at
    }

    /**
     * Un ticket cambió (evento 'ticket.updated').
     *
     * Puede venir de otro agente moviendo la tarjeta en el Kanban o editando el
     * panel del chat.
     */
    const onTicketUpdated = (payload: {
        conversation_id: number
        ticket: ChatTicket
    }): void => {
        const { conversation_id: conversationId, ticket } = payload

        if (detail.value?.id === conversationId) {
            detail.value.ticket = ticket
        }

        // El badge de la fila lee case_status, que es la etiqueta.
        const fila = chats.value.find((c) => c.id === conversationId)
        if (fila) fila.case_status = ticket.status_label

        // Los contadores de los filtros quedaron viejos.
        void loadCounts()
    }

    return {
        chats,
        detail,
        templates,
        quickReplies,
        filters,
        selectedId,
        selectedChat,
        hasFilters,
        loadingChats,
        loadingDetail,
        sending,
        retrying,
        chatsError,
        detailError,
        templatesError,
        sendError,
        loadChats,
        loadCounts,
        openChat,
        closeChat,
        sendMessage,
        sendTemplate,
        loadQuickReplies,
        retryMessage,
        setConversationStatus,
        updateTicket,
        updateContact,
        clearFilters,
        onMessageCreated,
        onMessageStatus,
        onTicketUpdated,

        /*
         * Controles de los avisos, para que la cabecera pinte el interruptor.
         * Se exponen desde aquí y no importando los composables en el
         * componente para que el interruptor gobierne la MISMA instancia que
         * usa onMessageCreated.
         */
        sonido,
        avisoEscritorio,
    }
}
