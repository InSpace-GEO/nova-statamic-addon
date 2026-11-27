<?php
namespace InSpace\NovaStatamic;

use Illuminate\Support\Collection;
use RuntimeException;
use Statamic\Fields\Field;

final class GroupFields
{
    public static function discover(Field $field,mixed $data,bool $preview = false,?string $prefix = null,?string $label = null): array
    {
        $prefix ??= $field->handle().':group';
        $label ??= $field->display();
        $result = [];
        foreach ($field->fieldtype()->fields()->all() as $child) {
            $name = $child->handle();
            $key = $prefix.':'.$name;
            $display = $label.' · '.$child->display();
            $value = is_array($data) ? ($data[$name] ?? null) : null;
            if ($child->type() === 'group') {
                $result += self::discover($child,$value,$preview,$key,$display);
            } elseif ($type = NativeField::valueType($child)) {
                if ($preview && $type === 'url' && is_string($value) && $value !== '') {
                    $value = (string)$child->fieldtype()->augment($value);
                }
                $result[$key] = ['type'=>$type,'optional'=>!$child->isRequired(),'label'=>$display,
                    'characterLimit'=>NativeField::characterLimit($child),'sample'=>is_string($value) ? $value : ''];
            }
        }
        return $result;
    }

    /** Preserve siblings and record only the addressed values for interrupted-write recovery. */
    private static function merge(mixed $data,array $changes,array &$observed): array
    {
        $data ??= [];
        if (!is_array($data) || ($data && array_is_list($data))) { throw new RuntimeException('The Group contains incompatible stored data.'); }
        foreach ($changes as $key=>$value) {
            $path = array_slice(explode(':',$key),2);
            $leaf = array_pop($path);
            $branch = &$data;
            foreach ($path as $part) {
                if ($value === null && !isset($branch[$part])) { continue 2; }
                $branch[$part] ??= [];
                if (!is_array($branch[$part]) || ($branch[$part] && array_is_list($branch[$part]))) {
                    throw new RuntimeException('A nested Group contains incompatible stored data.');
                }
                $branch = &$branch[$part];
            }
            $observed[$key] = array_intersect_key($branch,[$leaf=>true]);
            if ($value === null) { unset($branch[$leaf]); } else { $branch[$leaf] = $value; }
            unset($branch);
        }
        return $data;
    }

    public static function expand(array $plan,Collection $fields,array $example): array
    {
        $groups = [];
        foreach ($plan['values'] + array_fill_keys($plan['omit_on_create'],null) as $key=>$value) {
            if ((explode(':',$key,3)[1] ?? null) !== 'group') { continue; }
            $parent = explode(':',$key,2)[0];
            $groups[$parent][$key] = $value;
            unset($plan['values'][$key]);
        }
        foreach ($groups as $parent=>$changes) {
            $field = $fields->get($parent);
            if ($field?->type() !== 'group') { throw new RuntimeException('The mapped Group no longer exists.'); }
            $data = $example[$parent] ?? null;
            $destinations = self::discover($field,$data);
            foreach ($changes as $key=>$value) {
                $dest = $destinations[$key] ?? null;
                $expected = in_array($key,$plan['url_fields'] ?? [],true) ? 'url' : 'text';
                if (!$dest || ($value === null ? !$dest['optional'] : $dest['type'] !== $expected)
                    || ($value !== null && $expected === 'url' && !NativeField::validUrl($value))) {
                    throw new RuntimeException('A mapped Group field changed or cannot accept this value.');
                }
            }
            $ignored = [];
            $plan['values'][$parent] = self::merge($data,$changes,$ignored);
            $plan['group_updates'][$parent] = array_filter($changes,static fn ($value)=>$value !== null);
            $plan['omit_on_create'] = array_values(array_diff($plan['omit_on_create'],array_keys($changes)));
        }
        return $plan;
    }

    public static function updatedValues(array $plan,array $current,array &$observed): array
    {
        $values = $plan['values'];
        foreach ($plan['group_updates'] as $parent=>$changes) {
            unset($values[$parent],$observed[$parent]);
            if (!$changes) { continue; }
            $before = [];
            $values[$parent] = self::merge($current[$parent] ?? null,$changes,$before);
            $observed[$parent] = $before;
        }
        return $values;
    }
}
