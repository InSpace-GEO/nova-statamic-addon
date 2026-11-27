<?php
use InSpace\NovaStatamic\DraftWriter;
use Statamic\Facades\Entry;
use Statamic\Facades\User;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,(string)$e.PHP_EOL); exit(1); });
$home = Entry::findByUri('/');
if (!$home || rtrim($home->absoluteUrl(),'/') !== 'http://localhost:18752') { throw new RuntimeException('Local Statamic Pages preview required.'); }
$mounted = in_array('--mounted',$argv,true);
$example = Entry::find($mounted ? 'dbfd4cb0-ace1-4510-aba9-421ff59bbccd' : '99baf60f-f442-472c-b5fd-a7db3f4d6264');
if (!$example?->blueprint()) { throw new RuntimeException('Install the Informatiecentrum fixture.'); }
$actor = User::findByEmail('editor@example.test');
$slug = 'nova-tree-'.bin2hex(random_bytes(5));
$base = rtrim($home->absoluteUrl(),'/') . ($mounted ? '/inspectiehandboek/' : '/').$slug;
$dir = sys_get_temp_dir().'/'.$slug;
$plan = ['scope'=>[$home->locale(),$example->collectionHandle(),$example->blueprint()->handle(),$example->id()],'example'=>DraftWriter::captureExample($example),
    'values'=>['title'=>'Informatiecentrum'],'omit_on_create'=>[]];
$source = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002','client_id'=>'11',
    'domain_id'=>'12','url_id'=>'13','content_item_id'=>'14','content_item_version_id'=>'15','version_number'=>1,'source_sha256'=>str_repeat('e',64),
    'language'=>$home->site()->locale(),'publication_status'=>'publish','url'=>$base];
$child = ['id'=>'00000000-0000-4000-8000-000000000003','url_id'=>'16','content_item_id'=>'17','url'=>$base.'/'.$slug.'-advies']+$source;
$childPlan = ['values'=>['title'=>'Inspectieadvies']]+$plan;
try {
    if ($mounted) {
        $route = \InSpace\NovaStatamic\TemplateSync::collectionRoute($example);
        if (($route['path_prefix'] ?? null) !== '/inspectiehandboek/') { throw new RuntimeException('Missing mounted template route.'); }
        try {
            DraftWriter::create($dir,['url'=>rtrim($home->absoluteUrl(),'/').'/'.$slug]+$source,$plan,$actor->id(),true);
            throw new LogicException('Page escaped its mount.');
        } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'collection mount')) { throw $e; } }
    }
    try { DraftWriter::create($dir,$child,$childPlan,$actor->id(),true); throw new LogicException('Missing parent accepted.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'parent')) { throw $e; } }
    $parent = Entry::find(DraftWriter::create($dir,$source,$plan,$actor->id(),true));
    $interrupt = true;
    \Illuminate\Support\Facades\Event::listen(\Statamic\Events\CollectionTreeSaving::class,static function ($event) use (&$interrupt) {
        if ($interrupt) { $interrupt = false; return false; }
    });
    try { DraftWriter::create($dir,$child,$childPlan,$actor->id(),true); throw new LogicException('Expected interrupted placement.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'place the draft')) { throw $e; } }
    $reserved = json_decode(file_get_contents($dir.'/'.hash('sha256',json_encode([$home->locale(),$child['url']]))),true);
    $interrupted = Entry::find($reserved['id']);
    if (!$interrupted || $interrupted->published() || !empty($reserved['committed'])) { throw new RuntimeException('Interrupted placement exposed the page.'); }
    $page = Entry::find(DraftWriter::create($dir,$child,$childPlan,$actor->id(),true));
    if ($page->id() !== $interrupted->id() || $page->parent()?->id() !== $parent->id() || $page->absoluteUrl() !== $child['url'] || !$page->published()
        || DraftWriter::create($dir,$child,$childPlan,$actor->id(),true) !== $page->id()) { throw new RuntimeException('Incorrect nested page or duplicate.'); }
    if ($mounted && \InSpace\NovaStatamic\TemplateSync::collectionRoute($page) !== $route) {
        throw new RuntimeException('A nested example changed the collection routing prefix.');
    }
    try {
        DraftWriter::create($dir,['url'=>$base.'/'.$slug,'url_id'=>'98']+$child,$childPlan,$actor->id(),true);
        throw new LogicException('Two different page URLs claimed the same entry filename.');
    } catch (\InSpace\NovaStatamic\DestinationOccupied $expected) {}
    $later = ['id'=>'00000000-0000-4000-8000-000000000004','content_item_version_id'=>'18','version_number'=>2]+$child;
    $updated = false;
    DraftWriter::create($dir,$later,['values'=>['title'=>'Inspectie op locatie']]+$childPlan,$actor->id(),true,$updated,true);
    if (!$updated || Entry::find($page->id())->get('title') !== 'Inspectie op locatie' || Entry::find($parent->id())->get('title') !== 'Informatiecentrum') {
        throw new RuntimeException('Nested update changed the wrong page.');
    }
    $response = file_get_contents(str_replace('localhost:18752','127.0.0.1',$child['url']),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if (!$response || !str_contains($response,'Inspectie op locatie')) { throw new RuntimeException('Nested guest URL did not render the updated title.'); }
    echo "Verified missing parent, interrupted placement, nested publication, conflicting slug, replay, update and guest URL.\n";
} finally {
    foreach ([$child['url'],$base] as $url) {
        $entry = Entry::findByUri(parse_url($url,PHP_URL_PATH),$home->locale());
        if ($entry && str_starts_with($entry->slug(),$slug)) { $entry->delete(); }
    }
    foreach (glob($dir.'/*') as $file) { unlink($file); }
    if (is_dir($dir)) { rmdir($dir); }
}
