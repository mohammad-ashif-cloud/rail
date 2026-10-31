<?php

namespace App\Http;

use Illuminate\Http\Request;

/**
 * Rate-limit identity of the visitor behind a request.
 *
 * Laravel trusts no proxy headers. nginx decides the client address (REMOTE_ADDR):
 * - public listener: the TCP peer; client-supplied forwarded headers are stripped;
 * - internal listener (Next.js server only): the visitor IP that Next.js forwarded, accepted
 *   from private-network peers only, plus RAILVERSE_FRONTEND_PEER = the Next.js address.
 *
 * RAILVERSE_FRONTEND_PEER is a FastCGI server variable, which HTTP clients cannot set.
 * When it equals the client address, Next.js sent no visitor IP: the request fills the
 * frontend's shared cache and is not attributable to a single visitor.
 */
final class VisitorKey
{
    public const FRONTEND_CACHE_FILL = 'frontend-cache-fill';

    public static function for(Request $request): string
    {
        return self::isFrontendCacheFill($request) ? self::FRONTEND_CACHE_FILL : 'ip:'.$request->ip();
    }

    public static function isFrontendCacheFill(Request $request): bool
    {
        $peer = $request->server('RAILVERSE_FRONTEND_PEER');

        return is_string($peer) && $peer !== '' && $peer === $request->ip();
    }
}
