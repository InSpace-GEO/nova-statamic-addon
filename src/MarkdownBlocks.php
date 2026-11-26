<?php
namespace InSpace\NovaStatamic;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\MarkdownParser;
use RuntimeException;

final class MarkdownBlocks
{
    public static function discover(string $handle,string $source): array
    {
        if ($source === '' || strlen($source) > 1048576) { return []; }
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $document = (new MarkdownParser($environment))->parse($source);
        $lines = preg_split('/\r\n|\n|\r/',$source);
        $fields = $counts = [];
        foreach ($document->children() as $node) {
            if (!$node instanceof Heading && !$node instanceof Paragraph) { continue; }
            $tag = $node instanceof Heading ? 'h'.$node->getLevel() : 'p';
            $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            $child = $node->firstChild();
            if (!$child instanceof Text || $child !== $node->lastChild()) { continue; }
            $line = $node->getStartLine()-1;
            $end = $node->getEndLine()-1;
            $raw = $lines[$line];
            if (str_contains($raw,'{{') || trim($raw) === '') { continue; }
            $prefix = '';
            $suffix = '';
            if ($end !== $line) {
                if (!$node instanceof Heading || $end !== $line+1 || !preg_match('/^ {0,3}(?:=+|-+)[ \t]*$/D',$lines[$end])) { continue; }
                $prefix = substr($raw,0,strspn($raw,' '));
            } elseif ($node instanceof Heading) {
                if (!preg_match('/^( {0,3}#{1,6}[ \t]+)/',$raw,$match)) { continue; }
                $prefix = $match[1];
                if (preg_match('/[ \t]+#+[ \t]*$/D',substr($raw,strlen($prefix)),$closing)) { $suffix = $closing[0]; }
            }
            $id = $handle.':'.($tag === 'p' ? 'paragraph' : 'heading').':'.$tag.':'.$counts[$tag];
            $fields[$id] = ['tag'=>$tag,'text'=>$child->getLiteral(),'line'=>$line,'end'=>$end,'prefix'=>$prefix,'suffix'=>$suffix];
        }
        return $fields;
    }

    /** Resolve block writes against the synchronized source before changing any line positions. */
    public static function expand(array $plan): array
    {
        $groups = [];
        foreach ($plan['values'] + array_fill_keys($plan['omit_on_create'],null) as $key=>$value) {
            if (!str_contains($key,':')) { continue; }
            [$handle] = explode(':',$key,2);
            $groups[$handle][$key] = $value;
            unset($plan['values'][$key]);
        }
        if (!$groups) { return $plan; }
        $plan['omit_on_create'] = array_values(array_filter($plan['omit_on_create'],fn ($key)=>!str_contains($key,':')));
        foreach ($groups as $handle=>$changes) {
            $source = $plan['example'][$handle] ?? null;
            if (!is_string($source)) { throw new RuntimeException('The synchronized Markdown source is unavailable.'); }
            $blocks = self::discover($handle,$source);
            $design = hash('sha256',$source);
            $lines = preg_split('/(\r\n|\r|\n)/',$source,-1,PREG_SPLIT_DELIM_CAPTURE);
            foreach ($changes as $key=>$value) {
                if (!isset($blocks[$key])) { throw new RuntimeException('A synchronized Markdown block is missing.'); }
                $block = $blocks[$key];
                $index = $block['line']*2;
                if ($value === null) {
                    $lines[$index] = '';
                    $lines[$block['end']*2] = '';
                    continue;
                }
                if (preg_match('/[\x00-\x1f\x7f]/',$value)) { throw new RuntimeException('A Markdown block needs a single line of text.'); }
                if ($block['end'] !== $block['line'] && $value === '') { throw new RuntimeException('An underlined Markdown heading needs a nonempty replacement.'); }
                $literal = preg_replace_callback('/^[ ]|[ ]$|[!-\/:-@\[-`{-~]/',fn ($m)=>'&#'.ord($m[0]).';',$value);
                $lines[$index] = $block['prefix'].$literal.$block['suffix'];
                $plan['markdown_updates'][$handle][$key] = ['design'=>$design,'tag'=>$block['tag'],'literal'=>$literal];
                $plan['markdown_targets'][$handle][$key] = ['design'=>$design,'tag'=>$block['tag'],
                    'hash'=>hash('sha256',$lines[$index]),'line'=>$block['line']];
            }
            $plan['values'][$handle] = implode('',$lines);
            if (!empty($plan['markdown_targets'][$handle])) {
                $plan['markdown_targets'][$handle] = self::trackLines($plan['markdown_targets'][$handle],$lines,hash('sha256',$plan['values'][$handle]));
            }
            $plan['markdown_fields'][] = $handle;
        }
        return $plan;
    }

    /** Resolve all targets against one snapshot before replacing any original lines. */
    public static function updatedValues(array $plan,array $current,array $record,?array &$checkpoint = null): array
    {
        $values = $plan['values'];
        $checkpoint = $record['markdown'] ?? [];
        foreach ($plan['markdown_fields'] ?? [] as $handle) {
            unset($values[$handle]);
            $updates = $plan['markdown_updates'][$handle] ?? [];
            if (!$updates) { continue; }
            $source = $current[$handle] ?? null;
            if (!is_string($source)) { throw new RuntimeException('The destination Markdown document is unavailable.'); }
            $digest = hash('sha256',$source);
            $saved = $checkpoint[$handle] ?? [];
            if (isset($record['pending']) && ($record['pending_markdown'][$handle]['digest'] ?? null) === $digest) {
                $saved = $record['pending_markdown'][$handle];
            }
            $lines = preg_split('/(\r\n|\r|\n)/',$source,-1,PREG_SPLIT_DELIM_CAPTURE);
            $matches = [];
            foreach (self::discover($handle,$source) as $block) {
                $hash = hash('sha256',$lines[2*$block['line']]);
                $matches[$block['tag']][$hash][$block['line']] = $block;
            }
            foreach ($updates as $key=>$update) {
                $target = $saved['targets'][$key] ?? null;
                if (!$target || $target['design'] !== $update['design'] || $update['literal'] === '') {
                    throw new RuntimeException('The Markdown block has no matching saved mapping or needs a nonempty replacement.');
                }
                $candidates = $matches[$target['tag']][$target['hash']] ?? [];
                $block = $target['digest'] === $digest
                    ? ($candidates[$target['line']] ?? null)
                    : (!empty($target['unique']) && count($candidates) === 1 ? reset($candidates) : null);
                if (!$block) { throw new RuntimeException('The mapped Markdown block moved, changed or became ambiguous.'); }
                $lines[2*$block['line']] = $block['prefix'].$update['literal'].$block['suffix'];
                $saved['targets'][$key]['line'] = $block['line'];
                $saved['targets'][$key]['hash'] = hash('sha256',$lines[2*$block['line']]);
            }
            $values[$handle] = implode('',$lines);
            $saved['digest'] = hash('sha256',$values[$handle]);
            $tracked = self::trackLines(array_intersect_key($saved['targets'],$updates),$lines,$saved['digest']);
            $saved['targets'] = $tracked + $saved['targets'];
            $checkpoint[$handle] = $saved;
        }
        return $values;
    }

    private static function trackLines(array $targets,array $lines,string $digest): array
    {
        $counts = array_fill_keys(array_column($targets,'hash'),0);
        for ($index=0;$index<count($lines);$index+=2) {
            $hash = hash('sha256',$lines[$index]);
            if (isset($counts[$hash])) { ++$counts[$hash]; }
        }
        foreach ($targets as &$target) {
            $target['unique'] = $counts[$target['hash']] === 1;
            $target['digest'] = $digest;
        }
        return $targets;
    }
}
