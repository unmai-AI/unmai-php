<?php

namespace Unmai\Auth;

use Illuminate\Http\Request;
use RuntimeException;

final class LaravelAuth
{
    public function __construct(private Auth $auth) {}

    public function __invoke(Request $request, string $action)
    {
        abort_unless($request->isJson(), 415);
        $session = $request->session();
        $state = $session->get('unmai', []);
        try {
            $body = $this->auth->handle($action, $request->json()->all(), $state, $request->ip(),
                (string) $request->header('Origin'), $request->isSecure(), fn () => $session->migrate(true));

            return response()->json($body)->header('Cache-Control', 'private, no-store');
        } catch (RuntimeException $e) {
            return response()->json(['error' => 'Authentication failed'], in_array($e->getCode(), [400, 401, 403, 409, 422, 429], true) ? $e->getCode() : 503)
                ->header('Cache-Control', 'private, no-store');
        } finally {
            $session->put('unmai', $state);
        }
    }
}
