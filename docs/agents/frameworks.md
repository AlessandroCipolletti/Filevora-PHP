# Frameworks

There is no Laravel, Symfony, React, Next.js, Express, Fastify, or Hono adapter. The host builds a `Filevora\Http\Request` and calls `Handler::handle`.

Plain PHP is `Request::fromGlobals()` and `$response->send()`. `php bin/filevora init` writes that script.

## Laravel

Register one route. `PUT` part bodies must stay raw. Use `$request->getContent()`, not a parsed JSON body.

```php
Route::any('/api/files/{path?}', function (\Illuminate\Http\Request $request) use ($handler) {
    $headers = [];
    foreach ($request->headers->all() as $name => $values) {
        $headers[strtolower((string) $name)] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
    }
    $suffix = trim((string) $request->route('path'), '/');
    $incoming = new \Filevora\Http\Request(
        $request->getMethod(),
        '/api/files' . ($suffix === '' ? '' : '/' . $suffix),
        $headers,
        $request->getContent(),
        $request->query->all(),
    );
    $response = $handler->handle($incoming);

    return response($response->body, $response->status, $response->headers);
})->where('path', '.*');
```

Keep the principal in your auth middleware and return it from `authenticate`. Do not read `tenantId` from the JSON body.

## Symfony

Map one controller to `/api/files/{path}` with `requirements: { path: '.*' }`. Build `Filevora\Http\Request` from `$request->getMethod()`, the path, headers, `$request->getContent()`, and `$request->query->all()`. Return a `Symfony\Component\HttpFoundation\Response` with the Filevora status, headers, and body.

Part uploads need the raw body. Do not enable a form decoder on that route.

## Workers

Run `php bin/filevora worker` as its own process. Laravel queues and Symfony Messenger are not the Filevora queue. One worker is enough for the filesystem queue. Several workers are safe only when `REDIS_URL` is set, and they still do not share a queue with a Node BullMQ worker.
