<script setup lang="ts">
    import { computed, onMounted, ref } from 'vue'
    import { useRoute, useRouter } from 'vue-router'
    import Header from '../header/header.vue'
    import Instagram from '../../icons/social/icon.instagram.vue'
    import Plus from '../../icons/icon.plus.vue'
    import Close from '../../icons/icon.close.vue'
    import Info from '../../icons/icon.info.vue'
    import CommentDm from './settings.instagramCommentDm.vue'
    import DmAutoReply from './settings.instagramDmAutoReply.vue'
    import QuickReplyMenus from './settings.instagramQuickReplyMenus.vue'
    import BotHealth from './settings.instagramBotHealth.vue'
    import WhatsappSettings from './settings.instagramWhatsapp.vue'
    import FollowUp from './settings.instagramFollowUp.vue'
    import { useModal } from '@/composables/useModal'
    import {
        useInstagramAutomations,
        type AutomationKind,
        type InstagramAutomation,
        type ResponseType,
    } from '@/hooks/useInstagramAutomations'
    import api from '@/lib/axios'
    import { useInstagramQuickReplyMenus } from '@/hooks/useInstagramQuickReplyMenus'

    /*
     * Instagram no tiene WhatsApp Flows. Ice Breakers (preguntas frecuentes
     * antes de escribir) y Persistent Menu (menú fijo en el chat) son lo más
     * cercano, y esta vista es donde se configuran sin entrar al panel de Meta.
     */
    const {
        iceBreakers,
        menuItems,
        limits,
        pendingSync,
        cargando,
        sincronizando,
        error,
        ultimoResultado,
        puedeAgregarIceBreaker,
        puedeAgregarMenuItem,
        roto,
        cargar,
        crear,
        actualizar,
        eliminar,
        sincronizar,
    } = useInstagramAutomations()

    /*
     * Las plantillas se piden directo, igual que en templates.home.vue: no hay
     * un hook de plantillas en el proyecto y crear uno solo para este selector
     * seria mas codigo que el que ahorra.
     */
    type PlantillaBreve = { id: number; name: string; city: string | null; is_active: boolean }

    const plantillas = ref<PlantillaBreve[]>([])

    const cargarPlantillas = async (): Promise<void> => {
        try {
            const res = await api.get('/templates')

            // El endpoint responde { templates: [...] }, como ya lo lee
            // templates.home.vue. Antes se intentaba `res.data?.data ??
            // res.data`: el primero no existe y el segundo es el OBJETO de la
            // respuesta, asi que `plantillas` terminaba siendo un objeto y
            // cualquier .filter() sobre el reventaba el render del hijo
            // ("t.plantillas.filter is not a function") en cuanto se pintaba
            // el bloque de Plantilla.
            plantillas.value = Array.isArray(res.data?.templates) ? res.data.templates : []
        } catch {
            // El selector queda vacio y el aviso de "sin respuesta" hace el
            // resto: no vale la pena romper la vista por esto.
        }
    }

    onMounted(() => {
        cargar()
        cargarPlantillas()
    })

    /*
     * Pestañas por lo que HACE el cliente, no por cómo se llama la función de
     * Meta. Antes las cinco secciones iban apiladas en una sola página
     * larguísima, y para tocar la respuesta al buzón había que pasar por los
     * ice breakers, el menú, el DM por comentario y una lista de 20 intentos.
     *
     * La pestaña va en la URL (?tab=) para que un enlace o un refresh caigan
     * en la misma, y "Cuando comentan" es la primera porque es la que más
     * mensajes manda.
     */
    type Pestana = 'comentarios' | 'mensajes' | 'botones' | 'menus'

    const PESTANAS: { id: Pestana; titulo: string; cuando: string }[] = [
        {
            id: 'comentarios',
            titulo: 'Cuando comentan',
            cuando: 'Alguien comenta un post: se le responde en público y le llega un mensaje privado.',
        },
        {
            id: 'mensajes',
            titulo: 'Cuando escriben',
            cuando: 'Alguien escribe al privado: recibe una respuesta al instante, sin esperar a un agente.',
        },
        {
            id: 'botones',
            titulo: 'Botones del chat',
            cuando: 'Preguntas que el cliente ve antes de escribir, y el menú fijo dentro del chat.',
        },
        {
            id: 'menus',
            titulo: 'Menús de opciones',
            cuando: 'Mensajes con burbujas para tocar, y el WhatsApp adonde el bot manda a los interesados.',
        },
    ]

    const route = useRoute()
    const router = useRouter()

    const pestana = computed<Pestana>({
        get: () => {
            const tab = route.query.tab
            return PESTANAS.some((p) => p.id === tab) ? (tab as Pestana) : 'comentarios'
        },
        set: (valor) => {
            router.replace({ query: { ...route.query, tab: valor } })
        },
    })

    const pestanaActual = computed(() => PESTANAS.find((p) => p.id === pestana.value) ?? { cuando: '' })

    /** Botones con algo pendiente: se marca la pestaña para que no pase desapercibido. */
    const botonesPendientes = computed(() => !cargando.value && (pendingSync.value || roto.value))

    /** Solo las activas: una plantilla desactivada no responde nada. */
    const plantillasDisponibles = computed(() => plantillas.value.filter((t) => t.is_active))

    /*
     * Los menús de opciones, para elegir adónde lleva cada botón. El estado del
     * hook es compartido: lo carga la pestaña «Menús de opciones» (que siempre
     * está montada) y un menú recién creado ahí aparece acá sin recargar.
     */
    const { menus: menusDeOpciones } = useInstagramQuickReplyMenus()
    const menusDestino = computed(() => menusDeOpciones.value.filter((m) => m.is_active))

    // --- Modal de alta / edición ---

    const modalAbierto = ref(false)
    const panelModal = ref<HTMLElement | null>(null)
    const editando = ref<InstagramAutomation | null>(null)
    const guardando = ref(false)

    const form = ref({
        kind: 'ice_breaker' as AutomationKind,
        title: '',
        payload: '',
        response_type: 'template' as ResponseType,
        template_id: null as number | null,
        response_text: '',
        target_menu_id: null as number | null,
        sets_city: null as string | null,
        sets_course: '',
        url: '',
        is_active: true,
    })

    /** Las 5 sedes, igual que tickets.city. */
    const SEDES = [
        { valor: 'caracas', etiqueta: 'Caracas' },
        { valor: 'valencia', etiqueta: 'Valencia' },
        { valor: 'barquisimeto', etiqueta: 'Barquisimeto' },
        { valor: 'maracay', etiqueta: 'Maracay' },
        { valor: 'margarita', etiqueta: 'Margarita' },
    ]

    useModal(modalAbierto, () => cerrarModal(), { panel: panelModal })

    const abrirNuevo = (kind: AutomationKind): void => {
        editando.value = null
        form.value = {
            kind,
            title: '',
            payload: '',
            response_type: 'template',
            template_id: null,
            response_text: '',
            target_menu_id: null,
            sets_city: null,
            sets_course: '',
            url: '',
            is_active: true,
        }
        error.value = null
        modalAbierto.value = true
    }

    const abrirEdicion = (boton: InstagramAutomation): void => {
        editando.value = boton
        form.value = {
            kind: boton.kind,
            title: boton.title,
            payload: boton.payload,
            response_type: boton.response_type,
            template_id: boton.template_id,
            response_text: boton.response_text ?? '',
            target_menu_id: boton.target_menu_id,
            sets_city: boton.sets_city,
            sets_course: boton.sets_course ?? '',
            url: boton.url ?? '',
            is_active: boton.is_active,
        }
        error.value = null
        modalAbierto.value = true
    }

    const cerrarModal = (): void => {
        modalAbierto.value = false
        editando.value = null
    }

    /**
     * Sugiere el identificador a partir del título.
     *
     * El payload es lo que Meta devuelve en el webhook y debe ser MAYUSCULAS,
     * números y guión bajo. Pedirle a alguien de negocio que lo escriba a mano
     * es la forma más rápida de que el botón no responda nada, así que se
     * genera solo mientras no lo hayan tocado.
     */
    const payloadTocado = ref(false)

    const alEscribirTitulo = (): void => {
        if (payloadTocado.value || editando.value !== null) return

        form.value.payload = form.value.title
            .normalize('NFD')
            .replace(/[̀-ͯ]/g, '')
            .toUpperCase()
            .replace(/[^A-Z0-9]+/g, '_')
            .replace(/^_+|_+$/g, '')
            .slice(0, 120)
    }

    const guardar = async (): Promise<void> => {
        guardando.value = true

        const tipo = form.value.response_type

        const datos = {
            ...form.value,
            // El backend rechaza url en un ice_breaker; se manda null en vez de
            // cadena vacía para que la validación de 'url' no se dispare. En
            // WhatsApp el enlace lo arma el CRM, no se escribe a mano.
            url: form.value.kind === 'menu_item' && form.value.url !== '' && tipo !== 'whatsapp' ? form.value.url : null,
            response_text: tipo === 'text' || tipo === 'whatsapp' ? form.value.response_text || null : null,
            template_id: tipo === 'template' ? form.value.template_id : null,
            target_menu_id: tipo === 'template' || tipo === 'text' || tipo === 'menu' ? form.value.target_menu_id : null,
            sets_course: form.value.sets_course.trim() || null,
        }

        const ok = editando.value !== null
            ? await actualizar(editando.value.id, datos)
            : await crear(datos)

        guardando.value = false

        if (ok) {
            payloadTocado.value = false
            cerrarModal()
        }
    }

    // --- Borrado ---

    const confirmandoBorrado = ref<InstagramAutomation | null>(null)
    const panelBorrado = ref<HTMLElement | null>(null)

    useModal(confirmandoBorrado, () => (confirmandoBorrado.value = null), {
        panel: panelBorrado,
        // Escape no cierra una confirmación destructiva: es demasiado fácil
        // pulsarlo sin querer.
        cerrarConEscape: false,
    })

    const confirmarBorrado = async (): Promise<void> => {
        if (confirmandoBorrado.value === null) return

        await eliminar(confirmandoBorrado.value.id)
        confirmandoBorrado.value = null
    }

    const etiquetaRespuesta = (b: InstagramAutomation): string => {
        if (b.url) return 'Abre un enlace'

        if (b.response_type === 'whatsapp') return '→ Manda a WhatsApp'
        if (b.response_type === 'menu') return b.target_menu_name ? `→ Abre «${b.target_menu_name}»` : 'Menú sin elegir'
        if (b.response_type === 'handoff') return 'Lo atiende un agente'

        const base = b.response_type === 'text'
            ? 'Texto fijo'
            : (b.template_name !== null ? `Plantilla: ${b.template_name}` : 'Plantilla borrada')

        // El siguiente paso, para ver el flujo sin abrir cada botón.
        return b.target_menu_name ? `${base} · luego «${b.target_menu_name}»` : base
    }
</script>

<template>
    <div class="flex flex-col min-h-screen">

        <section class="p-2">
            <Header class="hidden md:flex w-full flex-col" />
        </section>

        <div class="flex-1 px-6 lg:px-12 py-10 flex flex-col items-center gap-8">

            <!-- Intro -->
            <section class="text-center flex flex-col gap-3 max-w-xl">
                <h1 class="font-primary text-3xl text-primary">Automatizaciones de Instagram</h1>
                <p class="text-sm text-primary/55 leading-relaxed">
                    Lo que Instagram responde solo, ordenado según lo que hace el cliente.
                </p>
                <router-link
                    :to="{ name: 'Guide' }"
                    class="text-xs font-semibold text-secondary underline self-center"
                >¿Primera vez? Sigue la guía paso a paso →</router-link>
            </section>

            <!-- ¿El bot está funcionando? Primero que todo: si el token no
                 sirve, nada de lo de abajo se envía. -->
            <BotHealth />

            <!-- Pestañas -->
            <div class="w-full max-w-3xl flex flex-col gap-3">
                <nav
                    role="tablist"
                    aria-label="Automatizaciones de Instagram"
                    class="grid grid-cols-2 sm:grid-cols-4 gap-1.5 p-1.5 rounded-2xl bg-primary/5 border border-primary/8"
                >
                    <button
                        v-for="p in PESTANAS"
                        :key="p.id"
                        role="tab"
                        :aria-selected="pestana === p.id"
                        @click="pestana = p.id"
                        class="relative px-3 py-2.5 rounded-xl text-xs font-bold transition-all cursor-pointer"
                        :class="pestana === p.id
                            ? 'bg-surface text-primary shadow-sm'
                            : 'text-primary/50 hover:text-primary hover:bg-primary/5'"
                    >
                        {{ p.titulo }}
                        <span
                            v-if="p.id === 'botones' && botonesPendientes"
                            class="absolute top-1.5 right-1.5 w-2 h-2 rounded-full"
                            :class="roto ? 'bg-red-500' : 'bg-amber-400'"
                            :aria-label="roto ? 'Hay botones sin respuesta' : 'Hay cambios sin publicar'"
                        ></span>
                    </button>
                </nav>

                <p class="text-xs text-primary/55 text-center leading-relaxed">
                    {{ pestanaActual.cuando }}
                </p>
            </div>

            <!-- Botones del chat (Ice Breakers + Persistent Menu). v-show y no
                 v-if en las cuatro: cada sección carga sus datos al montarse, y
                 así cambiar de pestaña no los vuelve a pedir ni pierde lo que
                 se estaba escribiendo. -->
            <div v-show="pestana === 'botones'" class="w-full flex flex-col items-center gap-8">

            <!-- Aviso: hay cambios sin enviar a Instagram -->
            <div
                v-if="pendingSync && !cargando"
                class="w-full max-w-3xl px-4 py-3 rounded-xl bg-amber-50 border border-amber-200 flex items-start gap-2.5"
            >
                <Info class="text-amber-500 shrink-0 mt-0.5" />
                <div class="flex-1 text-xs text-amber-900 leading-relaxed">
                    <p class="font-bold">Hay cambios sin publicar</p>
                    <p>
                        Los clientes siguen viendo la configuración anterior hasta que
                        la envíes a Instagram.
                    </p>
                </div>
                <button
                    @click="sincronizar"
                    :disabled="sincronizando"
                    class="btn-primary text-xs py-2 px-4 shrink-0 disabled:opacity-50 disabled:cursor-not-allowed"
                >
                    {{ sincronizando ? 'Enviando...' : 'Publicar' }}
                </button>
            </div>

            <!-- Aviso: botones apuntando a plantillas muertas -->
            <div
                v-if="roto && !cargando"
                class="w-full max-w-3xl px-4 py-3 rounded-xl bg-red-50 border border-red-200 flex items-start gap-2.5"
            >
                <Info class="text-red-500 shrink-0 mt-0.5" />
                <p class="text-xs text-red-900 leading-relaxed">
                    <span class="font-bold">Hay botones sin respuesta.</span>
                    Apuntan a una plantilla borrada o desactivada: si alguien los toca,
                    no recibirá nada y el caso queda esperando a un agente.
                </p>
            </div>

            <p v-if="error" class="text-xs text-red-600 max-w-3xl">{{ error }}</p>

            <p v-if="ultimoResultado" class="text-xs text-primary/60 max-w-3xl">
                {{ ultimoResultado }}
            </p>

            <!-- Ice Breakers -->
            <section class="w-full max-w-3xl flex flex-col gap-3">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <h2 class="font-primary text-xl text-primary flex items-center gap-2">
                            <Instagram class="text-secondary" />
                            Preguntas frecuentes
                        </h2>
                        <p class="text-xs text-primary/50 mt-0.5">
                            Se muestran ANTES de que el cliente escriba.
                            Máximo {{ limits.ice_breakers }}.
                        </p>
                    </div>
                    <button
                        @click="abrirNuevo('ice_breaker')"
                        :disabled="!puedeAgregarIceBreaker"
                        class="btn-primary text-xs py-2 px-4 shrink-0 disabled:opacity-40 disabled:cursor-not-allowed"
                        :title="puedeAgregarIceBreaker ? '' : `Instagram permite solo ${limits.ice_breakers}`"
                    >
                        <Plus /> Agregar
                    </button>
                </div>

                <p v-if="cargando" class="text-sm text-primary/40 py-4">Cargando...</p>

                <p v-else-if="iceBreakers.length === 0" class="glass-card p-6 text-sm text-primary/50 text-center">
                    Sin preguntas configuradas. El cliente verá el chat vacío y tendrá
                    que escribir por su cuenta.
                </p>

                <div v-else class="flex flex-col gap-2">
                    <div
                        v-for="b in iceBreakers"
                        :key="b.id"
                        class="glass-card px-4 py-3 flex items-center gap-3"
                        :class="{ 'opacity-50': !b.is_active }"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold text-primary truncate">{{ b.title }}</p>
                            <p class="text-[11px] text-primary/45">
                                {{ etiquetaRespuesta(b) }}
                                <span v-if="b.hits > 0"> · {{ b.hits }} {{ b.hits === 1 ? 'toque' : 'toques' }}</span>
                            </p>
                        </div>

                        <span
                            v-if="b.broken"
                            class="text-[10px] font-bold uppercase tracking-widest px-2 py-1 rounded-full bg-red-100 text-red-700 shrink-0"
                        >Sin respuesta</span>

                        <span
                            v-else-if="b.needs_sync"
                            class="text-[10px] font-bold uppercase tracking-widest px-2 py-1 rounded-full bg-amber-100 text-amber-800 shrink-0"
                        >Sin publicar</span>

                        <button
                            @click="abrirEdicion(b)"
                            class="text-[11px] font-bold uppercase tracking-widest text-secondary hover:text-accent-hover transition-colors cursor-pointer shrink-0"
                        >Editar</button>

                        <button
                            @click="confirmandoBorrado = b"
                            class="p-1.5 rounded-lg text-primary/30 hover:text-red-500 hover:bg-red-50 transition-colors cursor-pointer shrink-0"
                            aria-label="Eliminar"
                        ><Close /></button>
                    </div>
                </div>
            </section>

            <!-- Persistent Menu -->
            <section class="w-full max-w-3xl flex flex-col gap-3">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <h2 class="font-primary text-xl text-primary">Menú del chat</h2>
                        <p class="text-xs text-primary/50 mt-0.5">
                            Siempre visible dentro de la conversación.
                            Recomendado hasta {{ limits.menu_items }}.
                        </p>
                    </div>
                    <button
                        @click="abrirNuevo('menu_item')"
                        :disabled="!puedeAgregarMenuItem"
                        class="btn-primary text-xs py-2 px-4 shrink-0 disabled:opacity-40 disabled:cursor-not-allowed"
                    >
                        <Plus /> Agregar
                    </button>
                </div>

                <p v-if="cargando" class="text-sm text-primary/40 py-4">Cargando...</p>

                <p v-else-if="menuItems.length === 0" class="glass-card p-6 text-sm text-primary/50 text-center">
                    Sin menú configurado.
                </p>

                <div v-else class="flex flex-col gap-2">
                    <div
                        v-for="b in menuItems"
                        :key="b.id"
                        class="glass-card px-4 py-3 flex items-center gap-3"
                        :class="{ 'opacity-50': !b.is_active }"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold text-primary truncate">{{ b.title }}</p>
                            <p class="text-[11px] text-primary/45">
                                {{ etiquetaRespuesta(b) }}
                                <span v-if="b.hits > 0"> · {{ b.hits }} {{ b.hits === 1 ? 'toque' : 'toques' }}</span>
                            </p>
                        </div>

                        <span
                            v-if="b.broken"
                            class="text-[10px] font-bold uppercase tracking-widest px-2 py-1 rounded-full bg-red-100 text-red-700 shrink-0"
                        >Sin respuesta</span>

                        <span
                            v-else-if="b.needs_sync"
                            class="text-[10px] font-bold uppercase tracking-widest px-2 py-1 rounded-full bg-amber-100 text-amber-800 shrink-0"
                        >Sin publicar</span>

                        <button
                            @click="abrirEdicion(b)"
                            class="text-[11px] font-bold uppercase tracking-widest text-secondary hover:text-accent-hover transition-colors cursor-pointer shrink-0"
                        >Editar</button>

                        <button
                            @click="confirmandoBorrado = b"
                            class="p-1.5 rounded-lg text-primary/30 hover:text-red-500 hover:bg-red-50 transition-colors cursor-pointer shrink-0"
                            aria-label="Eliminar"
                        ><Close /></button>
                    </div>
                </div>
            </section>

            <!-- Publicar.

                 El resultado se repite acá y no solo arriba: este boton esta al
                 final de la lista, asi que quien lo toca no ve el aviso de la
                 cabecera y la sincronizacion parece no hacer nada. -->
            <section class="w-full max-w-3xl flex flex-col items-center gap-2 pt-2">
                <button
                    @click="sincronizar"
                    :disabled="sincronizando || cargando"
                    class="btn-primary text-sm py-2.5 px-6 disabled:opacity-50 disabled:cursor-not-allowed"
                >
                    {{ sincronizando ? 'Enviando a Instagram...' : 'Publicar en Instagram' }}
                </button>

                <p v-if="error" class="text-xs text-red-600 text-center">{{ error }}</p>

                <p v-else-if="ultimoResultado" class="text-xs text-primary/60 text-center">
                    {{ ultimoResultado }}
                </p>
            </section>

            <p class="text-[11px] text-primary/40 max-w-xl text-center leading-relaxed">
                Instagram no actualiza el menú en tiempo real: quien ya tenga el chat
                abierto verá los cambios al refrescar su bandeja.
            </p>
            </div>

            <!-- DM a quien comenta un post. A diferencia de los botones, esto
                 NO se publica en Meta: el mensaje se manda al recibir el webhook
                 del comentario. -->
            <div v-show="pestana === 'comentarios'" class="w-full flex flex-col items-center">
                <CommentDm :plantillas="plantillas" />
            </div>

            <!-- Respuesta a quien escribe un DM: el mismo «Instagram responde
                 solo» visto desde el buzón. -->
            <div v-show="pestana === 'mensajes'" class="w-full flex flex-col items-center gap-8">
                <DmAutoReply :plantillas="plantillas" />
                <!-- El paso siguiente a la respuesta: el recordatorio a quien
                     no contestó, antes de que cierre su ventana de 24 h. -->
                <FollowUp />
            </div>

            <!-- Menús de opciones (Quick Replies). Los usan las dos pestañas de
                 arriba; se editan acá para no repetir el editor en cada una. -->
            <div v-show="pestana === 'menus'" class="w-full flex flex-col items-center gap-8">
                <WhatsappSettings />
                <QuickReplyMenus :plantillas="plantillas" />
            </div>
        </div>

        <!-- Modal de alta / edición -->
        <Teleport to="body">
            <Transition name="fade">
                <div v-if="modalAbierto" class="fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div class="absolute inset-0 bg-primary/30 backdrop-blur-sm" @click="cerrarModal" />

                    <div
                        ref="panelModal"
                        role="dialog"
                        aria-modal="true"
                        aria-label="Configurar botón"
                        class="relative w-full max-w-md bg-surface rounded-2xl shadow-2xl max-h-[90dvh] overflow-y-auto"
                    >
                        <header class="px-6 py-5 border-b border-primary/8 flex items-center justify-between gap-3">
                            <h2 class="font-primary text-lg text-primary">
                                {{ editando ? 'Editar botón' : 'Nuevo botón' }}
                            </h2>
                            <button
                                @click="cerrarModal"
                                class="p-2 rounded-xl hover:bg-primary/5 text-primary/40 hover:text-primary transition-colors cursor-pointer"
                                aria-label="Cerrar"
                            ><Close /></button>
                        </header>

                        <div class="px-6 py-5 flex flex-col gap-4">

                            <label class="flex flex-col gap-1">
                                <span class="text-[11px] font-semibold text-primary/60">
                                    Texto del botón
                                </span>
                                <input
                                    v-model="form.title"
                                    @input="alEscribirTitulo"
                                    type="text"
                                    maxlength="80"
                                    placeholder="¿Cuánto cuesta el curso?"
                                    class="input-group text-sm py-2 px-3 w-full"
                                >
                            </label>

                            <label class="flex flex-col gap-1">
                                <span class="text-[11px] font-semibold text-primary/60">
                                    Identificador interno
                                </span>
                                <input
                                    v-model="form.payload"
                                    @input="payloadTocado = true"
                                    type="text"
                                    placeholder="PRECIO_CURSO"
                                    class="input-group text-sm py-2 px-3 w-full font-mono"
                                >
                                <span class="text-[10px] text-primary/40 leading-relaxed">
                                    Solo MAYÚSCULAS, números y guión bajo. Se genera solo
                                    desde el texto; no hace falta tocarlo.
                                </span>
                            </label>

                            <label class="flex flex-col gap-1">
                                <span class="text-[11px] font-semibold text-primary/60">¿Qué responde?</span>
                                <select v-model="form.response_type" class="input-group text-sm py-2 px-3 w-full cursor-pointer">
                                    <option value="template">Una plantilla</option>
                                    <option value="text">Un texto que escribo acá</option>
                                    <option value="menu">Abrir un menú de opciones</option>
                                    <option value="whatsapp">Mandarlo a WhatsApp</option>
                                    <option value="handoff">Nada, lo atiende un agente</option>
                                </select>
                                <span
                                    v-if="form.response_type === 'whatsapp' && form.kind === 'menu_item'"
                                    class="text-[10px] text-primary/40 leading-relaxed"
                                >
                                    En el menú del chat es un enlace directo: un toque y se abre WhatsApp.
                                </span>
                            </label>

                            <label v-if="form.response_type === 'menu'" class="flex flex-col gap-1">
                                <span class="text-[11px] font-semibold text-primary/60">Menú que se abre</span>
                                <select v-model="form.target_menu_id" class="input-group text-sm py-2 px-3 w-full cursor-pointer">
                                    <option :value="null">Elige uno...</option>
                                    <option v-for="m in menusDestino" :key="m.id" :value="m.id">{{ m.name }}</option>
                                </select>
                                <span v-if="menusDestino.length === 0" class="text-[10px] text-primary/40">
                                    Todavía no hay menús: créalos en la pestaña «Menús de opciones».
                                </span>
                            </label>

                            <label v-if="form.response_type === 'whatsapp'" class="flex flex-col gap-1">
                                <span class="text-[11px] font-semibold text-primary/60">
                                    Lo que le llega escrito en WhatsApp (opcional)
                                </span>
                                <textarea
                                    v-model="form.response_text"
                                    rows="2"
                                    maxlength="500"
                                    class="input-group text-sm py-2 px-3 w-full resize-none"
                                    placeholder="Hola 👋 vengo de Instagram y quiero inscribirme"
                                />
                                <span class="text-[10px] text-primary/40 leading-relaxed">
                                    Vacío usa el texto de la configuración de WhatsApp. El caso pasa a
                                    <strong>Interesado</strong> en el tablero.
                                </span>
                            </label>

                            <label v-if="form.response_type === 'template'" class="flex flex-col gap-1">
                                <span class="text-[11px] font-semibold text-primary/60">Plantilla</span>
                                <select v-model="form.template_id" class="input-group text-sm py-2 px-3 w-full cursor-pointer">
                                    <option :value="null">Elegí una...</option>
                                    <option v-for="t in plantillasDisponibles" :key="t.id" :value="t.id">
                                        {{ t.name }}{{ t.city ? ` — ${t.city}` : '' }}
                                    </option>
                                </select>
                            </label>

                            <label v-if="form.response_type === 'text'" class="flex flex-col gap-1">
                                <span class="text-[11px] font-semibold text-primary/60">Respuesta</span>
                                <textarea
                                    v-model="form.response_text"
                                    rows="4"
                                    maxlength="900"
                                    class="input-group text-sm py-2 px-3 w-full resize-none"
                                    placeholder="¡Hola! El curso cuesta..."
                                />
                            </label>

                            <!-- El siguiente paso: sin esto la persona recibe la
                                 respuesta y no tiene nada más que tocar. -->
                            <label
                                v-if="form.response_type === 'template' || form.response_type === 'text'"
                                class="flex flex-col gap-1"
                            >
                                <span class="text-[11px] font-semibold text-primary/60">
                                    Después, mostrar las burbujas de
                                </span>
                                <select v-model="form.target_menu_id" class="input-group text-sm py-2 px-3 w-full cursor-pointer">
                                    <option :value="null">Ninguno (la conversación termina acá)</option>
                                    <option v-for="m in menusDestino" :key="m.id" :value="m.id">{{ m.name }}</option>
                                </select>
                                <span class="text-[10px] text-primary/40 leading-relaxed">
                                    Van en el mismo mensaje que la respuesta, para que siga tocando.
                                </span>
                            </label>

                            <label v-if="form.kind === 'menu_item' && form.response_type !== 'whatsapp'" class="flex flex-col gap-1">
                                <span class="text-[11px] font-semibold text-primary/60">
                                    Enlace (opcional)
                                </span>
                                <input
                                    v-model="form.url"
                                    type="url"
                                    placeholder="https://reinoaromas.tech"
                                    class="input-group text-sm py-2 px-3 w-full"
                                >
                                <span class="text-[10px] text-primary/40 leading-relaxed">
                                    Si lo llenás, el botón abre esa página en vez de responder
                                    un mensaje.
                                </span>
                            </label>

                            <!-- Lo que el caso aprende al tocarlo: sede y curso. -->
                            <div class="grid grid-cols-2 gap-2">
                                <label class="flex flex-col gap-1">
                                    <span class="text-[11px] font-semibold text-primary/60">Registrar sede</span>
                                    <select v-model="form.sets_city" class="input-group text-sm py-2 px-3 w-full cursor-pointer">
                                        <option :value="null">—</option>
                                        <option v-for="s in SEDES" :key="s.valor" :value="s.valor">{{ s.etiqueta }}</option>
                                    </select>
                                </label>
                                <label class="flex flex-col gap-1">
                                    <span class="text-[11px] font-semibold text-primary/60">Registrar curso</span>
                                    <input v-model="form.sets_course" type="text" maxlength="120" placeholder="Velas, Jabones..." class="input-group text-sm py-2 px-3 w-full">
                                </label>
                            </div>

                            <label class="flex items-center gap-2 cursor-pointer">
                                <input v-model="form.is_active" type="checkbox" class="cursor-pointer">
                                <span class="text-xs text-primary/70">Activo</span>
                            </label>

                            <p v-if="error" class="text-xs text-red-600">{{ error }}</p>
                        </div>

                        <footer class="px-6 py-4 border-t border-primary/8 flex gap-2">
                            <button
                                @click="guardar"
                                :disabled="guardando"
                                class="btn-primary text-xs py-2 px-4 disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                {{ guardando ? 'Guardando...' : 'Guardar' }}
                            </button>
                            <button
                                @click="cerrarModal"
                                class="text-xs font-semibold text-primary/50 hover:text-primary px-3 py-2 rounded-xl hover:bg-primary/5 transition-colors cursor-pointer"
                            >Cancelar</button>
                        </footer>
                    </div>
                </div>
            </Transition>
        </Teleport>

        <!-- Confirmar borrado -->
        <Teleport to="body">
            <Transition name="fade">
                <div v-if="confirmandoBorrado" class="fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div class="absolute inset-0 bg-primary/30 backdrop-blur-sm" />

                    <div
                        ref="panelBorrado"
                        role="dialog"
                        aria-modal="true"
                        class="relative w-full max-w-sm bg-surface rounded-2xl shadow-2xl p-6 flex flex-col gap-4"
                    >
                        <h2 class="font-primary text-lg text-primary">¿Eliminar este botón?</h2>
                        <p class="text-sm text-primary/60 leading-relaxed">
                            «{{ confirmandoBorrado.title }}» dejará de aparecer en Instagram
                            cuando publiques los cambios.
                        </p>
                        <div class="flex gap-2">
                            <button
                                @click="confirmarBorrado"
                                class="text-xs font-bold uppercase tracking-widest bg-red-500 hover:bg-red-600 text-white py-2 px-4 rounded-xl transition-colors cursor-pointer"
                            >Eliminar</button>
                            <button
                                @click="confirmandoBorrado = null"
                                class="text-xs font-semibold text-primary/50 hover:text-primary px-3 py-2 rounded-xl hover:bg-primary/5 transition-colors cursor-pointer"
                            >Cancelar</button>
                        </div>
                    </div>
                </div>
            </Transition>
        </Teleport>
    </div>
</template>
