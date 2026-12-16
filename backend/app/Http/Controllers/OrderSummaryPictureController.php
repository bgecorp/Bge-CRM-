<?php

namespace App\Http\Controllers;

use App\Services\MessengerBot\OrderSummaryPicture;

/** Messenger fetches a customer's order summary picture here. The long random code in the address is the check. */
class OrderSummaryPictureController extends Controller
{
    public function __invoke(string $file)
    {
        $picture = OrderSummaryPicture::read($file);
        abort_if($picture === null, 404);

        return response($picture, 200, [
            'Content-Type' => 'image/jpeg',
            // It shows a customer's details: nothing on the way may keep a copy or list it.
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
