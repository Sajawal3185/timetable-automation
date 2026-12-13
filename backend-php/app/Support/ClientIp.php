<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The caller's address, for the per-address rate limits.
 *
 * What we know, and from where:
 *  - Cloudflare documents CF-Connecting-IP as "the client IP address connecting
 *    to Cloudflare", sent only "on the traffic from Cloudflare's edge to your origin"
 *    (https://developers.cloudflare.com/fundamentals/reference/http-headers/#cf-connecting-ip).
 *  - Render says it uses Cloudflare's infrastructure in front of every service
 *    (https://render.com/docs/ddos-protection), but documents no client-IP header.
 *  - Tested on staging (28 Nov 2026): $request->ip() (the last X-Forwarded-For
 *    entry, see bootstrap/app.php) is an address of Cloudflare's or Render's own and
 *    changes from request to request, so 15 parallel bad logins for one account
 *    never hit the 10-per-address limit. A request that ARRIVED with its own
 *    CF-Connecting-IP got 403 from Cloudflare.
 *  - Neither Cloudflare nor Render documents that 403, or that a client-sent
 *    header is overwritten. So "a client can't fake it" is our own test result,
 *    not a documented guarantee, and could change. If it did, someone could
 *    spread requests over made-up addresses; the limits that do NOT use the
 *    address still hold (one code a minute and 5 wrong tries an hour per email,
 *    30 logins a minute per account).
 *
 * So: CF-Connecting-IP when it holds a valid IP, else ip(). The fallback is for
 * local runs, CI and tests (127.0.0.1, one bucket, which is fine there). On Render
 * every request passes through Cloudflare, so the header is always there; if it
 * ever were missing, everyone would share ip()'s changing proxy addresses: the
 * limits would get looser, never stricter, so no one is locked out by it.
 */
final class ClientIp
{
    public const HEADER = 'CF-Connecting-IP';

    public static function of(Request $request): string
    {
        $cloudflare = trim((string) $request->header(self::HEADER, ''));

        if ($cloudflare !== '' && filter_var($cloudflare, FILTER_VALIDATE_IP) !== false) {
            return $cloudflare;
        }

        return (string) $request->ip();
    }
}
