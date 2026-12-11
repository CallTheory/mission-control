<?php

namespace App\Providers;

use App\Database\GuardedSqlServerConnector;
use App\Extensions\SafeSaml2Provider;
use App\Services\FeatureFlags;
use App\Services\Geo\CachingGeocoder;
use App\Services\Geo\Geocoder;
use App\Services\Geo\GeocodioGeocoder;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Facades\Socialite;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // A singleton so its per-request memo actually spans the request: the
        // flag map is read many times per page.
        $this->app->singleton(FeatureFlags::class);

        // Laravel's ConnectionFactory resolves `db.connector.{driver}` from the container when
        // it is bound, so this one line covers every SQL Server connection the application
        // makes, including the many that configure themselves at runtime. See the class for
        // why an unreachable server needs this.
        $this->app->bind('db.connector.sqlsrv', GuardedSqlServerConnector::class);

        // Bound, not a singleton: the key is read from DataSource on each
        // resolution, so a key saved on System -> Integrations takes effect at once.
        $this->app->bind(Geocoder::class, fn (): Geocoder => new CachingGeocoder(GeocodioGeocoder::fromDataSource()));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerFilamentColors();

        // Override the default SAML2 provider with our PHP 8.4 compatible version
        // This fixes the strict type issue where getFirstAssertion() can return null
        Socialite::extend('saml2', function ($app) {
            $config = $app['config']['services.saml2'];

            return (new SafeSaml2Provider($app['request']))->setConfig($config);
        });
    }

    /**
     * Point Filament's semantic colours at the same palette the app's design tokens
     * use (resources/css/app.css), so Filament tables and forms inherit Mission
     * Control's look instead of shipping their own. Filament defaults `primary` to
     * amber and `gray` to zinc; both would clash with the token system.
     */
    private function registerFilamentColors(): void
    {
        FilamentColor::register([
            'primary' => Color::Indigo,
            'gray' => Color::Gray,
            'danger' => Color::Red,
            'success' => Color::Green,
            'warning' => Color::Amber,
            'info' => Color::Blue,
        ]);
    }
}
