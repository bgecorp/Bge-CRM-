<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends an answer squeezed (gzip) when the browser can read it that way. The web server squeezes
 * ready-made files by itself but not what this program writes, so the application form's own
 * data (the place lists most of all) went out about five times bigger than it needs to be.
 */
class CompressResponse
{
    // Below this it is not worth it: the answer already fits in one small packet.
    private const SMALLEST = 1024;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse
            || $response->headers->has('Content-Encoding') || ! function_exists('gzencode')
            || ! in_array('gzip', $request->getEncodings(), true)) {
            return $response;
        }
        $content = $response->getContent();
        if (! is_string($content) || strlen($content) < self::SMALLEST) {
            return $response;
        }
        $squeezed = gzencode($content, 6);
        if ($squeezed === false) {
            return $response;
        }

        $response->setContent($squeezed);
        $response->headers->set('Content-Encoding', 'gzip');
        $response->headers->set('Content-Length', (string) strlen($squeezed));
        // A cache between us and the phone must keep the squeezed and the plain answer apart.
        $response->setVary('Accept-Encoding', false);

        return $response;
    }
}
