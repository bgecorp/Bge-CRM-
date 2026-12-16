<?php

namespace App\Services\MessengerBot;

use App\Models\WebOrder;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The order summary as a designed picture (the owner's choice: dark brown header, white card, gold
 * total). Everything on it comes from the saved order. It is drawn at double size and shrunk, so
 * the edges come out smooth, and it grows taller with a long address.
 *
 * It shows a customer's name, number and address, and Messenger can only fetch it from a web
 * address. So the address holds a long random code, and it stops working after KEEP_HOURS.
 */
class OrderSummaryPicture
{
    public const KEEP_HOURS = 24;

    private const FOLDER = 'order-summaries';

    private const SCALE = 2;

    private const WIDTH = 1080;

    private ?GdImage $im = null;

    /** Draws the picture, keeps it for a day, and gives the address Messenger fetches it from. */
    public function url(WebOrder $order, bool $changed = false): string
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::FOLDER) as $old) {
            if ($disk->lastModified($old) < now()->subHours(self::KEEP_HOURS)->getTimestamp()) {
                $disk->delete($old);
            }
        }
        $file = Str::random(40).'.jpg';
        if (! $disk->put(self::FOLDER.'/'.$file, $this->jpeg($order, $changed))) {
            throw new RuntimeException('The order summary picture could not be saved.');
        }

        return config('messenger_bot.order_summaries.base_url').'/'.$file;
    }

    /** The picture at an address given out by url(), or null when there is none or its time is over. */
    public static function read(string $file): ?string
    {
        $disk = Storage::disk('local');
        $path = self::FOLDER.'/'.$file;
        if (! $disk->exists($path) || $disk->lastModified($path) < now()->subHours(self::KEEP_HOURS)->getTimestamp()) {
            return null;
        }

        return $disk->get($path);
    }

    public function jpeg(WebOrder $order, bool $changed = false): string
    {
        if (! function_exists('imagettftext')) {
            throw new RuntimeException('This server cannot draw text in pictures.');
        }
        // The first round only measures: how tall the card and the picture are for this order.
        [$height, $cardEnd] = $this->draw($order, $changed, 1, 1);
        $this->draw($order, $changed, $height, $cardEnd);
        $final = imagecreatetruecolor(self::WIDTH, $height);
        imagecopyresampled($final, $this->im, 0, 0, 0, 0, self::WIDTH, $height, self::WIDTH * self::SCALE, $height * self::SCALE);
        $this->im = null;
        ob_start();
        imagejpeg($final, null, 90);

        return (string) ob_get_clean();
    }

    /** @return array{0: int, 1: int} the height of the picture, and where the white card ends */
    private function draw(WebOrder $order, bool $changed, int $height, int $cardEnd): array
    {
        $measuring = $height === 1;
        $this->im = null;
        $this->im = $measuring ? imagecreatetruecolor(1, 1) : imagecreatetruecolor(self::WIDTH * self::SCALE, $height * self::SCALE);
        [$regular, $semi, $bold] = array_map(fn ($w) => resource_path("order-summary/Montserrat-{$w}.ttf"), ['Regular', 'SemiBold', 'Bold']);
        [$white, $ink, $soft, $line, $gold] = ['ffffff', '2f1c11', '8d7560', 'eadfcd', 'b98a35'];
        $center = self::WIDTH / 2;
        $left = 84;
        $right = self::WIDTH - 84;
        $item = $order->items[0];

        // Header: coffee brown that fades, curved at the bottom, with a gold edge and faint coffee beans.
        if (! $measuring) {
            imagefilledrectangle($this->im, 0, 0, self::WIDTH * self::SCALE, $height * self::SCALE, $this->color('f5ecdc'));
            $this->curve(382, 82, 'e9c877', 'b98a35');
            $this->curve(372, 80, '55321d', '2a150b');
            foreach ([[92, 84, 46, 31, -35], [152, 200, 34, 23, 25], [60, 300, 40, 27, 60], [990, 92, 46, 31, 40], [934, 204, 34, 23, -20], [1026, 296, 40, 27, -60], [214, 60, 24, 16, 70], [868, 52, 24, 16, -70]] as $bean) {
                $this->bean(...$bean);
            }
            $this->photo('logo', $center - 270, 62, 540);
            $this->centered($center, 276, 'ORDER SUMMARY', 58, $bold, $white, 5);
            if ($changed) {
                $half = $this->width('UPDATED', 26, $bold, 4) / 2 + 28;
                $this->box($center - $half, 300, $center + $half, 350, 25, 'f0d48b', 'c99a45');
                $this->centered($center, 335, 'UPDATED', 26, $bold, $ink, 4);
            } else {
                $this->bar($center - 120, 310, $center - 18, 312, $gold);
                $this->bar($center + 18, 310, $center + 120, 312, $gold);
                imagefilledpolygon($this->im, array_map(fn ($v) => (int) ($v * self::SCALE), [$center, 303, $center + 8, 311, $center, 319, $center - 8, 311]), $this->color($gold));
            }
            $this->shadow(32, 372, self::WIDTH - 32, $cardEnd, 34, 18);
            $this->box(32, 372, self::WIDTH - 32, $cardEnd, 34, $white);
        }

        $y = 440;
        $this->text($left, $y, 'Order No.', 29, $regular, $soft);
        $this->rightText($right, $y, 'Date', 29, $regular, $soft);
        $this->text($left, $y + 50, $order->order_number, 38, $bold, $ink);
        $this->rightText($right, $y + 50, $order->created_at->timezone('Asia/Manila')->format('F j, Y'), 38, $bold, $ink);
        $y += 86;
        $this->bar($left, $y, $right, $y + 2, $line);

        $y += 60;
        $this->text($left, $y, 'Deliver to', 29, $regular, $soft);
        $y += 4;
        $name = self::clean($order->customer_name);
        $size = 47;
        while ($size > 34 && $this->width($name, $size, $bold) > $right - $left) {
            $size--; // a very long name gets smaller to fit on one line
        }
        foreach ($this->wrap($name, $size, $bold, $right - $left) as $part) {
            $y += 54;
            $this->text($left, $y, $part, $size, $bold, $ink);
        }
        $y += 54;
        $this->text($left, $y, self::clean($order->phone), 36, $semi, $ink);
        $address = self::clean($order->address);
        $lines = $this->wrap($address, 35, $regular, $right - $left);
        if (count($lines) > 1 && ! str_contains(end($lines), ' ')) {
            $lines = $this->wrap($address, 35, $regular, ($right - $left) * .85); // no word left alone on the last line
        }
        foreach ($lines as $part) {
            $y += 50;
            $this->text($left, $y, $part, 35, $regular, $ink);
        }

        // What was ordered
        $y += 46;
        $this->box(58, $y, self::WIDTH - 58, $y + 352, 24, 'fbf4e6', 'f4e7cf');
        $this->photo('pack', 82, $y + 27, 196);
        $this->text(312, $y + 80, $item['name'], 48, $bold, $ink);
        foreach ([
            ['Quantity', number_format((int) $item['quantity']).' packs', $ink],
            ['Price per pack', '₱'.number_format((float) $item['price']), $ink],
            ['Shipping', 'FREE', '2f7d32'],
        ] as $i => [$label, $value, $color]) {
            $row = $y + 158 + $i * 68;
            $this->text(312, $row, $label, 35, $regular, $soft);
            $this->rightText($right, $row, $value, 37, $bold, $color);
            if ($i < 2) {
                $this->bar(312, $row + 22, $right, $row + 24, 'e6d5b6');
            }
        }

        // Total
        $y += 380;
        $this->shadow(58, $y, self::WIDTH - 58, $y + 154, 24, 14);
        $this->box(58, $y, self::WIDTH - 58, $y + 154, 24, 'e9c877', 'b98a35');
        $this->box(61, $y + 3, self::WIDTH - 61, $y + 151, 21, '55321d', '2e180d');
        $this->text(98, $y + 95, 'TOTAL', 52, $bold, $white, 3);
        $this->rightText(self::WIDTH - 98, $y + 106, '₱'.number_format((float) $order->total), 84, $bold, 'f4cf72');

        $y += 222;
        $payment = ChatOrders::PAYMENTS[$order->payment_method] ?? (string) $order->payment_method;
        $this->text($left, $y, 'Payment', 33, $regular, $soft);
        $this->rightText($right, $y, $payment.($order->payment_method === 'cod' ? ' (COD)' : ''), 36, $bold, $ink);
        $this->bar($left, $y + 25, $right, $y + 27, $line);
        $y += 74;
        $this->text($left, $y, 'Status', 33, $regular, $soft);
        $this->rightText($right, $y, 'For confirmation ng LongLife team', 36, $bold, $ink);
        $end = $y + 50;

        $y = $end + 88;
        $this->centered($center, $y, 'Paki-check po kung tama ang lahat.', 39, $bold, $ink);
        $this->centered($center, $y + 54, 'Kung may babaguhin, i-message lang po kami dito.', 35, $regular, $ink);
        $this->centered($center, $y + 118, 'Salamat po!', 41, $bold, $gold);

        return [(int) ($y + 170), (int) $end];
    }

    /** One line of plain text: no emojis or line breaks, which the font has no letters for. */
    private static function clean(?string $text): string
    {
        $text = preg_replace('/[^\p{L}\p{M}\p{N}\p{P}\p{Sc}\s+=|~^<>°]/u', '', (string) $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** @return list<string> */
    private function wrap(string $text, int $size, string $font, float $max): array
    {
        $lines = [''];
        foreach (explode(' ', $text) as $word) {
            $last = count($lines) - 1;
            $try = trim($lines[$last].' '.$word);
            if ($this->width($try, $size, $font) <= $max) {
                $lines[$last] = $try;

                continue;
            }
            // A single word wider than the card is cut into pieces.
            foreach ($this->width($word, $size, $font) > $max ? mb_str_split($word, 20) : [$word] as $piece) {
                $lines[] = $piece;
            }
        }

        return array_values(array_filter($lines, fn ($l) => $l !== '')) ?: [''];
    }

    private function color(string $hex, int $seeThrough = 0): int
    {
        return imagecolorallocatealpha($this->im, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), $seeThrough);
    }

    private function mix(string $from, string $to, float $part): int
    {
        $at = fn (int $i) => (int) round(hexdec(substr($from, $i, 2)) + (hexdec(substr($to, $i, 2)) - hexdec(substr($from, $i, 2))) * $part);

        return imagecolorallocate($this->im, $at(0), $at(2), $at(4));
    }

    private function width(string $text, int $size, string $font, int $spacing = 0): float
    {
        $box = @imagettfbbox($size * .75 * self::SCALE, 0, $font, $text);
        if ($box === false) {
            throw new RuntimeException('The font of the order summary picture could not be opened.');
        }

        return $box[2] / self::SCALE + $spacing * (mb_strlen($text) - 1);
    }

    private function text(float $x, float $y, string $text, int $size, string $font, string $color, int $spacing = 0): void
    {
        if (imagesx($this->im) === 1) {
            return;
        }
        $put = fn (float $at, string $part) => imagettftext($this->im, $size * .75 * self::SCALE, 0, (int) ($at * self::SCALE), (int) ($y * self::SCALE), $this->color($color), $font, $part);
        if ($spacing === 0) {
            $put($x, $text);

            return;
        }
        foreach (mb_str_split($text) as $i => $letter) {
            $put($x + $this->width(mb_substr($text, 0, $i + 1), $size, $font) - $this->width($letter, $size, $font) + $spacing * $i, $letter);
        }
    }

    private function centered(float $center, float $y, string $text, int $size, string $font, string $color, int $spacing = 0): void
    {
        $this->text($center - $this->width($text, $size, $font, $spacing) / 2, $y, $text, $size, $font, $color, $spacing);
    }

    private function rightText(float $right, float $y, string $text, int $size, string $font, string $color): void
    {
        $this->text($right - $this->width($text, $size, $font), $y, $text, $size, $font, $color);
    }

    private function bar(float $x1, float $y1, float $x2, float $y2, string $color): void
    {
        imagefilledrectangle($this->im, (int) ($x1 * self::SCALE), (int) ($y1 * self::SCALE), (int) ($x2 * self::SCALE) - 1, (int) ($y2 * self::SCALE) - 1, $this->color($color));
    }

    /** A rounded box, row by row, so it can fade from one color to another and stay even when see-through. */
    private function box(float $x1, float $y1, float $x2, float $y2, float $radius, string $from, ?string $to = null, int $seeThrough = 0): void
    {
        if (imagesx($this->im) === 1) {
            return;
        }
        [$x1, $y1, $x2, $y2, $radius] = array_map(fn ($v) => (int) ($v * self::SCALE), [$x1, $y1, $x2, $y2, $radius]);
        $flat = $this->color($from, $seeThrough);
        for ($y = $y1; $y < $y2; $y++) {
            $over = max($y1 + $radius - $y, $y - ($y2 - $radius) + 1, 0);
            $in = (int) round($radius - sqrt(max(0, $radius * $radius - $over * $over)));
            imageline($this->im, $x1 + $in, $y, $x2 - $in - 1, $y, $to === null ? $flat : $this->mix($from, $to, ($y - $y1) / ($y2 - $y1)));
        }
    }

    private function shadow(float $x1, float $y1, float $x2, float $y2, float $radius, int $size): void
    {
        for ($i = $size; $i > 0; $i -= 2) {
            $this->box($x1 - $i, $y1 - $i + $size * .4, $x2 + $i, $y2 + $i + $size * .4, $radius + $i, '4a2c16', null, 125);
        }
    }

    private function curve(int $base, int $deep, string $from, string $to): void
    {
        $half = self::WIDTH * self::SCALE / 2;
        for ($y = 0; $y < ($base + $deep) * self::SCALE; $y++) {
            $part = $y < $base * self::SCALE ? 1 : sqrt(1 - (($y - $base * self::SCALE) / ($deep * self::SCALE)) ** 2);
            imageline($this->im, (int) ($half * (1 - $part)), $y, (int) ($half * (1 + $part)), $y, $this->mix($from, $to, $y / (($base + $deep) * self::SCALE)));
        }
    }

    /** A faint coffee bean: a tilted oval with a wavy line through it. */
    private function bean(float $x, float $y, float $long, float $short, float $tilt): void
    {
        $tilt = deg2rad($tilt);
        $point = fn (float $u, float $v) => [(int) (($x + $u * cos($tilt) - $v * sin($tilt)) * self::SCALE), (int) (($y + $u * sin($tilt) + $v * cos($tilt)) * self::SCALE)];
        $oval = [];
        for ($i = 0; $i < 60; $i++) {
            array_push($oval, ...$point($long * cos($i * M_PI / 30), $short * sin($i * M_PI / 30)));
        }
        imagefilledpolygon($this->im, $oval, $this->color('c99a52', 108));
        $over = $under = [];
        for ($i = -20; $i <= 20; $i++) {
            $wave = $short * .22 * sin($i / 20 * M_PI);
            $thick = $short * .07 * (1 - abs($i) / 22) + .8;
            array_push($over, ...$point($long * $i / 20, $wave - $thick));
            array_unshift($under, ...$point($long * $i / 20, $wave + $thick));
        }
        imagefilledpolygon($this->im, [...$over, ...$under], $this->color('24120a', 60));
    }

    private function photo(string $name, float $x, float $y, float $width): void
    {
        if (imagesx($this->im) === 1) {
            return;
        }
        $photo = @imagecreatefrompng(resource_path("order-summary/{$name}.png"));
        if (! $photo) {
            throw new RuntimeException("The {$name} of the order summary picture could not be opened.");
        }
        $height = $width * imagesy($photo) / imagesx($photo);
        imagecopyresampled($this->im, $photo, (int) ($x * self::SCALE), (int) ($y * self::SCALE), 0, 0, (int) ($width * self::SCALE), (int) ($height * self::SCALE), imagesx($photo), imagesy($photo));
    }
}
