<?php

namespace App\Domains\Search\Http\Controllers;

use App\Domains\Search\Actions\SearchOrganizationAction;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SearchController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected SearchOrganizationAction $searchOrganizationAction,
    ) {}

    public function __invoke(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize('view', $organization);

        $search = Str::limit($request->string('query')->trim()->value(), 100, '');

        return response()->json($this->searchOrganizationAction->handle($organization, $search, $request->user()));
    }
}
