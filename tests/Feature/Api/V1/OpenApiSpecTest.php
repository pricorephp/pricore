<?php

use Illuminate\Support\Facades\Artisan;

it('generates a valid OpenAPI specification for the API', function () {
    $path = storage_path('app/openapi-spec-test.json');

    Artisan::call('scramble:export', ['--path' => $path]);

    expect(file_exists($path))->toBeTrue();

    $spec = json_decode((string) file_get_contents($path), true);
    @unlink($path);

    expect($spec['openapi'])->toStartWith('3.');
    expect($spec['info']['title'])->toBe('Pricore API');
    expect($spec['paths'])->not->toBeEmpty();

    // The bearer security scheme is documented and applied globally.
    expect(array_keys($spec['components']['securitySchemes']))->toContain('http');
    expect($spec['components']['securitySchemes']['http']['scheme'])->toBe('bearer');
    expect($spec['security'])->toBe([['http' => []]]);

    // Core resources are present.
    $paths = implode("\n", array_keys($spec['paths']));
    expect($paths)->toContain('organizations');
    expect($paths)->toContain('repositories');
    expect($paths)->toContain('tokens');

    // Data objects are documented by their properties, and lists by their pagination envelope.
    expect(array_keys($spec['components']['schemas']['RepositoryData']['properties']))->toContain('uuid', 'repoIdentifier', 'packagePaths');

    $listSchema = $spec['paths']['/organizations/{organization}/repositories']['get']['responses']['200']['content']['application/json']['schema'];

    expect(array_keys($listSchema['properties']))->toBe(['data', 'links', 'meta'])
        ->and($listSchema['properties']['data']['items']['$ref'])->toBe('#/components/schemas/RepositoryData');

    // Every endpoint has a summary, and names the scope its route requires.
    $operations = collect($spec['paths'])->flatMap(fn (array $path) => array_values($path));

    expect($operations->filter(fn (array $operation) => blank($operation['summary'] ?? null))->pluck('operationId')->all())->toBe([])
        ->and($spec['paths']['/organizations/{organization}/packages']['get']['description'])->toContain('`read:packages`')
        ->and($spec['paths']['/organizations/{organization}/repositories/{repository}']['patch']['description'])->toContain('`tag_format`', '`write:repositories`');
});

it('has an up-to-date specification in the docs', function () {
    $path = storage_path('app/openapi-spec-docs-test.json');

    Artisan::call('scramble:export', ['--path' => $path]);

    $generated = json_decode((string) file_get_contents($path), true);
    @unlink($path);

    $published = json_decode((string) file_get_contents(base_path('docs/public/openapi.json')), true);

    // The server URL depends on the environment the specification is exported in.
    unset($generated['servers'], $published['servers']);

    expect($generated === $published)->toBeTrue('Run `composer api:docs` and commit docs/public/openapi.json.');
});
