<?php
namespace InSpace\NovaStatamic;

use Statamic\Fields\Field;

final class NativeField
{
    public static function layoutType(Field $field): ?string
    {
        if ($field->type() !== 'terms') { return self::valueType($field); }
        if (in_array($field->handle(),['slug','id','blueprint','template','layout','origin','author','published','redirect'],true)) { return null; }
        return $field->get('taxonomies') && !$field->get('query_scopes') ? 'fixed_terms' : 'terms';
    }

    public static function termOptions(Field $field,string $site,$user,?array $ids = null): array
    {
        if (self::layoutType($field) !== 'fixed_terms') { return []; }
        $taxonomies = array_filter((array)$field->get('taxonomies'),static function ($handle) use ($user) {
            $taxonomy = \Statamic\Facades\Taxonomy::findByHandle($handle);
            return $taxonomy && $user->can('view',$taxonomy);
        });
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

    public static function validUrl(string $value): bool
    {
        $parts = parse_url($value);
        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['https','http'],true)
            && !isset($parts['user']) && !isset($parts['pass'])
            && !preg_match('~[\x00-\x20\x7f{}<>"\x5c]|%(?![0-9a-f]{2})~i',$value)
            && filter_var($value,FILTER_VALIDATE_URL) !== false;
    }
}
