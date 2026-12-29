<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DashboardSessionSync
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Horizon renders its own HTML layout outside the Vue app.
        if ($response->isOk() && str_starts_with($response->headers->get('Content-Type', ''), 'text/html')) {
            $response->setContent(str_replace(
                '</head>',
                '<script src="/js/session-sync.js"></script></head>',
                $response->getContent()
            ));
        }

        return $response;
    }
}
