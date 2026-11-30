import { computed, ref } from 'vue'
import api from '@/lib/axios'

/**
 * Estado del token de Instagram, el que hace que el bot pueda hablar.
 *
 * Existe por el apagón del 2026-11-02: el token se venció y durante cuatro
 * semanas nada de lo que el bot mandaba por Instagram llegó, sin un solo aviso
 * en el CRM. Ahora lo consumen dos sitios: el aviso rojo que se ve en todas
 * las pantallas y la tarjeta "Estado del bot" de Automatizar IG.
 *
 * El estado vive FUERA de la función a propósito: es uno solo para toda la
 * app. Así, al pegar un token nuevo en la tarjeta, el aviso de arriba se apaga
 * en el acto sin recargar la página.
 *
 * OJO: el baseURL de axios ya es `/api`, las rutas NO llevan `/api` delante.
 */

export type InstagramTokenStatus =
    | 'ok'
    | 'expiring'
    | 'unverified'
    | 'rejected'
    | 'expired'
    | 'missing'

export type InstagramTokenState = {
    status: InstagramTokenStatus
    /** El bot puede enviar (ok, por vencer o sin verificar todavía). */
    healthy: boolean
    source: 'crm' | 'env' | null
    account_username: string | null
    expires_at: string | null
    days_left: number | null
    obtained_at: string | null
    refreshed_at: string | null
    checked_at: string | null
    /** El mensaje de Meta al rechazarlo. */
    error: string | null
    error_at: string | null
    /** false = el cron del servidor no está corriendo; null = no se sabe aún. */
    scheduler_ok: boolean | null
    /** Envíos del bot que fallaron (cola, DM por comentario, menús directos). */
    failures?: { last_hour: number; today: number }
    /** Fallaron 5 o más en la última hora: algo anda mal aunque el token sirva. */
    failing?: boolean
}

const token = ref<InstagramTokenState | null>(null)
const cargando = ref(false)
const verificando = ref(false)
const guardando = ref(false)
const error = ref<string | null>(null)
const aviso = ref<string | null>(null)

export function useInstagramToken() {
    /** El bot NO puede enviar nada: hay que actuar ya. */
    const caido = computed(() => token.value !== null && !token.value.healthy)

    /** El token sirve pero los envíos están fallando (permiso, límite, Meta). */
    const fallando = computed(() => token.value !== null && token.value.healthy && token.value.failing === true)

    const cargar = async (): Promise<void> => {
        cargando.value = true

        try {
            const { data } = await api.get('/instagram/token')
            token.value = data.token ?? null
        } catch {
            // Silencioso a propósito: este estado se pide desde el layout en
            // todas las pantallas, y un fallo de red no debe pintar errores en
            // la bandeja. La tarjeta de Automatizar IG muestra su propio error.
        } finally {
            cargando.value = false
        }
    }

    /** Pregunta a Meta en el momento, sin esperar al cron. */
    const verificar = async (): Promise<void> => {
        verificando.value = true
        error.value = null
        aviso.value = null

        try {
            const { data } = await api.post('/instagram/token/verify')
            token.value = data.token ?? token.value

            if (data.ok) {
                aviso.value = 'Meta confirmó que el token funciona.'
            } else {
                error.value = data.error ?? 'Meta rechazó el token.'
            }
        } catch (e: unknown) {
            error.value = mensajeDeError(e, 'No se pudo verificar ahora. Intenta de nuevo.')
        } finally {
            verificando.value = false
        }
    }

    /** Guarda un token recién generado en el panel de Meta. */
    const guardar = async (accessToken: string): Promise<boolean> => {
        guardando.value = true
        error.value = null
        aviso.value = null

        try {
            const { data } = await api.post('/instagram/token', { access_token: accessToken.trim() })
            token.value = data.token ?? token.value
            aviso.value = '¡Listo! El bot de Instagram vuelve a funcionar.'

            return true
        } catch (e: unknown) {
            error.value = mensajeDeError(e, 'No se pudo guardar el token.')

            return false
        } finally {
            guardando.value = false
        }
    }

    return {
        token,
        caido,
        fallando,
        cargando,
        verificando,
        guardando,
        error,
        aviso,
        cargar,
        verificar,
        guardar,
    }
}

/** El primer error de validación si vino, el `message` si no, el genérico al final. */
function mensajeDeError(e: unknown, porDefecto: string): string {
    const respuesta = (e as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })
        ?.response?.data

    const primerError = respuesta?.errors ? Object.values(respuesta.errors)[0]?.[0] : undefined

    return primerError ?? respuesta?.message ?? porDefecto
}
