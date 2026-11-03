<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use App\Support\OutletContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOutletSelected
{
    public function __construct(private readonly OutletContext $outletContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->outletContext->id($request) === null) {
            return ApiResponse::error(
                'Pilih outlet terlebih dahulu untuk melanjutkan.',
                Response::HTTP_CONFLICT,
                null,
                ['requires_outlet_selection' => true],
                'outlet_required',
            );
        }

        return $next($request);
    }
}
