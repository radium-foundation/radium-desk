<?php

use App\Providers\AppServiceProvider;
use App\Providers\CentralWalletServiceProvider;
use App\Providers\ExecutiveMetricsServiceProvider;
use App\Providers\InfrastructureServiceProvider;
use App\Providers\MorphoOtbsAdapterServiceProvider;
use App\Providers\StartekAcplAdapterServiceProvider;
use App\Providers\PlatformDashboardServiceProvider;

return [
    AppServiceProvider::class,
    InfrastructureServiceProvider::class,
    ExecutiveMetricsServiceProvider::class,
    PlatformDashboardServiceProvider::class,
    CentralWalletServiceProvider::class,
    MorphoOtbsAdapterServiceProvider::class,
    StartekAcplAdapterServiceProvider::class,
];
