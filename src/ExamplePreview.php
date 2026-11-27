<?php
namespace InSpace\NovaStatamic;

use Statamic\Contracts\Entries\Entry;

final class ExamplePreview
{
    public static function option(Entry $entry): array
    {
        return ['id'=>$entry->id(),'title'=>$entry->value('title') ?: $entry->slug(),
            'uri'=>$entry->uri(),'url'=>self::url($entry),'site'=>$entry->locale()];
    }

    public static function labels(array $options, bool $showSite, bool $showPaths = false): array
    {
        foreach ($options as &$option) {
            $option['label'] = $option['title'].($showSite ? ' ('.$option['site'].')' : '');
        }
        unset($option);
        $titles = array_count_values(array_column($options,'label'));
        foreach ($options as &$option) {
            if (($showPaths || $titles[$option['label']] > 1) && $option['uri']) {
                $option['label'] .= ' · '.$option['uri'];
            }
        }
        unset($option);
        $labels = array_count_values(array_column($options,'label'));
        foreach ($options as &$option) {
            if ($labels[$option['label']] > 1) { $option['label'] .= ' · #'.$option['id']; }
        }
        return $options;
    }

    public static function url(Entry $entry): ?string
    {
        if (!$entry->uri()) { return null; }
        return $entry->status() === 'published' ? $entry->absoluteUrl() : cp_route('nova.example-preview',['id'=>$entry->id()]);
    }
}
