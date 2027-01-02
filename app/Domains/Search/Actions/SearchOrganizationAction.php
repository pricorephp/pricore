<?php

namespace App\Domains\Search\Actions;

use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Domains\Search\Contracts\Data\SearchPackageData;
use App\Domains\Search\Contracts\Data\SearchProjectData;
use App\Domains\Search\Contracts\Data\SearchRepositoryData;
use App\Http\Data\SearchData;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class SearchOrganizationAction
{
    public const int LIMIT = 10;

    public function __construct(
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    public function handle(Organization $organization, string $search, User|AccessToken|null $actor): SearchData
    {
        if ($search === '') {
            return new SearchData(packages: [], repositories: []);
        }

        $packages = $this->whereContains($this->packageAccessResolver->visiblePackagesQuery($actor, $organization), ['packages.name', 'packages.description'], $search)
            ->orderByRaw('mirror_uuid is not null')
            ->orderBy('name')
            ->limit(static::LIMIT)
            ->get()
            ->map(fn (Package $package) => SearchPackageData::fromModel($package, $organization))
            ->all();

        $repositories = $this->whereContains($organization->repositories()->getQuery(), ['name'], $search)
            ->orderBy('name')
            ->limit(static::LIMIT)
            ->get()
            ->each(fn (Repository $repository) => $repository->setRelation('organization', $organization))
            ->map(fn (Repository $repository) => SearchRepositoryData::fromModel($repository))
            ->all();

        $projects = $this->whereContains($organization->projects()->getQuery(), ['name'], $search)
            ->orderBy('name')
            ->limit(static::LIMIT)
            ->get()
            ->map(fn (Project $project) => SearchProjectData::fromModel($project, $organization))
            ->all();

        return new SearchData(packages: $packages, repositories: $repositories, projects: $projects);
    }

    /**
     * Matches the search as literal text: `_` and `%` are valid in package
     * names and would otherwise act as LIKE wildcards.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<int, literal-string>  $columns
     * @return Builder<TModel>
     */
    protected function whereContains(Builder $query, array $columns, string $search): Builder
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
        $operator = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

        return $query->where(function (Builder $query) use ($columns, $operator, $pattern) {
            foreach ($columns as $column) {
                $query->orWhereRaw("{$column} {$operator} ? escape '!'", [$pattern]);
            }
        });
    }
}
