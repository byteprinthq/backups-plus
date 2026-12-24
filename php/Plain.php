<?php

declare(strict_types=1);

namespace Backups;

use Closure;
use Illuminate\Http\Request;
use Node\Trouble;
use Symfony\Component\HttpFoundation\Response;

/**
 * What we say is in the language of the person. What the program on the node could not do is said in our words: they know that it is about
 * backups, and say what to do now.
 */
final readonly class Plain
{
    public function handle(Request $request, Closure $next): Response
    {
        return Language::of($request->user(), function () use ($request, $next): Response {
            $response = $next($request);
            $trouble = $response->exception ?? null;

            if (Tables::lack($trouble)) {
                return (new Refusal('tables', [], 503))->render();
            }

            return $trouble instanceof Trouble ? (new Refusal($trouble->reason, [], max(400, $response->getStatusCode())))->render() : $response;
        });
    }
}
