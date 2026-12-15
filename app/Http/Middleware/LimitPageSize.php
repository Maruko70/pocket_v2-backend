<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Stops ?per_page=100000 from loading a whole table into memory. */
class LimitPageSize
{
    private const MAX = 200;

    public function handle(Request $request, Closure $next)
    {
        if ($request->query->has('per_page')) {
            $perPage = max(1, min((int) $request->query('per_page'), self::MAX));
            $request->query->set('per_page', $perPage);
            $request->merge(['per_page' => $perPage]); // JSON requests read from their own bag
        }

        return $next($request);
    }
}
