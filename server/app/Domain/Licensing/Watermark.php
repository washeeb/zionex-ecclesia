<?php

namespace App\Domain\Licensing;

/**
 * A hidden stamp (as in the Suite): the build id and who the copy was given to, as zero-width characters in a comment at
 * the end of every PHP file of a release, so a leaked copy names the church it was given to (`zoe:trace`).
 */
final class Watermark
{
    private const ZERO = "\u{200B}";

    private const ONE = "\u{200C}";

    private const MARK = "\u{2060}";

    public static function hide(string $text): string
    {
        $bits = '';
        foreach (str_split($text) as $ch) {
            $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
        }

        return self::MARK.strtr($bits, ['0' => self::ZERO, '1' => self::ONE]).self::MARK;
    }

    /** @return list<string> */
    public static function reveal(string $text): array
    {
        $out = [];
        $pattern = '/'.preg_quote(self::MARK, '/').'((?:'.preg_quote(self::ZERO, '/').'|'.preg_quote(self::ONE, '/').')+)'.preg_quote(self::MARK, '/').'/u';
        preg_match_all($pattern, $text, $m);
        foreach ($m[1] as $hidden) {
            $s = '';
            foreach (str_split(strtr($hidden, [self::ZERO => '0', self::ONE => '1']), 8) as $byte) {
                if (strlen($byte) === 8) {
                    $s .= chr(bindec($byte));
                }
            }
            $out[] = $s;
        }

        return $out;
    }
}
