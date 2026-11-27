<?php
namespace InSpace\NovaStatamic;

use Statamic\Fields\Field;

final class NativeField
{
    public static function layoutType(Field $field): ?string
    {
        if ($field->type() === 'assets') {
            if (in_array($field->handle(),['slug','id','blueprint','template','layout','origin','author','published','redirect'],true)) { return null; }
            $container = $field->get('container');
            if ($field->get('max_files') === 1 && is_string($container) && $container !== ''
                && !$field->get('restrict') && !$field->get('query_scopes') && !$field->get('dynamic')) {
                return 'asset_url:'.$container;
            }
            return 'assets';
        }
        if ($field->type() !== 'terms') { return self::valueType($field); }
        if (in_array($field->handle(),['slug','id','blueprint','template','layout','origin','author','published','redirect'],true)) { return null; }
        return $field->get('taxonomies') && !$field->get('query_scopes') ? 'fixed_terms' : 'terms';
    }

    public static function assetPath(Field $field,string $containerHandle,string $url,$user): string
    {
        if (self::layoutType($field) !== 'asset_url:'.$containerHandle || !self::validUrl($url)) {
            throw new \RuntimeException('The synchronized single-image field or its container changed.');
        }
        $container = \Statamic\Facades\AssetContainer::findByHandle($containerHandle);
        $base = $container ? rtrim((string)$container->absoluteUrl(),'/').'/' : null;
        $path = $base && str_starts_with($url,$base) ? rawurldecode(substr($url,strlen($base))) : '';
        if ($path === '' || preg_match('~[\x00-\x1f\x7f\\\\?#%]|(?:^|/)(?:\.{1,2}|)(?:/|$)~',$path)) {
            throw new \RuntimeException('Choose an existing image URL from the configured Statamic container.');
        }
        $asset = $container->asset($path);
        if (!$asset || !$asset->isImage() || !$user->can('view',$asset) || $asset->absoluteUrl() !== $url) {
            throw new \RuntimeException('The image is missing or unavailable to the posting user.');
        }
        return $asset->path();
    }

    public static function termOptions(Field $field,string $site,$user,?array $ids = null): array
    {
        if (self::layoutType($field) !== 'fixed_terms') { return []; }
        $taxonomies = array_filter((array)$field->get('taxonomies'),static function ($handle) use ($user) {
            $taxonomy = \Statamic\Facades\Taxonomy::findByHandle($handle);
            return $taxonomy && $user->can('view',$taxonomy);
        });
        if (!$taxonomies) { return []; }
        $query = \Statamic\Facades\Term::query()->whereIn('taxonomy',array_values($taxonomies))->where('site',$site);
        if ($ids !== null) { $query->whereIn('id',$ids); }
        $options = [];
        foreach ($query->get() as $term) { $options[$term->id()] = $term->title().' · '.$term->taxonomyHandle(); }
        return $options;
    }

    public static function fixedTermValue(?Field $field,string $site,$user,array $ids): mixed
    {
        $max = $field?->get('max_items');
        if (!$field || !$ids || !array_is_list($ids) || count(array_filter($ids,'is_string')) !== count($ids)
            || ($max && count($ids)>$max) || array_diff($ids,array_keys(self::termOptions($field,$site,$user,$ids)))) {
            throw new \RuntimeException('A fixed term is unavailable for this field, user or site. Review the selected terms.');
        }
        return $field->fieldtype()->process($ids);
    }

    public static function valueType(Field $field): ?string
    {
        return match ($field->type()) {
            'link' => in_array($field->handle(), ['slug','id','blueprint','template','layout','origin','author','published','redirect'],true) ? null : 'url',
            'text','textarea' => 'text',
            default => null,
        };
    }

    public static function characterLimit(Field $field): ?int
    {
        if (!in_array($field->type(),['text','textarea'],true)) { return null; }
        $limit = null;
        foreach ((array)$field->get('validate',[]) as $group) {
            // Conditional, numeric and custom rules can change how Laravel interprets max.
            // Only project rule sets whose string semantics are unambiguous.
            if (!is_string($group)) { return null; }
            foreach (explode('|',$group) as $rule) {
                if (in_array($rule,['required','nullable','string','sometimes','present','filled'],true)) { continue; }
                if (preg_match('/^min:[0-9]+$/D',$rule)) { continue; }
                if (!preg_match('/^max:([1-9][0-9]*)$/D',$rule,$match)) { return null; }
                $limit = min($limit ?? PHP_INT_MAX,(int)$match[1]);
            }
        }
        return $limit !== null && $limit <= 100000 ? $limit : null;
    }

    public static function validUrl(string $value): bool
    {
        $parts = parse_url($value);
        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['https','http'],true)
            && !isset($parts['user']) && !isset($parts['pass'])
            && !preg_match('~[\x00-\x20\x7f{}<>"\x5c]|%(?![0-9a-f]{2})~i',$value)
            && filter_var($value,FILTER_VALIDATE_URL) !== false;
    }
}
