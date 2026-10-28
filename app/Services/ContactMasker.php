<?php

namespace App\Services;

use InvalidArgumentException;

class ContactMasker
{
    private const EMAIL = '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+/u';

    private const LINK_END = '(?=[.,!?;:)\]]*(?:\s|$))';

    private const LINK = '/(?:\bhttps?:\/\/|\bwww\.)\S+?'.self::LINK_END
        .'|\b(?:[a-z0-9-]+\.)+(?:com|net|org|ph|me|ly|io|co|gl|gg|to|app|info|biz|xyz|link)\b(?:\/\S*?)?'.self::LINK_END.'/iu';

    private const NUMBER = '/(?<![\p{L}\p{N}\/])\+?\(?\d(?:[ .\-()]{0,3}\d)*(?![\p{L}\p{N}\/])/u';

    private const ISO_DATE = '/^\d{4}-\d{2}-\d{2}$/';

    private const MIN_DIGITS = 7;

    private const MAX_DIGITS = 13;

    public function mask(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Text is not valid UTF-8.');
        }

        $text = $this->replace(self::EMAIL, fn () => '[email hidden]', $text);
        $text = $this->replace(self::LINK, fn () => '[link hidden]', $text);

        return $this->replace(self::NUMBER, function (array $match): string {
            $digits = strlen((string) preg_replace('/\D/', '', $match[0]));

            if ($digits < self::MIN_DIGITS || $digits > self::MAX_DIGITS || preg_match(self::ISO_DATE, $match[0]) === 1) {
                return $match[0];
            }

            return '[number hidden]';
        }, $text);
    }

    /**
     * @param  callable(array<int, string>): string  $callback
     */
    private function replace(string $pattern, callable $callback, string $text): string
    {
        $result = preg_replace_callback($pattern, $callback, $text);

        if ($result === null) {
            throw new InvalidArgumentException('Text could not be masked.');
        }

        return $result;
    }
}
