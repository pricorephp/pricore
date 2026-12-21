<?php

namespace App\Services\OpenApi;

use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Support\Str;

/**
 * Documents the token scope each endpoint requires, read from its `scope:*` middleware.
 */
class DocumentRequiredScope extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $middleware = collect($routeInfo->route->gatherMiddleware())
            ->first(fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'scope:'));

        if (! is_string($middleware)) {
            return;
        }

        $scope = Str::after($middleware, 'scope:');

        $operation->description(trim("{$operation->description}\n\nRequires the `{$scope}` scope."));
    }
}
