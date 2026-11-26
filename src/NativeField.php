<?php
namespace InSpace\NovaStatamic;

use Statamic\Fields\Field;

final class NativeField
{
    public static function layoutType(Field $field): ?string
    {
        return $field->type() === 'terms' ? 'terms' : self::valueType($field);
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
