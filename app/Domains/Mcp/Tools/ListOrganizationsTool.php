<?php

namespace App\Domains\Mcp\Tools;

use App\Domains\Mcp\Tools\Concerns\InteractsWithOrganization;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-organizations')]
#[Description('List the Pricore organizations you are a member of, with your role and the Composer repository URL of each.')]
#[IsReadOnly]
class ListOrganizationsTool extends Tool
{
    use InteractsWithOrganization;

    public function __construct(
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->user($request);

        $organizations = $user->organizations()
            ->orderBy('name')
            ->get();

        $packagesCounts = $this->visiblePackagesCounts($user, $organizations);

        return Response::structured(['organizations' => $organizations->map(fn (Organization $organization): array => [
            'slug' => $organization->slug,
            'name' => $organization->name,
            'role' => $organization->pivot?->role->value,
            'packages_count' => $packagesCounts[$organization->uuid] ?? 0,
            'composer_repository_url' => url("/{$organization->slug}"),
        ])->all()]);
    }

    /**
     * The number of packages the user can see, per organization uuid, in a
     * single query.
     *
     * @param  Collection<int, Organization>  $organizations
     * @return array<string, int>
     */
    private function visiblePackagesCounts(User $user, Collection $organizations): array
    {
        if ($organizations->isEmpty()) {
            return [];
        }

        return Package::query()
            ->where(function (Builder $query) use ($user, $organizations) {
                foreach ($organizations as $organization) {
                    $query->orWhereIn('packages.uuid', $this->packageAccessResolver
                        ->visiblePackagesQuery($user, $organization)
                        ->select('packages.uuid'));
                }
            })
            ->groupBy('packages.organization_uuid')
            ->selectRaw('packages.organization_uuid, count(*) as packages_count')
            ->pluck('packages_count', 'organization_uuid')
            ->map(fn (int|string $count): int => (int) $count)
            ->all();
    }

    /**
     * @return array<string, never>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
