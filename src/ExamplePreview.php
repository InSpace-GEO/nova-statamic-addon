<?php
namespace InSpace\NovaStatamic;

use Statamic\Contracts\Entries\Entry;

final class ExamplePreview
{
    public static function url(Entry $entry): ?string
    {
        if (!$entry->uri()) { return null; }
        return $entry->status() === 'published' ? $entry->absoluteUrl() : cp_route('nova.example-preview',['id'=>$entry->id()]);
    }
}
