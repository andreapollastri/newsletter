<?php

namespace App\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Errors of the API as problem details (RFC 9457): `type`, `title`, `status`, `detail`, and for a
 * validation problem the `errors` by field. `message` repeats `detail` for clients written for 2.x.
 */
final class ApiProblem
{
    public static function from(Throwable $e): ?JsonResponse
    {
        [$status, $detail, $extra, $headers] = match (true) {
            $e instanceof ValidationException => [422, $e->getMessage(), ['errors' => $e->errors()], []],
            $e instanceof AuthenticationException => [401, __('Send a valid token: Authorization: Bearer …'), [], []],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), $e->getMessage(), [], $e->getHeaders()],
            default => [null, null, [], []],
        };

        if ($status === null) {
            return null;
        }

        $title = Response::$statusTexts[$status] ?? 'Error';
        $detail = $detail !== '' ? $detail : $title;

        return response()->json(
            ['type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => $detail, 'message' => $detail] + $extra,
            $status,
            $headers + ['Content-Type' => 'application/problem+json'],
        );
    }
}
