<script setup lang="ts">
    import { computed, onMounted, ref } from 'vue'
    import Header from '../header/header.vue'
    import Check from '../../icons/icon.check.vue'
    import Info from '../../icons/icon.info.vue'
    import api from '@/lib/axios'
    import { useInstagramToken } from '@/hooks/useInstagramToken'
    import { useInstagramQuickReplyMenus } from '@/hooks/useInstagramQuickReplyMenus'

    /*
     * Guía paso a paso para dejar el bot de Instagram y las respuestas rápidas
     * configurados, pensada para el equipo del negocio, no para el dev.
     *
     * Cada paso dice si YA está listo (se lee del CRM en vivo, no es una lista
     * para tachar a mano) y trae un botón que lleva a la pantalla exacta. Así
     * la guía sirve también de chequeo: si algo se apaga, el paso vuelve a
     * "Pendiente" sin que nadie tenga que acordarse.
     */

    type Destino = { name: string; query?: Record<string, string> }

    type Paso = {
        id: string
        titulo: string
        resumen: string
        instrucciones: string[]
        nota?: string
        destino?: Destino
        boton?: string
        /** null = este paso no tiene un estado que se pueda leer. */
        listo: boolean | null
    }

    const { token, cargar: cargarToken } = useInstagramToken()
    const { menus, cargar: cargarMenus } = useInstagramQuickReplyMenus()

    // Lo que cada paso necesita saber. Cada carga va por su lado: si una falla,
    // ese paso queda "sin dato" y el resto de la guía funciona igual.
    const plantillas = ref<{ is_active: boolean; is_quick_reply: boolean }[] | null>(null)
    const whatsappListo = ref<boolean | null>(null)
    const comentarios = ref<{ is_active: boolean; broken: boolean } | null>(null)
    const mensajes = ref<{ is_active: boolean; broken: boolean } | null>(null)
    const botones = ref<{ hay: boolean; pendientes: boolean } | null>(null)

    const pedir = async <T,>(ruta: string, leer: (data: any) => T, destino: { value: T | null }): Promise<void> => {
        try {
            const { data } = await api.get(ruta)
            destino.value = leer(data)
        } catch {
            destino.value = null
        }
    }

    onMounted(() => {
        cargarToken()
        cargarMenus()
        pedir('/templates', (d) => (Array.isArray(d?.templates) ? d.templates : []), plantillas)
        pedir('/instagram/bot-settings', (d) => d?.settings?.ready === true, whatsappListo)
        pedir('/instagram/comment-settings', (d) => d?.settings ?? null, comentarios)
        pedir('/instagram/dm-settings', (d) => d?.settings ?? null, mensajes)
        pedir(
            '/instagram/automations',
            (d) => ({
                hay: (d?.ice_breakers?.length ?? 0) + (d?.menu_items?.length ?? 0) > 0,
                pendientes: d?.pending_sync === true,
            }),
            botones,
        )
    })

    const pasos = computed((): Paso[] => [
        {
            id: 'bot',
            titulo: 'Revisa que el bot esté encendido',
            resumen: 'Arriba de Automatizar IG está el «Estado del bot». Verde es que funciona; rojo, que no sale nada por Instagram.',
            instrucciones: [
                'Entra a Automatizar IG y mira la primera tarjeta.',
                'Si dice «El bot de Instagram está funcionando», no hay nada que hacer: el token se renueva solo.',
                'Si está en rojo, sigue los pasos que aparecen ahí para generar un token nuevo en Meta, pégalo y toca «Guardar y encender el bot».',
            ],
            nota: 'Cuando el bot se apaga, también sale un aviso rojo «Instagram apagado» en el menú de la izquierda, en todas las pantallas.',
            destino: { name: 'Instagram Automations' },
            boton: 'Ver el estado del bot',
            listo: token.value === null ? null : token.value.healthy,
        },
        {
            id: 'plantillas',
            titulo: 'Escribe tus plantillas',
            resumen: 'Son los textos que el bot y los agentes mandan: precios, qué incluye cada curso, dirección, horarios.',
            instrucciones: [
                'Ve a Plantillas y toca «Nueva plantilla».',
                'Ponle un nombre que reconozcas (ej: «Curso Valencia — info») y escribe el mensaje.',
                'Puedes usar {{nombre}}, {{ciudad}}, {{curso}} y {{agente}}: se cambian solos por los datos de cada cliente.',
                'Elige la ciudad y el canal si la plantilla es solo para uno.',
            ],
            nota: 'Instagram acepta hasta 1000 caracteres por mensaje. Una plantilla más larga sirve en WhatsApp pero no en Instagram.',
            destino: { name: 'Templates' },
            boton: 'Ir a Plantillas',
            listo: plantillas.value === null ? null : plantillas.value.some((t) => t.is_active),
        },
        {
            id: 'rapidos',
            titulo: 'Activa los mensajes rápidos del chat',
            resumen: 'Las plantillas que más usan los agentes pueden ser un botón encima de la barra de escribir: un clic y se envían.',
            instrucciones: [
                'En Plantillas, abre la plantilla que quieras tener a mano.',
                'Enciende «Botón de respuesta rápida» y guarda.',
                'Ordénalas como el guion de atención: saludo primero, luego precios, horarios, despedida.',
            ],
            nota: 'Caben hasta 8 botones. Las demás plantillas siguen en el desplegable del chat.',
            destino: { name: 'Templates' },
            boton: 'Ir a Plantillas',
            listo: plantillas.value === null ? null : plantillas.value.some((t) => t.is_active && t.is_quick_reply),
        },
        {
            id: 'whatsapp',
            titulo: 'Configura el WhatsApp de inscripciones',
            resumen: 'Adónde manda el bot a quien quiere inscribirse. Le llega un enlace con el mensaje ya escrito.',
            instrucciones: [
                'Ve a Automatizar IG → pestaña «Menús de opciones» → «WhatsApp para inscripciones».',
                'Escribe el número como quieras (ej: 0424-4549563): el CRM lo guarda en el formato correcto.',
                'En «Lo que le llega escrito», {{interes}} se cambia por lo último que tocó el cliente (ej: «Curso Valencia»).',
                'Toca «Probar el enlace» para ver cómo lo recibe el cliente.',
            ],
            nota: 'Cuando alguien toca un botón de WhatsApp, su caso pasa solo a «Interesado» en el Tablero.',
            destino: { name: 'Instagram Automations', query: { tab: 'menus' } },
            boton: 'Configurar WhatsApp',
            listo: whatsappListo.value,
        },
        {
            id: 'menus',
            titulo: 'Arma los menús de opciones',
            resumen: 'Un mensaje con burbujas para tocar. Es lo que guía al cliente sin que tenga que escribir.',
            instrucciones: [
                'En «Menús de opciones», toca «Nuevo menú»: un nombre para reconocerlo y el mensaje que verá el cliente.',
                'Agrega una opción por burbuja (máximo 20 letras cada una) y elige qué hace al tocarla: una plantilla, un texto, abrir otro menú, mandarlo a WhatsApp o dejarlo a un agente.',
                'En las respuestas con información, usa «Después, mostrar las burbujas de…» para que el cliente siga tocando (ej: «Inscribirme», «Otras sedes»).',
            ],
            nota: 'Hoy están armados INFO CURSOS (las sedes) y SEGUIR (Inscribirme / Otras sedes). La vista previa de cada menú muestra cómo lo ve el cliente.',
            destino: { name: 'Instagram Automations', query: { tab: 'menus' } },
            boton: 'Ir a Menús de opciones',
            listo: menus.value.length === 0 ? null : menus.value.some((m) => m.is_complete),
        },
        {
            id: 'comentarios',
            titulo: 'Responde a quien comenta un post',
            resumen: 'Alguien comenta «info» o «precio» y recibe una respuesta debajo del comentario y un mensaje privado con el menú.',
            instrucciones: [
                'Pestaña «Cuando comentan».',
                '«1. Respuesta pública»: el texto que va debajo del comentario. Déjalo en Activo.',
                '«2. Mensaje privado»: elige «Menú de opciones» → INFO CURSOS.',
                '«Solo si el comentario dice…»: las palabras que lo disparan, separadas por comas. Vacío = responde a todos.',
                'Guarda y deja el mensaje privado en Activo.',
            ],
            nota: 'Instagram permite un solo mensaje privado por comentario y hasta 7 días después de comentado.',
            destino: { name: 'Instagram Automations', query: { tab: 'comentarios' } },
            boton: 'Configurar comentarios',
            listo: comentarios.value === null ? null : comentarios.value.is_active && !comentarios.value.broken,
        },
        {
            id: 'mensajes',
            titulo: 'Responde a quien escribe al privado',
            resumen: 'Quien escribe por primera vez recibe el menú al instante, a cualquier hora, sin esperar a un agente.',
            instrucciones: [
                'Pestaña «Cuando escriben».',
                '«A quién responder»: «Solo el primer mensaje» (así el bot no interrumpe una conversación en curso).',
                '«Qué se envía»: «Menú de opciones» → INFO CURSOS.',
                'Deja vacías las palabras clave para responderle a todos, y marcado «No responder si un agente ya tomó el caso».',
                'Guarda y toca Activo.',
            ],
            nota: 'Abajo de esa pestaña está la lista de los últimos intentos: si a alguien no le respondió, ahí dice por qué.',
            destino: { name: 'Instagram Automations', query: { tab: 'mensajes' } },
            boton: 'Configurar mensajes',
            listo: mensajes.value === null ? null : mensajes.value.is_active && !mensajes.value.broken,
        },
        {
            id: 'botones',
            titulo: 'Configura los botones del chat y publícalos',
            resumen: 'Preguntas que el cliente ve al abrir el chat por primera vez (máximo 4) y un menú fijo que siempre está a mano.',
            instrucciones: [
                'Pestaña «Botones del chat».',
                'En «Preguntas frecuentes», agrega las preguntas (ej: «¿A dónde se dicta el curso?», «Quiero inscribirme») y elige qué responde cada una, igual que una opción de menú.',
                'En «Menú del chat», los botones que siempre se ven. Un botón de WhatsApp ahí abre el chat directo.',
                'Al terminar, toca «Publicar en Instagram». Sin ese paso los clientes siguen viendo lo anterior.',
            ],
            nota: 'Un punto amarillo en la pestaña quiere decir que hay cambios sin publicar. Las preguntas frecuentes se ven en la app del teléfono, no en la computadora.',
            destino: { name: 'Instagram Automations', query: { tab: 'botones' } },
            boton: 'Ir a Botones del chat',
            listo: botones.value === null ? null : botones.value.hay && !botones.value.pendientes,
        },
    ])

    const listos = computed(() => pasos.value.filter((p) => p.listo === true).length)

    /** El primer paso que falta: se abre solo para que se vea por dónde seguir. */
    const abierto = ref<string | null>(null)
    const primeroPendiente = computed(() => pasos.value.find((p) => p.listo === false)?.id ?? null)
    const estaAbierto = (id: string): boolean => (abierto.value ?? primeroPendiente.value) === id
    const alternar = (id: string): void => {
        abierto.value = estaAbierto(id) ? '' : id
    }
</script>

<template>
    <div class="flex flex-col min-h-screen">
        <section class="p-2">
            <Header class="hidden md:flex w-full flex-col" />
        </section>

        <div class="flex-1 px-6 lg:px-12 py-10 flex flex-col items-center gap-8">

            <section class="text-center flex flex-col gap-3 max-w-xl">
                <h1 class="font-primary text-3xl text-primary">Guía del bot de Instagram</h1>
                <p class="text-sm text-primary/55 leading-relaxed">
                    Cómo dejar todo configurado, paso a paso. Cada paso dice si ya está listo y tiene un
                    botón que te lleva directo a esa pantalla.
                </p>
                <p class="text-[11px] font-bold uppercase tracking-widest text-primary/40">
                    {{ listos }} de {{ pasos.length }} pasos listos
                </p>
            </section>

            <!-- El recorrido del cliente: para entender qué se está armando antes
                 de tocar nada. -->
            <section class="w-full max-w-3xl flex flex-col gap-3">
                <h2 class="font-primary text-xl text-primary">Así atiende el bot a un cliente</h2>
                <div class="glass-card p-4 grid grid-cols-1 sm:grid-cols-4 gap-2 items-stretch">
                    <div class="rounded-xl border border-primary/10 p-3 flex flex-col gap-1">
                        <p class="text-[10px] font-bold uppercase tracking-widest text-primary/40">1 · Llega</p>
                        <p class="text-xs text-primary leading-relaxed">
                            Comenta un post, escribe al privado o toca una pregunta frecuente.
                        </p>
                    </div>
                    <div class="rounded-xl border border-primary/10 p-3 flex flex-col gap-1">
                        <p class="text-[10px] font-bold uppercase tracking-widest text-primary/40">2 · Elige</p>
                        <p class="text-xs text-primary leading-relaxed">
                            Recibe el menú con las sedes y toca la que le interesa.
                        </p>
                    </div>
                    <div class="rounded-xl border border-primary/10 p-3 flex flex-col gap-1">
                        <p class="text-[10px] font-bold uppercase tracking-widest text-primary/40">3 · Se informa</p>
                        <p class="text-xs text-primary leading-relaxed">
                            Le llega la info (tu plantilla) con dos burbujas: Inscribirme u Otras sedes.
                        </p>
                    </div>
                    <div class="rounded-xl border-2 border-secondary/50 bg-secondary/5 p-3 flex flex-col gap-1">
                        <p class="text-[10px] font-bold uppercase tracking-widest text-secondary">4 · WhatsApp</p>
                        <p class="text-xs text-primary leading-relaxed">
                            Toca Inscribirme: se abre WhatsApp con el mensaje escrito y su caso pasa a Interesado.
                        </p>
                    </div>
                </div>
            </section>

            <!-- Los pasos -->
            <section class="w-full max-w-3xl flex flex-col gap-2">
                <h2 class="font-primary text-xl text-primary mb-1">Paso a paso</h2>

                <article
                    v-for="(paso, i) in pasos"
                    :key="paso.id"
                    class="glass-card overflow-hidden"
                >
                    <button
                        type="button"
                        @click="alternar(paso.id)"
                        :aria-expanded="estaAbierto(paso.id)"
                        class="w-full px-4 py-3 flex items-center gap-3 text-left cursor-pointer"
                    >
                        <span
                            class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold shrink-0"
                            :class="paso.listo === true ? 'bg-green-100 text-green-700' : 'bg-primary/8 text-primary/60'"
                        >
                            <Check v-if="paso.listo === true" />
                            <template v-else>{{ i + 1 }}</template>
                        </span>
                        <span class="flex-1 min-w-0">
                            <span class="block text-sm font-semibold text-primary">{{ paso.titulo }}</span>
                            <span class="block text-[11px] text-primary/50 leading-relaxed">{{ paso.resumen }}</span>
                        </span>
                        <span
                            v-if="paso.listo === true"
                            class="text-[10px] font-bold uppercase tracking-widest px-2 py-1 rounded-full bg-green-100 text-green-700 shrink-0"
                        >Listo</span>
                        <span
                            v-else-if="paso.listo === false"
                            class="text-[10px] font-bold uppercase tracking-widest px-2 py-1 rounded-full bg-amber-100 text-amber-800 shrink-0"
                        >Pendiente</span>
                    </button>

                    <div v-if="estaAbierto(paso.id)" class="px-4 pb-4 pl-14 flex flex-col gap-3">
                        <ol class="text-xs text-primary/80 leading-relaxed list-decimal pl-4 flex flex-col gap-1.5">
                            <li v-for="(linea, j) in paso.instrucciones" :key="j">{{ linea }}</li>
                        </ol>

                        <p
                            v-if="paso.nota"
                            class="text-[11px] text-primary/55 leading-relaxed flex items-start gap-1.5"
                        >
                            <Info class="shrink-0 mt-0.5 text-primary/40" />
                            <span>{{ paso.nota }}</span>
                        </p>

                        <router-link
                            v-if="paso.destino"
                            :to="paso.destino"
                            class="btn-primary text-xs py-2 px-4 self-start"
                        >{{ paso.boton }} →</router-link>
                    </div>
                </article>
            </section>

            <!-- Probar y resolver -->
            <section class="w-full max-w-3xl grid grid-cols-1 md:grid-cols-2 gap-3">
                <div class="glass-card p-4 flex flex-col gap-2">
                    <h2 class="font-primary text-lg text-primary">Pruébalo como cliente</h2>
                    <ol class="text-xs text-primary/80 leading-relaxed list-decimal pl-4 flex flex-col gap-1.5">
                        <li>Desde otra cuenta de Instagram que nunca le haya escrito a @reinoaromas, abre su chat en el teléfono.</li>
                        <li>Toca una pregunta frecuente y sigue las burbujas hasta «Inscribirme»: debe abrirse WhatsApp con el mensaje escrito.</li>
                        <li>Comenta «info» en un post: debe salir la respuesta pública y llegar el mensaje privado.</li>
                        <li>En el CRM, la conversación aparece en Mensajería y el caso en el Tablero como Interesado.</li>
                    </ol>
                </div>

                <div class="glass-card p-4 flex flex-col gap-2">
                    <h2 class="font-primary text-lg text-primary">Si algo no funciona</h2>
                    <ul class="text-xs text-primary/80 leading-relaxed flex flex-col gap-1.5">
                        <li><strong>Aviso rojo «Instagram apagado»</strong>: el token venció. Ve al paso 1.</li>
                        <li><strong>«Hay cambios sin publicar»</strong>: toca «Publicar en Instagram» en Botones del chat.</li>
                        <li><strong>Un botón dice «Sin respuesta»</strong>: su plantilla se borró o se desactivó. Edítalo y elige otra.</li>
                        <li><strong>A alguien no le respondió</strong>: mira «últimos intentos» en Cuando escriben o Cuando comentan; ahí dice el motivo.</li>
                    </ul>
                </div>
            </section>
        </div>
    </div>
</template>
