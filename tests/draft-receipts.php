<?php

use Statamic\Facades\Entry;
use Statamic\Facades\User;
$dir = sys_get_temp_dir().'/nova-draft-'.bin2hex(random_bytes(10));
$storage = $dir.'/scheduler';
foreach (['framework/cache/data','framework/views','framework/sessions','statamic/tmp','logs'] as $path) {
    mkdir($storage.'/'.$path,0700,true);
}
$_ENV['LARAVEL_STORAGE_PATH'] = $storage;
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); });
$example = Entry::find('128173cd-78e6-4a45-bf9a-000000000005');
if (!$example || rtrim($example->absoluteUrl(),'/') !== 'http://localhost:18752/werkgebieden/roermond') {
    throw new RuntimeException('This test requires the local Werkgebieden fixture.');
}
$actor = User::findByEmail('editor@example.test');

$slug = 'nova-test-'.bin2hex(random_bytes(6));
$delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002',
    'client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,
    'url_id'=>'100','content_item_version_id'=>'101','source_sha256'=>str_repeat('e',64),
    'language'=>$example->site()->locale(),'url'=>'http://localhost:18752/werkgebieden/'.$slug,'publication_status'=>'draft'];
$plan = ['scope'=>[$example->locale(),'werkgebieden','regio',$example->id()],
    'values'=>['body_heading'=>'Lokale inspectie','body'=>'0'],'omit_on_create'=>['aside_heading']];

$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket,false);
fclose($socket);
$origin = 'http://'.$address;
$service = proc_open([PHP_BINARY,'-S',$address,__DIR__.'/receipt-service.php'],[1=>['file',$dir.'/http.log','a'],2=>['file',$dir.'/http.log','a']],$pipes,null,['NOVA_TEST_RECEIPTS'=>$dir.'/history']);
try {
    for ($i=0;$i<100;$i++) {
        if ($probe=@stream_socket_client('tcp://'.$address)) { fclose($probe); break; }
        usleep(20000);
    }
    $site = $delivery['site_id'];
    $key = random_bytes(32);
    \InSpace\NovaStatamic\Connection::handle($dir,$key,['operation'=>'save','base_url'=>$origin,'site_id'=>$site,'token'=>'local-receipt-test']);
    $template = '00000000-0000-4000-8000-000000000003';
    $attempt = '00000000-0000-4000-8000-000000000004';
    $field = ['id'=>'heading','label'=>'Heading','required'=>true,'value_type'=>'text','constraints'=>[]];
    $delivery['configuration'] = ['id'=>$template,'revision'=>1,'page_type'=>'service','name'=>'Region','groups'=>[],'fields'=>[$field]];
    $delivery['content'] = ['heading'=>'Lokale inspectie'];
    $authority = ['scope'=>$plan['scope'],'template'=>['page_type'=>'service','name'=>'Region','definition'=>['fields'=>[$field]]],
        'targets'=>['heading'=>'body_heading'],'omissions'=>['aside_heading']];
    $folder = $dir.'/templates/'.hash('sha256',json_encode([$origin,$site],JSON_THROW_ON_ERROR));
    mkdir($folder,0700,true);
    file_put_contents($folder.'/'.$template.'-1.json',json_encode($authority,JSON_THROW_ON_ERROR));
    $bytes = json_encode($delivery,JSON_THROW_ON_ERROR);
    $deliver = fn () => \InSpace\NovaStatamic\Connection::deliverDraft($dir,$key,$origin,$site,$bytes,$actor->id(),$attempt,'"'.hash('sha256',$bytes).'"');
    $listing = ['id'=>$delivery['id'],'content_item_version_id'=>$delivery['content_item_version_id'],
        'source_sha256'=>$delivery['source_sha256'],'created_at'=>'2026-01-01T00:00:00Z'];
    $second = ['id'=>'00000000-0000-4000-8000-000000000099']+$listing;
    $now = 1000;
    $calls = 0;
    $discover = static function ($cursor) use ($listing,$second,&$calls) {
        if (($calls++ === 0 ? null : '2') !== $cursor) { throw new LogicException('Lost the discovery checkpoint.'); }
        return json_encode(['items'=>$cursor === null ? [$listing,$second] : [],'next_cursor'=>'2'],JSON_THROW_ON_ERROR);
    };
    $run = function () use ($dir,$origin,$site,$discover,$deliver,$listing,&$now) {
        $queue = \InSpace\NovaStatamic\DeliveryWorker::run($dir,$origin,$site,$discover,static function ($item) use ($deliver,$listing) {
            if ($item !== $listing) { return 'independent item'; }
            return $deliver();
        },$now);
        $now += 3600;
        if (isset($queue['errors'][$listing['id']])) {
            if ($now === 4600 && $queue['items'] !== ['independent item']) { throw new LogicException('Blocked another queued delivery.'); }
            throw new RuntimeException($queue['errors'][$listing['id']]);
        }
        if ($queue['pending'] || count($queue['items']) !== 1) { throw new LogicException('Unexpected queue state.'); }
        return $queue['items'][0];
    };
    foreach (['received_complete','publication_succeeded'] as $stage) {
        try { $run(); throw new LogicException('Missing receipt failure.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'HTTP 503')) { throw $e; } }
        $draft = Entry::findByUri('/werkgebieden/'.$slug,$example->locale());
        if (($stage === 'received_complete') === (bool)$draft) { throw new RuntimeException('Native write occurred in the wrong phase.'); }
    }
    $id = $run();
    if ($id !== $deliver() || !$draft || $draft->published() || $draft->id() !== $id || $draft->get('body_heading') !== 'Lokale inspectie') {
        throw new RuntimeException('Receipt recovery produced a different native draft.');
    }
    $history = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    if (array_column($history,'kind') !== ['received_complete','received_complete','publication_succeeded','publication_succeeded']
        || $history[0] !== $history[1] || $history[2] !== $history[3] || $history[0]['event_id'] === $history[2]['event_id']
        || $history[2]['publication']['native']['id'] !== $id || $history[2]['publication']['url_status'] !== 'provisional') {
        throw new RuntimeException('Incorrect receipt identity, order or native evidence.');
    }
    // The scheduler and its child both use a separate connection and Laravel storage root.
    $private = storage_path('app/private/nova-connection');
    $settings = ['operation'=>'save','base_url'=>$origin,'site_id'=>$site,'token'=>'local-receipt-test'];
    $scheduler = $app->make(\Illuminate\Console\Scheduling\Schedule::class);
    $task = collect($scheduler->events())->first(fn ($event) => $event->description === 'nova-draft-deliveries');
    if (!$task || $task->expression !== '* * * * *' || $task->filtersPass($app)) { throw new RuntimeException('Unexpected default schedule.'); }
    $siteKey = (string)config('app.key');
    \InSpace\NovaStatamic\Connection::handle($private,$siteKey,$settings+['posting_user_id'=>$actor->id(),'posting_user_email'=>$actor->email()]);
    if (!$task->filtersPass($app)) { throw new RuntimeException('Enabled task skipped.'); }
    $scheduledFolder = $private.'/templates/'.basename($folder);
    mkdir($scheduledFolder,0700,true);
    copy($folder.'/'.$template.'-1.json',$scheduledFolder.'/'.$template.'-1.json');
    $delivery['url'] .= '-scheduled';
    $delivery['id'] = '00000000-0000-4000-8000-000000000008';
    file_put_contents($dir.'/history.snapshot',json_encode($delivery,JSON_THROW_ON_ERROR));
    $task->sendOutputTo($dir.'/scheduled-result');
    for ($pass=0;$pass<2;$pass++) {
        $task->run($app);
        $output = file_get_contents($dir.'/scheduled-result');
        $result = json_decode($output,true);
        if ($task->exitCode !== 0 || ($result['pending'] ?? null) !== 0 || count($result['items']) !== 1-$pass) {
            throw new RuntimeException('Scheduled run failed (exit '.var_export($task->exitCode,true).', command '.$task->buildCommand().'): '.$output);
        }
    }
    $events = json_decode(file_get_contents($dir.'/history'),true);
    if (count($events) !== count($history)+2 || end($events)['kind'] !== 'publication_succeeded') {
        throw new RuntimeException('Missing scheduled draft receipt.');
    }
    \Statamic\Facades\Stache::clear();
    $scheduledDraft = Entry::find(end($events)['publication']['native']['id']);
    if (!$scheduledDraft || $scheduledDraft->published() || $scheduledDraft->slug() !== $slug.'-scheduled'
        || $scheduledDraft->get('body_heading') !== 'Lokale inspectie') { throw new RuntimeException('Unexpected scheduled entry.'); }
    \InSpace\NovaStatamic\Connection::handle($private,$siteKey,$settings+['posting_user_id'=>'','posting_user_email'=>'']);
    if ($task->filtersPass($app)) { throw new RuntimeException('Disabled task still runs.'); }
    echo "Laravel scheduled polling created and acknowledged one unpublished entry, resumed its cursor, and respected opt-out.\n";
    echo "Receipt retries replayed both events around one verified native draft.\n";
} finally {
    proc_terminate($service);
    proc_close($service);
    $draft = Entry::findByUri('/werkgebieden/'.$slug,$example->locale());
    if ($draft && !$draft->published() && $draft->slug() === $slug) { $draft->delete(); }
    $scheduledDraft = Entry::findByUri('/werkgebieden/'.$slug.'-scheduled',$example->locale());
    if ($scheduledDraft && !$scheduledDraft->published() && $scheduledDraft->slug() === $slug.'-scheduled') { $scheduledDraft->delete(); }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($dir);
}
