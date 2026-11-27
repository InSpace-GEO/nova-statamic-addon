<?php
use InSpace\NovaStatamic\DraftWriter;
use Statamic\Events\EntryCreated;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Illuminate\Support\Facades\Event;

require '/preview/vendor/autoload.php';
$app = require '/preview/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e) { fwrite(STDERR,(string)$e.PHP_EOL); exit(1); });

$parent = Entry::find('75d4da63-3121-4d0d-a49b-8887ae1ccd12');
$regionalParent = $parent?->in('en');
if (!$parent?->collection()->propagate() || $parent->absoluteUrl() !== 'http://localhost:18754/werkgebied'
    || $regionalParent?->absoluteUrl() !== 'http://localhost:18754/en/service-area') {
    throw new RuntimeException('Install the bilingual Inspectieroutes example first.');
}
$slug = 'nova-propagation-'.bin2hex(random_bytes(6));
$directory = sys_get_temp_dir().'/'.$slug;
$actor = User::findByEmail('editor@example.test');
$source = ['url'=>$parent->absoluteUrl().'/'.$slug,'language'=>'nl','publication_status'=>'publish',
    'id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002','source_sha256'=>str_repeat('a',64),
    'client_id'=>'10','domain_id'=>'11','url_id'=>'12','content_item_id'=>'13','content_item_version_id'=>'14','version_number'=>1];
$source['url_family'] = ['url_group_id'=>'15','primary_language'=>'nl','primary_url'=>$source['url'],'primary_url_id'=>'12'];
$member = ['url'=>$regionalParent->absoluteUrl().'/'.$slug.'-en','language'=>'en','id'=>'00000000-0000-4000-8000-000000000003',
    'url_id'=>'16','content_item_id'=>'17','content_item_version_id'=>'18']+$source;
$plan = fn ($entry,$title) => ['scope'=>[$entry->locale(),'inspectieroutes','verslag',$entry->id()],'example'=>DraftWriter::captureExample($entry),
    'values'=>['title'=>$title],'omit_on_create'=>[]];
$write = fn ($delivery,$example,$title) => DraftWriter::create($directory,$delivery,$plan($example,$title),$actor->id(),true);
$manual = null;
Event::listen(EntryCreated::class,static function ($event) use ($slug,&$manual) {
    if ($event->entry->slug() !== $slug || $manual) { return; }
    $manual = Entry::make()->collection('inspectieroutes')->locale('nl')->blueprint('verslag')
        ->slug($slug.'-manual')->data(['title'=>'Ordinary draft'])->published(false);
    if (!$manual->save()) { throw new RuntimeException('Could not save ordinary draft.'); }
});
$interruptPublication = true;
Event::listen(\Statamic\Events\EntrySaving::class,static function ($event) use ($slug,&$interruptPublication) {
    if ($interruptPublication && $event->entry->slug() === $slug && $event->entry->published()) {
        $interruptPublication = false;
        return false;
    }
    return null;
});
try {
    try { $write($source,$parent,'Nederlands rapport'); throw new LogicException('Expected interruption before publication.'); }
    catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'publish the placed page')) { throw $error; } }
    $draft = Entry::query()->where('collection','inspectieroutes')->where('site','nl')->where('slug',$slug)->first();
    if (!$draft || $draft->fresh()->published() || $draft->in('en')) { throw new RuntimeException('Interrupted publication exposed a site.'); }
    $original = Entry::find($write($source,$parent,'Nederlands rapport'));
    if ($original->id() !== $draft->id() || !$original->published() || $original->parent()?->id() !== $parent->id() || $original->in('en')
        || !$manual?->in('en') || $manual->in('en')->published()) {
        throw new RuntimeException('Incorrect sites for the delivered page or the ordinary editorial draft.');
    }
    $translated = Entry::find($write($member,$regionalParent,'English report'));
    if (!$translated->published() || $translated->origin()?->id() !== $original->id() || $translated->parent()?->id() !== $regionalParent->id()
        || $translated->absoluteUrl() !== $member['url'] || $write($member,$regionalParent,'English report') !== $translated->id()
        || $write($source,$parent,'Nederlands rapport') !== $original->id()) {
        throw new RuntimeException('Explicit localization, native placement or replay failed.');
    }
    foreach ([[$parent,'/werkgebied/'],[$original,'/werkgebied/'],[$regionalParent,'/en/service-area/'],[$translated,'/en/service-area/']] as [$entry,$prefix]) {
        if ((\InSpace\NovaStatamic\TemplateSync::collectionRoute($entry)['path_prefix'] ?? null) !== $prefix) {
            throw new RuntimeException('Branch routing changed with the depth or site of the example.');
        }
    }
    foreach ([[$source['url'],'Nederlands rapport'],[$member['url'],'English report']] as [$url,$title]) {
        $body = file_get_contents(str_replace('localhost:18754','127.0.0.1',$url),false,stream_context_create([
            'http'=>['header'=>"Host: localhost:18754\r\n",'follow_location'=>0],
        ]));
        if (!$body || !str_contains($body,$title)) { throw new RuntimeException('Guest page did not render the localized title.'); }
    }
    echo "Verified interrupted and recovered original publication, native editorial propagation during delivery, linked translation in its local tree, and replay.\n";
} finally {
    foreach (Entry::query()->where('collection','inspectieroutes')->get()->filter(fn ($entry) => str_starts_with($entry->slug(),$slug))->sortByDesc(fn ($entry) => $entry->hasOrigin()) as $entry) {
        $entry->delete();
    }
    foreach (glob($directory.'/*') as $file) { unlink($file); }
    if (is_dir($directory)) { rmdir($directory); }
}
