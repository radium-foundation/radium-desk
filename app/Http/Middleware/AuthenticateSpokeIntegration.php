<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer check used by spoke /api/integrations/v1/* receivers.
 * Accepts the shared Desk integration token (Authorization: Bearer, or X-Desk-Token).
 * Fails closed with 401 when the token is missing, wrong, or not configured.
 */
final class AuthenticateSpokeIntegration
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = $this->configuredTokens();
        $provided = $this->extractToken($request);

        if ($configured === [] || $provided === null || ! $this->matches($configured, $provided)) {
            return response()->json([
                'status' => 401,
                'message' => 'Unauthorized',
            ], 401);
        }

        return $next($request);
    }

    /**
     * @return list<string>
     */
    private function configuredTokens(): array
    {
        $tokens = config('spoke_integration.tokens', []);

        if (! is_array($tokens)) {
            return [];
        }

        $normalized = [];

        foreach ($tokens as $token) {
            if (! is_string($token)) {
                continue;
            }

            $token = trim($token);

            if ($token !== '') {
                $normalized[$token] = $token;
            }
        }

        return array_values($normalized);
    }

    /**
     * @param  list<string>  $configured
     */
    private function matches(array $configured, string $provided): bool
    {
        foreach ($configured as $token) {
            if (hash_equals($token, $provided)) {
                return true;
            }
        }

        return false;
    }

    private function extractToken(Request $request): ?string
    {
        $header = $request->header('Authorization');

        if (is_string($header) && str_starts_with($header, 'Bearer ')) {
            $token = trim(substr($header, 7));

            return $token !== '' ? $token : null;
        }

        $alternate = $request->header('X-Desk-Token');

        if (is_string($alternate) && trim($alternate) !== '') {
            return trim($alternate);
        }

        return null;
    }
}
