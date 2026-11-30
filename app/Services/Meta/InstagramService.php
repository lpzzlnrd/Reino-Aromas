<?php

namespace App\Services\Meta;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InstagramAutomation;
use App\Models\InstagramBotSetting;
use App\Models\InstagramQuickReplyMenu;
use App\Models\Message;
use App\Models\Ticket;
use App\Services\ContactService;
use App\Services\ConversationService;
use App\Services\OutboundMessageService;
use App\Services\TemplateService;
use App\Services\TicketService;
use App\Services\ActivityLogService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class InstagramService
{
    /**
     * Tope de caracteres que Instagram acepta en un DM.
     *
     * Pasarse devuelve el error 100 con subcódigo 2534038, y Meta lo manda
     * traducido al idioma de la app — en chino, lo que deja al agente sin
     * entender por qué su mensaje no salió. Se valida acá antes de llamar a
     * Meta para fallar con un texto que el agente sí puede leer.
     *
     * OJO: el editor de plantillas permite hasta 4000 caracteres porque ese es
     * el tope cómodo de WhatsApp (4096). Una misma plantilla puede ser válida
     * en WhatsApp e inválida en Instagram, y por eso el límite vive acá, en el
     * canal, y no en la validación de la plantilla.
     */
    public const MAX_CARACTERES_DM = 1000;

    /**
     * Subcódigo de Meta para "el mensaje supera el largo permitido".
     *
     * Público porque SendInstagramMessageJob lo consulta para decidir que el
     * fallo es definitivo y no vale la pena reintentar.
     */
    public const SUBCODIGO_MENSAJE_LARGO = 2534038;

    public function __construct(
        private ContactService $contactService,
        private ConversationService $conversationService,
        private TicketService $ticketService,
        private ActivityLogService $activityLogService,
        private OutboundMessageService $outbound,
        private MetaCredentials $credentials = new MetaCredentials(),
    ) {}

    /**
     * Procesa el payload completo del webhook de Instagram.
     * Llamado desde ProcessInstagramMessageJob.
     */
    public function processWebhookPayload(array $payload): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['messaging'] ?? [] as $messaging) {
                $this->handleMessagingEvent($messaging);
            }

            // Los comentarios NO llegan por `messaging` sino por `changes`, que
            // hasta ahora se descartaba en silencio: aunque el topic estuviera
            // suscrito en Meta, no pasaba nada. Mismo patron que los postbacks
            // antes de handlePostback().
            foreach ($entry['changes'] ?? [] as $change) {
                $this->handleChange($change);
            }
        }
    }

    /**
     * Maneja un cambio de `entry.changes`.
     *
     * Hoy solo interesan los comentarios. Los demas campos se ignoran en
     * silencio y no con un warning: la app esta suscrita a varios topics y
     * loguear cada uno llenaria el log de ruido que parece un fallo.
     *
     * @param  array<string, mixed> $change
     */
    private function handleChange(array $change): void
    {
        $field = $change['field'] ?? null;
        $value = $change['value'] ?? [];

        if (! is_array($value)) {
            return;
        }

        // `comments` es el topic de comentarios en posts. `live_comments` es el
        // de directos y trae la misma forma, pero se deja fuera a proposito: un
        // DM automatico en medio de un live es otra conversacion de producto.
        if ($field === 'comments') {
            $this->comentarios()->handleComment($value);
        }
    }

    /**
     * El servicio de comentarios, resuelto tarde.
     *
     * No va en el constructor porque InstagramCommentService depende de este
     * servicio para enviar el DM: inyectarlo al reves cerraria un ciclo que el
     * contenedor no puede construir.
     */
    private function comentarios(): InstagramCommentService
    {
        return app(InstagramCommentService::class);
    }

    /**
     * Maneja un evento de mensajería individual del webhook.
     */
    private function handleMessagingEvent(array $messaging): void
    {
        $senderId = $messaging['sender']['id'] ?? null;
        $messageData = $messaging['message'] ?? null;

        // Instagram manda por el mismo campo 'messaging' los acuses de lectura
        // y de entrega, que traen 'read' o 'delivery' en vez de 'message'. No
        // son errores: se ignoran en silencio. Antes caian en el warning de
        // abajo y llenaban el log de ruido que parecia un fallo.
        if (isset($messaging['read']) || isset($messaging['delivery'])) {
            return;
        }

        // Los botones automaticos (Ice Breakers y Persistent Menu) no llegan
        // como 'message' sino como 'postback'. Se atienden ANTES de exigir
        // messageData, o caerian en el warning de abajo y no harian nada.
        if ($senderId && isset($messaging['postback'])) {
            $this->handlePostback($senderId, $messaging['postback']);

            return;
        }

        if (!$senderId || !$messageData) {
            Log::warning('[Instagram] Evento de mensajería sin sender o message', $messaging);
            return;
        }

        // Un eco es un mensaje que mandó la CUENTA: desde el CRM o desde la
        // app de Instagram del teléfono. Antes se descartaban todos, así que lo
        // que el equipo respondía desde el teléfono no existía para el CRM: el
        // 75% de las conversaciones figuraba "sin respuesta" sin poder saber
        // cuánto era real. Ahora se guardan los que el CRM no conoce.
        if ($messageData['is_echo'] ?? false) {
            $this->guardarEco($messaging, $messageData);

            return;
        }

        $externalId = $messageData['mid'] ?? null;

        // Idempotencia: ignorar si ya procesamos este mensaje
        if ($externalId && Message::where('external_id', $externalId)->exists()) {
            Log::info("[Instagram] Mensaje duplicado ignorado: {$externalId}");
            return;
        }

        // Tocar una burbuja de un menu (quick reply) NO dispara un postback:
        // Meta lo entrega como un 'message' normal que lleva
        // message.quick_reply.payload. Se trata igual que un boton -- el
        // payload es lo que identifica la opcion -- o la persona toca "Curso
        // Valencia" y no recibe nada. Va despues de la idempotencia: el mid si
        // viene aqui, asi que un reintento de Meta no duplica la respuesta.
        $payloadBurbuja = (string) ($messageData['quick_reply']['payload'] ?? '');

        if ($payloadBurbuja !== '') {
            $this->handlePostback($senderId, [
                'payload' => $payloadBurbuja,
                'title'   => (string) ($messageData['text'] ?? ''),
            ], $externalId);

            return;
        }

        // El webhook de Instagram NO trae el nombre: 'sender' solo lleva el id
        // (a diferencia de Messenger, donde sender.name viene en el payload).
        // El username se pide aparte a la User Profile API.
        $perfil = $this->fetchUserProfile($senderId);

        $contact = $this->contactService->findOrCreate('instagram', $senderId, [
            'display_name'        => $perfil['username'] ?? $perfil['name'] ?? null,
            'instagram_handle'    => $perfil['username'] ?? null,
            'profile_picture_url' => $perfil['profile_pic'] ?? null,
        ]);

        $conversation = $this->conversationService->getOrOpenActive($contact);

        $mensaje = $this->storeInboundMessage($conversation, $messageData, $externalId);

        // Origen: un anuncio o un enlace ig.me traen `referral`; si no, escribió
        // directo al privado.
        $this->ticketService->ensureTicketExists(
            $conversation,
            TicketService::origenDesdeReferral($messaging['referral'] ?? $messageData['referral'] ?? null, 'dm'),
        );

        $this->conversationService->updateLastMessageAt($conversation);
        $this->conversationService->refreshWindowStatus($conversation);

        // La respuesta automática va al final y con el mensaje ya persistido:
        // decide mirando cuántos entrantes tiene la conversación, y contarlos
        // antes daría uno de menos. Tampoco lanza — un fallo suyo no puede
        // tumbar el webhook, o Meta reintentaría y el mensaje del cliente se
        // duplicaría en la bandeja.
        $this->autoReply()->responder($conversation, $mensaje, $senderId);
    }

    /**
     * Guarda como saliente un mensaje que la cuenta mandó fuera del CRM.
     *
     * El cliente es el DESTINATARIO del eco. Solo se guarda en una conversación
     * que ya existe: un mensaje que el negocio inicia desde el teléfono a
     * alguien que nunca escribió no es un lead del CRM.
     *
     * Dos defensas contra duplicados, porque el CRM también recibe el eco de
     * lo que él mismo manda: el mid (que el CRM guarda como external_id al
     * enviar) y, si el envío todavía no lo tenía anotado, el mismo texto
     * saliente sin mid en los últimos minutos, al que se le pone el mid.
     *
     * Nunca dispara la respuesta automática ni toca la ventana de 24 h: la
     * ventana la abre el cliente, no nosotros.
     *
     * @param array<string, mixed> $messaging
     * @param array<string, mixed> $messageData
     */
    private function guardarEco(array $messaging, array $messageData): void
    {
        $igsid = (string) ($messaging['recipient']['id'] ?? '');
        $mid   = is_string($messageData['mid'] ?? null) ? $messageData['mid'] : null;

        if ($igsid === '' || ($mid !== null && Message::where('external_id', $mid)->exists())) {
            return;
        }

        $contact = Contact::query()
            ->where('channel', Contact::CHANNEL_INSTAGRAM)
            ->where('channel_id', $igsid)
            ->first();

        $conversation = $contact?->conversations()->latest('id')->first();

        if ($conversation === null) {
            return;
        }

        $texto = is_string($messageData['text'] ?? null) ? $messageData['text'] : null;

        if ($mid !== null && $texto !== null) {
            $sinMid = $conversation->messages()
                ->where('direction', Message::DIRECTION_OUTBOUND)
                ->whereNull('external_id')
                ->where('body', $texto)
                ->where('created_at', '>=', now()->subMinutes(10))
                ->latest('id')
                ->first();

            if ($sinMid !== null) {
                $sinMid->forceFill(['external_id' => $mid])->save();

                return;
            }
        }

        Message::create([
            'conversation_id' => $conversation->id,
            'sender_user_id'  => null,
            'direction'       => Message::DIRECTION_OUTBOUND,
            'channel'         => 'instagram',
            'external_id'     => $mid,
            'type'            => $this->resolveMessageType($messageData),
            'body'            => $texto,
            'media_url'       => $this->extractMediaUrl($messageData),
            // 'origen' distingue lo respondido desde el teléfono de lo enviado
            // por el CRM (sender_user_id null en los dos casos).
            'meta_payload'    => $messageData + ['origen' => 'app_instagram'],
            'status'          => Message::STATUS_SENT,
            'sent_at'         => now(),
        ]);

        $this->conversationService->updateLastMessageAt($conversation);
    }

    /**
     * El servicio de respuesta automática al DM.
     *
     * Se resuelve perezosamente y no por constructor: depende de este mismo
     * servicio para enviar los menús, y pedirlo arriba sería una dependencia
     * circular que el contenedor no puede armar.
     */
    private function autoReply(): InstagramDmAutoReplyService
    {
        return app(InstagramDmAutoReplyService::class);
    }

    /**
     * Persiste el mensaje entrante en la BD.
     */
    private function storeInboundMessage(Conversation $conversation, array $messageData, ?string $externalId): Message
    {
        $type = $this->resolveMessageType($messageData);
        $body = $messageData['text'] ?? null;
        $mediaUrl = $this->extractMediaUrl($messageData);

        return Message::create([
            'conversation_id' => $conversation->id,
            'sender_user_id'  => null,
            'direction'       => 'inbound',
            'channel'         => 'instagram',
            'external_id'     => $externalId,
            'type'            => $type,
            'body'            => $body,
            'media_url'       => $mediaUrl,
            'meta_payload'    => $messageData,
            'status'          => 'delivered',
        ]);
    }

    /**
     * Alguien toco un Ice Breaker o una entrada del Persistent Menu.
     *
     * El `payload` es el string que se configuro en el CRM y que Meta devuelve
     * tal cual: es lo unico que permite saber QUE boton se toco.
     *
     * Se crea contacto, conversacion y ticket igual que con un mensaje normal,
     * porque para el negocio esto ES un lead entrante: la diferencia es que ya
     * viene con una intencion declarada.
     *
     * El titulo del boton se guarda como mensaje entrante para que el agente
     * vea en el chat que pregunto la persona; sin eso, la conversacion
     * empezaria con la respuesta automatica y nadie sabria a que responde.
     *
     * @param array<string, mixed> $postback
     */
    private function handlePostback(string $senderId, array $postback, ?string $externalId = null): void
    {
        $payload = (string) ($postback['payload'] ?? '');
        $titulo  = (string) ($postback['title'] ?? '');

        if ($payload === '') {
            Log::warning('[Instagram] Postback sin payload', $postback);

            return;
        }

        $automatizacion = InstagramAutomation::query()
            ->where('payload', $payload)
            ->first();

        // Un payload que el CRM no conoce: quedo configurado en Meta por fuera,
        // o se borro del CRM sin resincronizar. No se descarta el evento --
        // sigue siendo un lead -- pero se avisa para poder limpiarlo.
        if ($automatizacion === null) {
            Log::warning('[Instagram] Postback de un boton que el CRM no conoce', [
                'payload' => $payload,
                'titulo'  => $titulo,
            ]);
        }

        $perfil = $this->fetchUserProfile($senderId);

        $contact = $this->contactService->findOrCreate('instagram', $senderId, [
            'display_name'        => $perfil['username'] ?? $perfil['name'] ?? null,
            'instagram_handle'    => $perfil['username'] ?? null,
            'profile_picture_url' => $perfil['profile_pic'] ?? null,
        ]);

        $conversation = $this->conversationService->getOrOpenActive($contact);

        // El boton pulsado, como mensaje entrante. external_id null para los
        // postbacks reales: Meta no manda un mid, y la columna es unique -- dos
        // postbacks con external_id vacio chocarian. Las burbujas de un menu
        // si traen el mid del mensaje, que es lo que da la idempotencia.
        $entrante = Message::create([
            'conversation_id' => $conversation->id,
            'sender_user_id'  => null,
            'direction'       => 'inbound',
            'channel'         => 'instagram',
            'external_id'     => $externalId,
            'type'            => 'text',
            'body'            => $titulo !== '' ? $titulo : $payload,
            'meta_payload'    => $postback,
            'status'          => 'delivered',
        ]);

        // Origen: qué botón lo trajo (solo cuenta si es su primer contacto).
        $ticket = $this->ticketService->ensureTicketExists($conversation, [
            'source' => match ($automatizacion?->kind) {
                InstagramAutomation::KIND_ICE_BREAKER => 'ice_breaker',
                InstagramAutomation::KIND_MENU_ITEM   => 'menu',
                InstagramAutomation::KIND_QUICK_REPLY => 'quick_reply',
                default                               => 'dm',
            },
            'ref'   => $payload,
            'label' => $automatizacion?->title ?? $titulo,
        ]);

        // El botón dice sede y curso: quedan en el caso. Antes se guardaba el
        // título del botón ("Que incluye") como curso y la sede quedaba vacía.
        if ($automatizacion !== null) {
            $this->registrarSedeYCurso($ticket, $automatizacion);
        }

        $this->conversationService->updateLastMessageAt($conversation);
        $this->conversationService->refreshWindowStatus($conversation);

        if ($automatizacion === null) {
            return;
        }

        $automatizacion->increment('hits');

        // La salida del flujo: el enlace a WhatsApp con el tema ya escrito.
        if ($automatizacion->response_type === InstagramAutomation::RESPONSE_WHATSAPP) {
            $this->derivarAWhatsApp($conversation, $automatizacion, $entrante);

            return;
        }

        $respuesta = $automatizacion->respuesta();

        // handoff, o una plantilla borrada/desactivada: no se responde nada y
        // el ticket queda en la bandeja para que lo tome un agente. Es
        // deliberado -- mejor silencio que un mensaje vacio.
        if ($respuesta === null || trim($respuesta) === '') {
            Log::info('[Instagram] Boton sin respuesta automatica; queda para un agente', [
                'payload'       => $payload,
                'response_type' => $automatizacion->response_type,
            ]);

            return;
        }

        // La plantilla guarda marcadores ({{nombre}}, {{ciudad}}...): sin
        // renderizarlos el cliente leeria las llaves tal cual.
        $templates = app(TemplateService::class);
        $respuesta = $templates->render(
            $respuesta,
            $templates->valoresPara($conversation->contact, $conversation->ticket),
        );

        // Con burbujas para seguir, la respuesta y las opciones van en el MISMO
        // mensaje: es lo que mantiene a la persona dentro del flujo en vez de
        // dejarla con un texto y nada que tocar.
        $burbujas = $automatizacion->burbujasDeSeguimiento();

        if ($burbujas !== []) {
            $this->enviarConBurbujas($conversation, $senderId, $respuesta, $burbujas);
            $automatizacion->targetMenu?->increment('sends');

            return;
        }

        // Se encola por el servicio comun para que el mensaje quede persistido
        // como 'pending' y visible en el chat aunque la cola este caida.
        $this->outbound->queueTextMessage($conversation, $respuesta);
    }

    /**
     * Copia al caso la sede y el curso que dice el botón tocado.
     *
     * Gana la última elección mientras el caso no esté reservado ni cerrado:
     * quien mira Valencia y después Caracas está interesado en Caracas. Una vez
     * reservado, lo que cuenta es lo que reservó.
     */
    private function registrarSedeYCurso(Ticket $ticket, InstagramAutomation $boton): void
    {
        if (in_array($ticket->status, [Ticket::STATUS_RESERVADO, Ticket::STATUS_CERRADO], true)) {
            return;
        }

        $cambios = array_filter([
            'city'            => $boton->sets_city,
            'course_interest' => $boton->sets_course,
        ], fn ($v) => is_string($v) && $v !== '');

        if ($cambios !== []) {
            $ticket->update($cambios);
        }
    }

    /**
     * Manda un texto con burbujas y lo deja registrado en el chat.
     *
     * Va directo a la API y no por la cola: OutboundMessageService solo sabe
     * encolar texto, y las burbujas viajan en el mismo mensaje (igual que en
     * InstagramDmAutoReplyService::enviarMenu()). Se registra aunque falle,
     * para que el agente vea en el chat qué se intentó y por qué no salió.
     *
     * Sin burbujas manda texto simple: un mensaje con quick_replies vacío
     * Meta lo rechaza.
     *
     * Público: también lo usa el seguimiento automático
     * (InstagramFollowUpService), que marca su mensaje con $metaPayload.
     *
     * @param list<array{content_type: string, title: string, payload: string}> $burbujas
     * @param array<string, mixed>                                              $metaPayload
     */
    public function enviarConBurbujas(
        Conversation $conversation,
        string $igsid,
        string $texto,
        array $burbujas,
        array $metaPayload = [],
    ): bool {
        $resultado = $burbujas !== []
            ? $this->sendQuickReplies($igsid, $texto, $burbujas)
            : $this->sendMessage($igsid, $texto);
        $ok = (bool) ($resultado['success'] ?? false);

        $error = $resultado['error'] ?? null;
        $motivo = is_array($error) && is_string($error['message'] ?? null)
            ? $error['message']
            : (is_string($error) ? $error : 'Meta rechazó el envío');

        $conversation->messages()->create([
            'direction'     => Message::DIRECTION_OUTBOUND,
            'channel'       => 'instagram',
            'type'          => Message::TYPE_TEXT,
            'body'          => $texto,
            'status'        => $ok ? Message::STATUS_SENT : Message::STATUS_FAILED,
            'failed_reason' => $ok ? null : mb_substr($motivo, 0, 1000),
            'external_id'   => $ok && is_string($resultado['message_id'] ?? null) ? $resultado['message_id'] : null,
            'meta_payload'  => $metaPayload !== [] ? $metaPayload : null,
            'sent_at'       => $ok ? now() : null,
        ]);

        return $ok;
    }

    /**
     * Manda el enlace a WhatsApp y marca el caso como interesado.
     *
     * El texto que le aparece escrito a la persona al abrir WhatsApp lleva el
     * tema que tocó antes (me interesa: Curso Valencia): así quien atiende el
     * WhatsApp sabe de qué viene sin preguntar, y la persona no tiene que
     * explicarlo de nuevo.
     */
    private function derivarAWhatsApp(Conversation $conversation, InstagramAutomation $boton, Message $entrante): void
    {
        $config = InstagramBotSetting::actual();

        if (! $config->whatsappListo()) {
            Log::warning('[Instagram] Botón de WhatsApp sin número configurado; queda para un agente', [
                'payload' => $boton->payload,
            ]);

            return;
        }

        $interes = $this->ultimoInteres($conversation, $entrante);

        $this->outbound->queueTextMessage($conversation, $config->mensaje($boton->response_text, $interes));

        $this->marcarInteresado($conversation, $interes);
    }

    /**
     * El último tema que tocó la persona antes de pedir WhatsApp.
     *
     * Se busca hacia atrás el último botón que respondía información (una
     * plantilla o un texto): Curso Valencia, Que incluye. Los que solo
     * navegan (Otras sedes) o derivan no dicen nada del interés.
     */
    private function ultimoInteres(Conversation $conversation, Message $entrante): ?string
    {
        // reorder(): messages() ya ordena ASCENDENTE y un latest() encima
        // quedaba en segundo lugar: se recorría del más viejo al más nuevo y se
        // devolvía el PRIMER tema tocado, no el último.
        $anteriores = $conversation->messages()
            ->reorder()
            ->where('direction', Message::DIRECTION_INBOUND)
            ->where('id', '<', $entrante->id)
            ->whereNotNull('meta_payload')
            ->latest('id')
            ->limit(15)
            ->get();

        foreach ($anteriores as $mensaje) {
            $payload = is_array($mensaje->meta_payload) ? ($mensaje->meta_payload['payload'] ?? null) : null;

            if (! is_string($payload) || $payload === '') {
                continue;
            }

            $boton = InstagramAutomation::query()->where('payload', $payload)->first();

            if ($boton !== null && in_array($boton->response_type, [
                InstagramAutomation::RESPONSE_TEMPLATE,
                InstagramAutomation::RESPONSE_TEXT,
            ], strict: true)) {
                return $boton->title;
            }
        }

        return null;
    }

    /**
     * Pasa el caso a Interesado en el tablero, si todavía era Nuevo.
     *
     * Solo desde Nuevo: alguien que ya está Reservado o En seguimiento no
     * puede retroceder porque volvió a tocar el botón. Nunca lanza: el enlace
     * ya salió, y un fallo acá (el broadcast del tablero, por ejemplo) no puede
     * convertirse en un reintento de Meta que duplique el mensaje.
     */
    private function marcarInteresado(Conversation $conversation, ?string $interes): void
    {
        try {
            $ticket = $conversation->ticket()->first();

            if ($ticket === null) {
                return;
            }

            $extra = $interes !== null && trim((string) $ticket->course_interest) === ''
                ? ['course_interest' => mb_substr($interes, 0, 120)]
                : [];

            if ($ticket->status !== Ticket::STATUS_NUEVO) {
                if ($extra !== []) {
                    $ticket->update($extra);
                }

                return;
            }

            $this->ticketService->qualifyAutomatically(
                $ticket,
                Ticket::STATUS_INTERESADO,
                (string) $ticket->priority,
                'instagram_whatsapp',
                $extra,
            );
        } catch (\Throwable $e) {
            Log::warning('[Instagram] No se pudo marcar el caso como interesado', [
                'conversation_id' => $conversation->id,
                'error'           => $e->getMessage(),
            ]);
        }
    }

    /**
     * Pide el perfil del usuario a la User Profile API.
     *
     * Hace falta porque el webhook de Instagram solo manda `sender.id`; el
     * nombre y el username hay que pedirlos con una llamada aparte al nodo del
     * IGSID.
     *
     * Se prefiere `username` sobre `name` para el nombre visible: en Instagram
     * la gente se reconoce por el @, y `name` puede venir null si el usuario no
     * lo configuro.
     *
     * Nunca lanza: un contacto sin nombre es peor que uno llamado "Instagram
     * User", pero perder el MENSAJE por no poder resolver el perfil es mucho
     * peor. Si falla, se registra y el mensaje se guarda igual.
     *
     * @return array{name?: string, username?: string, profile_pic?: string}
     */
    private function fetchUserProfile(string $igsid): array
    {
        $accessToken = $this->credentials->obtener('instagram_access_token')
            ?: $this->credentials->obtener('access_token');

        if (! $accessToken) {
            return [];
        }

        try {
            $response = Http::timeout(10)
                ->withToken($accessToken)
                ->get($this->credentials->urlGraphInstagram($igsid), [
                    'fields' => 'name,username,profile_pic',
                ]);
        } catch (\Throwable $e) {
            Log::warning('[Instagram] No se pudo pedir el perfil del usuario', [
                'igsid' => $igsid,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if ($response->failed()) {
            $this->vigilarToken($response->json('error', []));

            // El caso normal: "User consent is required to access user profile"
            // cuando el usuario comento pero nunca escribio. No es un fallo
            // nuestro, asi que se registra como info y no como error.
            Log::info('[Instagram] Perfil no disponible', [
                'igsid' => $igsid,
                'error' => $response->json('error.message'),
            ]);

            return [];
        }

        return array_filter([
            'name'        => $response->json('name'),
            'username'    => $response->json('username'),
            'profile_pic' => $response->json('profile_pic'),
        ]);
    }

    /**
     * Envía un mensaje de texto saliente vía Instagram Messaging API.
     * Llamado desde SendInstagramMessageJob.
     */
    public function sendMessage(string $recipientIgsid, string $text): array
    {
        // Antes de gastar la llamada: Meta rechaza los mensajes largos con un
        // error traducido al idioma de la app, que el agente no puede leer.
        // mb_strlen y no strlen: los emojis y las tildes cuentan como un
        // carácter para Meta, pero strlen los contaría como varios bytes y
        // rechazaría mensajes que en realidad caben.
        if (($largo = mb_strlen($text)) > self::MAX_CARACTERES_DM) {
            Log::warning('[Instagram] Mensaje demasiado largo, no se envió', [
                'recipient' => $recipientIgsid,
                'largo'     => $largo,
                'maximo'    => self::MAX_CARACTERES_DM,
            ]);

            return [
                'success' => false,
                'error'   => $this->errorMensajeLargo($largo),
            ];
        }

        // Falla con el nombre de la variable ausente en vez de pedirle a Meta
        // una URL con el id vacío.
        $igAccountId = $this->credentials->obtener('instagram_account_id');

        // El producto "Instagram API con login de Instagram" tiene su propio
        // token; si no está configurado se cae al de la app principal, que es
        // el correcto cuando Instagram entra por el topic de esa app.
        $accessToken = $this->credentials->obtener('instagram_access_token')
            ?: $this->credentials->obtener('access_token');

        // graph.instagram.com, NO graph.facebook.com: el host de Facebook
        // responde "(#3) Application does not have the capability to make this
        // API call" para estos endpoints. Ver urlGraphInstagram().
        $response = Http::withToken($accessToken)
            ->post($this->credentials->urlGraphInstagram("{$igAccountId}/messages"), [
                'recipient' => ['id' => $recipientIgsid],
                'message'   => ['text' => $text],
            ]);

        if ($response->failed()) {
            $error = $response->json('error', []);
            $this->vigilarToken($error);
            Log::error('[Instagram] Error al enviar mensaje', [
                'recipient' => $recipientIgsid,
                'error'     => $error,
            ]);

            return ['success' => false, 'error' => $this->errorLegible($error, $text)];
        }

        return [
            'success'    => true,
            'message_id' => $response->json('message_id'),
        ];
    }

    /**
     * Convierte un error de Meta en algo que el agente pueda leer.
     *
     * Meta traduce sus mensajes al idioma configurado en la app, y para esta
     * cuenta llegan en chino: el agente ve un muro de caracteres que no le
     * dice qué hacer. Los subcódigos, en cambio, son estables y numéricos.
     *
     * Solo se reescriben los errores accionables por el agente. El resto se
     * devuelve tal cual: inventar un texto amable para un fallo que no
     * entendemos escondería la causa real justo cuando hace falta.
     *
     * @param  array<string, mixed>|mixed $error
     * @return array<string, mixed>|mixed
     */
    private function errorLegible(mixed $error, string $text): mixed
    {
        if (! is_array($error)) {
            return $error;
        }

        if (($error['error_subcode'] ?? null) === self::SUBCODIGO_MENSAJE_LARGO) {
            return $this->errorMensajeLargo(mb_strlen($text)) + ['meta_error' => $error];
        }

        return $error;
    }

    /**
     * Forma del error de mensaje largo, con el dato que el agente necesita:
     * cuánto se pasó y de cuánto es el tope.
     *
     * @return array<string, mixed>
     */
    private function errorMensajeLargo(int $largo): array
    {
        return [
            'message'       => "El mensaje tiene {$largo} caracteres y Instagram solo permite "
                . self::MAX_CARACTERES_DM . '. Acorta el texto de la plantilla e inténtalo de nuevo.',
            'type'          => 'MensajeDemasiadoLargo',
            'code'          => 100,
            'error_subcode' => self::SUBCODIGO_MENSAJE_LARGO,
        ];
    }

    /**
     * Envía un mensaje con un menú de opciones (Quick Replies).
     *
     * Es lo más cercano a un WhatsApp Flow que ofrece Instagram: hasta 13
     * burbujas sobre el teclado. Al tocar una, Meta NO manda un postback como
     * con los Ice Breakers: entrega un `message` normal con
     * `quick_reply.payload`. handleMessagingEvent() lo detecta y lo deriva a
     * handlePostback(), que resuelve el payload contra InstagramAutomation.
     *
     * Las burbujas viajan DENTRO del mensaje, no como una publicación aparte:
     * por eso esto es un envío normal con una clave `quick_replies` más, y no
     * una llamada al perfil como la sincronización de Ice Breakers.
     *
     * @param  list<array{content_type: string, title: string, payload: string}> $opciones
     * @param  string|null $commentId Si viene, el DM se manda por el comentario
     *                                (abre la ventana) en vez de por el IGSID.
     * @return array{success: bool, message_id?: string|null, error?: mixed}
     */
    public function sendQuickReplies(
        string $recipientIgsid,
        string $text,
        array $opciones,
        ?string $commentId = null,
    ): array {
        if ($opciones === []) {
            // Sin burbujas esto sería un mensaje de texto suelto, y mandarlo
            // como si fuera un menú dejaría a la persona sin forma de
            // responder salvo escribiendo. Quien llama decide si manda texto.
            return [
                'success' => false,
                'error'   => [
                    'message' => 'El menú no tiene opciones activas que enviar.',
                    'type'    => 'MenuSinOpciones',
                ],
            ];
        }

        if (($largo = mb_strlen($text)) > self::MAX_CARACTERES_DM) {
            Log::warning('[Instagram] Menú con texto demasiado largo, no se envió', [
                'recipient' => $recipientIgsid,
                'largo'     => $largo,
            ]);

            return ['success' => false, 'error' => $this->errorMensajeLargo($largo)];
        }

        // Meta rechaza el mensaje ENTERO si sobra una burbuja, así que se
        // recorta acá: es preferible un menú de 13 opciones a ninguno.
        $opciones = array_slice($opciones, 0, InstagramQuickReplyMenu::MAX_OPCIONES);

        $igAccountId = $this->credentials->obtener('instagram_account_id');

        $accessToken = $this->credentials->obtener('instagram_access_token')
            ?: $this->credentials->obtener('access_token');

        // comment_id cuando el menú es la respuesta a un comentario: ahí la
        // ventana la abre el comentario público y el IGSID todavía no sirve
        // como destinatario. Ver sendCommentReply().
        $recipient = $commentId !== null
            ? ['comment_id' => $commentId]
            : ['id' => $recipientIgsid];

        $response = Http::withToken($accessToken)
            ->post($this->credentials->urlGraphInstagram("{$igAccountId}/messages"), [
                'recipient' => $recipient,
                'message'   => [
                    'text'          => $text,
                    'quick_replies' => $opciones,
                ],
            ]);

        if ($response->failed()) {
            $error = $response->json('error', []);
            $this->vigilarToken($error);
            Log::error('[Instagram] Error al enviar el menú de opciones', [
                'recipient'  => $recipientIgsid,
                'comment_id' => $commentId,
                'opciones'   => count($opciones),
                'error'      => $error,
            ]);

            return ['success' => false, 'error' => $this->errorLegible($error, $text)];
        }

        return [
            'success'    => true,
            'message_id' => $response->json('message_id'),
        ];
    }

    /**
     * Envia un DM a quien comento un post, usando el id del comentario.
     *
     * Es un endpoint distinto de sendMessage() solo en el destinatario:
     * `recipient.comment_id` en vez de `recipient.id`. Meta lo permite porque
     * el comentario publico cuenta como la interaccion que abre la ventana.
     *
     * LIMITES DE META, que no son negociables y explican el resto del disenio:
     *
     *  - UN solo mensaje por comentario. Un segundo intento se rechaza.
     *  - Ventana de 7 dias desde el comentario.
     *  - No se puede retomar la conversacion despues por iniciativa propia; si
     *    la persona responde, ahi si se abre la ventana normal de 24h.
     *
     * Por eso la idempotencia se guarda en `instagram_comment_replies` ANTES de
     * enviar y no despues: si el proceso muere entre la llamada y el registro,
     * es preferible no haber mandado el DM a mandarlo dos veces.
     *
     * @return array{success: bool, message_id?: string|null, error?: mixed}
     */
    public function sendCommentReply(string $commentId, string $text): array
    {
        // Validar antes pesa más acá que en sendMessage(): Meta permite UN solo
        // DM por comentario, así que un rechazo por largo quema el único
        // intento y esa persona ya no recibe nada nunca.
        if (($largo = mb_strlen($text)) > self::MAX_CARACTERES_DM) {
            Log::warning('[Instagram] DM por comentario demasiado largo, no se envió', [
                'comment_id' => $commentId,
                'largo'      => $largo,
                'maximo'     => self::MAX_CARACTERES_DM,
            ]);

            return [
                'success' => false,
                'error'   => $this->errorMensajeLargo($largo),
            ];
        }

        $igAccountId = $this->credentials->obtener('instagram_account_id');

        $accessToken = $this->credentials->obtener('instagram_access_token')
            ?: $this->credentials->obtener('access_token');

        // graph.instagram.com, igual que el resto del producto de IG. Ver la
        // nota en sendMessage().
        $response = Http::withToken($accessToken)
            ->post($this->credentials->urlGraphInstagram("{$igAccountId}/messages"), [
                'recipient' => ['comment_id' => $commentId],
                'message'   => ['text' => $text],
            ]);

        if ($response->failed()) {
            $error = $response->json('error', []);
            $this->vigilarToken($error);
            Log::error('[Instagram] Error al enviar el DM de bienvenida por comentario', [
                'comment_id' => $commentId,
                'error'      => $error,
            ]);

            return ['success' => false, 'error' => $this->errorLegible($error, $text)];
        }

        return [
            'success'    => true,
            'message_id' => $response->json('message_id'),
        ];
    }

    /**
     * Publica una respuesta PUBLICA debajo del comentario.
     *
     * Es el aviso "te escribimos al privado": sin el, la persona no sabe que
     * tiene un DM esperando (le llega a Solicitudes si no sigue la cuenta, que
     * es una carpeta que nadie mira), y el resto de la gente no ve que la cuenta
     * responde.
     *
     * Endpoint distinto del DM: aqui el comentario es el NODO, no el
     * destinatario -- POST /{comment-id}/replies con `message` en la query.
     *
     * LIMITES DE LA DOC, que explican los cortes de arriba:
     *
     *  - Solo comentarios de primer nivel. Una respuesta a una respuesta se
     *    cuelga del comentario padre, asi que responder un hilo duplicaria el
     *    aviso bajo el comentario original.
     *  - No se puede responder a comentarios ocultos.
     *  - Nada de esto aplica a Instagram Live.
     *
     * @return array{success: bool, reply_id?: string|null, error?: mixed}
     */
    public function replyToComment(string $commentId, string $text): array
    {
        $accessToken = $this->credentials->obtener('instagram_access_token')
            ?: $this->credentials->obtener('access_token');

        // El mensaje va como query string y no en el cuerpo: asi lo define la
        // referencia de IG Comment Replies.
        $response = Http::withToken($accessToken)
            ->post($this->credentials->urlGraphInstagram("{$commentId}/replies"), [
                'message' => $text,
            ]);

        if ($response->failed()) {
            $error = $response->json('error', []);
            $this->vigilarToken($error);
            Log::error('[Instagram] Error al responder el comentario en publico', [
                'comment_id' => $commentId,
                'error'      => $error,
            ]);

            return ['success' => false, 'error' => $error];
        }

        return [
            'success'  => true,
            'reply_id' => $response->json('id'),
        ];
    }

    /**
     * Si Meta rechazó el token, que se note en el CRM al primer envío fallido.
     *
     * Sin esto el apagón del 2026-11-02 pasó cuatro semanas desapercibido: cada
     * envío fallaba en silencio y la vista de Cuentas seguía diciendo
     * "Conectado". Se resuelve con app() y no por constructor para no cambiar
     * la firma de un servicio que se construye en muchos sitios.
     */
    private function vigilarToken(mixed $error): void
    {
        app(InstagramTokenService::class)->anotarRechazo($error);
    }

    /**
     * Verifica la firma HMAC del webhook entrante.
     *
     * Sin app_secret devuelve false sin calcular nada: un HMAC con clave vacía
     * lo puede reproducir cualquiera. Ver la nota en WhatsAppService.
     */
    public function verifySignature(string $rawBody, string $signature): bool
    {
        // Instagram puede entrar por dos caminos, y CADA UNO firma con un
        // secret distinto:
        //
        //   a) el producto "Instagram API con login de Instagram", que es una
        //      app aparte con su propio app secret -> META_INSTAGRAM_APP_SECRET
        //   b) el topic 'instagram' de la app principal -> META_APP_SECRET
        //
        // Usar el secret equivocado devuelve 403 a Meta y el mensaje se pierde
        // sin dejar rastro en el log de Laravel: el rechazo ocurre antes.
        // Se prueban los dos en vez de elegir por configuracion, porque asi la
        // integracion sigue funcionando si el negocio cambia de camino sin que
        // nadie se acuerde de tocar el .env.
        $secretos = array_values(array_filter([
            $this->credentials->obtener('instagram_app_secret'),
            $this->credentials->obtener('app_secret'),
        ]));

        if ($secretos === []) {
            Log::error('[Instagram] Sin META_INSTAGRAM_APP_SECRET ni META_APP_SECRET: se rechaza el webhook por no poder verificar su firma.');

            return false;
        }

        foreach ($secretos as $secreto) {
            $expected = 'sha256=' . hash_hmac('sha256', $rawBody, (string) $secreto);

            // hash_equals y no ===: comparar firmas con == filtra informacion
            // por el tiempo que tarda en fallar.
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        Log::warning('[Instagram] Firma del webhook invalida con todos los secrets configurados.', [
            'secrets_probados' => count($secretos),
        ]);

        return false;
    }

    private function resolveMessageType(array $messageData): string
    {
        if (isset($messageData['attachments'])) {
            $attachmentType = $messageData['attachments'][0]['type'] ?? 'document';
            return match ($attachmentType) {
                'image'  => 'image',
                'audio'  => 'audio',
                'video'  => 'video',
                default  => 'document',
            };
        }

        return 'text';
    }

    private function extractMediaUrl(array $messageData): ?string
    {
        return $messageData['attachments'][0]['payload']['url'] ?? null;
    }
}
