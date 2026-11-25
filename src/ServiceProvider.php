<?php

namespace InSpace\NovaStatamic;

use Statamic\Facades\CP\Nav;
use Statamic\Providers\AddonServiceProvider;

final class ServiceProvider extends AddonServiceProvider
{
    protected $routes = ['cp' => __DIR__ . '/../routes/cp.php'];

    public function bootAddon()
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'nova');
        Nav::extend(function ($nav) {
            $nav->create('NOVA')->section('Tools')->route('nova.index')
                ->can('configure collections');
        });
    }
}
