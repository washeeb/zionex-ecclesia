<?php

namespace App\Domain;

use Illuminate\Support\Facades\DB;

/**
 * The church's number series (receipt numbers and the like). Taken inside the caller's transaction under a row lock:
 * two people saving at once wait for each other and never get the same number; a number is never handed out twice,
 * and a rolled-back save gives its number back.
 */
final class Numbers
{
    public static function next(string $churchId, string $key, string $prefix, int $width = 6): string
    {
        DB::table('number_series')->insertOrIgnore(['church_id' => $churchId, 'key' => $key, 'last' => 0]);
        $last = (int) DB::table('number_series')->where('church_id', $churchId)->where('key', $key)->lockForUpdate()->value('last') + 1;
        DB::table('number_series')->where('church_id', $churchId)->where('key', $key)->update(['last' => $last]);

        return $prefix.str_pad((string) $last, $width, '0', STR_PAD_LEFT);
    }
}
