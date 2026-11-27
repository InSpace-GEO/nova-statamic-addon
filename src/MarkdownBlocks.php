<?php
namespace InSpace\NovaStatamic;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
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
            if ($node instanceof ListBlock) {
                foreach ($node->iterator() as $item) {
                    if (!$item instanceof ListItem) { continue; }
                    $paragraph = $item->firstChild();
                    if (!$paragraph instanceof Paragraph || $paragraph !== $item->lastChild()
                        || $paragraph->getStartLine() !== $paragraph->getEndLine() || $item->getStartLine() !== $paragraph->getStartLine()) { continue; }
                    $child = $paragraph->firstChild();
                    if (!$child instanceof Text || $child !== $paragraph->lastChild()) { continue; }
                    $line = $item->getStartLine()-1;
                    $raw = $lines[$line];
                    if (!preg_match('/^([ \t]*(?:[-+*]|[0-9]{1,9}[.)])[ \t]+)(\S.*?)([ \t]*)$/D',$raw,$parts)
                        || str_contains($raw,'{{') || preg_match('/^\[[ xX]\]/',$parts[2])) { continue; }
                    $counts['li'] = ($counts['li'] ?? 0)+1;
                    $fields[$handle.':list_item:li:'.$counts['li']] = ['tag'=>'li','text'=>$child->getLiteral(),
                        'line'=>$line,'end'=>$line,'prefix'=>$parts[1],'suffix'=>$parts[3]];
                }
                continue;
            }
            if (!$node instanceof Heading && !$node instanceof Paragraph) { continue; }
            $tag = $node instanceof Heading ? 'h'.$node->getLevel() : 'p';
            $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            $child = $node->firstChild();
            $line = $node->getStartLine()-1;
            if ($node->getEndLine() === $line+1 && !str_contains($lines[$line],'{{')) {
                // Some article templates render standalone section labels as bold paragraphs.
                if ($node instanceof Paragraph && $child instanceof Strong && $child === $node->lastChild()
                    && $child->firstChild() instanceof Text && $child->firstChild() === $child->lastChild()
                    && preg_match('/^( {0,3})(\*\*|__)(.+)\2([ \t]*)$/uD',$lines[$line],$parts)
                    && html_entity_decode($parts[3],ENT_QUOTES|ENT_HTML5,'UTF-8') === $child->firstChild()->getLiteral()) {
                    $fields[$handle.':paragraph:p:'.$counts['p']] = ['tag'=>'p','text'=>$child->firstChild()->getLiteral(),
                        'line'=>$line,'end'=>$line,'prefix'=>$parts[1].$parts[2],'suffix'=>$parts[2].$parts[4],'strong'=>true];
                    continue;
                }
                $link = self::inlineLink($node,$lines[$line]);
                if ($link) {
                    $kind = $link['image'] ? 'md_image:img' : 'md_link:a';
                    $id = "$handle:$kind:".$tag.':'.$counts[$tag];
                    $fields[$id] = ['part'=>'label','text'=>$link['label']]+$link+['tag'=>$tag,'line'=>$line];
                    $fields[$id.':url'] = ['part'=>'url','text'=>$link['url']]+$link+['tag'=>$tag,'line'=>$line];
                    continue;
                }
            }
            if (!$child instanceof Text || $child !== $node->lastChild()) { continue; }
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

    /** Confirm the exact byte span of one inline link or image against the parsed Markdown. */
    private static function inlineLink($node,string $raw): ?array
    {
        $link = null;
        foreach ($node->children() as $child) {
            if ($child instanceof Text) { continue; }
            if ((!$child instanceof Link && !$child instanceof Image) || $link) { return null; }
            $text = $child->firstChild();
            if ((!$text instanceof Text && !($child instanceof Image && $text === null)) || $text !== $child->lastChild()) { return null; }
            $link = $child;
        }
        if (!$link || preg_match_all('~\[([^\[\]\\\\]*)\]\(([^()\s<>\\\\]+)(\s+"[^"\\\\]*")?\)~u',$raw,$matches,PREG_SET_ORDER | PREG_OFFSET_CAPTURE) !== 1) { return null; }
        $m = $matches[0];
        [$whole,$start] = $m[0];
        $image = $link instanceof Image;
        if ($image) {
            if ($start === 0 || $raw[$start-1] !== '!') { return null; }
            --$start;
            $whole = '!'.$whole;
        }
        $label = $link->firstChild()?->getLiteral() ?? '';
        $url = $link->getUrl();
        if (html_entity_decode($m[1][0],ENT_QUOTES|ENT_HTML5,'UTF-8') !== $label || html_entity_decode($m[2][0],ENT_QUOTES|ENT_HTML5,'UTF-8') !== $url
            || !(NativeField::validUrl($url) || (str_starts_with($url,'/') && !str_starts_with($url,'//') && !preg_match('/[\s{}<>]/',$url)))) { return null; }
        return ['image'=>$image,'label'=>$label,'url'=>$url,'before'=>substr($raw,0,$start),'after'=>substr($raw,$start+strlen($whole)),
            'rawLabel'=>$m[1][0],'rawUrl'=>$m[2][0],'title'=>$m[3][0] ?? ''];
    }

    private static function literal(string $value): string
    {
        if (preg_match('/[\x00-\x1f\x7f]/',$value)) { throw new RuntimeException('A Markdown block needs a single line of text.'); }
        return preg_replace_callback('/^[ ]|[ ]$|[!-\/:-@\[-`{-~]/',fn ($m)=>'&#'.ord($m[0]).';',$value);
    }

    private static function writeLink(array $block,array $parts): string
    {
        $image = !empty($block['image']);
        if (!$image && array_key_exists('label',$parts) && $parts['label'] === '') { throw new RuntimeException('A mapped Markdown link label needs nonempty text.'); }
        $label = array_key_exists('label',$parts) ? self::literal($parts['label'] ?? '') : $block['rawLabel'];
        if (!$image && $label === '' && isset($parts['url'])) { throw new RuntimeException('A mapped Markdown link URL needs link text.'); }
        $url = $block['rawUrl'] ?? null;
        if (array_key_exists('url',$parts)) {
            $value = $parts['url'];
            if ($value !== null && !NativeField::validUrl($value)) { throw new RuntimeException('Invalid URL for a Markdown link.'); }
            $url = $value === null ? null : strtr(htmlspecialchars($value,ENT_QUOTES,'UTF-8'),['('=>'&#40;',')'=>'&#41;']);
            if ($url === null && !array_key_exists('label',$parts)) { $label = self::literal($block['label']); }
        }
        $inner = ($image || $label !== '') && $url !== null ? ($image ? '![' : '[').$label.']('.$url.$block['title'].')' : $label;
        return $block['before'].$inner.$block['after'];
    }

    /** Resolve block writes against the synchronized source before changing any line positions. */
    public static function expand(array $plan): array
    {
        $groups = [];
        foreach ($plan['values'] + array_fill_keys($plan['omit_on_create'],null) as $key=>$value) {
            if (!str_contains($key,':') || (explode(':',$key,3)[1] ?? null) === 'group') { continue; }
            [$handle] = explode(':',$key,2);
            $groups[$handle][$key] = $value;
            unset($plan['values'][$key]);
        }
        if (!$groups) { return $plan; }
        $plan['omit_on_create'] = array_values(array_filter($plan['omit_on_create'],fn ($key)=>!str_contains($key,':') || (explode(':',$key,3)[1] ?? null) === 'group'));
        foreach ($groups as $handle=>$changes) {
            $source = $plan['example'][$handle] ?? null;
            if (!is_string($source)) { throw new RuntimeException('The synchronized Markdown source is unavailable.'); }
            $blocks = self::discover($handle,$source);
            $design = hash('sha256',$source);
            $lines = preg_split('/(\r\n|\r|\n)/',$source,-1,PREG_SPLIT_DELIM_CAPTURE);
            $links = [];
            $removedLines = [];
            foreach ($changes as $key=>$value) {
                if (!isset($blocks[$key])) { throw new RuntimeException('A synchronized Markdown block is missing.'); }
                $block = $blocks[$key];
                $index = $block['line']*2;
                if (isset($block['part'])) {
                    $id = $block['part'] === 'url' ? substr($key,0,-4) : $key;
                    $links[$id][$block['part']] = $value;
                    continue;
                }
                if ($value === null) {
                    if ($block['tag'] === 'li' && isset($lines[$index+1])) {
                        $lines[$index+1] = '';
                        $removedLines[$block['line']] = true;
                    }
                    $lines[$index] = '';
                    $lines[$block['end']*2] = '';
                    continue;
                }
                if ($block['end'] !== $block['line'] && $value === '') { throw new RuntimeException('An underlined Markdown heading needs a nonempty replacement.'); }
                if (!empty($block['strong']) && $value === '') { throw new RuntimeException('A bold Markdown label needs a nonempty replacement.'); }
                $literal = self::literal($value);
                $lines[$index] = $block['prefix'].$literal.$block['suffix'];
                $plan['markdown_updates'][$handle][$key] = ['design'=>$design,'tag'=>$block['tag'],'literal'=>$literal];
                $plan['markdown_targets'][$handle][$key] = ['design'=>$design,'tag'=>$block['tag'],
                    'hash'=>hash('sha256',$lines[$index]),'line'=>$block['line']];
            }
            foreach ($links as $id=>$parts) {
                $block = $blocks[$id];
                $line = $block['line'];
                $lines[2*$line] = self::writeLink($block,$parts);
                $updates = array_filter($parts,static fn ($value)=>$value !== null);
                if (!$updates) { continue; }
                $plan['markdown_updates'][$handle][$id] = ['design'=>$design,'parts'=>$updates];
                $target = ['tag'=>$block['tag'],'line'=>$line,'design'=>$design,'hash'=>hash('sha256',$lines[2*$line])];
                if (array_key_exists('url',$parts) && $parts['url'] === null) {
                    $target['unlinked'] = ['before'=>$block['before'],'after'=>$block['after']];
                }
                $plan['markdown_targets'][$handle][$id] = $target;
            }
            $plan['values'][$handle] = implode('',$lines);
            if (!empty($plan['markdown_targets'][$handle])) {
                if ($removedLines) {
                    $positions = [];
                    $nextLine = 0;
                    for ($line=0;$line*2<count($lines);++$line) {
                        $positions[$line] = $nextLine;
                        if (!isset($removedLines[$line])) { ++$nextLine; }
                    }
                    foreach ($plan['markdown_targets'][$handle] as &$target) { $target['line'] = $positions[$target['line']]; }
                    unset($target);
                }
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
                if (!$target || $target['design'] !== $update['design'] || ($update['literal'] ?? null) === '' || (!str_contains($key,':md_image:') && ($update['parts']['label'] ?? null) === '')) {
                    throw new RuntimeException('The Markdown block has no matching saved mapping or needs a nonempty replacement.');
                }
                $candidates = $matches[$target['tag']][$target['hash']] ?? [];
                $block = $target['digest'] === $digest
                    ? ($candidates[$target['line']] ?? null)
                    : (!empty($target['unique']) && count($candidates) === 1 ? reset($candidates) : null);
                if (!$block) { throw new RuntimeException('The mapped Markdown block moved, changed or became ambiguous.'); }
                if (isset($update['parts'])) {
                    $link = $target['unlinked'] ?? $block;
                    if (!isset($link['before']) || (isset($target['unlinked']) && isset($update['parts']['url']))) {
                        throw new RuntimeException('The Markdown link structure changed. Review its mapping.');
                    }
                    $lines[2*$block['line']] = self::writeLink($link,$update['parts']);
                } else { $lines[2*$block['line']] = $block['prefix'].$update['literal'].$block['suffix']; }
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
