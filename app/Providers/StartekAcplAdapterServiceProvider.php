<?php

namespace App\Providers;

use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekAcplWebFormsTransport;
use App\Services\Oem\Startek\StartekAdapterConfiguration;
use App\Services\Oem\Startek\StartekDeviceActivationParser;
use App\Services\Oem\Startek\StartekDeviceInformationParser;
use App\Services\Oem\Startek\StartekSubscriptionExtensionParser;
use App\Services\Oem\Startek\StartekViewStateFormBuilder;
use Illuminate\Support\ServiceProvider;

class StartekAcplAdapterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(base_path('config/startek.php'), 'startek');

        $this->app->singleton(StartekAdapterConfiguration::class, fn (): StartekAdapterConfiguration => StartekAdapterConfiguration::fromConfig());
        $this->app->singleton(StartekViewStateFormBuilder::class);
        $this->app->singleton(StartekDeviceInformationParser::class);
        $this->app->singleton(StartekDeviceActivationParser::class);
        $this->app->singleton(StartekSubscriptionExtensionParser::class);
        $this->app->singleton(StartekAcplWebFormsTransport::class);
        $this->app->singleton(StartekAcplAdapterService::class);
    }
}