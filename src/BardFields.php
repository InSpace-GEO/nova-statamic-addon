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

    /** Keep top-level positions compatible with previously synchronized Bard targets. */
    private static function blocks(array $nodes,string $prefix = ''): iterable
    {
        foreach ($nodes as $index=>$node) {
            $path = $prefix.$index;
            if (in_array($node['type'] ?? null,['bulletList','orderedList'],true)) {
                foreach ($node['content'] ?? [] as $item=>$row) {
                    if (($row['type'] ?? null) === 'listItem') {
                        yield from self::blocks($row['content'] ?? [],$path.'.'.$item.'.');
                    }
                }
            } elseif (($node['type'] ?? null) === 'blockquote') {
                foreach ($node['content'] ?? [] as $paragraph=>$child) {
                    if (($child['type'] ?? null) === 'paragraph') {
                        yield "$path.$paragraph" => [$child,'blockquote'];
                    }
                }
            } elseif (($node['type'] ?? null) === 'table') {
                foreach ($node['content'] ?? [] as $r=>$row) {
                    if (($row['type'] ?? null) !== 'tableRow') { continue; }
                    foreach ($row['content'] ?? [] as $c=>$cell) {
                        $tag = match ($cell['type'] ?? null) { 'tableHeader'=>'th','tableCell'=>'td',default=>null };
                        if (!$tag) { continue; }
                        foreach ($cell['content'] ?? [] as $p=>$paragraph) {
                            if (($paragraph['type'] ?? null) === 'paragraph') {
                                yield "$path.$r.$c.$p" => [$paragraph,$tag];
                            }
                        }
                    }
                }
            } elseif ($prefix === '' || ($node['type'] ?? null) === 'paragraph') {
                yield ($prefix === '' ? $index : $path) => [$node,$prefix === '' ? null : 'li'];
            }
        }
    }

    private static function &siblings(array &$nodes,array $path): array
    {
        $siblings = &$nodes;
        foreach ($path as $i) { $siblings = &$siblings[$i]['content']; }
        return $siblings;
    }

    private static function projectedPath(array $nodes,int|string $node): int|string
    {
        $result = [];
        foreach (explode('.',(string)$node) as $index) {
            $result[] = array_search((int)$index,array_keys($nodes),true);
            $nodes = $nodes[$index]['content'] ?? [];
        }
        return count($result) === 1 ? $result[0] : implode('.',$result);
    }

    public static function discover(string $parent,array $nodes): array
    {
        $fields = $counts = [];
        foreach (self::blocks($nodes) as $index=>[$node,$container]) {
            $type = $node['type'] ?? '';
            if (!in_array($type,['heading','paragraph'],true)) { continue; }
            $level = $node['attrs']['level'] ?? 1;
            if ($type === 'heading' && !in_array($level,[1,2,3,4,5,6],true)) { continue; }
            $tag = $type === 'paragraph' ? 'p' : 'h'.$level;
            if ($container !== null) { $type = match ($container) { 'li'=>'item','blockquote'=>'quote',default=>'cell' }; $tag = $container; }
            $number = $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            $content = $node['content'] ?? [];
            if (!is_array($content)) { continue; }
            $key = implode(':',[$parent,'bard_'.$type,$tag,$number]);
            foreach ($content as $run=>$child) {
                $text = $child['text'] ?? null;
                if (($child['type'] ?? null) !== 'text' || !is_string($text) || trim($text) === '') { continue; }
                $whole = count($content) === 1;
                $id = $whole ? $key : $key.':run:'.($run+1);
                $kind = match ($tag) { 'blockquote'=>'Quotation paragraph','li'=>'List item','th'=>'Table header','td'=>'Table cell',default=>strtoupper($tag) };
                $label = $kind.' '.$number.($whole ? '' : ' · Text '.($run+1));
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
            if (!preg_match('/^[^:]+:bard_(heading|paragraph|item|cell|quote):/',$key)) { continue; }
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
            $changedGroups = [];
            foreach ($changes as $key=>$value) {
                $dest = $fields[$key] ?? null;
                if (!$dest) { throw new RuntimeException('The captured Bard text is missing.'); }
                $node = $dest['node'];
                if (isset($dest['mark'])) {
                    $label = substr($key,0,-4);
                    if (array_key_exists($label,$changes) && ($changes[$label] === null || $changes[$label] === '')) {
                        if ($value !== null) { throw new RuntimeException('A mapped Bard URL needs its link text.'); }
                        continue;
                    }
                }
                $path = explode('.',(string)$node);
                $index = array_pop($path);
                $siblings = &self::siblings($nodes,$path);
                $block = &$siblings[$index];
                $run = $dest['run'];
                if (isset($dest['mark'])) {
                    if ($value === null) {
                        array_splice($block['content'][$run]['marks'],$dest['mark'],1);
                    } elseif (!NativeField::validUrl($value)) {
                        throw new RuntimeException('Invalid URL for a Bard link.');
                    } else {
                        $block['content'][$run]['marks'][$dest['mark']]['attrs']['href'] = $value;
                    }
                } elseif ($value === null && $dest['whole']) {
                    if (str_contains($key,':bard_cell:')) {
                        // Keep the paragraph and its cell so column spans and neighboring data stay aligned.
                        $block['content'] = [];
                        continue;
                    }
                    if (str_contains($key,':bard_item:') && $path && (int)$index === array_key_first($siblings) && count($siblings) > 1
                        && (array_values($siblings)[1]['type'] ?? '') !== 'paragraph') {
                        // A list item needs its leading paragraph when it still owns a nested list.
                        $block['content'] = [];
                        continue;
                    }
                    unset($siblings[$index]);
                    while ($path) {
                        if ($siblings) {
                            $changedGroups[implode('.',$path)] = $path;
                            break;
                        }
                        unset($changedGroups[implode('.',$path)]);
                        $empty = array_pop($path);
                        $siblings = &self::siblings($nodes,$path);
                        unset($siblings[$empty]);
                    }
                } elseif ($value === null || $value === '') {
                    unset($block['content'][$run]);
                    $changedRuns[$node] = true;
                } else {
                    $block['content'][$run]['text'] = $value;
                }
                if ($value !== null) {
                    $plan['bard_updates'][$parent][$key] = ['source'=>$source,'value'=>$value];
                }
            }
            $runPositions = [];
            foreach ($plan['bard_updates'][$parent] ?? [] as $key=>$update) {
                if ($update['value'] === '') { continue; }
                $field = $fields[$key];
                $index = $field['node'];
                $path = explode('.',(string)$index);
                $position = array_pop($path);
                $siblings = &self::siblings($nodes,$path);
                $runPositions[$index] ??= array_flip(array_keys($siblings[$position]['content']));
                $plan['bard_targets'][$parent][$key] = [
                    'source'=>$source,'node'=>self::projectedPath($nodes,$index),'run'=>$runPositions[$index][$field['run']],
                    'hash'=>hash('sha256',$update['value']),
                ];
            }
            foreach (array_keys($changedRuns) as $node) { $changedGroups[$node] = explode('.',(string)$node); }
            usort($changedGroups,static fn ($a,$b)=>count($b)<=>count($a));
            foreach ($changedGroups as $path) {
                $index = array_pop($path);
                $siblings = &self::siblings($nodes,$path);
                if (isset($siblings[$index])) { $siblings[$index]['content'] = array_values($siblings[$index]['content']); }
            }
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
                $path = explode('.',(string)$target['node']);
                $index = array_pop($path);
                $siblings = &self::siblings($nodes,$path);
                if ($kind === 'url') {
                    $siblings[$index]['content'][$target['run']]['marks'][$field['mark']]['attrs']['href'] = $change['value'];
                } else {
                    $siblings[$index]['content'][$target['run']]['text'] = $change['value'];
                }
            }
            $values[$parent] = $nodes;
        }
        return $values;
    }
}
