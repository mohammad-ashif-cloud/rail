<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Cell-location endpoints answer 503 while OPENCELLID_ENABLED is off. */
class EnsureCellDataEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('opencellid.enabled')) {
            return response()->json(['error' => [
                'code' => 'cell_data_disabled',
                'message' => 'Cell location data is not available on this server.',
            ]], 503);
        }

        return $next($request);
    }
}
