<?php

namespace App\Data;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ApiError extends HttpException
{
    public function __construct(int $status, public readonly string $errorCode, string $message, array $headers = [])
    {
        parent::__construct($status, $message, null, $headers);
    }

    public static function format(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();
        if (!$request->is('api/*') || $status < 400) {
            return $response;
        }

        $error = $request->attributes->get('chronos_error');
        $body = json_decode($response->getContent() ?: '{}', true) ?? [];
        [$code, $message] = match ($status) {
            401 => ['unauthenticated', 'Требуется вход.'],
            403 => ['forbidden', 'У роли нет доступа к операции.'],
            404 => ['not_found', 'Объект не найден или недоступен.'],
            419 => ['csrf_expired', 'Срок проверки сессии истёк. Повторите действие.'],
            422 => ['invalid_fields', isset($body['errors']) ? 'Проверьте поля запроса.' : ($body['message'] ?? 'Проверьте поля.')],
            429 => ['locked', 'Вход временно заблокирован.'],
            default => ['request_failed', 'Запрос не выполнен.'],
        };
        $response->headers->set('Content-Type', 'application/json');
        $response->setContent(json_encode(['error' => [
            'code' => $error?->errorCode ?? $code,
            'message' => $error?->getMessage() ?? $message,
            'request_id' => (string) Str::uuid(),
            ...isset($body['errors']) ? ['fields' => $body['errors']] : [],
        ]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $response;
    }

    public function render(Request $request): false
    {
        $request->attributes->set('chronos_error', $this);

        return false;
    }
}
