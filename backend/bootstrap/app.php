<?php

use App\Exceptions\BusinessRuleException;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\MeasureRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Formato único de erro da API (web e futuros apps):
 * {"error": {"code": "...", "message": "...", "fields": {...}?}}
 */
$error = fn (string $code, string $message, int $status, array $extra = []) => response()->json(
    ['error' => array_merge(['code' => $code, 'message' => $message], $extra)],
    $status,
);

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->statefulApi();
        // 1.40 (M5): requisições por minuto, tempo de resposta e erros (só números, no cache).
        $middleware->api(append: [MeasureRequests::class]);
        $middleware->throttleApi();
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') ? explode(',', env('TRUSTED_PROXIES')) : null);
        // API não redireciona para tela de login: responde 401.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($error): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);
        $exceptions->dontReport([BusinessRuleException::class]);

        $exceptions->render(fn (BusinessRuleException $e) => $error($e->errorCode, $e->getMessage(), $e->status, array_filter([
            'fields' => $e->fields,
            'details' => $e->details,
        ])));
        $exceptions->render(fn (ValidationException $e) => $error(
            'validation_failed', 'Verifique os campos informados.', 422, ['fields' => $e->errors()],
        ));
        $exceptions->render(fn (AuthenticationException $e) => $error('unauthenticated', 'Faça login para continuar.', 401));
        $exceptions->render(fn (AuthorizationException|AccessDeniedHttpException $e) => $error(
            'forbidden', 'Você não tem permissão para esta ação.', 403,
        ));
        $exceptions->render(fn (ModelNotFoundException|NotFoundHttpException $e) => $error('not_found', 'Não encontrado.', 404));
        $exceptions->render(fn (ThrottleRequestsException $e) => $error(
            'too_many_requests', 'Muitas tentativas. Aguarde um pouco e tente de novo.', 429,
        )->withHeaders($e->getHeaders()));
        $exceptions->render(function (Throwable $e, Request $request) use ($error) {
            if ($e instanceof TokenMismatchException || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 419)) {
                return $error('csrf_mismatch', 'Sessão expirada. Recarregue a página.', 419);
            }
            if ($e instanceof HttpExceptionInterface) {
                return $error('http_error', 'Requisição inválida.', $e->getStatusCode());
            }
            if (config('app.debug')) {
                return null; // detalhes do erro só em desenvolvimento
            }

            return $error('server_error', 'Erro inesperado. Tente novamente; se persistir, informe o código '
                .$request->attributes->get('request_id').'.', 500);
        });
    })->create();
