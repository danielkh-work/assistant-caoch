<?php

namespace App\Exceptions;

use App\Http\Responses\BaseResponse;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;
use Illuminate\Auth\Access\AuthorizationException;


class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->renderable(function (Throwable $e, $request) {
            if ($request->is("api/*")) {
                // abort(403) and friends raise a Symfony HttpException, which
                // is not in the table below and so fell through to `default`:
                // every abort(403) in this application was reaching API
                // clients as a 500 "Internal Server Error". Honour the status
                // the caller actually asked for.
                if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                    && ! $e instanceof \Illuminate\Http\Exceptions\HttpResponseException) {
                    $status = $e->getStatusCode();

                    if (!app()->runningUnitTests()) {
                        DB::rollback();
                    }

                    return (new BaseResponse($status, $status, $e->getMessage() ?: 'Request refused', []))
                        ->toResponse($request);
                }

                $httpCode = $statusCode = match (class_basename($e)) {
                    "NotFoundHttpException" => 404,
                    "MethodNotAllowedHttpException" => 405,
                    "AuthenticationException",
                     "AuthorizationException" => 401,
                    "QueryException" => 500,
                    "HttpResponseException" => 403,
                    "UnauthorizedException" => 403,
                    default => 500
                };

                $msg = match (class_basename($e)) {
                    "NotFoundHttpException" => ($e->getMessage() == "") ? "Invalid Route Requested" : "Requested resource not found",
                    "MethodNotAllowedHttpException" => "Invalid method Used",
                    "AuthenticationException" => "Invalid or Expired Token",
                    "AuthorizationException" => "Access Denied",
                    "QueryException" => "SQL Error",
                    "HttpResponseException" => "You are not authorized to perform this operation",
                    "UnauthorizedException" => $e->getMessage() ?: "You do not have permission to perform this action",
                    default => "Internal Server Error",
                };

                if (!app()->runningUnitTests()) {
                    DB::rollback();
                }

                return (new BaseResponse($httpCode, $statusCode, $e->getMessage() ?: $msg, []))
                    ->toResponse($request);
            }
        });

    }

    // public function render($request, Throwable $exception)
    // {
    //     if ($request->is('api/*')) {
    //         if (
    //             $exception instanceof ValidationException
    //         ) {
    //             return $this->customException($exception, $request);
    //         }
    //     }

    //     return parent::render($request, $exception);
    // }

    public function render($request, Throwable $exception)
    {
        if ($request->is('api/*')) {
            if ($exception instanceof ValidationException) {
                return $this->customException($exception, $request);
            }

            if ($exception instanceof AuthorizationException) {
                return response()->json([
                    'message' => 'You do not have permission to view this league.'
                ], 403);
            }
        }

        return parent::render($request, $exception);
    }

    protected function customException(ValidationException $e, $request = null)
    {
        $request = $request ?? request();

        if ($request->is('api/*')) {
            DB::rollback();

            return (new BaseResponse(
                STATUS_CODE_UNPROCESSABLE,
                STATUS_CODE_UNPROCESSABLE,
                $e->validator->errors()->first()
            ))->toResponse($request);
        }
    }
}
