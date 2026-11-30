<?php

use Illuminate\Support\Facades\Route;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Illuminate\Http\Request;
use InSpace\NovaStatamic\NativeField;

Route::get('nova', function (Request $request) {
    abort_unless(auth()->user()?->can('configure collections'), 403);
    $sites = Site::authorized();
    $requested = $request->validate(['novaSite'=>'sometimes|string','allSites'=>'sometimes|in:1']);
    $site = $requested['novaSite'] ?? Site::selected()->handle();
    if (isset($requested['novaSite'])) { abort_unless($sites->has($site),403); }
    $site = isset($requested['allSites']) ? null : ($sites->get($site) ?? $sites->first())?->handle();
    $collections = Collection::all()->filter(fn ($collection) => $site
        ? $collection->sites()->contains($site) : $collection->sites()->intersect($sites->keys())->isNotEmpty());
    return view('nova::index', ['collections'=>$collections, 'sites'=>$sites, 'mappingSite'=>$site]);
})->name('nova.index');

Route::get('nova/example-preview/{id}', function (string $id) {
    $entry = Entry::find($id);
    $user = auth()->user();
    abort_unless($user?->can('configure collections') && $entry && Site::authorized()->has($entry->locale())
        && $user->can('update',$entry),403);
    abort_unless($entry->uri(),404);
    $url = $entry->absoluteUrl();
    if ($entry->status() !== 'published') {
        $entry->setSupplement('live_preview',true);
        $token = \Facades\Statamic\CP\LivePreview::tokenize(null,$entry)->token();
        $url .= (str_contains($url,'?') ? '&' : '?').http_build_query(['live-preview'=>1,'token'=>$token]);
    }
    return redirect()->away($url,302,['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer']);
})->name('nova.example-preview');

Route::post('nova/examples', function (Request $request) {
    $user = auth()->user();
    abort_unless($user?->can('configure collections'),403);
    $input = $request->validate(['collection'=>'required|string','blueprint'=>'required|string','query'=>'required|string|max:200','site'=>'sometimes|string']);
    $collection = Collection::findByHandle($input['collection']);
    abort_unless($collection && $collection->entryBlueprints()->contains(fn ($blueprint) => $blueprint->handle() === $input['blueprint']),404);
    $term = '%'.trim($input['query']).'%';
    $matches = $collection->queryEntries()->where('blueprint',$input['blueprint'])
        ->where(fn ($query) => $query->where('title','like',$term)->orWhere('uri','like',$term))
        ->orderBy('id');
    $sites = Site::authorized();
    if (isset($input['site'])) {
        abort_unless($sites->has($input['site']),403);
        $matches->where('site',$input['site']);
    } else {
        $matches->whereIn('site',$sites->keys()->all());
    }
    $entries = [];
    foreach ($matches->lazy(100) as $entry) {
        if (!$user->can('edit',$entry)) { continue; }
        $entries[] = \InSpace\NovaStatamic\ExamplePreview::option($entry);
        if (count($entries) === 51) { break; }
    }
    return response()->json(['entries'=>\InSpace\NovaStatamic\ExamplePreview::labels(array_slice($entries,0,50),Site::hasMultiple(),true),'more'=>count($entries)>50]);
})->name('nova.examples');

Route::post('nova/connection', function (Request $request) {
    abort_unless(auth()->user()?->isSuper(), 403);
    try {
        $input = $request->except(['posting_user_id','posting_user_email']);
        if (($input['operation'] ?? null) === 'save' && $request->exists('posting_user_email')) {
            $email = $request->input('posting_user_email');
            if ($email !== null && !is_string($email)) { throw new InvalidArgumentException('Enter a posting user email address.'); }
            $email = trim($email ?? '');
            $actor = $email === '' ? null : \Statamic\Facades\User::findByEmail($email);
            if ($email !== '' && !$actor) { throw new InvalidArgumentException('No Statamic user has that email address.'); }
            $input['posting_user_id'] = $actor?->id() ?? '';
            $input['posting_user_email'] = $actor?->email() ?? '';
        }
        $result = \InSpace\NovaStatamic\Connection::handle(storage_path('app/private/nova-connection'),(string)config('app.key'),$input);
        if ($result['resume_discovery'] && !\InSpace\NovaStatamic\ReadyWake::runAfterResponse(base_path(),dirname(__DIR__).'/bin/inspect-deliveries.php')) {
            throw new \RuntimeException('Delivery check pending. Check the PHP CLI executable, worker script and web PHP process functions.');
        }
        return response()->json($result);
    } catch (InvalidArgumentException|RuntimeException $e) {
        return response()->json(['error'=>$e->getMessage()], 422);
    }
})->name('nova.connection');

Route::post('nova/rules', function (Request $request) {
    abort_unless(auth()->user()?->can('configure collections'), 403);
    $data = $request->validate(['entry' => 'required|string', 'field' => 'required|string']);
    $entry = Entry::find($data['entry']);
    abort_unless($entry && Site::authorized()->has($entry->locale()) && auth()->user()->can('edit', $entry), 403);
    $editable = $entry->blueprint()->fields()->all()->filter(fn ($f) => NativeField::layoutType($f));
    $valueTypes = $editable->mapWithKeys(fn ($f) => [$f->handle()=>NativeField::layoutType($f)])->all();
    $available = $editable
        ->mapWithKeys(fn ($f) => [$f->handle() => !($f->type() === 'assets' && (int)$f->get('min_files')) && !collect((array)$f->get('validate', []))
            ->flatMap(fn ($rule) => explode('|', (string)$rule))->contains(fn ($rule) => str_starts_with($rule, 'required'))])->all();
    try {
        $exampleData = \InSpace\NovaStatamic\DraftWriter::captureExample($entry);
        $blocks = $labels = $limits = [];
        foreach ($editable as $field) {
            $limit = NativeField::characterLimit($field);
            if ($limit !== null) { $limits[$field->handle()] = $limit; }
        }
        $templateLabels = $editable->mapWithKeys(fn ($field)=>[$field->handle()=>$field->display()])->all();
        foreach ($entry->blueprint()->fields()->all() as $field) {
            if ($field->type() === 'bard' && is_array($nodes = $exampleData[$field->handle()] ?? null)) {
                foreach (\InSpace\NovaStatamic\BardFields::discover($field->handle(),$nodes) as $key=>$child) {
                    $blocks[$key] = $child['text'];
                    $labels[$key] = $field->display().' · '.$child['label'];
                    $templateLabels[$key] = $field->display().' · '.$child['structuralLabel'];
                    $available[$key] = true;
                    $valueTypes[$key] = isset($child['mark']) ? 'url' : 'text';
                }
            }
            if (in_array($field->type(),['grid','replicator','group','seo_pro'],true)) {
                $childData = $exampleData[$field->handle()] ?? [];
                $children = in_array($field->type(),['group','seo_pro'],true) ? \InSpace\NovaStatamic\GroupFields::discover($field,$childData,true)
                    : \InSpace\NovaStatamic\ReplicatorFields::discover($field,(array)$childData,true);
                foreach ($children as $key=>$child) {
                    $blocks[$key] = $child['sample'];
                    $templateLabels[$key] = $labels[$key] = $child['label'];
                    $available[$key] = $child['optional'];
                    $valueTypes[$key] = $child['type'];
                    if ($child['characterLimit'] !== null) { $limits[$key] = $child['characterLimit']; }
                }
            }
            if ($field->type() !== 'markdown' || !is_string($source = $exampleData[$field->handle()] ?? '')) { continue; }
            $handle = $field->handle();
            if (!in_array($handle,['title','slug','id','blueprint','template','layout','origin','author','published','redirect','date'],true)) {
                $available[$handle] = !$field->isRequired();
                $valueTypes[$handle] = 'rich_text';
                $templateLabels[$handle] = $labels[$handle] = $field->display().' · Complete article';
                $blocks[$handle] = ['articleBlocks'=>\InSpace\NovaStatamic\MarkdownArticle::previewBlocks((string)$field->fieldtype()->augment($source))];
            }
            foreach (\InSpace\NovaStatamic\MarkdownBlocks::discover($field->handle(),$source) as $key=>$block) {
                $blocks[$key] = $block['text'];
                $kind = isset($block['part']) ? ($block['part'] === 'url' ? 'Link URL' : 'Link text') : strtoupper($block['tag']);
                if ($block['tag'] === 'li') { $kind = 'List item'; }
                if (!empty($block['image'])) { $kind = $block['part'] === 'url' ? 'Image URL' : 'Image description'; }
                $templateLabels[$key] = $field->display().' · '.$kind.' · Line '.($block['line']+1);
                $labels[$key] = $templateLabels[$key].' · '.mb_strimwidth($block['label'] ?? $block['text'],0,64,'…');
                $available[$key] = true;
                $valueTypes[$key] = ($block['part'] ?? '') === 'url' ? 'url' : 'text';
            }
        }
        if ($request->input('operation') === 'read' && !isset($available[$data['field']])) {
            $data['field'] = array_key_first($available);
        }
        if (!isset($available[$data['field']])) { throw new InvalidArgumentException('Choose an entry with a supported destination field.'); }
        $directory = storage_path('app/private/nova-connection');
        $key = (string)config('app.key');
        $scope = [$entry->locale(), $entry->collectionHandle(), $entry->blueprint()->handle(), $entry->id()];
        $route = \InSpace\NovaStatamic\TemplateSync::collectionRoute($entry);
        if ($request->input('operation') === 'sync') {
            abort_unless(auth()->user()?->isSuper(), 403);
            $projection = \InSpace\NovaStatamic\Connection::layout($directory,$key,$scope,$data['field'],
                ['operation'=>'project','name'=>$entry->title]+$request->all(),$available,$valueTypes,$templateLabels);
            foreach ($projection['template']['definition']['fields'] as $index=>$destination) {
                $limit = $limits[$projection['targets'][$destination['id']]] ?? null;
                if ($limit !== null) { $projection['template']['definition']['fields'][$index]['constraints'] = ['max_length'=>$limit]; }
            }
            if ((string)$projection['revision'] !== $request->input('revision')) { throw new RuntimeException('Reload the newer saved layout.'); }
            if ($request->has('syncPrefix')) {
                if (!$route || $route['path_prefix'] !== $request->input('syncPrefix')) { throw new RuntimeException('The collection URL changed. Reload the layout before synchronizing.'); }
                $projection['route'] = $route;
            }
            foreach ($projection['fixed_terms'] ?? [] as $handle=>$ids) {
                NativeField::fixedTermValue($editable->get($handle),$entry->locale(),auth()->user(),$ids);
            }
            $projection['example'] = $exampleData;
            return response()->json(\InSpace\NovaStatamic\Connection::syncLayout($directory,$key,$scope,$projection));
        }
        $changes = match ($request->input('operation')) {
            'save' => [$data['field']=>$request->all()],
            'saveLayout' => json_decode((string)$request->input('changes','{}'),true),
            default => [],
        };
        $validateTerms = fn ($handle,$ids) => NativeField::fixedTermValue($editable->get($handle),$entry->locale(),auth()->user(),$ids);
        foreach (is_array($changes) ? $changes : [] as $handle=>$change) {
            if (($change['purpose'] ?? null) === 'fixed_terms') {
                $validateTerms($handle,is_array($change['terms'] ?? null) ? $change['terms'] : []);
            }
        }
        $layout = \InSpace\NovaStatamic\Connection::layout($directory,$key,$scope,$data['field'],$request->all(),$available,$valueTypes,$templateLabels,$validateTerms);
        $termOptions = [];
        $termLimits = [];
        $samples = [];
        foreach ($editable->keys() as $handle) {
            $value = $exampleData[$handle] ?? null;
            if ($editable->get($handle)->type() === 'assets') {
                $assets = $entry->augmentedValue($handle)->value();
                if ($assets instanceof \Statamic\Contracts\Query\Builder) { $assets = $assets->get(); }
                foreach (is_iterable($assets) ? $assets : [$assets] as $asset) {
                    if ($asset instanceof \Statamic\Contracts\Assets\Asset && $asset->isImage() && auth()->user()->can('view',$asset)) {
                        $samples[$handle][] = ['image'=>$asset->url()];
                    }
                }
                continue;
            }
            if (in_array($valueTypes[$handle],['terms','fixed_terms'],true)) {
                if ($valueTypes[$handle] === 'fixed_terms') {
                    $termOptions[$handle] = NativeField::termOptions($editable->get($handle),$entry->locale(),auth()->user());
                    $termLimits[$handle] = (int)$editable->get($handle)->get('max_items');
                }
                $terms = $entry->augmentedValue($handle)->value();
                if ($terms instanceof \Statamic\Contracts\Query\Builder) { $terms = $terms->get(); }
                foreach (is_iterable($terms) ? $terms : [$terms] as $term) {
                    if ($term instanceof \Statamic\Contracts\Taxonomies\Term && $term->url()) {
                        $samples[$handle][] = ['url'=>$term->url(),'title'=>(string)$term->title()];
                    }
                }
                continue;
            }
            if ($valueTypes[$handle] === 'url' && is_string($value) && $value !== '') {
                $value = (string)$entry->augmentedValue($handle)->value();
            }
            if (is_string($value) && $value !== '') { $samples[$handle] = $value; }
        }
        return response()->json($layout + ['previewValues'=>$samples+array_filter($blocks,fn ($value)=>$value !== ''),'blockLabels'=>$labels,'termOptions'=>$termOptions,'termLimits'=>$termLimits,'collectionPrefix'=>$route['path_prefix'] ?? null]);
    } catch (InvalidArgumentException|RuntimeException $error) {
        return response()->json(['error'=>$error->getMessage()],422);
    }
})->name('nova.rules');

Route::get('nova/preview.js', function () {
    return response()->file(__DIR__ . '/../resources/js/preview.js', ['Content-Type' => 'application/javascript']);
})->name('nova.preview-script');

Route::get('nova/editor.css', fn () => response()->file(__DIR__ . '/../resources/css/editor.css', [
    'Content-Type' => 'text/css',
]))->name('nova.editor-style');

Route::get('nova/mapping-brand.css', fn () => response()->file(__DIR__ . '/../resources/nova/mapping-brand.css', ['Content-Type' => 'text/css']));
Route::get('nova/brand/{brandFile}', function (string $brandFile) {
    $types = ['space-grotesk.ttf' => 'font/ttf', 'inspace-wordmark.svg' => 'image/svg+xml'];
    abort_unless(isset($types[$brandFile]), 404);
    return response()->file(__DIR__ . '/../resources/nova/brand/' . $brandFile, ['Content-Type' => $types[$brandFile]]);
});
