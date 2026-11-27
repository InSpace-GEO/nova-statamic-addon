<?php
namespace InSpace\NovaStatamic;

use RuntimeException;
use Statamic\Contracts\Routing\UrlBuilder;
use Statamic\Facades\Blink;
use Statamic\Facades\Entry;

final class TreePlacement
{
    public static function resolve($entry,string $url,$actor): array
    {
        $structure = $entry->structure();
        $collection = $entry->collection();
        $route = $entry->route() ?? '';
        $mountEntry = $collection->mount();
        $mount = $mountEntry?->in($entry->locale());
        $mounted = $mount && str_contains($route,'mount') && str_contains($route,'parent_uri') && str_contains($route,'slug');
        if (($mountEntry ? !$mounted : trim($route,'/') !== '{parent_uri}/{slug}')
            || ($collection->propagate() && $collection->sites()->count() > 1)) {
            throw new RuntimeException('This structured collection needs a different route or propagation policy.');
        }
        $base = rtrim($entry->site()->absoluteUrl(),'/').'/';
        if (!str_starts_with($url,$base)) { throw new RuntimeException('The destination is outside the selected site.'); }
        $uri = '/'.substr($url,strlen($base));
        $parentUri = dirname($uri);
        $structure->flushCache($entry->locale());
        $tree = $structure->in($entry->locale());
        if (!$tree || ($structure->expectsRoot() && (!$tree->parent()?->entry() || $tree->parent()->id() !== ($tree->fileData()['tree'][0]['entry'] ?? null)))) {
            throw new RuntimeException('The selected Pages tree needs a root entry.');
        }
        $parent = null;
        $topLevel = $parentUri === '/';
        if ($mounted) {
            $mountUrl = $mount->absoluteUrl();
            if (!$mountUrl || !$mount->uri() || !str_starts_with($url,rtrim($mountUrl,'/').'/') || !$actor->can('view',$mount)) {
                throw new RuntimeException('The destination is outside the accessible collection mount.');
            }
            $buildUri = fn ($parentUri, $depth) => '/'.trim(app(UrlBuilder::class)->content($entry)->merge([
                'parent_uri'=>$parentUri, 'depth'=>$depth, 'is_root'=>false,
            ])->build($route),'/');
            $topLevel = $buildUri('',1) === $uri;
        }
        if (!$topLevel) {
            $parentEntry = Entry::findByUri($parentUri,$entry->locale());
            $parent = $parentEntry?->page();
            if (!$parent || $parentEntry->collectionHandle() !== $collection->handle() || $parentEntry->locale() !== $entry->locale()
                || ($mounted && $buildUri($parentEntry->uri(),$parent->depth()+1) !== $uri)
                || rtrim($parentEntry->absoluteUrl(),'/').'/'.$entry->slug() !== $url || !$actor->can('view',$parentEntry)) {
                throw new RuntimeException('The destination parent is missing or inaccessible in this Pages tree.');
            }
        }
        if ($structure->maxDepth() && ($parent ? $parent->depth()+1 : 1) > $structure->maxDepth()) {
            throw new RuntimeException('The destination exceeds the maximum depth of the Pages tree.');
        }
        return ['uri'=>$uri,'parent'=>$parent?->id()];
    }

    public static function finish($entry,array $placement,string $url,bool $publish): void
    {
        $structure = $entry->structure();
        $structure->flushCache($entry->locale());
        $tree = $structure->in($entry->locale());
        $id = $entry->id();
        $occupant = Entry::findByUri($placement['uri'],$entry->locale());
        if ($occupant && $occupant->id() !== $id) { throw new DestinationOccupied('The destination URL is already in use.'); }
        // The computed tree includes orphan entries at the top level. Inspect the saved branches before appending.
        $parents = [];
        $walk = static function ($branches,$parent) use (&$walk,&$parents) {
            foreach ($branches as $branch) {
                $parents[$branch['entry']] = $parent;
                $walk($branch['children'] ?? [],$branch['entry']);
            }
        };
        $walk($tree->fileData()['tree'],null);
        if (array_key_exists($id,$parents)) {
            if ($parents[$id] !== $placement['parent']) { throw new RuntimeException('The saved page has moved to another parent.'); }
        } else {
            if ($entry->published()) { throw new RuntimeException('The page was published before its placement was confirmed.'); }
            // Statamic can expose an existing top-level parent before its branch is explicitly stored.
            $before = $tree->fileData()['tree'];
            foreach ($tree->tree() as $branch) {
                if ($branch['entry'] !== $id && !array_key_exists($branch['entry'],$parents)) {
                    $tree->appendTo(null,$branch);
                }
            }
            if (!$tree->appendTo($placement['parent'],$entry)->save()) {
                $tree->tree($before)->flushCache();
                throw new RuntimeException('Statamic could not place the draft in the Pages tree.');
            }
        }
        Blink::store('entry-uris')->forget($id);
        Blink::store('structure-uris')->forget($id);
        $structure->flushCache($entry->locale());
        if (rtrim($entry->absoluteUrl(),'/') !== $url || Entry::findByUri($placement['uri'],$entry->locale())?->id() !== $id) {
            throw new RuntimeException('The Pages tree did not retain the requested URL.');
        }
        if ($publish && !$entry->published() && !$entry->published(true)->save()) {
            throw new RuntimeException('Statamic could not publish the placed page.');
        }
    }
}
