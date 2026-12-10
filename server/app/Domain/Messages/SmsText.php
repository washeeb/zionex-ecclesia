<?php

namespace App\Domain\Messages;

/**
 * How many SMS a text takes. Plain letters (the GSM alphabet) fit 160 in one, 153 per part when longer; a text with
 * other characters (emoji, some accents, Ghanaian letters like ɛ and ɔ) fits 70, then 67 per part.
 */
final class SmsText
{
    private const GSM = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    private const EXTENDED = '^{}\\[~]|€';

    /** @return array{parts: int, plain: bool, length: int} */
    public static function measure(string $text): array
    {
        $plain = true;
        $length = 0;
        foreach (mb_str_split($text) as $c) {
            if (str_contains(self::EXTENDED, $c)) {
                $length += 2;
            } elseif (str_contains(self::GSM, $c)) {
                $length++;
            } else {
                $plain = false;
                break;
            }
        }
        if (! $plain) {
            $length = mb_strlen($text);
        }
        [$one, $each] = $plain ? [160, 153] : [70, 67];

        return ['parts' => $length <= $one ? 1 : (int) ceil($length / $each), 'plain' => $plain, 'length' => $length];
    }
}
