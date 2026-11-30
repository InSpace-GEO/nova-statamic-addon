<?php
namespace InSpace\NovaStatamic;

use Illuminate\Support\Str;
use RuntimeException;
use Statamic\Facades\Entry;
use Statamic\Facades\User;

final class DraftWriter
{
    /** Origins currently being created by this worker for one delivery locale. */
    private static array $creatingOrigins = [];

    public static function creatingLocalization(\Statamic\Events\EntryCreating $event): ?bool
    {
        if (self::$creatingOrigins && isset(self::$creatingOrigins[$event->entry->origin()?->id()])) {
            return false;
        }
        // Statamic continues dispatching creation listeners on a null response.
        return null;
    }

    private static function saveNewEntry($entry, bool $isolate): bool
    {
        if (!$isolate) {
            return $entry->save();
        }
        $originId = $entry->id();
        self::$creatingOrigins[$originId] = true;
        try {
            return $entry->save();
        } finally {
            unset(self::$creatingOrigins[$originId]);
        }
    }

    public static function captureExample(\Statamic\Contracts\Entries\Entry $entry): array
    {
        // Merge stored fields only. Computed values and collection defaults remain owned by the site.
        $data = $entry->data()->all();
        $seen = [$entry->id()=>true];
        while ($origin = $entry->origin()) {
            if (isset($seen[$origin->id()])) { throw new RuntimeException('The example entry has a circular origin. Review its localizations.'); }
            $seen[$origin->id()] = true;
            $data += $origin->data()->all();
            $entry = $origin;
        }
        unset($data['updated_at'],$data['updated_by']);
        return $data;
    }

    public static function siteOwnsUrl(string $handle,string $url): bool
    {
        if (!\Statamic\Facades\Site::hasMultiple()) { return true; }
        $owner = \Statamic\Facades\Site::findByUrl($url);
        if (!$owner || $owner->handle() !== $handle) { return false; }
        $base = rtrim($owner->absoluteUrl(),'/');
        return !\Statamic\Facades\Site::all()->contains(fn ($site)=>$site->handle() !== $handle && rtrim($site->absoluteUrl(),'/') === $base);
    }

    private static function acceptsLanguage(string $language,\Statamic\Sites\Site $site): bool
    {
        $native = strtolower(str_replace('_','-',$site->locale()));
        if (in_array($language,[$native,strtolower($site->shortLocale())],true)) { return true; }
        if (!preg_match('/^([a-z]{2,3})-(?:[a-z]{2}|[0-9]{3})$/D',$language,$parts) || $native !== $parts[1]) { return false; }
        foreach (\Statamic\Facades\Site::all() as $other) {
            if ($other->handle() !== $site->handle() && strtolower($other->shortLocale()) === $native) { return false; }
        }
        return true;
    }

    private static function sameLanguage(array $record,string $language,\Statamic\Sites\Site $site): bool
    {
        $native = strtolower(str_replace('_','-',$site->locale()));
        $aliases = [$native,strtolower($site->shortLocale())];
        // Older journals could only have used the configured locale or its short code.
        $previous = $record['language'] ?? $native;
        return $previous === $language || (in_array($previous,$aliases,true) && in_array($language,$aliases,true));
    }

    private static function store(string $path, array $record): void
    {
        $tmp = tempnam(dirname($path),'draft-');
        try {
            $bytes = json_encode($record,JSON_THROW_ON_ERROR);
            if (!$tmp || file_put_contents($tmp,$bytes) !== strlen($bytes) || !rename($tmp,$path)) { throw new RuntimeException('Could not persist draft identity.'); }
        } finally { if ($tmp && is_file($tmp)) { unlink($tmp); } }
    }

    public static function primaryFamily(array $delivery): ?string
    {
        $family = $delivery['url_family'] ?? null;
        if ($family === null) { return null; }
        if (!is_array($family) || count($family) !== 4 || !DeliveryPage::decimalId($family['url_group_id'] ?? null)
            || !DeliveryPage::decimalId($family['primary_url_id'] ?? null) || !is_string($family['primary_language'] ?? null)
            || !preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/iD',$family['primary_language'])
            || !is_string($family['primary_url'] ?? null) || !is_string($delivery['url'] ?? null)) {
            throw new RuntimeException('The delivery has an invalid URL family.');
        }
        $language = strtolower(str_replace('_','-',(string)($delivery['language'] ?? '')));
        $primary = $family['primary_url'];
        if ($primary === '' || str_starts_with($primary,'//') || preg_match('~[?#\s\\\\]|(?:^|/)(?:\.|%2e){1,2}(?:/|$)~i',$primary)
            || (parse_url($primary,PHP_URL_SCHEME) !== null && !NativeField::validUrl($primary))) {
            throw new RuntimeException('The primary URL in the delivery family is invalid.');
        }
        $sameUrl = self::matchesPrimaryUrl($primary,$delivery['url']);
        $original = $family['primary_url_id'] === $delivery['url_id'] && strtolower($family['primary_language']) === $language;
        // Regional domains may share a path. Resolve a relative original against the retained entry.
        if (($original && !$sameUrl) || (!$original && $sameUrl && preg_match('~^https?://~i',$primary))) {
            throw new RuntimeException('The primary URL differs from the family identity.');
        }
        if (!$original && $family['primary_url_id'] === $delivery['url_id']) {
            throw new RuntimeException('The primary language differs from the family identity.');
        }
        if (!$original) { return null; }
        return $family['url_group_id'];
    }

    public static function matchesPrimaryUrl(string $primary,string $url): bool
    {
        return preg_match('~^https?://~i',$primary) ? rtrim($primary,'/') === rtrim($url,'/')
            : rtrim('/'.ltrim($primary,'/'),'/') === rtrim((string)parse_url($url,PHP_URL_PATH),'/');
    }

    private static function familyPath(string $directory,string $group,array $owner): string
    {
        return $directory.'/family-'.hash('sha256',json_encode([$owner[0],$owner[1],$group],JSON_THROW_ON_ERROR));
    }

    /** Before URL families, the per-URL journal already recorded the original's service and native identity. */
    private static function findOriginalCheckpoint(string $directory,array $family,array $owner): ?array
    {
        $primary = $family['primary_url'];
        $matches = [];
        foreach (\Statamic\Facades\Site::all() as $site) {
            if (!self::acceptsLanguage(strtolower($family['primary_language']),$site)) { continue; }
            $base = parse_url($site->absoluteUrl());
            $url = preg_match('~^https?://~i',$primary) ? $primary
                : $base['scheme'].'://'.$base['host'].(isset($base['port']) ? ':'.$base['port'] : '').'/'.ltrim($primary,'/');
            $url = rtrim($url,'/');
            if (!self::siteOwnsUrl($site->handle(),$url)) { continue; }
            $file = self::targetPath($directory,$site->handle(),$url);
            if (!is_file($file)) { continue; }
            $record = json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR);
            if (empty($record['committed']) || !isset($record['owner'])) { continue; }
            if (array_slice($record['owner'],0,5) !== [...array_slice($owner,0,4),$family['primary_url_id']]) { continue; }
            $matches[] = ['owner'=>$record['owner'],'url'=>$url,'locale'=>$site->handle(),'entry_id'=>$record['id']];
        }
        if (count($matches)>1) { throw new RuntimeException('Multiple retained originals match this URL family. Review the regional sites.'); }
        return $matches[0] ?? null;
    }

    private static function targetPath(string $directory,string $locale,string $url): string
    {
        return $directory.'/'.hash('sha256',json_encode([$locale,rtrim($url,'/')],JSON_THROW_ON_ERROR));
    }

    private static function translationOrigin(string $directory,array $family,array $owner,$candidate,$actor)
    {
        $path = self::familyPath($directory,$family['url_group_id'],$owner);
        $anchor = is_file($path) ? json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR) : self::findOriginalCheckpoint($directory,$family,$owner);
        if (!$anchor) { throw new WaitingForOriginal($family); }
        if (array_slice($anchor['owner'],0,4) !== array_slice($owner,0,4) || $anchor['owner'][4] !== $family['primary_url_id']
            || !self::matchesPrimaryUrl($family['primary_url'],$anchor['url'])) {
            throw new RuntimeException('The URL family identifies a different original entry.');
        }
        $journal = self::targetPath($directory,$anchor['locale'],$anchor['url']);
        $record = is_file($journal) ? json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR) : [];
        if (empty($record['committed'])) { throw new WaitingForOriginal($family); }
        $entry = Entry::find($anchor['entry_id']);
        if (!$entry || $entry->hasOrigin() || $record['id'] !== $entry->id() || $record['owner'] !== $anchor['owner']
            || (isset($record['url_group_id']) && $record['url_group_id'] !== $family['url_group_id']) || $entry->locale() !== $anchor['locale']
            || rtrim($entry->absoluteUrl(),'/') !== $anchor['url'] || $entry->locale() === $candidate->locale()
            || !self::acceptsLanguage(strtolower($family['primary_language']),$entry->site())
            || !self::sameLanguage($record,strtolower($family['primary_language']),$entry->site())
            || $entry->collectionHandle() !== $candidate->collectionHandle() || $entry->blueprint()->handle() !== $candidate->blueprint()->handle()
            || !$actor->can('edit',$entry)) { throw new RuntimeException('The native original or its localization permissions changed.'); }
        if (!isset($record['url_group_id']) || !is_file($path)) {
            // The connection lock covers both journals. A replay can finish an interrupted adoption.
            self::retainPrimary($directory,$family['url_group_id'],$anchor['owner'],$anchor['url'],$anchor['locale'],$entry->id());
            $record['url_group_id'] = $family['url_group_id'];
            self::store($journal,$record);
        }
        return $entry;
    }

    private static function retainPrimary(string $directory,string $group,array $owner,string $url,string $locale,?string $id): string
    {
        $path = self::familyPath($directory,$group,$owner);
        $lock = fopen($path.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Could not lock the URL family.'); }
        try {
            $primary = ['owner'=>$owner,'url'=>rtrim($url,'/'),'locale'=>$locale];
            if (is_file($path)) {
                $saved = json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
                $savedId = $saved['entry_id'] ?? '';
                if (!Str::isUuid($savedId) || ($id !== null && $savedId !== $id) || $saved !== $primary+['entry_id'=>$savedId]) {
                    throw new RuntimeException('The URL family already identifies a different original entry.');
                }
                return $savedId;
            }
            $id ??= (string)Str::uuid();
            self::store($path,$primary+['entry_id'=>$id]);
            return $id;
        } finally { fclose($lock); }
    }

    private static function validateEntry($entry,string $slug,bool $publish): void
    {
        $data = ['slug'=>$slug,'published'=>$publish] + ($entry->hasDate() ? ['date'=>$entry->date()] : []) + $entry->data()->all();
        $fields = $entry->blueprint()->fields();
        foreach ($fields->all() as $field) {
            $handle = $field->handle();
            if ($field->type() === 'seo_pro' && class_exists(\Statamic\SeoPro\Fieldtypes\SeoProFieldtype::class) && isset($data[$handle])) {
                // SEO Pro validates the CP source selector, but stores its scalar value in front matter.
                $data[$handle] = $field->fieldtype()->preProcess($data[$handle]);
                continue;
            }
            if ($field->type() !== 'assets' || !isset($data[$handle])) { continue; }
            // Assets validators expect control-panel IDs, while entries store container-relative paths.
            $paths = (array)$data[$handle];
            $ids = $field->fieldtype()->preProcess($data[$handle]);
            if (count($ids) !== count($paths)) { throw new RuntimeException('An entry asset is unavailable. Review the selected files.'); }
            $data[$handle] = $ids;
        }
        try {
            $fields->addValues($data)->validator()->withReplacements(['collection'=>$entry->collectionHandle(),'site'=>$entry->locale()])->validate();
        } catch (\Illuminate\Validation\ValidationException $error) {
            // Custom validation messages can contain submitted values. Identify the blueprint fields instead.
            $invalid = [];
            foreach (array_keys($error->errors()) as $attribute) {
                $parts = explode('.',(string)$attribute);
                $field = $fields->all()->get($parts[0]);
                if (!$field) { continue; }
                $name = $field->display();
                if (isset($parts[1]) && ctype_digit($parts[1]) && in_array($field->type(),['replicator','grid'],true)) {
                    $index = (int)$parts[1];
                    $name .= ' (row '.($index+1).')';
                    if (isset($parts[2])) {
                        $type = $field->fieldtype();
                        $set = $data[$parts[0]][$index]['type'] ?? null;
                        $children = $field->type() === 'grid' ? $type->fields($index)
                            : (is_string($set) && isset($type->flattenedSetsConfig()[$set]) ? $type->fields($set,$index) : null);
                        $child = $children?->all()->get($parts[2]);
                        if ($child) { $name .= ' · '.$child->display(); }
                    }
                }
                $invalid[$name] = true;
            }
            $detail = $invalid ? ' for '.implode(', ',array_keys($invalid)) : '';
            throw new RuntimeException('Statamic blueprint validation failed'.$detail.'. Check the field rules and supplied content.');
        }
    }

    /** Save a verified snapshot to its owned native entry. */
    public static function create(string $directory, array $delivery, array $plan, string $actorId, bool $allowPublish = false, ?bool &$updated = null, bool $allowLiveUpdates = false, ?array &$expectedValues = null): string
    {
        $updated = false;
        foreach (['client_id','domain_id','url_id','content_item_id','content_item_version_id'] as $identity) {
            if (!DeliveryPage::decimalId($delivery[$identity] ?? null)) { throw new RuntimeException('Missing native delivery source identity.'); }
        }
        $intent = PublicationPolicy::resolve($delivery, 'draft');
        $publish = $intent === 'publish' && $allowPublish;
        if (!is_int($delivery['version_number'] ?? null) || $delivery['version_number'] < 1
            || (!$publish && $intent !== 'draft')) {
            throw new RuntimeException('This delivery requires another publication policy or has no source identity.');
        }
        $group = self::primaryFamily($delivery);
        [$locale,$collection,$blueprint,$exampleId] = $plan['scope'];
        if (isset($plan['example'])) {
            $destination = \Statamic\Facades\Collection::findByHandle($collection);
            if (!$destination || !$destination->sites()->contains($locale) || !$destination->entryBlueprint($blueprint)) {
                throw new RuntimeException('The synchronized site, collection or blueprint is unavailable.');
            }
            // Evaluate native entry permissions with the captured author and current destination.
            $example = Entry::make()->collection($collection)->blueprint($blueprint)->locale($locale)->data($plan['example']);
        } else {
            $example = Entry::find($exampleId);
        }
        $actor = User::find($actorId);
        if (!$example || !$actor || $example->locale() !== $locale || $example->collectionHandle() !== $collection
            || $example->blueprint()->handle() !== $blueprint || !$actor->can('edit',$example)
            || !$actor->can('create', [\Statamic\Contracts\Entries\Entry::class,$example->collection(),$example->site()])) {
            throw new RuntimeException('The example or the authorized posting user is unavailable.');
        }
        $language = strtolower(str_replace('_','-',(string)($delivery['language'] ?? '')));
        if (!self::acceptsLanguage($language,$example->site())) {
            throw new RuntimeException('The delivery language does not match the configured Statamic site.');
        }
        $url = $delivery['url'] ?? null;
        if (!is_string($url) || !filter_var($url,FILTER_VALIDATE_URL)) { throw new RuntimeException('A native destination URL is required.'); }
        if (!self::siteOwnsUrl($locale,$url)) { throw new RuntimeException('The destination URL does not identify the Statamic site of this layout.'); }
        if (str_contains((string)$example->route(),'{mount}')) {
            $mount = $example->collection()->mount()?->in($locale);
            if (!$mount || !$mount->uri()) {
                throw new RuntimeException('The collection mount has no page URL on the selected site.');
            }
        }
        $slug = basename(rtrim(parse_url($url,PHP_URL_PATH) ?? '', '/'));
        if ($slug === '' || Str::slug($slug) !== $slug) { throw new RuntimeException('Unsupported destination slug.'); }
        $candidate = Entry::make()->collection($collection)->blueprint($blueprint)->locale($locale)->slug($slug)->published($publish);

        $data = self::captureExample($example);
        $dated = $candidate->hasDate();
        if ($dated) { unset($data['date']); }
        $fields = $example->blueprint()->fields()->all();
        $plan = GroupFields::expand($plan,$fields,$data);
        $expectedValues = $plan['values'];
        foreach (array_keys($plan['values'] + array_fill_keys($plan['omit_on_create'],true)) as $handle) {
            $field = $fields->get($handle);
            if (($dated && $handle === 'date') || in_array($handle,['slug','id','blueprint','template','layout','origin','author','published'],true)) {
                throw new RuntimeException('A mapped field controls native entry identity.');
            }
            $type = $field ? NativeField::valueType($field) : null;
            if (in_array($handle,$plan['article_fields'] ?? [],true)) {
                if (!$field || $field->type() !== 'markdown') { throw new RuntimeException('The article destination changed.'); }
                $plan['values'][$handle] = MarkdownArticle::convert($plan['values'][$handle],$field);
                $expectedValues[$handle] = $plan['values'][$handle];
                continue;
            }
            if (in_array($handle,$plan['markdown_fields'] ?? [],true)) {
                $type = $field?->type() === 'markdown' ? 'text' : null;
            }
            $structuredType = in_array($handle,$plan['replicator_fields'] ?? [],true) ? ($plan['repeated_types'][$handle] ?? 'replicator') : null;
            if (isset($plan['group_updates'][$handle])) { $structuredType = $field?->type() === 'seo_pro' ? 'seo_pro' : 'group'; }
            if (in_array($handle,$plan['bard_fields'] ?? [],true)) { $structuredType = 'bard'; }
            if ($structuredType !== null) {
                if ($field?->type() !== $structuredType || !is_array($plan['values'][$handle] ?? null)) { throw new RuntimeException('The structured destination field changed.'); }
                continue;
            }
            $writing = array_key_exists($handle,$plan['values']);
            if ($writing && isset($plan['asset_containers'][$handle])) {
                if (!$field) { throw new RuntimeException('The synchronized asset field is missing.'); }
                $plan['values'][$handle] = NativeField::assetPath($field,$plan['asset_containers'][$handle],$plan['values'][$handle],$actor);
                $expectedValues[$handle] = $plan['values'][$handle];
                continue;
            }
            if (!$writing && $field?->type() === 'assets' && !$field->isRequired() && !(int)$field->get('min_files')) { continue; }
            if (!$writing && $field?->type() === 'terms' && !$field->isRequired()) { continue; }
            $expected = in_array($handle,$plan['url_fields'] ?? [],true) ? 'url' : 'text';
            if (!$type
                || ($writing && ($type !== $expected || ($type === 'url' && !NativeField::validUrl($plan['values'][$handle]))))
                || (!$writing && $field->isRequired())) {
                throw new RuntimeException('A mapped field changed or controls native entry identity.');
            }
        }
        foreach ($plan['omit_on_create'] as $handle) { unset($data[$handle]); }
        foreach ($plan['values'] as $handle=>$value) { $data[$handle] = $value; }
        unset($data['updated_by'],$data['updated_at'],$data['author']);
        if ($fields->has('author')) { $data['author'] = $actorId; }
        $candidate->data($data);
        if ($publish && !$actor->can('publish',$candidate)) { throw new RuntimeException('The posting user cannot publish in this collection.'); }

        if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) { throw new RuntimeException('Draft storage unavailable.'); }
        $treeLock = null;
        if ($candidate->hasStructure()) {
            $treeLock = fopen($directory.'/tree-'.hash('sha256',json_encode([$collection,$locale],JSON_THROW_ON_ERROR)).'.lock','c');
            if (!$treeLock || !flock($treeLock,LOCK_EX)) { throw new RuntimeException('Cannot lock the Pages tree.'); }
        }
        $path = self::targetPath($directory,$locale,$url);
        $lock = fopen($path.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Could not lock the draft target.'); }
        try {
            $identity = [$delivery['site_id'],$delivery['url_id'],$delivery['id'],$delivery['content_item_version_id'],$delivery['source_sha256']];
            $owner = [$plan['origin'] ?? null,$delivery['site_id'],$delivery['client_id'],$delivery['domain_id'],$delivery['url_id'],$delivery['content_item_id']];
            $record = is_file($path) ? json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR) : null;
            if ($record && !self::sameLanguage($record,$language,$example->site())) {
                throw new RuntimeException('The retained entry belongs to another delivery language.');
            }
            $existing = $record ? Entry::find($record['id']) : null;
            $family = $delivery['url_family'] ?? null;
            if ($family !== null && $group === null) {
                $original = self::translationOrigin($directory,$family,$owner,$candidate,$actor);
                $sibling = $original->in($locale);
                if (($sibling && $sibling->id() !== ($record['id'] ?? null))
                    || ($existing && $existing->origin()?->id() !== $original->id())) {
                    throw new RuntimeException('This site already has another localization or the linked original changed.');
                }
                if ($record && ($record['original_id'] ?? null) !== $original->id()) {
                    throw new RuntimeException('The retained localization belongs to a different original.');
                }
                $candidate->origin($original);
                foreach ($plan['omit_on_create'] as $field) { $candidate->set($field,null); }
            }
            if (isset($record['original_id']) && !isset($original)) { throw new RuntimeException('This localization requires its retained URL family.'); }
            if ($dated) {
                // Retain the creation date across interrupted saves. An editor owns the date after creation.
                $date = $record['entry_date'] ?? now()->format('Y-m-d-His');
                $candidate->date($existing ? $existing->date()->copy() : $date);
            }
            $placement = $treeLock ? TreePlacement::resolve($candidate,rtrim($url,'/'),$actor) : null;
            $targetUrl = $placement ? rtrim($url,'/') : $candidate->absoluteUrl();
            $targetUri = $placement['uri'] ?? $candidate->uri();
            if ($placement && (!$existing || empty($record['committed'])) && !$actor->can('reorder',$candidate->collection())) {
                throw new RuntimeException('The posting user cannot place entries in the Pages tree.');
            }
            if ($placement && $record && ($record['placement'] ?? null) !== $placement) {
                throw new RuntimeException('The destination parent changed since this page was reserved.');
            }
            if (rtrim($targetUrl,'/') !== rtrim($url,'/')) { throw new RuntimeException('The destination does not match this site and collection route.'); }
            $newTarget = $record === null;
            $isolate = !$candidate->hasOrigin() && $candidate->collection()->propagate() && $candidate->collection()->sites()->count() > 1;
            if (!$newTarget) {
                if (isset($record['owner']) && $record['owner'] !== $owner) { throw new RuntimeException('This URL belongs to another source.'); }
            } else {
                if (Entry::findByUri($targetUri,$locale)) { throw new DestinationOccupied('The destination URL is already in use.'); }
                $record = ['id'=>(string)Str::uuid(),'identity'=>$identity,'owner'=>$owner,'version'=>$delivery['version_number'],'language'=>$language];
                if ($isolate) { $record['isolated'] = true; }
                if ($placement) { $record['placement'] = $placement; }
                if (isset($original)) { $record['original_id'] = $original->id(); }
                if ($dated) { $record['entry_date'] = $date; }
                foreach ($plan['article_fields'] ?? [] as $handle) {
                    $record['article_hashes'][$handle] = hash('sha256',json_encode($data[$handle] ?? null,JSON_THROW_ON_ERROR));
                }
                if (!empty($plan['bard_targets'])) { $record['bard_targets'] = $plan['bard_targets']; }
                foreach ($plan['markdown_targets'] ?? [] as $handle=>$targets) {
                    $record['markdown'][$handle] = ['digest'=>hash('sha256',$plan['values'][$handle]),'targets'=>$targets];
                }
                foreach ($plan['bard_fields'] ?? [] as $parent) {
                    $record['bard_digests'][$parent] = hash('sha256',json_encode($plan['values'][$parent],JSON_THROW_ON_ERROR));
                }
            }
            if ($placement && !$existing && is_file($candidate->path())) { throw new DestinationOccupied('Another entry already uses this slug in the collection.'); }
            if (($placement || !empty($record['isolated'])) && $existing && empty($record['committed'])) {
                if ($record['identity'] !== $identity || $existing->slug() !== $slug || $existing->collectionHandle() !== $collection
                    || $existing->locale() !== $locale || $existing->blueprint()->handle() !== $blueprint || !$actor->can('edit',$existing)
                    || ($publish && !$actor->can('publish',$existing))) { throw new RuntimeException('The interrupted page requires review.'); }
                foreach ($plan['values'] as $handle=>$value) {
                    if ($existing->get($handle) !== $value) { throw new RuntimeException('A mapped field changed before the page was placed.'); }
                }
                self::finishNewEntry($existing,$placement,$targetUrl,$publish,!empty($record['isolated']));
            }
            if ($group !== null) {
                if ((isset($record['url_group_id']) && $record['url_group_id'] !== $group) || ($record['owner'] ?? null) !== $owner
                    || (!$newTarget && $record['identity'] !== $identity && ($delivery['version_number'] <= $record['version'] || empty($record['committed'])))
                    || ($existing && ($existing->hasOrigin() || $existing->absoluteUrl() !== $targetUrl))) {
                    throw new RuntimeException('The retained entry cannot be the original of this URL family.');
                }
                $record['id'] = self::retainPrimary($directory,$group,$owner,$url,$locale,$newTarget ? null : $record['id']);
                if (!isset($record['url_group_id'])) {
                    $record['url_group_id'] = $group;
                    self::store($path,$record);
                }
            } elseif ($newTarget) { self::store($path,$record); }
            if ($record['identity'] === $identity && isset($record['version']) && $record['version'] !== $delivery['version_number']) {
                throw new RuntimeException('The retained delivery version changed.');
            }
            if ($existing && ($record['identity'] !== $identity || !empty($record['updated']))) {
                $state = $existing->published() ? 'publish' : 'draft';
                $publish = PublicationPolicy::resolve($delivery,$state,$state) === 'publish';
                if (($existing->published() || $publish) && !$allowLiveUpdates) {
                    throw new RuntimeException('This connection does not allow live entry updates.');
                }
            }
            if ($record['identity'] !== $identity || isset($record['pending'])) {
                if (!$existing || empty($record['committed']) || ($record['owner'] ?? null) !== $owner
                    || $delivery['version_number'] <= $record['version'] || $record['identity'][3] === $delivery['content_item_version_id']
                    || (isset($record['pending']) && $record['pending'] !== $identity)) {
                    throw new RuntimeException('Another version owns this target or still needs recovery.');
                }
                if ($existing->absoluteUrl() !== $targetUrl || $existing->locale() !== $locale
                    || $existing->collectionHandle() !== $collection || $existing->blueprint()->handle() !== $blueprint
                    || Entry::findByUri($targetUri,$locale)?->id() !== $existing->id() || !$actor->can('edit',$existing)
                    || (($publish || $existing->published()) && !$actor->can('publish',$existing))) {
                    throw new RuntimeException('The native update target or posting permission changed.');
                }
                if ($dated && $publish && $existing->private()) { throw new RuntimeException('The entry date makes this publication private.'); }
                foreach ($plan['article_fields'] ?? [] as $handle) {
                    if (!array_key_exists($handle,$plan['values'])) { continue; }
                    $current = $existing->get($handle);
                    $resuming = ($record['pending'] ?? null) === $identity && $current === $plan['values'][$handle];
                    if (!$resuming && ($record['article_hashes'][$handle] ?? null) !== hash('sha256',json_encode($current,JSON_THROW_ON_ERROR))) {
                        throw new RuntimeException('The complete article changed since the previous delivery. Review the entry before replacing it.');
                    }
                }
                $plan['values'] = MarkdownBlocks::updatedValues($plan,$existing->data()->all(),$record,$markdown);
                $plan['values'] = BardFields::updatedValues($plan,$existing->data()->all(),$record);
                $plan['values'] = ReplicatorFields::updatedValues($plan,$existing->data()->all(),$observed);
                if (!empty($plan['group_updates'])) {
                    $plan['values'] = GroupFields::updatedValues($plan,self::captureExample($existing),$observed);
                }
                $changes = array_filter($plan['values'],fn ($value,$handle) => $existing->get($handle) !== $value,ARRAY_FILTER_USE_BOTH);
                if ($changes || $existing->published() !== $publish) {
                    $before = hash('sha256',json_encode([$existing->published(),$observed],JSON_THROW_ON_ERROR));
                    if (isset($record['pending']) && $before !== $record['before']) {
                        throw new RuntimeException('Mapped fields changed during update recovery.');
                    }
                    foreach ($changes as $handle=>$value) { $existing->set($handle,$value); }
                    $existing->published($publish);
                    self::validateEntry($existing,$slug,$publish);
                    if (!isset($record['pending'])) {
                        $record['pending'] = $identity;
                        $record['before'] = $before;
                        if (!empty($plan['markdown_updates'])) { $record['pending_markdown'] = $markdown; }
                        foreach ($plan['bard_updates'] ?? [] as $parent=>$updates) {
                            $record['pending_bard'][$parent] = hash('sha256',json_encode($plan['values'][$parent],JSON_THROW_ON_ERROR));
                        }
                        self::store($path,$record);
                    }
                    if (!$existing->save()) { throw new RuntimeException('Statamic could not update this entry.'); }
                }
                $saved = Entry::find($existing->id());
                if (!$saved || $saved->published() !== $publish || $saved->absoluteUrl() !== $targetUrl) {
                    throw new RuntimeException('Cannot verify the updated entry.');
                }
                foreach ($plan['values'] as $handle=>$value) {
                    if ($saved->get($handle) !== $value) { throw new RuntimeException('Cannot verify the updated field.'); }
                }
                unset($record['pending'],$record['before'],$record['pending_bard'],$record['pending_markdown']);
                if ($markdown) { $record['markdown'] = $markdown; }
                foreach ($plan['bard_updates'] ?? [] as $parent=>$changes) {
                    $record['bard_digests'][$parent] = hash('sha256',json_encode($plan['values'][$parent],JSON_THROW_ON_ERROR));
                    foreach ($changes as $key=>$change) { $record['bard_targets'][$parent][$key]['hash'] = hash('sha256',$change['value']); }
                }
                $record['identity'] = $identity;
                foreach ($plan['article_fields'] ?? [] as $handle) {
                    if (array_key_exists($handle,$plan['values'])) {
                        $record['article_hashes'][$handle] = hash('sha256',json_encode($plan['values'][$handle],JSON_THROW_ON_ERROR));
                    }
                }
                $record['version'] = $delivery['version_number'];
                $record['updated'] = true;
                self::store($path,$record);
                $updated = true;
                $expectedValues = $plan['values'];
                return $existing->id();
            }
            if ($existing) {
                if ($existing->published() !== $publish || $existing->absoluteUrl() !== $targetUrl || $existing->blueprint()->handle() !== $blueprint
                    || $existing->collectionHandle() !== $collection || !$actor->can('edit',$existing)) {
                    throw new RuntimeException('The retained draft requires review.');
                }
                if (empty($record['committed'])) {
                    self::verifyFixedValues($existing,$record);
                    self::store($path,$record + ['committed'=>true]);
                }
                $updated = $record['updated'] ?? false;
                if ($updated) {
                    $plan['values'] = MarkdownBlocks::updatedValues($plan,$existing->data()->all(),$record);
                    $plan['values'] = BardFields::updatedValues($plan,$existing->data()->all(),$record);
                    $plan['values'] = ReplicatorFields::updatedValues($plan,$existing->data()->all(),$observed);
                    $expectedValues = empty($plan['group_updates']) ? $plan['values'] : GroupFields::updatedValues($plan,self::captureExample($existing),$observed);
                }
                return $existing->id();
            }
            if (!empty($record['committed'])) { throw new RuntimeException('The previously saved native draft was removed.'); }
            if (Entry::findByUri($targetUri,$locale)) { throw new RuntimeException('The destination URL is already in use.'); }
            foreach ($plan['fixed_terms'] ?? [] as $handle=>$ids) {
                $data[$handle] = NativeField::fixedTermValue($fields->get($handle),$locale,$actor,$ids);
                $candidate->set($handle,$data[$handle]);
                $record['fixed_values'][$handle] = $data[$handle];
            }
            if ($dated && $publish && $candidate->private()) { throw new RuntimeException('The entry date makes this publication private.'); }
            self::validateEntry($candidate,$slug,$publish);
            $candidate->id($record['id']);
            if (!empty($record['fixed_values'])) { self::store($path,$record); }
            if ($isolate && empty($record['isolated'])) {
                $record['isolated'] = true;
                self::store($path,$record);
            }
            if ($placement || !empty($record['isolated'])) { $candidate->published(false); }
            if (!self::saveNewEntry($candidate,$isolate)) { throw new RuntimeException('Statamic could not save this draft.'); }
            self::finishNewEntry($candidate,$placement,$targetUrl,$publish,!empty($record['isolated']));
            if (!empty($record['fixed_values'])) { self::verifyFixedValues(Entry::find($record['id']),$record); }
            self::store($path,$record + ['committed'=>true]);
            return $candidate->id();
        } finally { flock($lock,LOCK_UN); fclose($lock); if ($treeLock) { fclose($treeLock); } }
    }

    private static function finishNewEntry($entry,?array $placement,string $url,bool $publish,bool $isolated): void
    {
        if ($isolated && $entry->directDescendants()->isNotEmpty()) {
            throw new RuntimeException('Another site localization was created during delivery. Review the unpublished entries before retrying.');
        }
        if ($placement) {
            TreePlacement::finish($entry,$placement,$url,$publish);
        } elseif ($isolated) {
            if (rtrim($entry->absoluteUrl(),'/') !== rtrim($url,'/')) { throw new RuntimeException('The isolated entry changed URL.'); }
            if ($publish && !$entry->published() && !$entry->published(true)->save()) {
                throw new RuntimeException('Statamic could not publish the isolated entry.');
            }
        }
    }

    private static function verifyFixedValues($entry,array $record): void
    {
        foreach ($record['fixed_values'] ?? [] as $handle=>$value) {
            if ($entry?->get($handle) !== $value) { throw new RuntimeException('Statamic did not retain the selected terms.'); }
        }
    }
}
