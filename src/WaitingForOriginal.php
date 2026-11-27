<?php
namespace InSpace\NovaStatamic;

use RuntimeException;

final class WaitingForOriginal extends RuntimeException
{
    public function __construct(public readonly array $family)
    {
        parent::__construct('Waiting for the original Statamic entry.');
    }

    public static function key(array $family): string
    {
        return $family['url_group_id'].':'.$family['primary_url_id'].':'.strtolower($family['primary_language']);
    }
}
