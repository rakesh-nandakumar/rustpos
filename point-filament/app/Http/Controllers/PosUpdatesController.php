<?php

namespace App\Http\Controllers;

use App\Filament\Pages\Pos;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\NullSessionHandler;

/**
 * Where an open till gets its catalogue, and asks every few seconds what has
 * changed since ({@see Pos::terminalUpdates()}).
 *
 * Asking is not using: the session is read but not written back. A question on
 * its way while the cashier does something (picks a till, say) would otherwise
 * save the session as it was before and undo it, and a till left alone would
 * stay signed in for ever. While the cashier is working (`active`) it is written
 * once in a while, so a long sale does not outlive the login.
 */
class PosUpdatesController extends Controller
{
    private const KEEP_ALIVE = 600;

    public function __invoke(Request $request, Pos $page): Response
    {
        $session = $request->session();
        $now = now()->getTimestamp();

        if ($request->boolean('active') && $now - (int) $session->get('pos_kept_alive_at', 0) > self::KEEP_ALIVE) {
            $session->put('pos_kept_alive_at', $now);
        } else {
            $session->setHandler(new NullSessionHandler);
        }

        return $this->json($request, $page->terminalUpdates($request->all()));
    }

    /**
     * The whole catalogue of a large shop is tens of megabytes of JSON that
     * shrinks to a fifteenth of that. Not every host compresses JSON, so it is
     * done here; a server that would have leaves an encoded answer alone.
     *
     * @param  array<string, mixed>  $data
     */
    private function json(Request $request, array $data): Response
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store, private'];

        if (strlen($body) > 10000 && function_exists('gzencode') && ! ini_get('zlib.output_compression')
            && str_contains((string) $request->header('Accept-Encoding'), 'gzip')) {
            $body = (string) gzencode($body, 4);
            $headers += ['Content-Encoding' => 'gzip', 'Vary' => 'Accept-Encoding'];
        }

        return response($body, 200, $headers);
    }
}
