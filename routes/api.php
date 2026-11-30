<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Flows\FlowEndpointController;
use App\Http\Controllers\Api\Webhooks\FacebookWebhookController;
use App\Http\Controllers\Api\Webhooks\InstagramWebhookController;
use App\Http\Controllers\Api\Webhooks\WhatsAppWebhookController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\Facebook\FacebookAuthController;
use App\Http\Controllers\Facebook\FacebookPostController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\MetaAccountController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\InstagramAutomationController;
use App\Http\Controllers\InstagramCommentSettingController;
use App\Http\Controllers\InstagramBotSettingController;
use App\Http\Controllers\InstagramDmSettingController;
use App\Http\Controllers\InstagramQuickReplyMenuController;
use App\Http\Controllers\InstagramTokenController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|=============================================================================
| API Routes — Reino Aromas CRM
|
| Convención de respuesta (heredada de MetaBaseController):
|   éxito  → { "status": true,  ...datos }
|   error  → { "status": false, "message": "..." }
|
| Autenticación: cookie de sesión Laravel (Sanctum stateful).
| El Vue envía el header X-XSRF-TOKEN que axios lee del cookie automáticamente.
| No se usan tokens Bearer.
|=============================================================================
*/

/*
|-----------------------------------------------------------------------------
| Webhooks Meta — SIN autenticación
|
| Meta firma cada request con HMAC-SHA256 (X-Hub-Signature-256).
| La verificación ocurre dentro de cada controller.
| Estos endpoints deben ser accesibles públicamente para que Meta los alcance.
|-----------------------------------------------------------------------------
*/
Route::prefix('webhooks')->group(function (): void {

    Route::get('instagram', [InstagramWebhookController::class, 'verify'])
        ->name('webhooks.instagram.verify');

    Route::post('instagram', [InstagramWebhookController::class, 'receive'])
        ->name('webhooks.instagram.receive');

    Route::get('whatsapp', [WhatsAppWebhookController::class, 'verify'])
        ->name('webhooks.whatsapp.verify');

    Route::post('whatsapp', [WhatsAppWebhookController::class, 'receive'])
        ->name('webhooks.whatsapp.receive');

    /*
    | Facebook Messenger. Cada red necesita su propia URL: aunque el verify
    | token es común y Meta valide igual, cada controlador descarta los eventos
    | cuyo `object` no le corresponde. Apuntar la Página a la URL de WhatsApp
    | hace que los mensajes se pierdan sin dejar rastro en los logs.
    */
    Route::get('facebook', [FacebookWebhookController::class, 'verify'])
        ->name('webhooks.facebook.verify');

    Route::post('facebook', [FacebookWebhookController::class, 'receive'])
        ->name('webhooks.facebook.receive');

});

/*
|-----------------------------------------------------------------------------
| WhatsApp Flows — canal de datos, SIN autenticación de sesión
|
| Meta llama a este endpoint desde sus servidores: no hay cookie ni usuario.
| La seguridad es doble y va dentro del controlador:
|   1. firma HMAC en X-Hub-Signature-256 (responde 432 si no valida)
|   2. cifrado híbrido RSA + AES-GCM (responde 421 si no descifra)
|
| Se agrupa bajo /webhooks para que toda la superficie pública que llama Meta
| viva bajo el mismo prefijo — así una regla de nginx o un rate-limit futuro
| cubre todo de una vez. Técnicamente NO es un webhook (es un canal
| bidireccional), de ahí el segmento 'flows' que lo distingue.
|
| Esta URL se configura en el Flow Builder de WhatsApp Manager.
|-----------------------------------------------------------------------------
*/
Route::post('webhooks/flows', FlowEndpointController::class)->name('webhooks.flows');

/*
|-----------------------------------------------------------------------------
| Rutas autenticadas — requieren sesión activa (auth:sanctum stateful)
|-----------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum'])->group(function (): void {

    /*
    |-------------------------------------------------------------------------
    | Usuario autenticado
    | GET /api/user
    |
    | El Vue lo llama al montar (App.vue o composable de sesión) para saber
    | el nombre, rol y avatar del agente logueado.
    | Responde con los campos seguros del modelo User (password y
    | remember_token están en $hidden).
    |-------------------------------------------------------------------------
    */
    Route::get('/user', fn(Request $request) => response()->json($request->user()))
        ->name('api.user');

    /*
    |-------------------------------------------------------------------------
    | Gestión de usuarios administradores — solo superadmin
    |-------------------------------------------------------------------------
    */
    Route::get('/users', [UserController::class, 'index'])->name('api.users.index');
    Route::post('/users', [UserController::class, 'store'])->name('api.users.store');
    Route::put('/users/{user}', [UserController::class, 'update'])->name('api.users.update');
    Route::patch('/users/{user}/toggle-active', [UserController::class, 'toggleActive'])->name('api.users.toggle-active');

    /*
    |-------------------------------------------------------------------------
    | Plantillas de respuesta rápida
    |
    | El gestor (/app/settings/templates) consume el CRUD; el selector dentro
    | del chat usa forConversation + markUsed.
    |
    | OJO con el orden: /templates/preview va ANTES de las rutas con
    | {template}, o Laravel intentaría resolver "preview" como un ID y
    | devolvería 404.
    |-------------------------------------------------------------------------
    */
    Route::post('/templates/preview', [TemplateController::class, 'preview'])->name('api.templates.preview');

    Route::get('/templates', [TemplateController::class, 'index'])->name('api.templates.index');
    Route::post('/templates', [TemplateController::class, 'store'])->name('api.templates.store');
    Route::put('/templates/{template}', [TemplateController::class, 'update'])->name('api.templates.update');
    Route::delete('/templates/{template}', [TemplateController::class, 'destroy'])->name('api.templates.destroy');
    Route::patch('/templates/{template}/toggle-active', [TemplateController::class, 'toggleActive'])->name('api.templates.toggle-active');
    Route::post('/templates/{template}/use', [TemplateController::class, 'markUsed'])->name('api.templates.use');

    // Plantillas aplicables a una conversación, ya renderizadas con los datos
    // del contacto. Vive fuera del prefijo /meta porque no depende de Meta.
    Route::get('/conversations/{conversation}/templates', [TemplateController::class, 'forConversation'])
        ->name('api.conversations.templates');

    // Las marcadas de acceso rápido, que el chat pinta como botones sobre la
    // barra de escritura. Endpoint aparte del de arriba y no un filtro suyo:
    // el chat pide las dos listas al abrir una conversación y son de tamaño
    // muy distinto — ocho botones contra el catálogo completo.
    Route::get('/conversations/{conversation}/quick-replies', [TemplateController::class, 'quickRepliesForConversation'])
        ->name('api.conversations.quick-replies');

    /*
    |-------------------------------------------------------------------------
    | Automatizaciones de Instagram (Ice Breakers y Persistent Menu)
    |
    | Instagram no tiene WhatsApp Flows. Estos dos mecanismos son lo mas
    | cercano: botones que disparan un webhook `messaging_postbacks` y el CRM
    | responde con una plantilla o un texto fijo.
    |
    | OJO con el orden: /sync y /meta-state van ANTES de las rutas con
    | {automation}, o Laravel intentaria resolver "sync" como un id.
    |-------------------------------------------------------------------------
    */
    Route::prefix('instagram/automations')->name('api.instagram.automations.')->group(function (): void {
        Route::post('/sync', [InstagramAutomationController::class, 'sync'])->name('sync');
        Route::get('/meta-state', [InstagramAutomationController::class, 'metaState'])->name('meta-state');

        Route::get('/', [InstagramAutomationController::class, 'index'])->name('index');
        Route::post('/', [InstagramAutomationController::class, 'store'])->name('store');
        Route::patch('/{automation}', [InstagramAutomationController::class, 'update'])->name('update');
        Route::delete('/{automation}', [InstagramAutomationController::class, 'destroy'])->name('destroy');
    });

    /*
    |-------------------------------------------------------------------------
    | Menus de opciones de Instagram (Quick Replies)
    |
    | Un mensaje con hasta 13 burbujas: al tocar una, Meta dispara el mismo
    | webhook de postback que los Ice Breakers y handlePostback() responde. Por
    | eso no hay /sync -- un menu NO se publica en el perfil de Meta, viaja
    | dentro de un mensaje concreto.
    |
    | Las opciones cuelgan del menu para que la ruta diga a que menu pertenece
    | cada burbuja: son la misma tabla que los otros botones y sin el prefijo
    | haria falta un filtro por kind en cada llamada.
    |-------------------------------------------------------------------------
    */
    Route::prefix('instagram/quick-reply-menus')->name('api.instagram.quick-reply-menus.')->group(function (): void {
        Route::get('/', [InstagramQuickReplyMenuController::class, 'index'])->name('index');
        Route::post('/', [InstagramQuickReplyMenuController::class, 'store'])->name('store');
        Route::patch('/{menu}', [InstagramQuickReplyMenuController::class, 'update'])->name('update');
        Route::delete('/{menu}', [InstagramQuickReplyMenuController::class, 'destroy'])->name('destroy');

        Route::post('/{menu}/options', [InstagramQuickReplyMenuController::class, 'storeOption'])->name('options.store');
        Route::patch('/{menu}/options/{option}', [InstagramQuickReplyMenuController::class, 'updateOption'])->name('options.update');
        Route::delete('/{menu}/options/{option}', [InstagramQuickReplyMenuController::class, 'destroyOption'])->name('options.destroy');
    });

    /*
    |-------------------------------------------------------------------------
    | DM de bienvenida a quien comenta un post de Instagram
    |
    | Es UNA configuracion, no una lista: solo show y update. A diferencia de
    | los botones no hay nada que sincronizar con Meta -- el DM se manda al
    | recibir el webhook del comentario. Lo unico que hace falta en Meta es la
    | suscripcion al topic `comments`.
    |-------------------------------------------------------------------------
    */
    Route::prefix('instagram/comment-settings')->name('api.instagram.comment-settings.')->group(function (): void {
        Route::get('/', [InstagramCommentSettingController::class, 'show'])->name('show');
        Route::patch('/', [InstagramCommentSettingController::class, 'update'])->name('update');
    });

    /*
    |-------------------------------------------------------------------------
    | Respuesta automatica a quien escribe un DM
    |
    | El hermano del bloque de arriba: aquel atiende a quien COMENTA un post,
    | este a quien ESCRIBE al buzon. Tambien es UNA configuracion y tampoco
    | hay nada que sincronizar con Meta -- la respuesta sale al recibir el
    | webhook del mensaje, con el topic `messages` que ya esta suscrito.
    |-------------------------------------------------------------------------
    */
    Route::prefix('instagram/dm-settings')->name('api.instagram.dm-settings.')->group(function (): void {
        Route::get('/', [InstagramDmSettingController::class, 'show'])->name('show');
        Route::patch('/', [InstagramDmSettingController::class, 'update'])->name('update');
    });

    /*
    |-------------------------------------------------------------------------
    | Token de Instagram: estado, verificación y recambio
    |
    | El token vence a los 60 días; el cron lo renueva solo (ver
    | InstagramTokenService). Esto es para VER si está sano y, si ya venció,
    | pegar uno nuevo sin entrar al servidor. Cambiarlo es cosa de admins: con
    | ese token se escribe a los clientes en nombre del negocio.
    |-------------------------------------------------------------------------
    */
    // Adónde manda el bot a los interesados (el WhatsApp del negocio).
    Route::prefix('instagram/bot-settings')->name('api.instagram.bot-settings.')->group(function (): void {
        Route::get('/', [InstagramBotSettingController::class, 'show'])->name('show');
        Route::patch('/', [InstagramBotSettingController::class, 'update'])->name('update');
    });

    Route::prefix('instagram/token')->name('api.instagram.token.')->group(function (): void {
        Route::get('/', [InstagramTokenController::class, 'show'])->name('show');
        Route::post('/verify', [InstagramTokenController::class, 'verify'])->name('verify');
        Route::post('/', [InstagramTokenController::class, 'store'])
            ->middleware('role:superadmin,administrador')
            ->name('store');
    });

    /*
    |-------------------------------------------------------------------------
    | Tickets
    |
    | Alimentan el Kanban y el panel lateral del chat. Los cambios de estado,
    | prioridad y asignación pasan por TicketService para que queden en
    | activity_logs.
    |
    | /tickets/counts va ANTES de /tickets/{ticket} o Laravel resolvería
    | "counts" como un id y devolvería 404.
    |-------------------------------------------------------------------------
    */
    Route::get('/tickets/counts', [TicketController::class, 'counts'])->name('api.tickets.counts');

    Route::get('/tickets', [TicketController::class, 'index'])->name('api.tickets.index');
    Route::get('/tickets/{ticket}', [TicketController::class, 'show'])->name('api.tickets.show');
    Route::patch('/tickets/{ticket}', [TicketController::class, 'update'])->name('api.tickets.update');
    Route::put('/tickets/{ticket}/tags', [TicketController::class, 'syncTags'])->name('api.tickets.tags');

    /*
    |-------------------------------------------------------------------------
    | Etiquetas
    |
    | Catálogo para el selector del panel del chat. Es la contraparte de
    | PUT /tickets/{id}/tags: ese endpoint recibe tag_ids, y sin este no había
    | forma de saber qué ids existen.
    |
    | Solo lectura: las etiquetas las define el negocio y viven en TagsSeeder.
    |-------------------------------------------------------------------------
    */
    Route::get('/tags', [TagController::class, 'index'])->name('api.tags.index');

    /*
    |-------------------------------------------------------------------------
    | Estados de Venezuela
    |
    | Catálogo para los desplegables de la ficha del cliente, el panel del
    | chat y los filtros. Es la contraparte de los PATCH que aceptan `state`:
    | sin este endpoint el frontend tendría su propia copia de los 24 slugs, y
    | una copia duplicada es una copia que se desincroniza (ya pasó con las
    | etiquetas de estado de ticket).
    |
    | Solo lectura: la división político-territorial no la edita el negocio.
    | Vive en App\Models\Contact::stateLabels().
    |-------------------------------------------------------------------------
    */
    Route::get('/states', fn () => response()->json(
        collect(\App\Models\Contact::stateLabels())
            ->map(fn (string $label, string $slug): array => [
                'value' => $slug,
                'label' => $label,
            ])
            ->values()
    ))->name('api.states.index');

    /*
    |-------------------------------------------------------------------------
    | Reportes del panel de control
    |
    | /reports/summary trae los cuatro bloques del dashboard en una sola
    | llamada: cuatro requests en paralelo al montar la vista solo suman
    | latencia y parpadeo.
    |-------------------------------------------------------------------------
    */
    Route::get('/reports/summary', [ReportController::class, 'summary'])->name('api.reports.summary');
    Route::get('/reports/by-city', [ReportController::class, 'byCity'])->name('api.reports.by-city');
    Route::get('/reports/activity', [ReportController::class, 'activity'])->name('api.reports.activity');
    Route::get('/reports/funnel', [ReportController::class, 'funnel'])->name('api.reports.funnel');

    /*
    |-------------------------------------------------------------------------
    | Contactos
    |
    | Sin POST: los contactos nacen de los webhooks de Meta. Crearlos a mano
    | daría registros sin channel_id que ningún canal puede alcanzar.
    |-------------------------------------------------------------------------
    */
    Route::get('/contacts', [ContactController::class, 'index'])->name('api.contacts.index');
    Route::get('/contacts/{contact}', [ContactController::class, 'show'])->name('api.contacts.show');
    Route::patch('/contacts/{contact}', [ContactController::class, 'update'])->name('api.contacts.update');

    /*
    |=========================================================================
    | Meta — conversaciones y mensajes
    |
    | Agrupa los endpoints que el Vue consume para la bandeja de mensajes.
    | Los canales soportados hoy: facebook, instagram, whatsapp.
    |=========================================================================
    */
    Route::prefix('meta')->name('api.meta.')->group(function (): void {

        /*
        |---------------------------------------------------------------------
        | GET /api/meta/chats
        |
        | Lista de conversaciones para la bandeja, con el último mensaje de
        | cada una. Usado por useMetaData.ts → loadMetaChats().
        |
        | Estructura de cada item (tipo MetaApiChat del frontend):
        |   id            → conversation.id
        |   contact_name  → contact.display_name
        |   contact_avatar→ contact.profile_picture_url
        |   last_message  → último mensaje de la conversación
        |   message_time  → last_message_at de la conversación
        |   location      → contact.city
        |   case_status   → etiqueta del enum CaseStatus.ts, o 'Nuevo' sin ticket
        |   channel       → contact.channel (facebook | instagram | whatsapp)
        |
        | Filtros opcionales: ?status=&channel=&case=&search=&mine=1
        |---------------------------------------------------------------------
        */
        Route::get('/chats', [ConversationController::class, 'index'])->name('chats');

        /*
        |---------------------------------------------------------------------
        | GET /api/meta/conversations/{conversation}
        |
        | Detalle de una conversacion: contacto, ticket e historial completo
        | de mensajes. El Vue lo carga cuando el agente abre un chat.
        |---------------------------------------------------------------------
        */
        Route::get("/conversations/{conversation}", [ConversationController::class, "show"])
            ->name("conversations.show");

        // Cierre y reapertura del chat. No tocan el ticket: son ciclos de vida
        // distintos — el chat puede cerrarse con el ticket aun en seguimiento.
        Route::patch("/conversations/{conversation}/close", [ConversationController::class, "close"])
            ->name("conversations.close");

        Route::patch("/conversations/{conversation}/reopen", [ConversationController::class, "reopen"])
            ->name("conversations.reopen");

        /*
        |---------------------------------------------------------------------
        | POST /api/meta/conversations/{conversation}/messages
        |
        | Encola un mensaje saliente hacia el canal del contacto.
        |
        | MessageController no sabe de canales: OutboundMessageService elige el
        | Job segun contact.channel. Antes esta ruta apuntaba directo a
        | FacebookMessageController, asi que responder un WhatsApp intentaba
        | salir por Facebook.
        |
        | Body esperado: { "body": "texto del mensaje" }
        | Responde 202: el envio real ocurre en la cola y el mensaje nace
        | en estado "pending".
        |---------------------------------------------------------------------
        */
        Route::post("/conversations/{conversation}/messages", [MessageController::class, "store"])
            ->name("conversations.messages.store");

        /*
        |---------------------------------------------------------------------
        | Mensajes fallidos
        |
        | Hasta ahora un envio fallido solo existia como una fila con status
        | 'failed' y una linea en el log: nadie se enteraba salvo que abriera
        | ese chat. Estas dos rutas lo hacen visible y recuperable.
        |
        | /messages/failed va ANTES de /messages/{message} o Laravel intentaria
        | resolver "failed" como un id.
        |---------------------------------------------------------------------
        */
        Route::get("/messages/failed", [MessageController::class, "failed"])
            ->name("messages.failed");

        Route::post("/messages/{message}/retry", [MessageController::class, "retry"])
            ->name("messages.retry");

        // Envio de una plantilla ya renderizada en el servidor. Es lo que
        // consume el selector de plantillas del chat.
        Route::post("/conversations/{conversation}/messages/template/{template}", [MessageController::class, "storeFromTemplate"])
            ->name("conversations.messages.template");

        /*
        |=====================================================================
        | Cuentas vinculadas — lo que consume /app/settings/accounts
        |
        | El flujo de vinculación es el Embedded Signup de Meta: el JS SDK abre
        | un popup en el navegador y devuelve un `code` de 30 segundos, que se
        | cambia aquí por un token de larga duración. El intercambio va en el
        | backend porque necesita el app_secret, que no puede salir al cliente.
        |=====================================================================
        */
        Route::prefix('accounts')->name('accounts.')->group(function (): void {

            // Estado de los tres canales + la config que el SDK necesita para
            // arrancar (app_id, versión, config_id por canal).
            Route::get('/', [MetaAccountController::class, 'index'])->name('index');

            // Recibe el code del popup y guarda la cuenta.
            Route::post('/{channel}/exchange', [MetaAccountController::class, 'exchange'])
                ->name('exchange');

            // Comprueba contra la Graph API que el token sirve. "Configurado"
            // no es "funciona": un token revocado pasa el chequeo estático.
            Route::post('/{channel}/verify', [MetaAccountController::class, 'verify'])
                ->name('verify');

            // Desvincula. No borra la fila: marca 'disconnected' y limpia el
            // token, para conservar el rastro de quién la conectó.
            Route::delete('/{channel}', [MetaAccountController::class, 'destroy'])
                ->name('destroy');

        });

        /*
        |=====================================================================
        | Facebook — autenticación OAuth y páginas
        |=====================================================================
        */
        Route::prefix('facebook')->name('facebook.')->group(function (): void {

            /*
            |----------------------------------------------------------------
            | GET /api/meta/facebook/auth-url
            |
            | Genera la URL de autorización OAuth de Facebook.
            | El Vue la usa en settings.accounts.vue para el botón
            | "Vincular cuenta" de Facebook.
            |
            | Respuesta: { "status": true, "auth_url": "https://facebook.com/..." }
            |----------------------------------------------------------------
            */
            Route::get('/auth-url', [FacebookAuthController::class, 'authUrl'])
                ->name('auth-url');

            /*
            |----------------------------------------------------------------
            | GET /api/meta/facebook/callback
            |
            | Recibe el código OAuth de Facebook tras autorizar la app.
            | Intercambia el código por un token de larga duración y
            | devuelve las páginas disponibles para vincular.
            |
            | Respuesta: { "status": true, "access_token": "...", "pages": [...] }
            |----------------------------------------------------------------
            */
            Route::get('/callback', [FacebookAuthController::class, 'callback'])
                ->name('callback');

            /*
            |----------------------------------------------------------------
            | POST /api/meta/facebook/posts
            |
            | Publica un post en la página de Facebook configurada.
            | Body esperado: { "message": "texto del post" }
            |
            | Respuesta: { "status": true, "post_id": "...", "payload": {...} }
            |----------------------------------------------------------------
            */
            Route::post('/posts', [FacebookPostController::class, 'store'])
                ->name('posts.store');

        });

    });

});
