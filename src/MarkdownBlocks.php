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
            if (!$child instanceof Text || $child !== $node->lastChild() || $node->getStartLine() !== $node->getEndLine()) { continue; }
            $line = $node->getStartLine()-1;
            $raw = $lines[$line];
            if (str_contains($raw,'{{') || trim($raw) === '') { continue; }
            $prefix = '';
            if ($node instanceof Heading) {
                if (!preg_match('/^( {0,3}#{1,6}[ \t]+)/',$raw,$match)) { continue; }
                $prefix = $match[1];
            }
            $id = $handle.':'.($tag === 'p' ? 'paragraph' : 'heading').':'.$tag.':'.$counts[$tag];
            $fields[$id] = ['tag'=>$tag,'text'=>$child->getLiteral(),'line'=>$line,'prefix'=>$prefix];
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
            $lines = preg_split('/(\r\n|\r|\n)/',$source,-1,PREG_SPLIT_DELIM_CAPTURE);
            foreach ($changes as $key=>$value) {
                if (!isset($blocks[$key])) { throw new RuntimeException('A synchronized Markdown block is missing.'); }
                $block = $blocks[$key];
                $index = $block['line']*2;
                if ($value === null) {
                    $lines[$index] = '';
                    continue;
                }
                if (preg_match('/[\x00-\x1f\x7f]/',$value)) { throw new RuntimeException('A Markdown block needs a single line of text.'); }
                $literal = preg_replace_callback('/^[ ]|[ ]$|[!-\/:-@\[-`{-~]/',fn ($m)=>'&#'.ord($m[0]).';',$value);
                $lines[$index] = $block['prefix'].$literal;
            }
            $plan['values'][$handle] = implode('',$lines);
            $plan['markdown_fields'][] = $handle;
        }
        return $plan;
    }
}
