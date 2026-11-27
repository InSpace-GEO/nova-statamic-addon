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
foreach ([
    ['text','required|string|max:12',12],['textarea',['nullable','max:18','max:10'],10],
    ['text',['numeric','max:12'],null],['text',[],null],['text',['exclude_if:draft,true','max:5'],null],
] as [$type,$rules,$expected]) {
    $nativeField = new \Statamic\Fields\Field('summary',['type'=>$type,'validate'=>$rules,'character_limit'=>2]);
    if (\InSpace\NovaStatamic\NativeField::characterLimit($nativeField) !== $expected) {
        throw new RuntimeException('Reported an incorrect blueprint character limit.');
    }
}
$grid = new \Statamic\Fields\Field('checks',['type'=>'grid','fields'=>[
    ['handle'=>'summary','field'=>['type'=>'text','validate'=>['required','max:8']]],
]]);
$targets = \InSpace\NovaStatamic\ReplicatorFields::discover($grid,[['summary'=>'Example']],true);
if ($targets['checks:grid:row:1:summary']['characterLimit'] !== 8) {
    throw new RuntimeException('Grid discovery omitted the nested field limit.');
}
$actor = User::findByEmail('editor@example.test');
if (\InSpace\NovaStatamic\TemplateSync::collectionRoute($example) !== ['path_prefix'=>'/werkgebieden/','installation_path'=>'/']) {
    throw new RuntimeException('The local collection and its example did not resolve to the expected URL prefix.');
}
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
        'targets'=>['heading'=>'body_heading'],'omissions'=>['aside_heading','onderwerpen']];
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
    $publish['url_family'] = ['url_group_id'=>'902','primary_url_id'=>$publish['url_id'],'primary_language'=>str_replace('_','-',$publish['language']),
        'primary_url'=>parse_url($publish['url'],PHP_URL_PATH)];
    foreach (['primary_language'=>'fr','primary_url'=>'/another-original','primary_url_id'=>'900','url_group_id'=>'0'] as $property=>$wrong) {
        $mismatch = $publish;
        $mismatch['url_family']['primary_url'] = $publish['url'];
        $mismatch['url_family'][$property] = $wrong;
        try { \InSpace\NovaStatamic\DraftWriter::primaryFamily($mismatch); throw new LogicException('Accepted an inconsistent family identity.'); }
        catch (RuntimeException $e) { if (!preg_match('/family|primary URL/i',$e->getMessage())) { throw $e; } }
    }
    $publicBytes = json_encode($publish,JSON_THROW_ON_ERROR);
    $publicRun = fn (&$receipt = null) => \InSpace\NovaStatamic\Connection::deliverDraft($dir,$key,$origin,$site,$publicBytes,$actor->id(),$attempt,'"'.hash('sha256',$publicBytes).'"',true,$receipt);
    $settings = ['operation'=>'save','base_url'=>$origin,'site_id'=>$site,'posting_user_id'=>$actor->id()];
    \InSpace\NovaStatamic\Connection::handle($dir,$key,$settings);
    try { $publicRun(); throw new LogicException('Draft-only connection accepted a live publication.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'limited to draft')) { throw $e; } }
    \InSpace\NovaStatamic\Connection::handle($dir,$key,$settings+['publication_mode'=>'delivery']);
    file_put_contents($dir.'/history.snapshot',$publicBytes);
    $publicId = $publicRun($confirmed);
    if ($confirmed['cms_status'] !== 'publish' || (string)$confirmed['native']['id'] !== (string)$publicId
        || $publicRun($replayed) !== $publicId || $replayed !== $confirmed) {
        throw new RuntimeException('The worker result did not retain the acknowledged native publication on replay.');
    }
    $conflict = ['url_id'=>'421','id'=>'00000000-0000-4000-8000-000000000168','url'=>$publish['url'].'-other']+$publish;
    $conflict['url_family']['primary_url_id'] = $conflict['url_id'];
    $conflict['url_family']['primary_url'] = $conflict['url'];
    try {
        \InSpace\NovaStatamic\DraftWriter::create($dir.'/drafts',$conflict,['origin'=>$origin]+$plan,$actor->id(),true);
        throw new LogicException('Two originals were accepted for one URL family.');
    } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'different original')) { throw $e; } }
    unset($publish['url_family']);
    $publicEntry = Entry::find($publicId);
    $body = file_get_contents('http://127.0.0.1'.$publicEntry->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    $events = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    $publication = end($events)['publication'];
    if ($publicEntry->data()->has('onderwerpen') || $example->get('onderwerpen') !== ['inspectie']
        || $publicEntry->status() !== 'published' || !str_contains($body,'Lokale inspectie') || $publicRun() !== $publicId
        || $publication['url_status'] !== 'final' || $publication['cms_status'] !== 'publish' || $publication['url'] !== $publish['url']) {
        throw new RuntimeException('Published entry, final receipt or guest page differs from delivery.');
    }
    echo "Opt-in publication verified on the anonymous storefront with a final URL receipt and idempotent replay.\n";
    $publicEntry->set('intro','Handmatig bijgewerkt')->set('aside_heading','Redactionele toevoeging')->set('onderwerpen',['inspectie'])->save();
    $secondVersion = ['id'=>'00000000-0000-4000-8000-000000000092','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('a',64),'publication_status'=>'draft','content'=>['heading'=>'Nieuwe inspectietitel']]+$publish;
    $applyVersion = static function (array $version) use ($dir,$key,$origin,$site,$actor,$attempt) {
        $bytes = json_encode($version,JSON_THROW_ON_ERROR);
        return \InSpace\NovaStatamic\Connection::deliverDraft($dir,$key,$origin,$site,$bytes,$actor->id(),$attempt,'"'.hash('sha256',$bytes).'"',true);
    };
    try { $applyVersion($secondVersion); throw new LogicException('Create-only publication mode allowed a live update.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'live entry updates')) { throw $e; } }
    \InSpace\NovaStatamic\Connection::handle($dir,$key,$settings+['publication_mode'=>'delivery_updates']);
    if ($applyVersion($secondVersion) !== $publicId || $applyVersion($secondVersion) !== $publicId) {
        throw new RuntimeException('A later version changed native identity.');
    }
    $events = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    if (end($events)['publication']['cms_status'] !== 'publish') { throw new RuntimeException('Live update receipt reported the wrong status.'); }
    foreach ([['version_number'=>1],['version_number'=>3,'content_item_id'=>'14']] as $invalid) {
        try {
            $applyVersion($invalid+['id'=>'00000000-0000-4000-8000-0000000000'.(isset($invalid['content_item_id'])?'94':'93'),
                'content_item_version_id'=>'103','content'=>['heading'=>'Onjuiste versie']]+$secondVersion);
            throw new LogicException('Invalid source version accepted.');
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(),'owns this target') && !str_contains($e->getMessage(),'another source')) { throw $e; }
        }
    }
    $current = Entry::find($publicId);
    $body = file_get_contents('http://127.0.0.1'.$current->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if (!str_contains($body,'Nieuwe inspectietitel') || $current->get('intro') !== 'Handmatig bijgewerkt'
        || $current->get('onderwerpen') !== ['inspectie'] || $current->get('aside_heading') !== 'Redactionele toevoeging') { throw new RuntimeException('Update lost editor changes.'); }
    echo "A newer version kept the public entry ID, editor changes and create-only omissions. Stale and foreign versions were refused.\n";
    $guide = Entry::find('128173cd-78e6-4a45-bf9a-000000000009');
    $source = $guide->get('content');
    $blocks = \InSpace\NovaStatamic\MarkdownBlocks::discover('content',$source);
    $mixed = "## Kop\r\n\r\n~~~\r\n## Code\r\n~~~\r\n\r\n> Geciteerd\r\n\r\nEen *nadruk* blijft staan.";
    $bold = "  __Bovenaan__  \r\n\r\n**Onderin**\r\n\r\n**Vet** en verder\r\n\r\n**{{ titel }}**";
    $boldFields = \InSpace\NovaStatamic\MarkdownBlocks::discover('body',$bold);
    if (array_keys($boldFields) !== ['body:paragraph:p:1','body:paragraph:p:2']) { throw new RuntimeException('Mixed or template text was offered as one bold label.'); }
    $boldPlan = \InSpace\NovaStatamic\MarkdownBlocks::expand(['example'=>['body'=>$bold],
        'values'=>['body:paragraph:p:1'=>'A & B'],'omit_on_create'=>['body:paragraph:p:2']]);
    if ($boldPlan['values']['body'] !== str_replace(['Bovenaan','**Onderin**'],['A &#38; B',''],$bold)) {
        throw new RuntimeException('Mapping or omitting a bold label changed surrounding Markdown.');
    }
    if (array_keys(\InSpace\NovaStatamic\MarkdownBlocks::discover('content',$mixed)) !== ['content:heading:h2:1']) {
        throw new RuntimeException('Offered a Markdown block that cannot be rewritten losslessly.');
    }
    $expanded = \InSpace\NovaStatamic\MarkdownBlocks::expand(['example'=>['content'=>$mixed],'values'=>['content:heading:h2:1'=>'Nieuwe kop'],'omit_on_create'=>[]]);
    if ($expanded['values']['content'] !== str_replace('## Kop','## Nieuwe kop',$mixed)) { throw new RuntimeException('Changed unrelated Markdown source bytes.'); }
    $listSource = "3) Eerste\r\n4) Tweede\r\n5) Derde\r\n\r\n- [ ] Redactionele taak\r\n- *Behouden*\r\n";
    $listPlan = \InSpace\NovaStatamic\MarkdownBlocks::expand(['example'=>['content'=>$listSource],
        'values'=>['content:list_item:li:2'=>'Herzien'],'omit_on_create'=>['content:list_item:li:1']]);
    if ($listPlan['values']['content'] !== str_replace(["3) Eerste\r\n","4) Tweede"],['','4) Herzien'],$listSource)
        || $listPlan['markdown_targets']['content']['content:list_item:li:2']['line'] !== 0
        || count(\InSpace\NovaStatamic\MarkdownBlocks::discover('content',$listSource)) !== 3) {
        throw new RuntimeException('Markdown checklist numbering, line endings or task markup changed.');
    }
    $decorated = " ## Eerste ##  \r\n\r\n Tweede\r\n ---\r\n";
    $caption = 'content:md_link:a:p:1';
    $imageKey = 'content:md_image:img:p:1';
    $picture = ['content'=>"Zie ![Doorsnede](/maat.png \"Rapport\") hieronder.\r\n"];
    $omit = fn ($part) => \InSpace\NovaStatamic\MarkdownBlocks::expand(['example'=>$picture,'values'=>[],'omit_on_create'=>[$part]])['values']['content'];
    if ($omit($imageKey) !== "Zie ![](/maat.png \"Rapport\") hieronder.\r\n" ||
        $omit($imageKey.':url') !== "Zie Doorsnede hieronder.\r\n") { throw new RuntimeException('Image omission changed adjacent Markdown.'); }
    $decorative = \InSpace\NovaStatamic\MarkdownBlocks::discover('content',$omit($imageKey));
    if (($decorative[$imageKey]['text'] ?? null) !== '') { throw new RuntimeException('Could not remap a decorative image.'); }
    $linkExample = ['content'=>"Zie [het advies](/route \"Gids\") voor uitleg.\r\n"];
    $unlink = \InSpace\NovaStatamic\MarkdownBlocks::expand(['example'=>$linkExample,'values'=>[$caption=>'Nieuw & oud'],'omit_on_create'=>[$caption.':url']]);
    if ($unlink['values']['content'] !== "Zie Nieuw &#38; oud voor uitleg.\r\n") { throw new RuntimeException('URL omission changed surrounding Markdown.'); }
    $changes = ['content:heading:h2:1'=>'Eén','content:heading:h2:2'=>'Twee'];
    $expanded = \InSpace\NovaStatamic\MarkdownBlocks::expand(['example'=>['content'=>$decorated],'values'=>$changes,'omit_on_create'=>[]]);
    if ($expanded['values']['content'] !== " ## Eén ##  \r\n\r\n Twee\r\n ---\r\n") { throw new RuntimeException('Changed Markdown heading delimiters or line endings.'); }
    if ($blocks['content:heading:h2:1']['text'] !== 'Lokale dienstverlening') { throw new RuntimeException('Missing example Markdown heading.'); }
    $markdownAuthority = ['scope'=>[$guide->locale(),'inspectiegids','gids',$guide->id()],
        'example'=>\InSpace\NovaStatamic\DraftWriter::captureExample($guide),'targets'=>['heading'=>'content:heading:h2:1'],
        'omissions'=>['content:paragraph:p:1']]+$authority;
    $markdownAuthority['example']['content'] .= "\n\nControle na afloop\n=================\n\nOude tussenkop\n--------------\n";
    $markdownAuthority['targets']['check'] = 'content:heading:h1:1';
    $markdownAuthority['template']['definition']['fields'][] = ['id'=>'check','label'=>'Nacontrole']+$field;
    $markdownAuthority['omissions'][] = 'content:heading:h2:3';
    $markdownAuthority['example']['content'] .= "\nLees [het advies](/advies \"Overzicht\") voor uitleg.\n";
    $markdownAuthority['example']['content'] .= "\n\n![Maat](/assets/maat.png \"Diameters\")\n";
    $markdownAuthority['example']['content'] .= "\n- Overslaan bij aanleg\n- Controleer de camera\n- Bewaar deze notitie\n";
    $markdownAuthority['targets']['item'] = 'content:list_item:li:2';
    $markdownAuthority['omissions'][] = 'content:list_item:li:1';
    $markdownAuthority['template']['definition']['fields'][] = ['id'=>'item','label'=>'Controlepunt','required'=>false]+$field;
    $links = array_filter(\InSpace\NovaStatamic\MarkdownBlocks::discover('content',$markdownAuthority['example']['content']),fn ($b)=>isset($b['part']));
    [$caption,$href,$alt,$image] = array_keys($links);
    foreach (['caption'=>[$caption,'text'],'href'=>[$href,'url'],'alt'=>[$alt,'text'],'image'=>[$image,'url']] as $id=>[$target,$type]) {
        $markdownAuthority['targets'][$id] = $target;
        $markdownAuthority['template']['definition']['fields'][] = ['id'=>$id,'label'=>$id,'value_type'=>$type,'required'=>false]+$field;
    }
    file_put_contents($folder.'/'.$template.'-2.json',json_encode($markdownAuthority,JSON_THROW_ON_ERROR));
    $guideDelivery = ['id'=>'00000000-0000-4000-8000-000000000089','url'=>'http://localhost:18752/inspectiegids/'.$slug,
        'configuration'=>['revision'=>2,'fields'=>$markdownAuthority['template']['definition']['fields']]+$publish['configuration'],
        'content'=>['item'=>'Kalibreer de camera','heading'=>'Inspectie & advies [lokaal]','check'=>'Controle & nazorg','caption'=>'advies & uitleg','href'=>'https://example.test/advies','alt'=>'Maat & vorm','image'=>'https://example.test/buis.png']]+$publish;
    $guideBytes = json_encode($guideDelivery,JSON_THROW_ON_ERROR);
    $guideId = \InSpace\NovaStatamic\Connection::deliverDraft($dir,$key,$origin,$site,$guideBytes,$actor->id(),$attempt,'"'.hash('sha256',$guideBytes).'"',true);
    $guideEntry = Entry::find($guideId);
    $body = file_get_contents('http://127.0.0.1'.$guideEntry->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if (!str_contains($body,'<li>Kalibreer de camera</li>') || str_contains($body,'Overslaan bij aanleg') || !str_contains($body,'<li>Bewaar deze notitie</li>')
        || !str_contains($body,'<h2>Inspectie &amp; advies [lokaal]</h2>') || str_contains($body,'De inspecteur bekijkt')
        || !str_contains($body,'<h2>Voorbereiding</h2>') || !str_contains($body,'Houd het inspectiepunt vrij.')
        || !str_contains($body,'<h1>Controle &amp; nazorg</h1>') || str_contains($guideEntry->get('content'),'--------------') || str_contains($body,'Oude tussenkop')
        || !str_contains($body,'href="https://example.test/advies" title="Overzicht">advies &amp; uitleg</a> voor uitleg.')
        || !str_contains($body,'src="https://example.test/buis.png" alt="Maat &amp; vorm" title="Diameters"')
        || Entry::find($guide->id())->get('content') !== $source) { throw new RuntimeException('Markdown publication changed the wrong block.'); }
    echo "Stored Markdown heading mapping and paragraph omission verified on the public page.\n";
    $editorSource = "Een nieuwe inleiding.\n\n".$guideEntry->get('content')."\n\n> Bewaar deze *redactionele* notitie.\n";
    $guideEntry->set('content',$editorSource)->save();
    $version = ['id'=>'00000000-0000-4000-8000-000000000081','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('b',64),'content'=>['item'=>'Test de camera','heading'=>'Advies <nieuw>','check'=>'Nacontrole','href'=>'https://example.test/nieuw','image'=>'https://example.test/nieuw.png']]+$guideDelivery;
    if ($applyVersion($version) !== $guideId || $applyVersion($version) !== $guideId) { throw new RuntimeException('Markdown update changed native identity.'); }
    $guideEntry = Entry::find($guideId);
    $expectedSource = str_replace('## Inspectie &#38; advies &#91;lokaal&#93;','## Advies &#60;nieuw&#62;',$editorSource);
    $expectedSource = str_replace('- Kalibreer de camera','- Test de camera',$expectedSource);
    $expectedSource = str_replace('Controle &#38; nazorg','Nacontrole',$expectedSource);
    $expectedSource = str_replace('https://example.test/advies','https://example.test/nieuw',$expectedSource);
    $expectedSource = str_replace('https://example.test/buis.png','https://example.test/nieuw.png',$expectedSource);
    $guest = file_get_contents('http://127.0.0.1'.$guideEntry->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if ($guideEntry->get('content') !== $expectedSource || !str_contains($guest,'<h2>Advies &lt;nieuw&gt;</h2>')
        || !str_contains($guest,'<em>redactionele</em>')) { throw new RuntimeException('Markdown update changed surrounding source or rendered markup.'); }
    $third = ['id'=>'00000000-0000-4000-8000-000000000082','version_number'=>3,'content_item_version_id'=>'103',
        'content'=>['heading'=>'Definitief advies','check'=>'Nacontrole']]+$version;
    foreach ([str_replace('Advies &#60;nieuw&#62;','Gewijzigd',$expectedSource),$expectedSource."\n## Advies &#60;nieuw&#62;\n"] as $conflict) {
        $guideEntry->set('content',$conflict)->save();
        try { $applyVersion($third); throw new LogicException('Changed or duplicate Markdown target was overwritten.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'mapped Markdown block')) { throw $e; } }
        $guideEntry = Entry::find($guideId);
        if ($guideEntry->get('content') !== $conflict) { throw new RuntimeException('Failed Markdown update changed entry content.'); }
    }
    $guideEntry->set('content',$expectedSource)->save();
    $journal = $dir.'/drafts/'.hash('sha256',json_encode([$guide->locale(),$third['url']],JSON_THROW_ON_ERROR));
    $reservation = json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR);
    $writePlan = \InSpace\NovaStatamic\DeliveryPlan::resolve($dir,$origin,$site,$third);
    \InSpace\NovaStatamic\MarkdownBlocks::updatedValues($writePlan,['content'=>$expectedSource],$reservation,$checkpoint);
    if ($applyVersion($third) !== $guideId || !str_contains(Entry::find($guideId)->get('content'),'## Definitief advies')) {
        throw new RuntimeException('Markdown delivery did not recover after target repair.');
    }
    $reservation['pending'] = [$site,$third['url_id'],$third['id'],$third['content_item_version_id'],$third['source_sha256']];
    $reservation['before'] = hash('sha256',json_encode([true,['content'=>$expectedSource]],JSON_THROW_ON_ERROR));
    $reservation['pending_markdown'] = $checkpoint;
    file_put_contents($journal,json_encode($reservation,JSON_THROW_ON_ERROR));
    if (\InSpace\NovaStatamic\DraftWriter::create($dir.'/drafts',$third,$writePlan,$actor->id(),true,$updated,true) !== $guideId ||
        isset(json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR)['pending'])) {
        throw new RuntimeException('Could not recover an already applied Markdown version.');
    }
    echo "Later Markdown deliveries preserved editorial source bytes, escaped mapped text and rejected conflicting targets.\n";
    $steps = Entry::find('128173cd-78e6-4a45-bf9a-000000000010');
    $originalRows = $steps->get('stappen');
    $parent = $steps->blueprint()->fields()->all()->get('stappen');
    $disabled = ['enabled'=>false]+$originalRows[0];
    $choices = \InSpace\NovaStatamic\ReplicatorFields::discover($parent,[$originalRows[0],$disabled,$originalRows[1]]);
    if ($choices['stappen:set:stap:2:heading']['index'] !== 2 || $choices['stappen:set:stap:2:heading']['optional']
        || isset($choices['stappen:set:stap:3:heading'])) { throw new RuntimeException('Disabled or required Replicator field discovery mismatch.'); }
    $setAuthority = ['scope'=>[$steps->locale(),'inspectiegids','stappen',$steps->id()],
        'example'=>\InSpace\NovaStatamic\DraftWriter::captureExample($steps),'targets'=>['heading'=>'stappen:set:stap:2:heading','url'=>'stappen:set:stap:2:verwijzing'],
        'omissions'=>['stappen:set:stap:2:toelichting']]+$authority;
    $setAuthority['template']['definition']['fields'][] = ['id'=>'url','value_type'=>'url']+$field;
    file_put_contents($folder.'/'.$template.'-3.json',json_encode($setAuthority,JSON_THROW_ON_ERROR));
    $setDelivery = ['id'=>'00000000-0000-4000-8000-000000000090','url'=>$guideDelivery['url'].'-steps',
        'configuration'=>['revision'=>3,'fields'=>$setAuthority['template']['definition']['fields']]+$publish['configuration'],
        'content'=>['heading'=>'Bekijk het inspectierapport','url'=>'https://example.org/rapport']]+$publish;
    $setBytes = json_encode($setDelivery,JSON_THROW_ON_ERROR);
    $setId = \InSpace\NovaStatamic\Connection::deliverDraft($dir,$key,$origin,$site,$setBytes,$actor->id(),$attempt,'"'.hash('sha256',$setBytes).'"',true);
    $setEntry = Entry::find($setId);
    $rows = $setEntry->get('stappen');
    $guest = file_get_contents('http://127.0.0.1'.$setEntry->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if ($rows[0] !== $originalRows[0] || $rows[1]['id'] !== $originalRows[1]['id'] || isset($rows[1]['toelichting'])
        || !str_contains($guest,'<h2>Bekijk het inspectierapport</h2>') || !str_contains($guest,'href="https://example.org/rapport"')
        || str_contains($guest,'De inspecteur laat de opname zien.') || Entry::find($steps->id())->get('stappen') !== $originalRows) {
        throw new RuntimeException('Replicator delivery changed the wrong block or lost its published template.');
    }
    echo "Published the second Replicator block with mapped heading and URL, omission and intact sibling.\n";
    $rows[1]['toelichting'] = 'Redactionele aanvulling';
    $added = ['id'=>'extrastap','heading'=>'Extra stap']+$rows[0];
    $reordered = [$rows[1],$added,$rows[0]];
    $setEntry->set('stappen',$reordered)->save();
    $revision = ['id'=>'00000000-0000-4000-8000-000000000095','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('c',64),'content'=>['heading'=>'Vervolginspectie','url'=>'https://example.org/vervolg']]+$setDelivery;
    // Reproduce an interruption after the writer reserved the version, before the editor reordered the rows.
    $journal = $dir.'/drafts/'.hash('sha256',json_encode([$setEntry->locale(),$revision['url']],JSON_THROW_ON_ERROR));
    $reserved = json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR);
    $reserved['pending'] = [$site,$revision['url_id'],$revision['id'],$revision['content_item_version_id'],$revision['source_sha256']];
    $revisionPlan = \InSpace\NovaStatamic\DeliveryPlan::resolve($dir,$origin,$site,$revision);
    \InSpace\NovaStatamic\ReplicatorFields::updatedValues($revisionPlan,['stappen'=>$rows],$observed);
    $reserved['before'] = hash('sha256',json_encode([true,$observed],JSON_THROW_ON_ERROR));
    file_put_contents($journal,json_encode($reserved,JSON_THROW_ON_ERROR));
    if ($applyVersion($revision) !== $setId || $applyVersion($revision) !== $setId) { throw new RuntimeException('Replicator update changed native identity.'); }
    $expectedRows = $reordered;
    $expectedRows[0]['heading'] = 'Vervolginspectie';
    $expectedRows[0]['verwijzing'] = 'https://example.org/vervolg';
    $setEntry = Entry::find($setId);
    $guest = file_get_contents('http://127.0.0.1'.$setEntry->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if ($setEntry->get('stappen') !== $expectedRows || !str_contains($guest,'<h2>Vervolginspectie</h2>')
        || !str_contains($guest,'Redactionele aanvulling') || !str_contains($guest,'href="https://example.org/vervolg"')
        || !str_contains($guest,'<h2>Extra stap</h2>')) { throw new RuntimeException('Updating the reordered Replicator lost editorial content.'); }
    $next = ['id'=>'00000000-0000-4000-8000-000000000096','version_number'=>3,'content_item_version_id'=>'103',
        'content'=>['heading'=>'Laatste inspectie','url'=>'https://example.org/laatste']]+$revision;
    $invalidBlocks = [
        array_slice($expectedRows,1),
        [...$expectedRows,$expectedRows[0]],
        [['enabled'=>false]+$expectedRows[0],$added,$rows[0]],
        [['type'=>'ander']+$expectedRows[0],$added,$rows[0]],
    ];
    foreach ($invalidBlocks as $invalidRows) {
        $setEntry->set('stappen',$invalidRows)->save();
        try { $applyVersion($next); throw new LogicException('Updated a missing, ambiguous or disabled block.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'mapped Replicator block')) { throw $e; } }
        $setEntry = Entry::find($setId);
        if ($setEntry->get('stappen') !== $invalidRows) { throw new RuntimeException('Failed Replicator update changed native content.'); }
    }
    $setEntry->set('stappen',$expectedRows)->save();
    if ($applyVersion($next) !== $setId || Entry::find($setId)->get('stappen')[0]['heading'] !== 'Laatste inspectie') {
        throw new RuntimeException('Could not retry the delivery after restoring the block.');
    }
    echo "Replicator updates followed reordered native IDs, preserved editorial fields and resumed after a missing, duplicate or disabled block was repaired.\n";
    $grid = Entry::find('128173cd-78e6-4a45-bf9a-000000000012');
    $gridAuthority = ['scope'=>[$grid->locale(),'inspectiegids','controlelijst',$grid->id()],
        'example'=>\InSpace\NovaStatamic\DraftWriter::captureExample($grid),'targets'=>['heading'=>'controles:grid:row:2:locatie'],
        'omissions'=>['controles:grid:row:2:advies']]+$authority;
    file_put_contents($folder.'/'.$template.'-13.json',json_encode($gridAuthority,JSON_THROW_ON_ERROR));
    $gridDelivery = ['id'=>'00000000-0000-4000-8000-000000000131','url'=>$guideDelivery['url'].'-grid',
        'configuration'=>['revision'=>13]+$publish['configuration'],'content'=>['heading'=>'Tuininspectie']]+$publish;
    $invalidGrid = ['id'=>'00000000-0000-4000-8000-00000000013a','url'=>$gridDelivery['url'].'-invalid','content'=>['heading'=>'']]+$gridDelivery;
    $invalidItem = ['id'=>$invalidGrid['id']]+$listing;
    $queueDirectory = $dir.'/validation-worker';
    \InSpace\NovaStatamic\DeliveryWorker::run($queueDirectory,$origin,$site,
        fn ($cursor)=>json_encode(['items'=>[$invalidItem],'next_cursor'=>'1']),
        fn ($item)=>$applyVersion($invalidGrid));
    $failed = \InSpace\NovaStatamic\DeliveryWorker::failedDeliveries($queueDirectory,$origin,$site);
    $history = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    $events = array_filter($history,fn ($event)=>$event['delivery_id'] === $invalidGrid['id']);
    if (count($failed) !== 1 || !str_contains($failed[0]['error'],'Controlepunten (row 2) · Locatie')
        || array_column($events,'kind') !== ['received_complete']
        || Entry::findByUri('/inspectiegids/'.$slug.'-grid-invalid',$example->locale())) {
        throw new RuntimeException('Expected a field-specific validation failure before publishing. '.($failed[0]['error'] ?? 'No worker error.'));
    }
    $gridId = $applyVersion($gridDelivery);
    $gridEntry = Entry::find($gridId);
    $rows = $gridEntry->get('controles');
    $guest = file_get_contents('http://127.0.0.1'.$gridEntry->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if ($rows[0] !== $grid->get('controles')[0] || $rows[1] !== ['id'=>'tuin','locatie'=>'Tuininspectie']
        || !str_contains($guest,'<th scope="row">Tuininspectie</th><td></td>')) { throw new RuntimeException('Grid publication did not preserve its table.'); }
    $rows[1]['advies'] = 'Nieuw redactioneel advies';
    $gridEntry->set('controles',array_reverse($rows))->save();
    $later = ['id'=>'00000000-0000-4000-8000-000000000132','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('c',64),'content'=>['heading'=>'Inspectie achtertuin']]+$gridDelivery;
    $rows[1]['locatie'] = 'Inspectie achtertuin';
    if ($applyVersion($later) !== $gridId || Entry::find($gridId)->get('controles') !== array_reverse($rows)) {
        throw new RuntimeException('Grid update lost the native row or an editor change.');
    }
    echo "Grid delivery rendered the mapped row, omitted an optional cell and followed its native ID after reordering.\n";
    $report = Entry::find('128173cd-78e6-4a45-bf9a-000000000011');
    $original = $report->get('report_body');
    $linkKey = 'report_body:bard_paragraph:p:3:url';
    $split = $original[3];
    $split['content'][] = ['text'=>' vervolg']+$split['content'][0];
    $splitFields = \InSpace\NovaStatamic\BardFields::discover('body',[$split]);
    if (count($splitFields) !== 2 || array_filter($splitFields,fn ($field) => isset($field['mark']))) {
        throw new RuntimeException('Offered a partial URL for a link spanning two formatted runs.');
    }
    $linkPlan = ['values'=>[],'example'=>['report_body'=>$original],'omit_on_create'=>[$linkKey]];
    $withoutLink = \InSpace\NovaStatamic\BardFields::expand($linkPlan)['values']['report_body'];
    $plain = $original;
    array_shift($plain[3]['content'][0]['marks']);
    if ($withoutLink !== $plain) { throw new RuntimeException('Omitting a Bard link changed its text or styling.'); }
    $bardAuthority = ['scope'=>[$report->locale(),'inspectiegids','verslag',$report->id()],
        'example'=>\InSpace\NovaStatamic\DraftWriter::captureExample($report),
        'targets'=>['heading'=>'report_body:bard_heading:h2:1','advice'=>'report_body:bard_paragraph:p:2:run:2'],
        'omissions'=>['report_body:bard_paragraph:p:1']]+$authority;
    $bardAuthority['template']['definition']['fields'][] = ['id'=>'advice']+$field;
    $bardAuthority['targets']['guide'] = $linkKey;
    $bardAuthority['template']['definition']['fields'][] = ['id'=>'guide','value_type'=>'url']+$field;
    file_put_contents($folder.'/'.$template.'-4.json',json_encode($bardAuthority,JSON_THROW_ON_ERROR));
    $bardDelivery = ['id'=>'00000000-0000-4000-8000-000000000091','url'=>$guideDelivery['url'].'-bard',
        'configuration'=>['revision'=>4,'fields'=>$bardAuthority['template']['definition']['fields']]+$publish['configuration'],
        'content'=>['heading'=>'Controle & advies','advice'=>'Plan een inspectie','guide'=>'https://example.test/gids']]+$publish;
    $bytes = json_encode($bardDelivery,JSON_THROW_ON_ERROR);
    $reportId = \InSpace\NovaStatamic\Connection::deliverDraft($dir,$key,$origin,$site,$bytes,$actor->id(),$attempt,'"'.hash('sha256',$bytes).'"',true);
    $publishedReport = Entry::find($reportId);
    $expected = [$original[0],$original[2],$original[3]];
    $expected[2]['content'][0]['marks'][0]['attrs']['href'] = 'https://example.test/gids';
    $expected[0]['content'][0]['text'] = 'Controle & advies';
    $expected[1]['content'][1]['text'] = 'Plan een inspectie';
    $guest = file_get_contents('http://127.0.0.1'.$publishedReport->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if ($publishedReport->get('report_body') !== $expected || Entry::find($report->id())->get('report_body') !== $original
        || !str_contains($guest,'<strong>Controle &amp; advies</strong>') || !str_contains($guest,'Advies: <em>Plan een inspectie</em>.')
        || !str_contains($guest,'href="https://example.test/gids"') || str_contains($guest,'Deze toelichting vervalt.')) { throw new RuntimeException('Bard publication or inline formatting mismatch.'); }
    echo "Published a Bard heading and italic text run, retained their marks, and omitted an adjacent paragraph.\n";
    $expected[1]['content'][0]['text'] = 'Redactioneel advies: ';
    $expected[1]['content'][1]['marks'] = [['type'=>'bold']];
    $expected[2]['content'][0]['text'] = 'Bijgewerkte gids';
    $expected[2]['content'][0]['marks'] = array_reverse($expected[2]['content'][0]['marks']);
    $expected[] = $original[1];
    $publishedReport->set('report_body',$expected)->save();
    $version = ['id'=>'00000000-0000-4000-8000-000000000097','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('c',64),'content'=>['heading'=>'Tweede verslag','advice'=>'Bel voor advies','guide'=>'https://example.test/nieuw']]+$bardDelivery;
    if ($applyVersion($version) !== $reportId) { throw new RuntimeException('Bard update used another entry.'); }
    $expected[0]['content'][0]['text'] = 'Tweede verslag';
    $expected[1]['content'][1]['text'] = 'Bel voor advies';
    $expected[2]['content'][0]['marks'][1]['attrs']['href'] = 'https://example.test/nieuw';
    $publishedReport = Entry::find($reportId);
    $guest = file_get_contents('http://127.0.0.1'.$publishedReport->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if ($publishedReport->get('report_body') !== $expected || !str_contains($guest,'Redactioneel advies: <strong>Bel voor advies</strong>.')
        || !str_contains($guest,'Deze toelichting vervalt.') || $applyVersion($version) !== $reportId) {
        throw new RuntimeException('Bard update lost formatting, siblings or editorial content.');
    }
    $third = ['id'=>'00000000-0000-4000-8000-000000000098','version_number'=>3,'content_item_version_id'=>'103',
        'content'=>['heading'=>'Derde verslag','advice'=>'Neem contact op','guide'=>'https://example.test/laatste']]+$version;
    $drift = $expected;
    $drift[1]['content'][1]['text'] = 'Door de redactie gewijzigd';
    $editedLink = $expected;
    $editedLink[2]['content'][0]['marks'][1]['attrs']['href'] = '/redactie';
    foreach ([$drift,$editedLink,[$original[1],...$expected],[...$expected,$expected[0]]] as $conflict) {
        $publishedReport->set('report_body',$conflict)->save();
        try { $applyVersion($third); throw new LogicException('Overwrote changed, moved or ambiguous Bard text.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'mapped Bard text moved or changed')) { throw $e; } }
        $publishedReport = Entry::find($reportId);
        if ($publishedReport->get('report_body') !== $conflict) { throw new RuntimeException('Rejected Bard update partially wrote the heading.'); }
    }
    $publishedReport->set('report_body',$expected)->save();
    $journal = $dir.'/drafts/'.hash('sha256',json_encode([$report->locale(),$third['url']],JSON_THROW_ON_ERROR));
    $before = json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR);
    if ($applyVersion($third) !== $reportId || Entry::find($reportId)->get('report_body')[1]['content'][1]['text'] !== 'Neem contact op') {
        throw new RuntimeException('Bard update could not resume after the editorial conflict was resolved.');
    }
    // Crash between the native save and the final version checkpoint.
    $before['pending'] = [$site,$third['url_id'],$third['id'],$third['content_item_version_id'],$third['source_sha256']];
    $before['before'] = hash('sha256',json_encode([true,['report_body'=>$expected]],JSON_THROW_ON_ERROR));
    $before['pending_bard']['report_body'] = hash('sha256',json_encode(Entry::find($reportId)->get('report_body'),JSON_THROW_ON_ERROR));
    file_put_contents($journal,json_encode($before,JSON_THROW_ON_ERROR));
    $thirdPlan = \InSpace\NovaStatamic\DeliveryPlan::resolve($dir,$origin,$site,$third);
    if (\InSpace\NovaStatamic\DraftWriter::create($dir.'/drafts',$third,$thirdPlan,$actor->id(),true,$updated,true) !== $reportId ||
        isset(json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR)['pending'])) {
        throw new RuntimeException('Failed to recognize an already-written Bard update.');
    }
    echo "Later Bard versions preserved current formatting and restored paragraphs, and rejected conflicting edits before writing.\n";
    $list = Entry::find('128173cd-78e6-4a45-bf9a-000000000013');
    $listAuthority = ['scope'=>[$list->locale(),'inspectiegids','verslag',$list->id()],
        'example'=>\InSpace\NovaStatamic\DraftWriter::captureExample($list),'targets'=>['heading'=>'report_body:bard_item:li:3'],
        'omissions'=>['report_body:bard_item:li:1']]+$authority;
    file_put_contents($folder.'/'.$template.'-14.json',json_encode($listAuthority,JSON_THROW_ON_ERROR));
    $listDelivery = ['id'=>'00000000-0000-4000-8000-000000000141','url'=>$guideDelivery['url'].'-lijst',
        'configuration'=>['revision'=>14]+$publish['configuration'],'content'=>['heading'=>'Meet het waterniveau.']]+$publish;
    $listId = $applyVersion($listDelivery);
    $entry = Entry::find($listId);
    $guest = file_get_contents('http://127.0.0.1'.$entry->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if (str_contains($guest,'Maak de toegang vrij.') || !str_contains($guest,'<strong>Meet het waterniveau.</strong>') ||
        !str_contains($guest,'<ul>') || !str_contains($guest,'<ol')) { throw new RuntimeException('Bard list publication lost its nesting, formatting or omission.'); }
    $revision = ['id'=>'00000000-0000-4000-8000-000000000142','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('c',64),'content'=>['heading'=>'Meet de hoogte opnieuw.']]+$listDelivery;
    $expected = $entry->get('report_body');
    $moved = $expected;
    array_unshift($moved[0]['content'],$list->get('report_body')[0]['content'][0]);
    $entry->set('report_body',$moved)->save();
    try { $applyVersion($revision); throw new LogicException('Updated a moved list item by position.'); }
    catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'moved or changed')) { throw $error; } }
    if (Entry::find($listId)->get('report_body') !== $moved) { throw new RuntimeException('Rejected list update changed the current entry.'); }
    $expected[0]['content'][0]['content'][0]['content'][0]['text'] = 'Handmatige toelichting.';
    $entry->set('report_body',$expected)->save();
    $expected[0]['content'][0]['content'][1]['content'][0]['content'][0]['content'][0]['text'] = 'Meet de hoogte opnieuw.';
    if ($applyVersion($revision) !== $listId || Entry::find($listId)->get('report_body') !== $expected) {
        throw new RuntimeException('A later delivery lost the nested list target after omission.');
    }
    echo "Published and updated a nested Bard list item after omitting a preceding sibling.\n";
    $quote = Entry::find('128173cd-78e6-4a45-bf9a-000000000015');
    $quoteAuthority = ['scope'=>[$quote->locale(),'inspectiegids','verslag',$quote->id()],
        'example'=>\InSpace\NovaStatamic\DraftWriter::captureExample($quote),'targets'=>['heading'=>'report_body:bard_quote:blockquote:2'],
        'omissions'=>['report_body:bard_quote:blockquote:1']]+$authority;
    file_put_contents($folder.'/'.$template.'-16.json',json_encode($quoteAuthority,JSON_THROW_ON_ERROR));
    $quoteDelivery = ['id'=>'00000000-0000-4000-8000-000000000161','url'=>$guideDelivery['url'].'-citaat',
        'configuration'=>['revision'=>16]+$publish['configuration'],'content'=>['heading'=>'Het probleem is opgelost.']]+$publish;
    $quoteId = $applyVersion($quoteDelivery);
    $entry = Entry::find($quoteId);
    $guest = file_get_contents('http://127.0.0.1'.$entry->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    $dom = new DOMDocument();
    $dom->loadHTML($guest,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    if ($xpath->query('//blockquote/p')->length !== 1 || $xpath->evaluate('string(//blockquote/p/em)') !== 'Het probleem is opgelost.') {
        throw new RuntimeException('Bard quotation lost the mapped paragraph or retained an omitted paragraph.');
    }
    $nodes = $entry->get('report_body');
    $nodes[1]['content'][0]['text'] = 'Redactionele toelichting.';
    $entry->set('report_body',$nodes)->save();
    $newQuote = ['id'=>'00000000-0000-4000-8000-000000000162','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('c',64),'content'=>['heading'=>'De afvoer loopt weer door.']]+$quoteDelivery;
    $nodes[0]['content'][0]['content'][0]['text'] = 'De afvoer loopt weer door.';
    if ($applyVersion($newQuote) !== $quoteId || Entry::find($quoteId)->get('report_body') !== $nodes) {
        throw new RuntimeException('Bard quotation update lost the formatting or surrounding commentary.');
    }
    echo "Published and updated a quotation after omitting its first paragraph.\n";
    $table = Entry::find('128173cd-78e6-4a45-bf9a-000000000014');
    $tableAuthority = ['scope'=>[$table->locale(),'inspectiegids','verslag',$table->id()],
        'example'=>\InSpace\NovaStatamic\DraftWriter::captureExample($table),'targets'=>['heading'=>'report_body:bard_cell:td:2'],
        'omissions'=>['report_body:bard_cell:th:1']]+$authority;
    file_put_contents($folder.'/'.$template.'-15.json',json_encode($tableAuthority,JSON_THROW_ON_ERROR));
    $tableDelivery = ['id'=>'00000000-0000-4000-8000-000000000151','url'=>$guideDelivery['url'].'-tabel',
        'configuration'=>['revision'=>15]+$publish['configuration'],'content'=>['heading'=>'Twaalf centimeter']]+$publish;
    $tableId = $applyVersion($tableDelivery);
    $entry = Entry::find($tableId);
    $guest = file_get_contents('http://127.0.0.1'.$entry->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    $dom = new DOMDocument();
    $dom->loadHTML($guest,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    if (!$xpath->query('//table//th[@colspan="2" and not(normalize-space())]')->length ||
        $xpath->evaluate('string(//table//tr[2]/td[2]//em)') !== 'Twaalf centimeter') {
        throw new RuntimeException('Bard table lost its cell position, formatting or column span.');
    }
    $rows = $entry->get('report_body');
    $rows[0]['content'][1]['content'][0]['content'][0]['content'][0]['text'] = 'Redactioneel meetpunt';
    $entry->set('report_body',$rows)->save();
    $later = ['id'=>'00000000-0000-4000-8000-000000000152','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('c',64),'content'=>['heading'=>'Tien centimeter']]+$tableDelivery;
    $rows[0]['content'][1]['content'][1]['content'][0]['content'][0]['text'] = 'Tien centimeter';
    if ($applyVersion($later) !== $tableId || Entry::find($tableId)->get('report_body') !== $rows) {
        throw new RuntimeException('Bard table update overwrote an adjacent editorial change.');
    }
    echo "Bard table publication retained the empty spanning header and updated the formatted measurement.\n";
    $collision = ['id'=>'00000000-0000-4000-8000-0000000000cf','url'=>$example->absoluteUrl()]+$publish;
    $historyFile = $dir.'/history';
    $offset = count(json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR));
    touch($historyFile.'.lose-failure-ack');
    try { $applyVersion($collision); throw new LogicException('Accepted lost failure acknowledgment.'); }
    catch (\InSpace\NovaStatamic\ServiceReadError $e) {
        if ($e->getCode() !== 503 || $e->retryAt(1000) !== 1900) { throw $e; }
    }
    for ($pass=0;$pass<2;$pass++) {
        try { $applyVersion($collision); throw new LogicException('Returned a native ID for an occupied URL.'); }
        catch (\InSpace\NovaStatamic\ReportedPublicationFailure $e) {}
    }
    $events = array_slice(json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR),$offset);
    if (array_column($events,'kind') !== ['received_complete','publication_failed','publication_failed']
        || $events[1] !== $events[2] || $events[1]['reason'] !== 'destination_url_occupied' || isset($events[1]['publication'])) {
        throw new RuntimeException('The collision did not retain its failure receipt across retries.');
    }
    echo "An occupied destination reported one stable failure event and replayed its acknowledgment.\n";
    $withdrawn = ['id'=>'00000000-0000-4000-8000-0000000000df']+$collision;
    touch($historyFile.'.withdraw');
    for ($pass=0;$pass<2;$pass++) {
        try { $applyVersion($withdrawn); throw new LogicException('Accepted withdrawn delivery.'); }
        catch (\InSpace\NovaStatamic\ServiceReadError $e) { if ($e->getCode() !== 410) { throw $e; } }
    }
    $path = $dir.'/attempts/'.hash('sha256',json_encode([$origin,$site,$withdrawn['id'],$attempt],JSON_THROW_ON_ERROR));
    $journal = json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
    $history = json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR);
    $events = array_values(array_filter($history,fn ($event)=>$event['delivery_id'] === $withdrawn['id']));
    if (array_column($events,'kind') !== ['received_complete','publication_failed'] || $journal['phase'] !== 'retired'
        || $journal['event'] !== $events[1] || json_decode($journal['bytes'],true) !== $withdrawn) {
        throw new RuntimeException('A withdrawn attempt lost its evidence or resent a receipt.');
    }
    echo "A withdrawn attempt retained its snapshot and pending receipt without resending.\n";
    $conflict = ['id'=>'00000000-0000-4000-8000-0000000000cc','url'=>$delivery['url'].'-conflict']+$delivery;
    touch($historyFile.'.conflict');
    try { $applyVersion($conflict); throw new LogicException('Accepted a conflicting receipt.'); }
    catch (\InSpace\NovaStatamic\ServiceReadError $e) { if ($e->getCode() !== 409) { throw $e; } }
    touch($historyFile.'.denied');
    try { $applyVersion($conflict); throw new LogicException('Accepted a denied receipt.'); }
    catch (\InSpace\NovaStatamic\ServiceReadError $e) { if ($e->getCode() !== 403) { throw $e; } }
    $confirmedId = $applyVersion($conflict);
    $history = json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR);
    $events = array_values(array_filter($history,fn ($event)=>$event['delivery_id'] === $conflict['id']));
    if (array_column($events,'kind') !== ['received_complete','publication_succeeded','publication_succeeded','publication_succeeded']
        || $events[1] !== $events[2] || $events[2] !== $events[3] || (string)$confirmedId !== $events[1]['publication']['native']['id']) {
        throw new RuntimeException('Resolving the receipt conflict changed the saved native identity or receipt.');
    }
    echo "A conflict after the native save retained the same page and receipt on resume.\n";
    $storage = $dir.'/http-storage';
    $private = $storage.'/app/private/nova-connection';
    foreach (['framework/views','framework/cache/data','framework/sessions','logs'] as $path) {
        mkdir($storage.'/'.$path,0700,true);
    }
    $webSecret = bin2hex(random_bytes(32));
    \InSpace\NovaStatamic\Connection::handle($private,(string)config('app.key'),$settings+[
        'token'=>'local-receipt-test','webhook_secret'=>$webSecret]);
    $webFolder = $private.'/templates/'.basename($folder);
    mkdir($webFolder,0700,true);
    copy($folder.'/'.$template.'-1.json',$webFolder.'/'.$template.'-1.json');
    $webDelivery = ['id'=>'00000000-0000-4000-8000-0000000000ed','url'=>$delivery['url'].'-http']+$delivery;
    file_put_contents($dir.'/history.snapshot',json_encode($webDelivery,JSON_THROW_ON_ERROR));
    $offset = count(json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR));
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket,false);
    fclose($socket);
    $web = proc_open([PHP_BINARY,'-d','variables_order=EGPCS','-S',$address,'-t','/app/public','/app/public/index.php'],
        [1=>['file',$dir.'/web.log','a'],2=>['file',$dir.'/web.log','a']],$pipes,'/app',['LARAVEL_STORAGE_PATH'=>$storage]+getenv());
    try {
        for ($i=0;$i<100;$i++) {
            if ($probe=@stream_socket_client('tcp://'.$address)) { fclose($probe); break; }
            usleep(20000);
        }
        $body = json_encode(['event'=>'content.ready','content_id'=>'13','site'=>$site,'version'=>1],JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256',$timestamp.'.'.$body,$webSecret);
        $request = curl_init('http://'.$address.'/nova/posting/ready');
        curl_setopt_array($request,[CURLOPT_POSTFIELDS=>$body,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Host: localhost:18752','X-Nova-Timestamp: '.$timestamp,'X-Nova-Signature: sha256='.$signature]]);
        $response = curl_exec($request);
        if (curl_getinfo($request,CURLINFO_RESPONSE_CODE) !== 202 || empty(json_decode((string)$response,true)['wake_accepted'])) {
            throw new RuntimeException('Statamic did not acknowledge the signed HTTP notification (HTTP '.curl_getinfo($request,CURLINFO_RESPONSE_CODE).').');
        }
        $wake = \InSpace\NovaStatamic\ReadyWake::path($private,$origin,$site);
        for ($i=0;$i<200 && \InSpace\NovaStatamic\ReadyWake::pending($wake);$i++) { usleep(100000); }
        $events = array_slice(json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR),$offset);
        if (array_column($events,'kind') !== ['received_complete','publication_succeeded']
            || array_unique(array_column($events,'delivery_id')) !== [$webDelivery['id']]
            || \InSpace\NovaStatamic\ReadyWake::pending($wake)) {
            throw new RuntimeException('The signed HTTP notification did not finish the draft and receipt.');
        }
        $file = base_path('content/collections/werkgebieden/'.$slug.'-http.md');
        $data = \Statamic\Facades\YAML::file($file)->parse();
        if ($data['id'] !== $events[1]['publication']['native']['id'] || $data['published'] !== false
            || $data['body_heading'] !== 'Lokale inspectie') {
            throw new RuntimeException('The receipt did not match the mapped Statamic draft on disk.');
        }
        $state = \InSpace\NovaStatamic\Connection::handle($private,(string)config('app.key'),[]);
        $blocked = array_column($state['failed_deliveries'],null,'id')['00000000-0000-4000-8000-0000000000dc'] ?? [];
        if (($blocked['block_reason'] ?? null) !== 'remote_identity_conflict' || !$blocked['blocked'] || $blocked['failures'] !== 1) {
            throw new RuntimeException('HTTP 412 did not block the conflicting delivery on its first fetch.');
        }
        $goneId = '00000000-0000-4000-8000-0000000000de';
        $goneLogs = array_values(array_filter($state['log'],fn ($row)=>$row['id'] === $goneId));
        if (count($goneLogs) !== 1 || $goneLogs[0]['message'] !== 'Delivery superseded by posting-service (HTTP 410)'
            || in_array($goneId,array_column($state['failed_deliveries'],'id'),true)) {
            throw new RuntimeException('The withdrawn delivery was not retired and logged.');
        }
        echo "Statamic acknowledged a signed HTTP notification and fetched, wrote and reported the mapped draft.\n";
    } finally {
        proc_terminate($web);
        proc_close($web);
    }
} finally {
    $invalidEntry = Entry::findByUri('/inspectiegids/'.$slug.'-grid-invalid',$example->locale());
    if ($invalidEntry && $invalidEntry->slug() === $slug.'-grid-invalid') { $invalidEntry->delete(); }
    $conflictPage = Entry::findByUri('/werkgebieden/'.$slug.'-conflict',$example->locale());
    if ($conflictPage && !$conflictPage->published() && $conflictPage->slug() === $slug.'-conflict') { $conflictPage->delete(); }
    // The HTTP worker used an independent Stache cache, so the parent may not see this draft.
    $webFile = base_path('content/collections/werkgebieden/'.$slug.'-http.md');
    if (is_file($webFile) && \Statamic\Facades\YAML::file($webFile)->parse()['published'] === false) { unlink($webFile); }
    $entry = Entry::findByUri('/inspectiegids/'.$slug.'-citaat',$example->locale());
    if ($entry && $entry->slug() === $slug.'-citaat') { $entry->delete(); }
    $entry = Entry::findByUri('/inspectiegids/'.$slug.'-tabel',$example->locale());
    if ($entry && $entry->slug() === $slug.'-tabel') { $entry->delete(); }
    $entry = Entry::findByUri('/inspectiegids/'.$slug.'-lijst',$example->locale());
    if ($entry && $entry->slug() === $slug.'-lijst') { $entry->delete(); }
    $gridEntry = Entry::findByUri('/inspectiegids/'.$slug.'-grid',$example->locale());
    if ($gridEntry && $gridEntry->slug() === $slug.'-grid') { $gridEntry->delete(); }
    $reportEntry = Entry::findByUri('/inspectiegids/'.$slug.'-bard',$example->locale());
    if ($reportEntry && $reportEntry->slug() === $slug.'-bard') { $reportEntry->delete(); }
    $setEntry = Entry::findByUri('/inspectiegids/'.$slug.'-steps',$example->locale());
    if ($setEntry && $setEntry->slug() === $slug.'-steps') { $setEntry->delete(); }
    $guideEntry = Entry::findByUri('/inspectiegids/'.$slug,$example->locale());
    if ($guideEntry && $guideEntry->slug() === $slug) { $guideEntry->delete(); }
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
