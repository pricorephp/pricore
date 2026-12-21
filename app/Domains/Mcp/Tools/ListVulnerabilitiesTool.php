<?php

namespace App\Domains\Mcp\Tools;

use App\Domains\Mcp\Tools\Concerns\InteractsWithOrganization;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Domains\Security\Actions\CollectRelevantVersionUuidsAction;
use App\Domains\Security\Contracts\Enums\AdvisoryExposure;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\SecurityAdvisoryMatch;
use App\Models\SecurityDismissal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-vulnerabilities')]
#[Description('List the security advisories affecting an organization\'s packages, either directly or through their dependencies. Only the latest stable version of each package and the dev branches of packages that are not mirrored are checked, like the Security page, and advisories that an admin dismissed are left out. Exposure tells what a result means: "affected" needs action, as the version itself is vulnerable or allows no fixed version of a dependency; "avoidable" also allows versions past the affected ones, so updating the dependency is usually enough; "development" concerns a require-dev dependency.')]
#[IsReadOnly]
class ListVulnerabilitiesTool extends Tool
{
    use InteractsWithOrganization;

    protected const LIMIT = 200;

    public function __construct(
        protected CollectRelevantVersionUuidsAction $collectRelevantVersionUuidsAction,
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $organization = $this->organization($request);

        $validated = $request->validate([
            'package' => ['nullable', 'string', 'max:255'],
            'severity' => ['nullable', Rule::enum(AdvisorySeverity::class)],
            'exposure' => ['nullable', Rule::enum(AdvisoryExposure::class)],
        ]);

        $relevantVersionUuids = $this->collectRelevantVersionUuidsAction->handle(
            $organization,
            $this->packageAccessResolver->visiblePackagesQuery($this->user($request), $organization),
        );

        // Sort before limiting so the most urgent advisories are never the ones cut off
        $matches = SecurityAdvisoryMatch::query()
            ->select('security_advisory_matches.*')
            ->joinSub($relevantVersionUuids, 'relevant_versions', 'relevant_versions.uuid', '=', 'security_advisory_matches.package_version_uuid')
            ->join('security_advisories', 'security_advisories.uuid', '=', 'security_advisory_matches.security_advisory_uuid')
            ->whereNotExists(SecurityDismissal::forOuterMatch())
            ->with(['advisory', 'packageVersion.package'])
            ->when($validated['package'] ?? null, fn (Builder $query, string $package) => $query
                ->whereHas('packageVersion.package', fn (Builder $query) => $query->where('name', $package)))
            ->when($validated['severity'] ?? null, fn (Builder $query, string $severity) => $query
                ->where('security_advisories.severity', $severity))
            ->when($validated['exposure'] ?? null, fn (Builder $query, string $exposure) => $query
                ->where('security_advisory_matches.exposure', $exposure))
            ->tap(function (Builder $query) {
                $query->orderByRaw('security_advisory_matches.exposure = ? DESC', [AdvisoryExposure::Affected->value]);

                $severities = collect(AdvisorySeverity::cases())->sortByDesc(fn (AdvisorySeverity $severity) => $severity->weight());

                foreach ($severities as $severity) {
                    $query->orderByRaw('security_advisories.severity = ? DESC', [$severity->value]);
                }
            })
            ->orderBy('security_advisory_matches.uuid')
            ->limit(self::LIMIT + 1)
            ->get();

        if ($matches->isEmpty()) {
            return Response::text('No known vulnerabilities affect these packages.');
        }

        $truncated = $matches->count() > self::LIMIT;

        return Response::structured(array_filter([
            'vulnerabilities' => $matches->take(self::LIMIT)->map(fn (SecurityAdvisoryMatch $match): array => [
                'package' => $match->packageVersion->package->name,
                'version' => $match->packageVersion->version,
                'match_type' => $match->match_type->value,
                'affected_package' => $match->dependency_name ?? $match->advisory->package_name,
                'affected_versions' => $match->advisory->affected_versions,
                'exposure' => $match->exposure->value,
                'fixed_in' => $match->fixed_in,
                'advisory_id' => $match->advisory->advisory_id,
                'title' => $match->advisory->title,
                'severity' => $match->advisory->severity->value,
                'cve' => $match->advisory->cve,
                'link' => $match->advisory->link,
            ])->values()->all(),
            'truncated' => $truncated,
            'note' => $truncated
                ? 'Only the '.self::LIMIT.' most urgent matches are shown. Filter by package, severity or exposure to see the rest.'
                : null,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'organization' => $this->organizationSchema($schema),
            'package' => $schema->string()->description('Only show advisories for this package, e.g. acme/billing.'),
            'severity' => $schema->string()->enum(array_column(AdvisorySeverity::cases(), 'value'))->description('Only show advisories of this severity.'),
            'exposure' => $schema->string()->enum(array_column(AdvisoryExposure::cases(), 'value'))->description('Only show advisories with this exposure.'),
        ];
    }
}
