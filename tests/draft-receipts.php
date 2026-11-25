<?php

use Statamic\Facades\Entry;
use Statamic\Facades\User;
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); });
$example = Entry::find('128173cd-78e6-4a45-bf9a-000000000005');
if (!$example || rtrim($example->absoluteUrl(),'/') !== 'http://localhost:18752/werkgebieden/roermond') {
    throw new RuntimeException('This test requires the local Werkgebieden fixture.');
}
$actor = User::findByEmail('editor@example.test');
$dir = sys_get_temp_dir().'/nova-draft-'.bin2hex(random_bytes(10));
$slug = 'nova-test-'.bin2hex(random_bytes(6));
$delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002',
    'client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,
    'url_id'=>'100','content_item_version_id'=>'101','source_sha256'=>str_repeat('e',64),
    'language'=>$example->site()->locale(),'url'=>'http://localhost:18752/werkgebieden/'.$slug,'publication_status'=>'draft'];
$plan = ['scope'=>[$example->locale(),'werkgebieden','regio',$example->id()],
    'values'=>['body_heading'=>'Lokale inspectie','body'=>'0'],'omit_on_create'=>['aside_heading']];
mkdir($dir,0700);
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
    echo "Receipt retries replayed both events around one verified native draft.\n";
    $publish = ['id'=>'00000000-0000-4000-8000-000000000088','url'=>$delivery['url'].'-public','publication_status'=>'publish']+$delivery;
    $publicBytes = json_encode($publish,JSON_THROW_ON_ERROR);
    $publicRun = fn () => \InSpace\NovaStatamic\Connection::deliverDraft($dir,$key,$origin,$site,$publicBytes,$actor->id(),$attempt,'"'.hash('sha256',$publicBytes).'"',true);
    $settings = ['operation'=>'save','base_url'=>$origin,'site_id'=>$site,'posting_user_id'=>$actor->id()];
    \InSpace\NovaStatamic\Connection::handle($dir,$key,$settings);
    try { $publicRun(); throw new LogicException('Draft-only connection accepted a live publication.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'limited to draft')) { throw $e; } }
    \InSpace\NovaStatamic\Connection::handle($dir,$key,$settings+['publication_mode'=>'delivery']);
    file_put_contents($dir.'/history.snapshot',$publicBytes);
    $publicId = $publicRun();
    $publicEntry = Entry::find($publicId);
    $body = file_get_contents('http://127.0.0.1'.$publicEntry->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    $events = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    $publication = end($events)['publication'];
    if ($publicEntry->status() !== 'published' || !str_contains($body,'Lokale inspectie') || $publicRun() !== $publicId
        || $publication['url_status'] !== 'final' || $publication['cms_status'] !== 'publish' || $publication['url'] !== $publish['url']) {
        throw new RuntimeException('Published entry, final receipt or guest page differs from delivery.');
    }
    echo "Opt-in publication verified on the anonymous storefront with a final URL receipt and idempotent replay.\n";
} finally {
    $publicEntry = Entry::findByUri('/werkgebieden/'.$slug.'-public',$example->locale());
    if ($publicEntry && $publicEntry->slug() === $slug.'-public') { $publicEntry->delete(); }
    proc_terminate($service);
    proc_close($service);
    $draft = Entry::findByUri('/werkgebieden/'.$slug,$example->locale());
    if ($draft && !$draft->published() && $draft->slug() === $slug) { $draft->delete(); }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($dir);
}
