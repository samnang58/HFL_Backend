<?php

namespace App\Support;

final class CanonicalDatabaseId
{
    public static function normalize(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $id = (string) $value;
        $max = (string) PHP_INT_MAX;

        if (
            preg_match('/^[1-9][0-9]*$/D',$id) !== 1
            || strlen($id) > strlen($max)
            || (strlen($id) === strlen($max) && strcmp($id,$max) > 0)
        ) {
            return null;
        }

        return $id;
    }
}
