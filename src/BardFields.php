<?php
namespace InSpace\NovaStatamic;

use RuntimeException;

final class BardFields
{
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
                $fields[$id] = ['node'=>$index,'run'=>$run,'whole'=>$whole,'text'=>$text,'label'=>$label.' · '.mb_strimwidth(trim($text),0,60,'…')];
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
            $changedRuns = [];
            foreach ($changes as $key=>$value) {
                $dest = $fields[$key] ?? null;
                if (!$dest) { throw new RuntimeException('The captured Bard text is missing.'); }
                $node = $dest['node'];
                $run = $dest['run'];
                if ($value === null && $dest['whole']) {
                    unset($nodes[$node]);
                } elseif ($value === null || $value === '') {
                    unset($nodes[$node]['content'][$run]);
                    $changedRuns[$node] = true;
                } else {
                    $nodes[$node]['content'][$run]['text'] = $value;
                }
            }
            foreach (array_keys($changedRuns) as $node) { $nodes[$node]['content'] = array_values($nodes[$node]['content']); }
            $plan['values'][$parent] = array_values($nodes);
            $plan['bard_fields'][] = $parent;
            $plan['omit_on_create'] = array_values(array_diff($plan['omit_on_create'],array_keys($changes)));
        }
        return $plan;
    }
}
