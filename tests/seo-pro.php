<?php
use InSpace\NovaStatamic\DraftWriter;
use InSpace\NovaStatamic\GroupFields;
use Statamic\Facades\Entry;
use Statamic\Facades\User;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function(Throwable $e) { fwrite(STDERR,(string)$e.PHP_EOL); exit(1); });
$example = Entry::find('128173cd-78e6-4a45-bf9a-000000000005');
if ($example?->absoluteUrl() !== 'http://localhost:18752/werkgebieden/roermond') {
    throw new RuntimeException('Requires the local Statamic fixture.');
}
$field = $example->blueprint()->fields()->all()->get('seo');
if ($field?->type() !== 'seo_pro' || count(GroupFields::discover($field,null)) !== 2 || GroupFields::discover($field,false)) {
    throw new RuntimeException('SEO Pro metadata discovery or disabled-entry handling failed.');
}
$data = DraftWriter::captureExample($example);
$data['seo'] = ['title'=>'Example SEO','description'=>'Example description','noindex'=>true];
$plan = ['scope'=>[$example->locale(),'werkgebieden','regio',$example->id()],'example'=>$data,
    'values'=>['seo:seo_pro:title'=>'Pilot metadata'],'omit_on_create'=>['seo:seo_pro:description']];
$slug = 'seo-pro-'.bin2hex(random_bytes(5));
$dir = sys_get_temp_dir().'/'.$slug;
$delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002',
    'client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,'url_id'=>'100','content_item_version_id'=>'101',
    'source_sha256'=>str_repeat('e',64),'language'=>$example->site()->locale(),'publication_status'=>'draft',
    'url'=>'http://localhost:18752/werkgebieden/'.$slug];
$actor = User::findByEmail('editor@example.test');
$id = DraftWriter::create($dir,$delivery,$plan,$actor->id());
$draft = Entry::find($id);
$metadata = $draft->get('seo');
if ($draft->published() || $metadata !== ['title'=>'Pilot metadata','noindex'=>true]) {
    throw new RuntimeException('SEO overrides were not preserved in the unpublished entry.');
}
$metadata['description'] = 'Edited independently';
$draft->set('seo',$metadata)->save();
$plan['values']['seo:seo_pro:title'] = 'Updated metadata';
$delivery['version_number']++;
$delivery['content_item_version_id'] = '102';
$delivery['id'] = '00000000-0000-4000-8000-000000000003';
$delivery['source_sha256'] = str_repeat('f',64);
foreach (['update','replay'] as $operation) {
    if (DraftWriter::create($dir,$delivery,$plan,$actor->id()) !== $id) { throw new RuntimeException('Duplicate on '.$operation); }
}
$actual = Entry::find($id)->get('seo');
if ($actual['title'] !== 'Updated metadata' || $actual['description'] !== 'Edited independently' || $actual['noindex'] !== true) {
    throw new RuntimeException('Independent metadata edit was overwritten.');
}
$html = (new \Statamic\SeoPro\Tags\SeoProTags())->setContext(Entry::find($id)->toAugmentedArray())->setParameters([])->meta();
if (!preg_match('~<title>[^<]*Updated metadata[^<]*</title>~i',$html)
    || !preg_match('~<meta[^>]+name="description"[^>]+content="Edited independently"~i',$html)) {
    throw new RuntimeException('SEO Pro did not render the updated title and description.');
}
$fields = $example->blueprint()->fields()->all();
foreach (['@seo:title','{{ title }}'] as $dynamic) {
    try {
        GroupFields::expand(['values'=>['seo:seo_pro:title'=>$dynamic],'omit_on_create'=>[]],$fields,$data);
        throw new LogicException('Dynamic syntax accepted as an SEO literal.');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(),'literal metadata')) { throw $e; }
    }
}
echo "SEO Pro discovery, inheritance, rendered metadata, update and replay passed.\n";
