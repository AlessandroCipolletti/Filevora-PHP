# Frameworks

There is no Laravel, Symfony, React, Next.js, Express, Fastify, or Hono package in this repository. The host passes a PSR-7 request to `Handler::handle()` and sends the PSR-7 response it gets back.

Plain PHP: `$handler->serveGlobals()`. `php bin/filevora init` writes a script that does this. Any other host: build a `Psr\Http\Message\ServerRequestInterface` with the host's PSR-7 bridge, call `handle()`, and send the returned `ResponseInterface`.

Filevora does not install a PSR-7 bridge for any framework. Bridges such as `symfony/psr-http-message-bridge` or `laravel/*` adapters are host dependencies. This package does not test them.

## Rules that apply to every framework

- Part uploads (`PUT /sessions/:id/parts/:n`) must keep the raw body. Pass the body stream through. Do not enable a form or JSON decoder on that route.
- The host authenticates the caller in `authenticate`. Take `tenantId` from the authenticated principal. Never read it from the JSON body.
- Do not expose the `/files` routes without the host's own auth middleware in front of them. `/content/:token` and `/public/...` are the only unauthenticated routes, and they are signed or public by design.

## Laravel (host-side pattern, not tested here)

Mount one catch-all route that hands the request to the handler. Convert the Laravel request to PSR-7 with a bridge, call `handle()`, and convert the PSR-7 response back.

```php
Route::any('/api/files/{path?}', function (\Illuminate\Http\Request $request) use ($handler) {
    // $psr7 = $bridge->createRequest($request);   // host's PSR-7 bridge
    // $psr = $handler->handle($psr7);
    // return $foundation->createResponse($psr);   // host's PSR-7 bridge
})->where('path', '.*');
```

Keep the principal in your auth middleware and return it from `authenticate`.

## Symfony (host-side pattern, not tested here)

Map one controller to `/api/files/{path}` with `requirements: ['path' => '.*']`. Convert the Symfony request to PSR-7 with a bridge, call `handle()`, and convert the result back to a `Symfony\Component\HttpFoundation\Response`.

## Workers

Run `php bin/filevora worker` as its own process. Laravel queues and Symfony Messenger are not the Filevora queue. One worker is enough for the filesystem queue. Several workers are safe only with `REDIS_URL` set, and they do not share a queue with a Node BullMQ worker.

For a single drain in a cron or deploy hook, use `php bin/filevora worker --once`.
