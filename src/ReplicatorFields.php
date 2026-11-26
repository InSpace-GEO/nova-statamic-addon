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
        $fieldtype = $parent->fieldtype();
        $grid = $parent->type() === 'grid';
        $sets = $grid ? [] : $fieldtype->flattenedSetsConfig();
        $idHandle = config('statamic.system.row_id_handle','id');
        foreach ($rows as $index=>$row) {
            if (!is_array($row)) { continue; }
            $set = $grid ? 'row' : ($row['type'] ?? null);
            if (!$grid && (!is_string($set) || !isset($sets[$set]) || ($row['enabled'] ?? true) === false)) { continue; }
            $number = $counts[$set] = ($counts[$set] ?? 0) + 1;
            $children = $grid ? $fieldtype->fields($index) : $fieldtype->fields($set,$index);
            foreach ($children->all() as $child) {
                $handle = $child->handle();
                $type = NativeField::valueType($child);
                if (!$type || in_array($handle,[$idHandle,'id','_id'],true) || (!$grid && in_array($handle,['type','enabled'],true))) { continue; }
                $key = implode(':',[$parent->handle(),$grid ? 'grid' : 'set',$set,$number,$handle]);
                $sample = $row[$handle] ?? null;
                if ($preview && $type === 'url' && is_string($sample) && $sample !== '') {
                    $sample = (string)$child->fieldtype()->augment($sample);
                }
                $result[$key] = ['index'=>$index,'handle'=>$handle,'type'=>$type,'optional'=>!$child->isRequired(),
                    'characterLimit'=>$preview ? NativeField::characterLimit($child) : null,
                    'sample'=>is_string($sample) ? $sample : '',
                    'label'=>$parent->display().' · '.($grid ? 'Row' : ($sets[$set]['display'] ?? $set)).' '.$number.' · '.$child->display()];
            }
        }
        return $result;
    }

    public static function expand(array $plan): array
    {
        $groups = [];
        foreach ($plan['values'] + array_fill_keys($plan['omit_on_create'],null) as $key=>$value) {
            if (!preg_match('/^[^:]+:(set|grid):/',$key)) { continue; }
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
            if (!in_array($field?->type(),['grid','replicator'],true) || !is_array($rows)) { throw new RuntimeException('The synchronized repeated field is unavailable.'); }
            $destinations = self::discover($field,$rows);
            $idHandle = config('statamic.system.row_id_handle','id');
            $ids = array_count_values(array_filter(array_column($rows,$idHandle),'is_string'));
            foreach ($changes as $key=>$value) {
                $dest = $destinations[$key] ?? null;
                if (!$dest || ($value === null && !$dest['optional'])) { throw new RuntimeException('The repeated field changed or cannot be omitted.'); }
                if ($value === null) { unset($rows[$dest['index']][$dest['handle']]); continue; }
                $expected = in_array($key,$plan['url_fields'] ?? [],true) ? 'url' : 'text';
                if ($dest['type'] !== $expected) { throw new RuntimeException('The repeated field type changed after sync.'); }
                $row = $rows[$dest['index']];
                $plan['replicator_updates'][$parent][] = [
                    'id'=>is_string($row[$idHandle] ?? null) && $ids[$row[$idHandle]] === 1 ? $row[$idHandle] : null,
                    'set'=>$field->type() === 'grid' ? null : $row['type'],'handle'=>$dest['handle'],'value'=>$value,
                ];
                $rows[$dest['index']][$dest['handle']] = $value;
            }
            $plan['values'][$parent] = $rows;
            $plan['replicator_fields'][] = $parent;
            $plan['repeated_types'][$parent] = $field->type();
        }
        $plan['omit_on_create'] = array_values(array_filter($plan['omit_on_create'],fn ($key)=>!preg_match('/^[^:]+:(set|grid):/',$key)));
        return $plan;
    }

    /** Apply mapped children to current native rows. Create-only omissions have no effect here. */
    public static function updatedValues(array $plan,array $current,?array &$observed = null): array
    {
        $values = $plan['values'];
        $observed = array_intersect_key($current,$values);
        foreach ($plan['replicator_fields'] ?? [] as $parent) {
            unset($values[$parent],$observed[$parent]);
            $updates = $plan['replicator_updates'][$parent] ?? [];
            if (!$updates) { continue; }
            $rows = $current[$parent] ?? null;
            if (!is_array($rows)) { throw new RuntimeException('The destination repeated field is unavailable.'); }
            $indices = [];
            $idHandle = config('statamic.system.row_id_handle','id');
            foreach ($rows as $index=>$row) {
                if (is_string($row[$idHandle] ?? null)) { $indices[$row[$idHandle]][] = $index; }
            }
            foreach ($updates as $update) {
                $id = $update['id'];
                if (!is_string($id) || $id === '' || count($indices[$id] ?? []) !== 1) {
                    if ($update['set'] === null) { throw new RuntimeException('The mapped Grid row has no unique native ID.'); }
                    throw new RuntimeException('The mapped Replicator block has no unique native ID.');
                }
                $index = $indices[$id][0];
                if ($update['set'] !== null && (($rows[$index]['type'] ?? null) !== $update['set'] || ($rows[$index]['enabled'] ?? true) === false)) {
                    throw new RuntimeException('The mapped Replicator block changed type or is disabled.');
                }
                // Recovery checks just the addressed leaf, so an unrelated editorial move can survive a retry.
                $observed[$parent][$id][$update['handle']] = array_intersect_key($rows[$index],[$update['handle']=>true]);
                $rows[$index][$update['handle']] = $update['value'];
            }
            $values[$parent] = $rows;
        }
        return $values;
    }
}
