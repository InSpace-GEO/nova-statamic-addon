<?php
use InSpace\NovaStatamic\DraftWriter;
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
$retiredTaxonomy = new \Statamic\Fields\Field('topics',['type'=>'terms','taxonomies'=>['removed-taxonomy']]);
if (\InSpace\NovaStatamic\NativeField::termOptions($retiredTaxonomy,$example->locale(),$actor) !== []) {
    throw new RuntimeException('A retired taxonomy exposed terms from another taxonomy.');
}
$dir = sys_get_temp_dir().'/nova-draft-'.bin2hex(random_bytes(10));
$slug = 'nova-test-'.bin2hex(random_bytes(6));
$delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002',
    'client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,
    'url_id'=>'100','content_item_version_id'=>'101','source_sha256'=>str_repeat('e',64),
    'language'=>$example->site()->locale(),'url'=>'http://localhost:18752/werkgebieden/'.$slug,'publication_status'=>'draft'];
$plan = ['scope'=>[$example->locale(),'werkgebieden','regio',$example->id()],
    'values'=>['body_heading'=>'Lokale inspectie','body'=>'0','afspraak_link'=>'https://example.org/inspectie?ref=nova'],'url_fields'=>['afspraak_link'],'omit_on_create'=>['aside_heading']];
try {
    $sites = \Statamic\Facades\Site::config();
    $regional = ['name'=>'Regional fixture','locale'=>$example->site()->locale(),'url'=>'http://localhost:18752/werkgebieden/'];
    try {
        \Statamic\Facades\Site::setSites($sites+['regional'=>$regional]);
        $report = Entry::find('128173cd-78e6-4a45-bf9a-000000000011');
        $translation = $report->makeLocalization('regional')->id((string)\Illuminate\Support\Str::uuid())
            ->data(['title'=>'Regionaal inspectieverslag','updated_by'=>'fixture']);
        $inherited = DraftWriter::captureExample($translation);
        if ($inherited['report_body'] !== $report->get('report_body') || $inherited['title'] !== 'Regionaal inspectieverslag'
            || isset($inherited['updated_by']) || !isset(\InSpace\NovaStatamic\BardFields::discover('report_body',$inherited['report_body'])['report_body:bard_heading:h2:1'])) {
            throw new RuntimeException('Missing inherited Bard document or regional title override.');
        }
        $translation->set('report_body',[]);
        if (DraftWriter::captureExample($translation)['report_body'] !== []) { throw new RuntimeException('An intentionally empty translation inherited its origin value.'); }
        echo "Localized design capture retained inherited Bard destinations, regional overrides and an explicit empty document.\n";
        if (!DraftWriter::siteOwnsUrl('regional',$delivery['url'])
            || !DraftWriter::siteOwnsUrl($example->locale(),'http://localhost:18752/werkgebieden-extra/test')
            || \InSpace\NovaStatamic\TemplateSync::collectionRoute($example) !== null) { throw new RuntimeException('Regional site prefix ownership mismatch.'); }
        try { DraftWriter::create($dir,$delivery,$plan,$actor->id()); throw new LogicException('Root writer accepted a regional URL.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'Statamic site')) { throw $e; } }
        \Statamic\Facades\Site::setSites($sites+['regional'=>$regional,'duplicate'=>$regional]);
        if (DraftWriter::siteOwnsUrl('regional',$delivery['url']) || DraftWriter::siteOwnsUrl('duplicate',$delivery['url']) || is_dir($dir)) {
            throw new RuntimeException('Ambiguous site URLs must stay unassigned before draft reservation.');
        }
    } finally { \Statamic\Facades\Site::setSites($sites); }
    $multisite = config('statamic.system.multisite');
    $handle = str_replace('-','_',$slug);
    try {
        config(['statamic.system.multisite'=>true]);
        $regional['locale'] = 'nl';
        \Statamic\Facades\Site::setSites($sites+['regional'=>$regional]);
        $guides = \Statamic\Facades\Collection::make($handle)->sites([$example->locale(),'regional'])->routes('/inspectiegids/{slug}');
        $guides->save();
        $contents = $report->blueprint()->contents();
        $contents['tabs']['main']['sections'][0]['fields'][] = ['handle'=>'regional_note','field'=>['type'=>'text']];
        $blueprint = \Statamic\Facades\Blueprint::make('collections.'.$handle.'::verslag')->setContents($contents);
        $blueprint->save();
        $regionalPlan = \InSpace\NovaStatamic\BardFields::expand(['scope'=>['regional',$handle,'verslag',$translation->id()],
            'example'=>$inherited,'values'=>['report_body:bard_heading:h2:1'=>'Regionale bevindingen'],'omit_on_create'=>[]]);
        $regionalUrl = $regional['url'].'inspectiegids/'.$slug;
        $primaryUrl = 'http://localhost:18752/inspectiegids/'.$slug;
        $family = ['url_group_id'=>'502','primary_url_id'=>$delivery['url_id'],'primary_url'=>$primaryUrl,
            'primary_language'=>str_replace('_','-',$delivery['language'])];
        $member = ['language'=>'nl-BE','url_family'=>$family,'url_id'=>'503','url'=>$regionalUrl]+$delivery;
        $contradictory = ['url_id'=>$family['primary_url_id'],'url_family'=>['primary_url'=>'/inspectiegids/'.$slug]+$family]+$member;
        try { DraftWriter::primaryFamily($contradictory); throw new LogicException('Accepted a different language for the primary service URL ID.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'family identity')) { throw $e; } }
        $another = ['locale'=>'nl_NL','url'=>'http://localhost:18752/nl-nl/']+$regional;
        \Statamic\Facades\Site::setSites($sites+['regional'=>$regional,'netherlands'=>$another]);
        try { DraftWriter::create($dir,$member,$regionalPlan,$actor->id()); throw new LogicException('Ambiguous regional fallback was accepted.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'delivery language')) { throw $e; } }
        \Statamic\Facades\Site::setSites($sites+['regional'=>$regional]);
        try { DraftWriter::create($dir,$member,$regionalPlan,$actor->id()); throw new LogicException('Created an independent regional entry before the original.'); }
        catch (\InSpace\NovaStatamic\WaitingForOriginal $waiting) { if ($waiting->family !== $family) { throw $waiting; } }
        $primaryPlan = $regionalPlan;
        $primaryPlan['scope'][0] = $example->locale();
        $primaryPlan['values']['regional_note'] = 'Alleen bij het origineel';
        $regionalPlan['omit_on_create'][] = 'regional_note';
        $primaryId = DraftWriter::create($dir,['url'=>$primaryUrl]+$delivery,$primaryPlan,$actor->id());
        $primaryDraft = Entry::find($primaryId);
        $wrong = ['url_family'=>['primary_url_id'=>'99999']+$family]+$member;
        try { DraftWriter::create($dir,$wrong,$regionalPlan,$actor->id()); throw new LogicException('Adopted an original with a different URL ID.'); }
        catch (\InSpace\NovaStatamic\WaitingForOriginal $waiting) { if ($waiting->family !== $wrong['url_family']) { throw $waiting; } }
        $regionalId = DraftWriter::create($dir,$member,$regionalPlan,$actor->id());
        $regionalDraft = Entry::find($regionalId);
        if ($regionalDraft->origin()?->id() !== $primaryId || DraftWriter::create($dir,$member,$regionalPlan,$actor->id()) !== $regionalId
            || $regionalDraft->locale() !== 'regional' || $regionalDraft->absoluteUrl() !== $regionalUrl || $regionalDraft->published()
            || $regionalDraft->value('regional_note') !== null || $primaryDraft->get('regional_note') !== 'Alleen bij het origineel'
            || $regionalDraft->get('title') !== 'Regionaal inspectieverslag'
            || $regionalDraft->get('report_body')[0]['content'][0]['text'] !== 'Regionale bevindingen'
            || $report->get('report_body') !== $inherited['report_body']) {
            throw new RuntimeException('Regional publication lost the captured design, locale or origin.');
        }
        try {
            DraftWriter::create($dir,['url'=>$regionalUrl.'-another','url_id'=>'504']+$member,$regionalPlan,$actor->id());
            throw new LogicException('Created two localizations in one site.');
        } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'another localization')) { throw $e; } }
        $later = ['id'=>'00000000-0000-4000-8000-000000000099','version_number'=>2,'content_item_version_id'=>'999']+$member;
        $updatedPlan = ['values'=>['title'=>'Bijgewerkt origineel advies'],'scope'=>$regionalPlan['scope'],
            'example'=>$inherited,'omit_on_create'=>[]];
        try { DraftWriter::create($dir,['language'=>'nl-NL']+$later,$updatedPlan,$actor->id()); throw new LogicException('A different region claimed the localized entry.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'delivery language')) { throw $e; } }
        if (DraftWriter::create($dir,$later,$updatedPlan,$actor->id()) !== $regionalId
            || Entry::find($regionalId)->origin()?->id() !== $primaryId || Entry::find($primaryId)->get('title') !== 'Regionaal inspectieverslag') {
            throw new RuntimeException('Updating the localization lost its original or edited the original title.');
        }
        echo "Wrote a regional native draft with an inherited formatted heading and its localized title.\n";
    } finally {
        if (isset($regionalDraft) && $regionalDraft->slug() === $slug && $regionalDraft->locale() === 'regional') { $regionalDraft->delete(); }
        if (isset($primaryDraft) && $primaryDraft->slug() === $slug) { $primaryDraft->delete(); }
        \Statamic\Facades\Site::setSites($sites);
        config(['statamic.system.multisite'=>$multisite]);
    }
    $id = DraftWriter::create($dir,$delivery,$plan,$actor->id());
    $gallery = Entry::find('db1edce9-e03b-4aeb-bc05-0836d1187269');
    $assetPath = $gallery->get('hoofdfoto');
    $asset = \Statamic\Facades\AssetContainer::findByHandle('assets')->asset($assetPath);
    $galleryData = DraftWriter::captureExample($gallery);
    unset($galleryData['hoofdfoto']);
    $galleryData['bijlagen'] = [$assetPath];
    $photoPlan = ['scope'=>[$gallery->locale(),'inspectiegids','beeldadvies',$gallery->id()],'example'=>$galleryData,
        'values'=>['hoofdfoto'=>$asset->absoluteUrl()],'asset_containers'=>['hoofdfoto'=>'assets'],'url_fields'=>['hoofdfoto'],'omit_on_create'=>['bijlagen']];
    $photoDelivery = ['url'=>'http://localhost:18752/inspectiegids/'.$slug.'-photo','publication_status'=>'publish']+$delivery;
    foreach (['https://foreign.example.test/assets/'.$assetPath,$asset->absoluteUrl().'.missing'] as $invalid) {
        try {
            DraftWriter::create($dir,$photoDelivery,['values'=>['hoofdfoto'=>$invalid]]+$photoPlan,$actor->id(),true);
            throw new LogicException('Accepted a foreign or missing image.');
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(),'image') || Entry::findByUri('/inspectiegids/'.$slug.'-photo',$gallery->locale())) { throw $e; }
        }
    }
    $photo = Entry::find(DraftWriter::create($dir,$photoDelivery,$photoPlan,$actor->id(),true));
    if (!$photo->published() || $photo->get('hoofdfoto') !== $assetPath || $photo->data()->has('bijlagen')) {
        throw new RuntimeException('Native image selection or omission failed.');
    }
    $body = file_get_contents('http://127.0.0.1'.$photo->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n"]]));
    if (!str_contains($body,'src="'.$asset->url().'"')) { throw new RuntimeException('Published image was not rendered.'); }
    $photo->set('bijlagen',[$assetPath])->save();
    $nextPhoto = ['id'=>'00000000-0000-4000-8000-000000000009','version_number'=>2,'content_item_version_id'=>'102','source_sha256'=>str_repeat('a',64)]+$photoDelivery;
    DraftWriter::create($dir,$nextPhoto,$photoPlan,$actor->id(),true,$updated,true);
    if (Entry::find($photo->id())->get('bijlagen') !== [$assetPath]) { throw new RuntimeException('Delivery cleared editorial assets.'); }
    echo "Published the existing container image, rejected missing and foreign files, and preserved a later gallery edit.\n";
    $draft = Entry::find($id);
    if (!$draft || $draft->published() || $draft->get('body_heading') !== 'Lokale inspectie' || $draft->get('body') !== '0'
        || $draft->get('onderwerpen') !== $example->get('onderwerpen') || $draft->get('afspraak_link') !== 'https://example.org/inspectie?ref=nova'
        || (string)$draft->augmentedValue('afspraak_link')->value() !== 'https://example.org/inspectie?ref=nova'
        || $draft->data()->has('aside_heading') || $draft->get('intro') !== $example->get('intro')
        || $draft->absoluteUrl() !== $delivery['url'] || DraftWriter::create($dir,$delivery,$plan,$actor->id()) !== $id) {
        throw new RuntimeException('Native draft or replay did not match.');
    }
    $wrongType = $plan;
    unset($wrongType['url_fields']);
    try { DraftWriter::create($dir,$delivery,$wrongType,$actor->id()); throw new LogicException('Changed field type accepted.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'mapped field changed')) { throw $e; } }
    $omitPlan = $plan;
    unset($omitPlan['values']['afspraak_link']);
    $omitPlan['omit_on_create'][] = 'afspraak_link';
    $omitDelivery = ['url'=>$delivery['url'].'-omit']+$delivery;
    $omitted = Entry::find(DraftWriter::create($dir,$omitDelivery,$omitPlan,$actor->id()));
    if ($omitted->data()->has('afspraak_link') || !$example->data()->has('afspraak_link')) {
        throw new RuntimeException('Link omission changed the example or left a value.');
    }
    $headers = get_headers('http://127.0.0.1'.$draft->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if (!preg_match('/^HTTP\/\S+ 404\b/', $headers[0] ?? '')) { throw new RuntimeException('Draft is guest-visible or the storefront is unavailable.'); }
    try { DraftWriter::create($dir,['url'=>$example->absoluteUrl()]+$delivery,$plan,$actor->id()); throw new LogicException('Occupied URL accepted.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'already in use')) { throw $e; } }
    $source = Entry::make()->collection('werkgebieden')->blueprint('regio')->locale($example->locale())
        ->slug($slug.'-example')->published(false)->data($example->data()->all())->set('intro','Captured introduction');
    $source->save();
    $captured = ['example'=>DraftWriter::captureExample($source)]+$plan;
    $captured['scope'][3] = $source->id();
    $source->set('intro','Changed after sync')->save();
    $source->delete();
    $frozenDelivery = ['url'=>$delivery['url'].'-frozen']+$delivery;
    $frozen = Entry::find(DraftWriter::create($dir,$frozenDelivery,$captured,$actor->id()));
    if ($frozen->published() || $frozen->get('intro') !== 'Captured introduction'
        || $frozen->get('body_heading') !== 'Lokale inspectie' || $frozen->data()->has('aside_heading')) {
        throw new RuntimeException('Deleted example changed the synchronized draft.');
    }
    try { DraftWriter::create($dir,$frozenDelivery,$captured,'missing-user'); throw new LogicException('Unknown posting user accepted.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'posting user')) { throw $e; } }
    echo "Captured Statamic design survived editing and deleting its example\n";
    $next = ['id'=>'00000000-0000-4000-8000-000000000003','version_number'=>2,
        'content_item_version_id'=>'102','source_sha256'=>str_repeat('f',64)]+$delivery;
    $nextPlan = ['values'=>['body_heading'=>'Vervolginspectie']]+$plan;
    $article = Entry::find('a2d22097-6fa3-499d-8aeb-36c2db4544d2');
    if (!$article || $article->uri() !== '/nieuws/2025/inspectiedag') { throw new RuntimeException('Install the dated news fixture.'); }
    if (\InSpace\NovaStatamic\TemplateSync::collectionRoute($article) !== ['path_prefix'=>'/nieuws/','installation_path'=>'/']) {
        throw new RuntimeException('The dated news route did not retain its year-independent collection prefix.');
    }
    $mounted = Entry::find('e5c6a0f5-cd13-45b6-bcc1-806a82b2d602');
    if (!$mounted || $mounted->absoluteUrl() !== 'http://localhost:18752/informatiecentrum/advies/camera-inspectie'
        || \InSpace\NovaStatamic\TemplateSync::collectionRoute($mounted) !== ['path_prefix'=>'/informatiecentrum/advies/','installation_path'=>'/']) {
        throw new RuntimeException('Mounted collection did not resolve its native example and stable route prefix.');
    }
    $mountedPlan = ['scope'=>[$mounted->locale(),'adviesbladen','adviesblad',$mounted->id()],
        'example'=>DraftWriter::captureExample($mounted),'values'=>['title'=>'Camera-inspectie'],'omit_on_create'=>[]];
    try {
        DraftWriter::create($dir,['url'=>'http://localhost:18752/advies/'.$slug]+$delivery,$mountedPlan,$actor->id());
        throw new LogicException('The mounted design wrote an entry outside its current route.');
    } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'collection route')) { throw $e; } }
    $articlePlan = ['scope'=>[$article->locale(),'nieuws','nieuwsbericht',$article->id()],
        'example'=>DraftWriter::captureExample($article),'values'=>['title'=>'Gedateerd testbericht','browser_copy'=>'Inspectie & onderhoud','search_snippet'=>'Zo begint het onderzoek.'],'omit_on_create'=>[]];
    $articlePlan['example']['report'] = ['heading'=>'Eerste controle','note'=>'Interne aanwijzing','page_link'=>'/technieken/camera-inspectie',
        'seo'=>['description'=>'Conceptbeschrijving']];
    $articlePlan['values']['report:group:heading'] = 'Inspectiepunten';
    $articlePlan['values']['report:group:seo:description'] = 'Gegroepeerde zoekbeschrijving.';
    $articlePlan['values']['report:group:page_link'] = 'https://example.test/meetadvies';
    $articlePlan['url_fields'][] = 'report:group:page_link';
    $articlePlan['omit_on_create'][] = 'report:group:note';
    $articlePlan['values']['body:heading:h2:1'] = 'Een nieuw meetpunt';
    $articlePlan['example']['body'] .= "\n\n**Vervolgadvies**";
    $articlePlan['values']['body:paragraph:p:2'] = 'De eerste controle';
    $articleSourcePlan = $articlePlan;
    $articlePlan = \InSpace\NovaStatamic\MarkdownBlocks::expand($articlePlan);
    $originalTimezone = date_default_timezone_get();
    $appTimezone = config('app.timezone');
    try {
        config(['app.timezone'=>'Europe/Amsterdam']);
        date_default_timezone_set('Europe/Amsterdam');
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2027-12-31 23:15:00','UTC'));
        $boundaryUrl = 'http://localhost:18752/nieuws/2028/'.$slug.'-midnight';
        $boundaryDelivery = ['url'=>$boundaryUrl]+$delivery;
        $boundary = Entry::find(DraftWriter::create($dir,$boundaryDelivery,$articlePlan,$actor->id()));
        if ($boundary->date()->format('Y-m-d') !== '2028-01-01' || $boundary->absoluteUrl() !== $boundaryUrl) {
            throw new RuntimeException('The new date-only entry did not land on the application calendar date.');
        }
        $boundaryPlan = $articlePlan;
        $boundaryPlan['values']['title'] = 'Bijgewerkt na middernacht';
        $boundaryNext = ['url'=>$boundaryUrl]+$next;
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2028-01-02 12:00:00','UTC'));
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if (DraftWriter::create($dir,$boundaryNext,$boundaryPlan,$actor->id()) !== $boundary->id()) {
                throw new RuntimeException('The new-year update or replay changed the draft identity.');
            }
        }
        $updatedBoundary = Entry::find($boundary->id());
        if ($updatedBoundary->get('title') !== $boundaryPlan['values']['title'] || $updatedBoundary->date()->format('Y-m-d') !== '2028-01-01'
            || $updatedBoundary->absoluteUrl() !== $boundaryUrl || $updatedBoundary->status() !== 'draft') {
            throw new RuntimeException('The new-year update changed the stored article date, URL or draft status.');
        }
        echo "Amsterdam date-only creation, update and replay retained the January 1 route.\n";
    } finally {
        if (isset($boundary) && $boundary->slug() === $slug.'-midnight') { $boundary->delete(); }
        \Illuminate\Support\Carbon::setTestNow();
        config(['app.timezone'=>$appTimezone]);
        date_default_timezone_set($originalTimezone);
    }
    $newsUrl = 'http://localhost:18752/nieuws/'.now()->year.'/'.$slug;
    $newsDelivery = ['url'=>$newsUrl]+$delivery;
    $news = Entry::find(DraftWriter::create($dir,$newsDelivery,$articlePlan,$actor->id()));
    if (\InSpace\NovaStatamic\ExamplePreview::url($news) !== cp_route('nova.example-preview',['id'=>$news->id()])
        || \InSpace\NovaStatamic\ExamplePreview::url($article) !== $article->absoluteUrl()) {
        throw new RuntimeException('The example picker should open drafts through the control panel and published entries on the site.');
    }
    if ($news->status() !== 'draft' || !$news->date()->isToday() || $news->absoluteUrl() !== $newsUrl) {
        throw new RuntimeException('News draft inherited the example date or resolved to a different URL.');
    }
    $verifyArticleHead = static function (string $html) use ($articlePlan): void {
        $document = new DOMDocument();
        $document->loadHTML($html,LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $titles = $xpath->query('/html/head/title');
        $descriptions = $xpath->query('/html/head/meta[@name="description"]');
        if ($titles->length !== 1 || $titles->item(0)->textContent !== $articlePlan['values']['browser_copy']
            || $descriptions->length !== 1 || $descriptions->item(0)->getAttribute('content') !== $articlePlan['values']['report:group:seo:description']
            || $xpath->evaluate('string(//main//h1)') !== $articlePlan['values']['title']) {
            throw new RuntimeException('Expected the mapped article heading, one SEO title and one grouped description.');
        }
    };
    $http = \Illuminate\Support\Facades\Http::withHeaders(['Host'=>'localhost:18752'])->withoutRedirecting();
    $localArticle = 'http://127.0.0.1'.$news->uri();
    if ($http->get($localArticle)->status() !== 404) { throw new RuntimeException('Draft should be hidden from anonymous requests.'); }
    $previewRequest = \Illuminate\Http\Request::create(\InSpace\NovaStatamic\ExamplePreview::url($news));
    auth()->setUser($actor);
    $previewRedirect = app(\Illuminate\Contracts\Http\Kernel::class)->handle($previewRequest);
    $location = $previewRedirect->headers->get('Location') ?? '';
    if ($previewRedirect->getStatusCode() !== 302 || !str_starts_with($location,$newsUrl.'?')) {
        throw new RuntimeException('Expected the authorized draft picker to redirect to the article with a preview token.');
    }
    $preview = $http->get($localArticle.'?'.parse_url($location,PHP_URL_QUERY));
    if (!$preview->successful()) { throw new RuntimeException('Could not render the private article preview.'); }
    $verifyArticleHead($preview->body());
    $report = $news->get('report');
    if ($report['heading'] !== 'Inspectiepunten' || isset($report['note']) || $report['seo']['description'] !== 'Gegroepeerde zoekbeschrijving.') {
        throw new RuntimeException('Nested Group creation or omission failed.');
    }
    $report['note'] = 'Door de redactie toegevoegd.';
    $news->set('report',$report)->save();
    $articleSourcePlan['values']['report:group:heading'] = 'Onderzoek ter plaatse';
    $articleSourcePlan['values']['body:paragraph:p:2'] = 'Controle na onderhoud';
    $articlePlan = \InSpace\NovaStatamic\MarkdownBlocks::expand($articleSourcePlan);
    try {
        \Illuminate\Support\Carbon::setTestNow(now()->addYear());
        $publishNews = ['publication_status'=>'publish','url'=>$newsUrl]+$next;
        if (DraftWriter::create($dir,$publishNews,$articlePlan,$actor->id(),true,$updated,true) !== $news->id()
            || Entry::find($news->id())->status() !== 'published' || Entry::find($news->id())->absoluteUrl() !== $newsUrl) {
            throw new RuntimeException('Dated publication changed native identity, date route or status.');
        }
    } finally { \Illuminate\Support\Carbon::setTestNow(); }
    $page = file_get_contents('http://127.0.0.1'.$news->uri(),false,stream_context_create(['http'=>['header'=>"Host: localhost:18752\r\n",'follow_location'=>0]]));
    if (!str_contains($page,'Een nieuw meetpunt') || !str_contains($page,'<h2>Onderzoek ter plaatse</h2>') || !str_contains($page,'Door de redactie toegevoegd.')
        || !str_contains($page,'href="https://example.test/meetadvies"')) {
        throw new RuntimeException('The grouped heading update lost its editorial sibling.');
    }
    if (!$page || !str_contains($page,'Gedateerd testbericht') || !str_contains($page,'<strong>Controle na onderhoud</strong>')) {
        throw new RuntimeException('Dated article or updated bold section label did not render at the delivery URL.');
    }
    $verifyArticleHead($page);
    echo "Dated draft creation, publication in a later year and guest URL passed.\n";
    $fixedPlan = ['fixed_terms'=>['onderwerpen'=>['onderwerpen::onderhoud']]]+$plan;
    $fixedUrl = $delivery['url'].'-fixed';
    $fixed = Entry::find(DraftWriter::create($dir,['url'=>$fixedUrl]+$delivery,$fixedPlan,$actor->id()));
    if ($fixed->get('onderwerpen') !== ['onderhoud']) { throw new RuntimeException('Fixed terms were not applied.'); }
    $fixed->set('onderwerpen',['renovatie'])->save();
    DraftWriter::create($dir,['url'=>$fixedUrl]+$next,$nextPlan+$fixedPlan,$actor->id());
    if (Entry::find($fixed->id())->get('onderwerpen') !== ['renovatie']) { throw new RuntimeException('Delivery replaced editorial terms.'); }
    $journal = $dir.'/'.hash('sha256',json_encode([$example->locale(),$delivery['url']],JSON_THROW_ON_ERROR));
    $pending = json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR);
    $pending['pending'] = [$next['site_id'],$next['url_id'],$next['id'],$next['content_item_version_id'],$next['source_sha256']];
    $pending['before'] = hash('sha256',json_encode([false,['body_heading'=>$draft->get('body_heading')]],JSON_THROW_ON_ERROR));
    file_put_contents($journal,json_encode($pending,JSON_THROW_ON_ERROR));
    $draft->set('body_heading','Redactionele correctie')->save();
    try { DraftWriter::create($dir,$next,$nextPlan,$actor->id()); throw new LogicException('Recovery overwrote a conflicting edit.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'during update recovery')) { throw $e; } }
    $draft->set('body_heading','Vervolginspectie')->set('intro','Bewaar de wijziging')->save();
    if (DraftWriter::create($dir,$next,$nextPlan,$actor->id(),false,$updated) !== $id || !$updated
        || Entry::find($id)->get('intro') !== 'Bewaar de wijziging'
        || isset(json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR)['pending'])) {
        throw new RuntimeException('Interrupted update recovery lost the entry or retained a pending operation.');
    }
    echo "Interrupted update recovery preserved a conflicting edit and recognized an already-applied write.\n";
    echo "Native draft creation, mapped fields, omissions, sibling preservation, URL ownership, guest visibility and replay passed\n";
} finally {
    if (isset($photo) && $photo->slug() === $slug.'-photo') { $photo->delete(); }
    if (isset($news) && $news && $news->collectionHandle() === 'nieuws' && $news->slug() === $slug) { $news->delete(); }
    if (isset($fixed) && $fixed && !$fixed->published() && $fixed->slug() === $slug.'-fixed') { $fixed->delete(); }
    if (isset($source) && $source->id() && Entry::find($source->id()) && $source->slug() === $slug.'-example') { $source->delete(); }
    if (isset($frozen) && $frozen && !$frozen->published() && $frozen->slug() === $slug.'-frozen') { $frozen->delete(); }
    if (isset($omitted) && $omitted && !$omitted->published() && $omitted->slug() === $slug.'-omit') { $omitted->delete(); }
    if (isset($draft) && $draft && !$draft->published() && $draft->slug() === $slug) { $draft->delete(); }
    // Early Statamic 6 search indexes retain collection handles for the lifetime of this process.
    if (isset($blueprint)) { $blueprint->delete(); }
    if (isset($guides)) { $guides->delete(); }
    foreach (glob($dir.'/*') as $f) { unlink($f); }
    if (is_dir($dir)) { rmdir($dir); }
}
