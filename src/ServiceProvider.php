<?php

namespace InSpace\NovaStatamic;

use Illuminate\Console\Scheduling\Schedule;
use Statamic\Facades\CP\Nav;
use Statamic\Providers\AddonServiceProvider;

final class ServiceProvider extends AddonServiceProvider
{
    protected $routes = ['cp' => __DIR__ . '/../routes/cp.php'];

    protected function schedule(Schedule $schedule)
    {
        $schedule->exec(escapeshellarg(PHP_BINARY), [__DIR__.'/../bin/inspect-deliveries.php','--scheduled-drafts'])
            ->name('nova-draft-deliveries')->everyMinute()
            ->when(static function () {
                $directory = storage_path('app/private/nova-connection');
                if (!is_file($directory.'/connection.bin')) { return false; }
                $connection = Connection::inspection($directory,(string)config('app.key'),['operation'=>'cliCredentials']);
                return $connection['posting_user_id'] !== '';
            });
    }

    public function bootAddon()
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'nova');
        Nav::extend(function ($nav) {
            $nav->create('NOVA')->section('Tools')->route('nova.index')
                ->can('configure collections');
        });
    }
}
