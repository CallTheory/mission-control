<?php

use App\Http\Controllers\API\Agents\CallerHistoryController as CallerHistory;
use App\Http\Controllers\API\Agents\InboundEmail\ForwardController as ForwardInboundEmail;
use App\Http\Controllers\API\Agents\InboundEmail\ViewController as ViewInboundEmail;
use App\Http\Controllers\API\Integrations\StripeFillOutController as StripeFillOut;
use App\Http\Controllers\Api\McpController;
use App\Http\Controllers\API\MeController;
use App\Http\Controllers\API\Regions\ClientRegionContainsController;
use App\Http\Controllers\API\Regions\RegionContainsController;
use App\Http\Controllers\API\Utilities\ApaCaseController;
use App\Http\Controllers\API\Utilities\Base64DecodeController;
use App\Http\Controllers\API\Utilities\Base64EncodeController;
use App\Http\Controllers\API\Utilities\CamelCaseController;
use App\Http\Controllers\API\Utilities\IsJsonController;
use App\Http\Controllers\API\Utilities\IsUrlController;
use App\Http\Controllers\API\Utilities\KebabCaseController;
use App\Http\Controllers\API\Utilities\PregMatchController;
use App\Http\Controllers\API\Utilities\SnakeCaseController;
use App\Http\Controllers\API\Utilities\StudlyCaseController;
use App\Http\Controllers\API\Utilities\TextBetweenController;
use App\Http\Controllers\API\Utilities\TitleCaseController;
use App\Http\Controllers\API\Utilities\TransliterateAsciiController;
use App\Http\Controllers\API\Webhooks\FaxWebhookController;
use App\Http\Controllers\Mcp\McpOAuthController;
use App\Http\Middleware\AuthenticateMcp;
use App\Models\Stats\Helpers;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

if (Helpers::isSystemFeatureEnabled('api-gateway')) {

    Route::match(['get', 'post'], '/utilities/kebab-case', KebabCaseController::class)
        ->name('api.utilities.kebab-case');

    Route::match(['get', 'post'], '/utilities/transliterate', TransliterateAsciiController::class)
        ->name('api.utilities.transliterate');

    Route::match(['get', 'post'], '/utilities/text-between', TextBetweenController::class)
        ->name('api.utilities.text-between');

    Route::match(['get', 'post'], '/utilities/preg-match', PregMatchController::class)
        ->name('api.utilities.preg-match');

    Route::match(['get', 'post'], '/utilities/is/json', IsJsonController::class)
        ->name('api.utilities.is.json');

    Route::match(['get', 'post'], '/utilities/is/url', IsUrlController::class)
        ->name('api.utilities.is.url');

    Route::match(['get', 'post'], '/utilities/apa-title-case', ApaCaseController::class)
        ->name('api.utilities.apa-title-case');

    Route::match(['get', 'post'], '/utilities/title-case', TitleCaseController::class)
        ->name('api.utilities.title-case');

    Route::match(['get', 'post'], '/utilities/base64-encode', Base64EncodeController::class)
        ->name('api.utilities.base64-encode');

    Route::match(['get', 'post'], '/utilities/base64-decode', Base64DecodeController::class)
        ->name('api.utilities.base64-decode');

    Route::match(['get', 'post'], '/utilities/camel-case', CamelCaseController::class)
        ->name('api.utilities.camel-case');

    Route::match(['get', 'post'], '/utilities/snake-case', SnakeCaseController::class)
        ->name('api.utilities.snake-case');

    Route::match(['get', 'post'], '/utilities/studly-case', StudlyCaseController::class)
        ->name('api.utilities.studly-case');

    // Stripe New Customer Form. Rate limited to blunt customer-enumeration and
    // resource-creation abuse on this unauthenticated endpoint.
    Route::get('/integrations/stripe-fillout', StripeFillOut::class)
        ->middleware('throttle:10,1')
        ->name('api.integrations.stripe-fillout');

    // Basic "me" api with auth
    Route::get('/me', MeController::class)
        ->name('api.me')
        ->middleware('auth:sanctum');

    // Requires an API key from the application, also takes ani as POST param
    Route::post('/agents/recent-caller/{clientNumber}', CallerHistory::class)
        ->name('api.agents.recent-caller')
        ->middleware('auth:sanctum');

    // Is an address inside a map region? Always requires a token carrying the
    // regions:check permission, whatever the gateway's token setting says, and
    // answers 404 while map regions are switched off. See RegionContainsController.
    Route::match(['get', 'post'], '/regions/area/{slug}/contains', RegionContainsController::class)
        ->where('slug', '[a-z0-9-]+')
        ->name('api.regions.contains')
        ->middleware(['auth:sanctum', 'throttle:geo-regions']);

    // The same question against every active region tagged with an IS client
    // number: inside any of them is a yes. Same token rule and status codes.
    Route::match(['get', 'post'], '/regions/client/{clientNumber}/contains', ClientRegionContainsController::class)
        ->where('clientNumber', '[0-9]+')
        ->name('api.regions.client-contains')
        ->middleware(['auth:sanctum', 'throttle:geo-regions']);

}

/*
 * MCP is gated on its own feature flag, not on api-gateway.
 *
 * These routes used to live inside the api-gateway block, while every piece of
 * MCP interface -- System > MCP Server, the team utility, the protocol test page
 * -- is gated on 'mcp-server'. Turning MCP on without also turning the API
 * gateway on therefore produced a fully working UI in front of an endpoint that
 * did not exist, and the 404 said nothing about why. The switch that reveals the
 * feature is now the switch that serves it.
 */
if (Helpers::isSystemFeatureEnabled('mcp-server')) {

    // MCP Streamable HTTP transport. POST: JSON-RPC; GET: 405 (no server-initiated
    // stream). AuthenticateMcp, not auth:sanctum: an MCP client needs the 401 and its
    // WWW-Authenticate header to discover the OAuth flow below.
    Route::prefix('mcp')->group(function () {
        Route::match(['get', 'post'], '/protocol', [McpController::class, 'protocol'])
            ->middleware(AuthenticateMcp::class)
            ->name('api.mcp.protocol');

        // OAuth endpoints an MCP client calls server-to-server (no session, no CSRF).
        // The browser half -- sign-in and consent -- is in routes/web.php.
        Route::post('/oauth/register', [McpOAuthController::class, 'register'])
            ->middleware('throttle:10,1')
            ->name('api.mcp.oauth.register');
        Route::post('/oauth/token', [McpOAuthController::class, 'token'])
            ->middleware('throttle:60,1')
            ->name('api.mcp.oauth.token');
    });
}

if (Helpers::isSystemFeatureEnabled('cloud-faxing')) {
    Route::post('/webhooks/fax/mfax', [FaxWebhookController::class, 'mfax'])
        ->name('api.webhooks.fax.mfax');

    Route::post('/webhooks/fax/ringcentral', [FaxWebhookController::class, 'ringcentral'])
        ->name('api.webhooks.fax.ringcentral');
}

if (Helpers::isSystemFeatureEnabled('inbound-email')) {

    // Requires valid signed url generated from inbound email controllers
    Route::get('/agents/inbound-email/view/{email}', ViewInboundEmail::class)
        ->name('api.agents.inbound-email.view')
        ->middleware('signed');

    // Protected by a system-generated API key available in an email section
    Route::post('/agents/inbound-email/forward/{email}', ForwardInboundEmail::class)
        ->name('api.agents.inbound-email.forward');
}
