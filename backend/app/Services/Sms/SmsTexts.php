<?php

namespace App\Services\Sms;

/** Small rules for text messages: what a mobile number looks like, and what a plain text may hold. */
class SmsTexts
{
    // Every character a plain text message can carry (the GSM alphabet). Anything else turns the
    // whole text into the costly kind that holds only 70 characters a part.
    private const PLAIN = 'A-Za-z0-9 \r\n@£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ!"#¤%&\'()*+,\-.\/:;<=>?¡ÄÖÑÜ§¿äöñüà^{}\\\\\[~\]|€';

    private const SWAPS = [
        '₱' => 'P', '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '…' => '...',
        '•' => '-', "\u{00A0}" => ' ', 'á' => 'a', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'A', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U',
        'â' => 'a', 'ê' => 'e', 'î' => 'i', 'ô' => 'o', 'û' => 'u',
    ];

    /** A Philippine mobile number as +639XXXXXXXXX, or null when it is not one (a landline, a short code, a sender name). */
    public static function mobile(?string $typed): ?string
    {
        $typed = trim((string) $typed);
        if (! preg_match('/^\+?[0-9 ()\-.]+$/', $typed)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $typed);
        $digits = match (true) {
            strlen($digits) === 12 && str_starts_with($digits, '639') => substr($digits, 2),
            strlen($digits) === 11 && str_starts_with($digits, '09') => substr($digits, 1),
            strlen($digits) === 10 && str_starts_with($digits, '9') && ! str_starts_with($typed, '+') => $digits,
            default => '',
        };

        return preg_match('/^9[0-9]{9}$/', $digits) ? '+63'.$digits : null;
    }

    /** The same number the way people write it: 09XXXXXXXXX. */
    public static function local(string $mobile): string
    {
        return '0'.substr($mobile, 3);
    }

    /**
     * A text as it goes out: only plain characters (no emoji, no peso sign, no curly quotes), no
     * web links (the networks often block texts that carry one), and not longer than allowed.
     */
    public static function plain(string $text, ?int $max = null): string
    {
        $text = strtr($text, self::SWAPS);
        $text = preg_replace('#\b(?:https?://|www\.)\S+#iu', '', $text) ?? $text;
        // Markdown the bot may slip in.
        $text = str_replace(['**', '__', '`'], '', $text);
        $text = preg_replace('/[^'.self::PLAIN.']/u', '', $text) ?? $text;
        // What the removed characters left behind: doubled spaces, a space before a comma, empty lines.
        $text = preg_replace(['/[ \t]+/', '/ +([,.!?;:])/', '/ *\r?\n */', '/\n{3,}/'], [' ', '$1', "\n", "\n\n"], $text) ?? $text;
        $text = trim($text);

        $max ??= (int) config('sms.max_chars');
        if (mb_strlen($text) > $max) {
            $cut = mb_substr($text, 0, $max);
            // End on a whole sentence when there is one in the second half, else on a whole word.
            $at = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '! ') ?: 0, mb_strrpos($cut, '? ') ?: 0, mb_strrpos($cut, "\n") ?: 0);
            $text = $at > $max / 2 ? rtrim(mb_substr($cut, 0, $at + 1)) : rtrim(mb_substr($cut, 0, mb_strrpos($cut, ' ') ?: $max));
        }

        return $text;
    }

    /** The customer wants no more texts: the whole message is one of the usual words for it. */
    public static function isStop(?string $text): bool
    {
        return (bool) preg_match('/^\s*(stop|stop na|unsubscribe|unsub|hinto|tigil|tama na)\s*(po)?\s*[.!]*\s*$/iu', (string) $text);
    }

    /** A ready wording with this store's names in it, tidied so a missing name leaves no gap. */
    public static function fill(string $wording, ?string $store, ?string $name): string
    {
        $text = strtr($wording, ['{store}' => trim((string) $store) ?: "tindahan n'yo", '{name}' => trim((string) $name)]);

        return trim(preg_replace(['/ +([,!?.])/', '/,(?=[!?.])/', '/ {2,}/'], ['$1', '', ' '], $text));
    }
}
