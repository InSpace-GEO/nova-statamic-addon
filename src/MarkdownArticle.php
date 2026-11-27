<?php
namespace InSpace\NovaStatamic;

use DOMDocument;
use DOMElement;
use DOMNode;
use League\HTMLToMarkdown\HtmlConverter;
use RuntimeException;
use Statamic\Fields\Field;

final class MarkdownArticle
{
    /** A theme can render these sibling blocks directly inside its main region. */
    public static function previewBlocks(string $html): array
    {
        if ($html === '' || strlen($html) > 1048576) { return []; }
        $document = new DOMDocument();
        $document->loadHTML('<html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $blocks = [];
        foreach ($document->getElementsByTagName('body')->item(0)->childNodes as $node) {
            if ($node->nodeType === XML_TEXT_NODE && trim($node->textContent) === '') { continue; }
            if (!$node instanceof DOMElement || !in_array($node->tagName,['p','h1','h2','h3','h4','h5','h6','ul','ol','blockquote'],true)
                || trim($node->textContent) === '') { return []; }
            $blocks[] = ['tag'=>$node->tagName,'text'=>$node->textContent];
        }
        return $blocks;
    }

    /** Convert with the destination's own rendering options and reject lossy conversions. */
    public static function convert(string $html, Field $field): string
    {
        if ($field->type() !== 'markdown' || strlen($html) > 1048576
            || !mb_check_encoding($html, 'UTF-8') || str_contains(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'), '{')) {
            throw new RuntimeException('Invalid formatted article for a Markdown field.');
        }
        $expected = self::structure($html);
        $markdown = (new HtmlConverter(['header_style' => 'atx']))->convert($html);
        if (self::structure((string) $field->fieldtype()->augment($markdown)) !== $expected) {
            throw new RuntimeException('The Markdown field could not preserve the supplied article formatting.');
        }
        return $markdown;
    }

    private static function structure(string $fragment): array
    {
        $document = new DOMDocument();
        $document->loadHTML('<html><head><meta charset="utf-8"></head><body>'.$fragment.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $document->getElementsByTagName('body')->item(0);
        return self::children($body);
    }

    private static function children(DOMNode $parent): array
    {
        $nodes = [];
        foreach ($parent->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $text = preg_replace('/[ \t\n\r]+/u', ' ', $child->nodeValue);
                if ($text !== ' ' || !in_array($parent->nodeName, ['body','ul','ol','blockquote'], true)) {
                    $nodes[] = $text;
                }
                continue;
            }
            if (!$child instanceof DOMElement) {
                throw new RuntimeException('Unsupported formatted article node.');
            }
            $tag = ['b'=>'strong','i'=>'em'][$child->tagName] ?? $child->tagName;
            if (!in_array($tag, ['h1','h2','h3','h4','h5','h6','p','strong','em','ul','ol','li','blockquote','a','br'], true)) {
                throw new RuntimeException('Unsupported formatted article element.');
            }
            $attributes = [];
            foreach ($child->attributes as $attribute) {
                if ($tag !== 'a' || !in_array($attribute->name, ['href','title'], true)) {
                    throw new RuntimeException('Unsupported formatted article attribute.');
                }
                $attributes[$attribute->name] = $attribute->value;
            }
            if (isset($attributes['href']) && !NativeField::validUrl($attributes['href'])
                && !preg_match('~^/(?!/)[^\s{}<>"\\\\]*$~uD', $attributes['href'])) {
                throw new RuntimeException('Unsupported formatted article link.');
            }
            ksort($attributes);
            $nodes[] = [$tag, $attributes, self::children($child)];
        }
        return $nodes;
    }
}
