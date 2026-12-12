<?php

namespace Hibira\Laravel\Chat\Local\Http;

use Closure;
use Hibira\Laravel\Chat\Local\ChatError;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Answers every error on the chat routes with the spec's shape:
 * {"error": {"code": "...", "message": "..."}}. Unexpected errors are
 * reported to your exception handler and answered without details.
 */
class RenderChatErrors
{
    public function handle(Request $request, Closure $next)
    {
        try {
            $response = $next($request);
        } catch (Throwable $e) {
            return self::render($e);
        }
        // Middleware further out (auth) may have produced a redirect or HTML.
        if (property_exists($response, 'exception') && $response->exception instanceof Throwable) {
            return self::render($response->exception);
        }

        return $response;
    }

    public static function render(Throwable $e): JsonResponse
    {
        if ($e instanceof ChatError) {
            return new JsonResponse($e->body(), $e->status());
        }
        if ($e instanceof AuthenticationException) {
            return self::error(401, 'unauthenticated', 'Sign in first.');
        }
        if ($e instanceof \Illuminate\Session\TokenMismatchException) {
            return self::error(419, 'unauthenticated', 'The CSRF token is missing or expired. Send X-CSRF-TOKEN.');
        }
        if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
            return self::error(404, 'not_found', 'Not found.');
        }
        if ($e instanceof \Illuminate\Auth\Access\AuthorizationException) {
            return self::error(403, 'forbidden', 'Not allowed.');
        }
        if ($e instanceof ValidationException) {
            return self::error(422, 'invalid', $e->getMessage(), $e->errors());
        }
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $codes = [401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found', 405 => 'invalid', 409 => 'conflict', 413 => 'too_large', 419 => 'unauthenticated', 429 => 'rate_limited'];
            $response = self::error($status, $codes[$status] ?? 'error', $status === 429 ? 'Too many requests.' : ($e->getMessage() ?: 'Request failed.'));
            foreach ($e->getHeaders() as $name => $value) {
                $response->headers->set($name, $value);
            }

            return $response;
        }
        report($e);

        return self::error(500, 'error', 'Something went wrong.');
    }

    protected static function error(int $status, string $code, string $message, ?array $details = null): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== null) {
            $error['details'] = $details;
        }

        return new JsonResponse(['error' => $error], $status);
    }
}
