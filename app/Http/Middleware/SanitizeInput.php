<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class SanitizeInput
{
    public function handle(Request $request, Closure $next)
    {
        // Only sanitize input parameters — never $request->all(), which includes
        // uploaded files and can corrupt multipart FormData (doctor/major images).
        $input = $request->input();

        if ($input) {
            array_walk_recursive($input, function (&$value) {
                if (is_string($value)) {
                    // Remove null bytes
                    $value = str_replace(chr(0), '', $value);

                    // Strip HTML tags but preserve plain text
                    $value = strip_tags($value);

                    // Trim whitespace
                    $value = trim($value);

                    // Collapse excessive horizontal whitespace (keep newlines in bio-like fields)
                    $value = preg_replace('/[^\S\n]+/', ' ', $value);
                    $value = preg_replace('/\n{3,}/', "\n\n", $value);
                }
            });

            $request->merge($input);
        }

        return $next($request);
    }
}
