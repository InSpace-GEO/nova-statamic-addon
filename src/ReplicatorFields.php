<?php
namespace InSpace\NovaStatamic;

use RuntimeException;
use Statamic\Facades\Entry;
use Statamic\Fields\Field;

final class ReplicatorFields
{
    public static function discover(Field $parent, array $rows, bool $preview = false): array
    {
        $result = $counts = [];
        $replicator = $parent->fieldtype();
        $sets = $replicator->flattenedSetsConfig();
        foreach ($rows as $index=>$row) {
            $set = $row['type'] ?? null;
            if (!is_string($set) || !isset($sets[$set]) || ($row['enabled'] ?? true) === false) { continue; }
            $number = $counts[$set] = ($counts[$set] ?? 0) + 1;
            foreach ($replicator->fields($set,$index)->all() as $child) {
                $handle = $child->handle();
                $type = NativeField::valueType($child);
                if (!$type || in_array($handle,['type','id','_id','enabled'],true)) { continue; }
                $key = implode(':',[$parent->handle(),'set',$set,$number,$handle]);
                $sample = $row[$handle] ?? null;
                if ($preview && $type === 'url' && is_string($sample) && $sample !== '') {
                    $sample = (string)$child->fieldtype()->augment($sample);
                }
                $result[$key] = ['index'=>$index,'handle'=>$handle,'type'=>$type,'optional'=>!$child->isRequired(),
                    'sample'=>is_string($sample) ? $sample : '',
                    'label'=>$parent->display().' · '.($sets[$set]['display'] ?? $set).' '.$number.' · '.$child->display()];
            }
        }
        return $result;
    }

    public static function expand(array $plan): array
    {
        $groups = [];
        foreach ($plan['values'] + array_fill_keys($plan['omit_on_create'],null) as $key=>$value) {
            if (!str_contains($key,':set:')) { continue; }
            [$parent] = explode(':',$key,2);
            $groups[$parent][$key] = $value;
            unset($plan['values'][$key]);
        }
        if (!$groups) { return $plan; }
        [$locale,$collection,$blueprint] = $plan['scope'];
        $entry = Entry::make()->collection($collection)->blueprint($blueprint)->locale($locale)->data($plan['example'] ?? []);
        $fields = $entry->blueprint()->fields()->all();
        foreach ($groups as $parent=>$changes) {
            $rows = $plan['example'][$parent] ?? null;
            $field = $fields->get($parent);
            if ($field?->type() !== 'replicator' || !is_array($rows)) { throw new RuntimeException('The synchronized Replicator field is unavailable.'); }
            $destinations = self::discover($field,$rows);
            foreach ($changes as $key=>$value) {
                $dest = $destinations[$key] ?? null;
                if (!$dest || ($value === null && !$dest['optional'])) { throw new RuntimeException('The repeated field changed or cannot be omitted.'); }
                if ($value === null) { unset($rows[$dest['index']][$dest['handle']]); continue; }
                $expected = in_array($key,$plan['url_fields'] ?? [],true) ? 'url' : 'text';
                if ($dest['type'] !== $expected) { throw new RuntimeException('The repeated field type changed after sync.'); }
                $rows[$dest['index']][$dest['handle']] = $value;
            }
            $plan['values'][$parent] = $rows;
            $plan['replicator_fields'][] = $parent;
        }
        $plan['omit_on_create'] = array_values(array_filter($plan['omit_on_create'],fn ($key)=>!str_contains($key,':set:')));
        return $plan;
    }
}
