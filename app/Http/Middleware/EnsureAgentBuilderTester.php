<?php

namespace App\Http\Middleware;

use App\Support\AgentBuilderAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAgentBuilderTester
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(AgentBuilderAccess::allows($request->user()), 404);

        return $next($request);
    }
}
