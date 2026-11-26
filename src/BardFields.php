<?php
namespace InSpace\NovaStatamic;

use RuntimeException;

final class BardFields
{
    private static function linkMark(array $child): ?int
    {
        $found = null;
        foreach ($child['marks'] ?? [] as $index=>$mark) {
            if (($mark['type'] ?? '') !== 'link') { continue; }
            if ($found !== null || !is_int($index)) { return null; }
            $found = $index;
        }
        return $found;
    }

    public static function discover(string $parent,array $nodes): array
    {
        $fields = $counts = [];
        foreach ($nodes as $index=>$node) {
            $type = $node['type'] ?? '';
            if (!in_array($type,['heading','paragraph'],true)) { continue; }
            $level = $node['attrs']['level'] ?? 1;
            if ($type === 'heading' && !in_array($level,[1,2,3,4,5,6],true)) { continue; }
            $tag = $type === 'paragraph' ? 'p' : 'h'.$level;
            $number = $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            $content = $node['content'] ?? [];
            if (!is_array($content)) { continue; }
            $key = implode(':',[$parent,'bard_'.$type,$tag,$number]);
            foreach ($content as $run=>$child) {
                $text = $child['text'] ?? null;
                if (($child['type'] ?? null) !== 'text' || !is_string($text) || trim($text) === '') { continue; }
                $whole = count($content) === 1;
                $id = $whole ? $key : $key.':run:'.($run+1);
                $label = strtoupper($tag).' '.$number.($whole ? '' : ' · Text '.($run+1));
                $fields[$id] = ['node'=>$index,'run'=>$run,'whole'=>$whole,'text'=>$text,'structuralLabel'=>$label,'label'=>$label.' · '.mb_strimwidth(trim($text),0,60,'…')];
                $mark = self::linkMark($child);
                $href = $child['marks'][$mark]['attrs']['href'] ?? null;
                if ($mark === null || !is_string($href) || !(NativeField::validUrl($href)
                    || (str_starts_with($href,'/') && !str_starts_with($href,'//') && !preg_match('~[\x00-\x20\x7f{}<>"\x5c]~',$href)))) { continue; }
                // Adjacent runs with one link can render as one anchor with mixed formatting.
                foreach ([$run-1,$run+1] as $neighbor) {
                    $other = $content[$neighbor] ?? [];
                    if (($other['marks'][self::linkMark($other)]['attrs']['href'] ?? null) === $href) { continue 2; }
                }
                $fields[$id.':url'] = ['node'=>$index,'run'=>$run,'mark'=>$mark,'text'=>$href,
                    'structuralLabel'=>$label.' · Link URL','label'=>$label.' · Link URL · '.mb_strimwidth(trim($text),0,60,'…')];
            }
        }
        return $fields;
    }

    public static function expand(array $plan): array
    {
        $groups = [];
        foreach ($plan['values'] + array_fill_keys($plan['omit_on_create'],null) as $key=>$value) {
            if (!preg_match('/^[^:]+:bard_(heading|paragraph):/',$key)) { continue; }
            [$parent] = explode(':',$key,2);
            $groups[$parent][$key] = $value;
            unset($plan['values'][$key]);
        }
        foreach ($groups as $parent=>$changes) {
            $nodes = $plan['example'][$parent] ?? null;
            if (!is_array($nodes)) { throw new RuntimeException('The captured Bard document is unavailable.'); }
            $fields = self::discover($parent,$nodes);
            $source = hash('sha256',json_encode($nodes,JSON_THROW_ON_ERROR));
            $changedRuns = [];
            foreach ($changes as $key=>$value) {
                $dest = $fields[$key] ?? null;
                if (!$dest) { throw new RuntimeException('The captured Bard text is missing.'); }
                $node = $dest['node'];
                $run = $dest['run'];
                if (isset($dest['mark'])) {
                    $label = substr($key,0,-4);
                    if (array_key_exists($label,$changes) && ($changes[$label] === null || $changes[$label] === '')) {
                        if ($value !== null) { throw new RuntimeException('A mapped Bard URL needs its link text.'); }
                        continue;
                    }
                    if ($value === null) {
                        array_splice($nodes[$node]['content'][$run]['marks'],$dest['mark'],1);
                    } elseif (!NativeField::validUrl($value)) {
                        throw new RuntimeException('Invalid URL for a Bard link.');
                    } else {
                        $nodes[$node]['content'][$run]['marks'][$dest['mark']]['attrs']['href'] = $value;
                    }
                } elseif ($value === null && $dest['whole']) {
                    unset($nodes[$node]);
                } elseif ($value === null || $value === '') {
                    unset($nodes[$node]['content'][$run]);
                    $changedRuns[$node] = true;
                } else {
                    $nodes[$node]['content'][$run]['text'] = $value;
                }
                if ($value !== null) {
                    $plan['bard_updates'][$parent][$key] = ['source'=>$source,'value'=>$value];
                }
            }
            $positions = array_flip(array_keys($nodes));
            $runPositions = [];
            foreach ($plan['bard_updates'][$parent] ?? [] as $key=>$update) {
                if ($update['value'] === '') { continue; }
                $field = $fields[$key];
                $index = $field['node'];
                $runPositions[$index] ??= array_flip(array_keys($nodes[$index]['content']));
                $plan['bard_targets'][$parent][$key] = [
                    'source'=>$source,'node'=>$positions[$index],'run'=>$runPositions[$index][$field['run']],
                    'hash'=>hash('sha256',$update['value']),
                ];
            }
            foreach (array_keys($changedRuns) as $node) { $nodes[$node]['content'] = array_values($nodes[$node]['content']); }
            $plan['values'][$parent] = array_values($nodes);
            $plan['bard_fields'][] = $parent;
            $plan['omit_on_create'] = array_values(array_diff($plan['omit_on_create'],array_keys($changes)));
        }
        return $plan;
    }

    /** Address the previously written native run and leave surrounding nodes and inline marks as authored. */
    public static function updatedValues(array $plan,array $current,array $record): array
    {
        $values = $plan['values'];
        foreach ($plan['bard_fields'] ?? [] as $parent) {
            unset($values[$parent]);
            $changes = $plan['bard_updates'][$parent] ?? [];
            if (!$changes) { continue; }
            $nodes = $current[$parent] ?? null;
            if (!is_array($nodes)) { throw new RuntimeException('The destination Bard document is unavailable.'); }
            $digest = hash('sha256',json_encode($nodes,JSON_THROW_ON_ERROR));
            $applied = isset($record['pending']) && ($record['pending_bard'][$parent] ?? null) === $digest;
            $unchanged = $applied || ($record['bard_digests'][$parent] ?? null) === $digest;
            $matches = [];
            $currentFields = [];
            foreach (self::discover($parent,$nodes) as $id=>$field) {
                $tag = explode(':',$id)[2];
                $kind = isset($field['mark']) ? 'url' : 'text';
                $currentFields[$tag][$field['node']][$field['run']][$kind] = $field;
                $hash = hash('sha256',$field['text']);
                $matches[$tag][$kind][$hash] = ($matches[$tag][$kind][$hash] ?? 0) + 1;
            }
            foreach ($changes as $key=>$change) {
                $target = $record['bard_targets'][$parent][$key] ?? null;
                if (!$target || $target['source'] !== $change['source'] || $change['value'] === '') {
                    throw new RuntimeException('The Bard target is unavailable or cannot retain an empty text run.');
                }
                $tag = explode(':',$key)[2];
                $kind = str_ends_with($key,':url') ? 'url' : 'text';
                $field = $currentFields[$tag][$target['node']][$target['run']][$kind] ?? null;
                if (!$field && $unchanged && $kind === 'text') {
                    $run = $current[$parent][$target['node']]['content'][$target['run']] ?? [];
                    if (($run['type'] ?? null) === 'text' && is_string($run['text'] ?? null)) { $field = $run; }
                }
                if (!$field || (!$unchanged && $matches[$tag][$kind][hash('sha256',$field['text'])] !== 1)
                    || (hash('sha256',$field['text']) !== $target['hash'] && !($applied && $field['text'] === $change['value']))) {
                    throw new RuntimeException('The mapped Bard text moved or changed and requires review.');
                }
                if ($kind === 'url') {
                    $nodes[$target['node']]['content'][$target['run']]['marks'][$field['mark']]['attrs']['href'] = $change['value'];
                } else {
                    $nodes[$target['node']]['content'][$target['run']]['text'] = $change['value'];
                }
            }
            $values[$parent] = $nodes;
        }
        return $values;
    }
}
