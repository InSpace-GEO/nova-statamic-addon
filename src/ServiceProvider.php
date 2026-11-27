<?php

namespace InSpace\NovaStatamic;

use Statamic\Facades\CP\Nav;
use Statamic\Providers\AddonServiceProvider;

final class ServiceProvider extends AddonServiceProvider
{
    protected $routes = ['cp' => __DIR__ . '/../routes/cp.php'];

    public function bootAddon()
    {
        \Illuminate\Support\Facades\Event::listen(\Statamic\Events\EntryCreating::class,[DraftWriter::class,'creatingLocalization']);
        \Illuminate\Support\Facades\Route::post('nova/posting/ready', function (\Illuminate\Http\Request $request) {
            $status = Connection::acceptReady(storage_path('app/private/nova-connection'),(string)config('app.key'),
                $request->getContent(),(string)$request->header('X-Nova-Timestamp'),(string)$request->header('X-Nova-Signature'));
            if ($status === 202 && !ReadyWake::runAfterResponse(base_path(),dirname(__DIR__).'/bin/inspect-deliveries.php')) {
                $status = 503;
            }
            return response()->json($status === 202 ? ['accepted'=>true,'wake_accepted'=>true] : ['accepted'=>false],
                $status,['Cache-Control'=>'private, no-store']);
        })->name('nova.ready');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'nova');
        Nav::extend(function ($nav) {
            $nav->create('NOVA')->section('Tools')->route('nova.index')
                ->can('configure collections');
        });
    }
}
