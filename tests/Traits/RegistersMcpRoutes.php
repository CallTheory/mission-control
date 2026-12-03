<?php

declare(strict_types=1);

namespace Tests\Traits;

use Illuminate\Support\Facades\Route;

/**
 * Register the real MCP routes -- protocol endpoint and OAuth -- for a test.
 *
 * They sit behind the mcp-server flag, which routes/*.php read at registration time,
 * before a test can set it. So the flag is set first and both route files are loaded
 * again, the way RouteServiceProvider loads them. Using the real files rather than a
 * hand-written copy is the point: a copy would leave the actual definitions (middleware,
 * names, paths) untested.
 */
trait RegistersMcpRoutes
{
    use InteractsWithFeatureFlags;

    protected function registerMcpRoutes(): void
    {
        $this->enableSystemFeature('mcp-server');

        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::middleware('api')->prefix('api')->group(base_path('routes/api.php'));

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }
}
