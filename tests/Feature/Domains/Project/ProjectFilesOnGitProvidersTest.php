<?php

use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Services\GitProviders\BitbucketProvider;
use App\Domains\Repository\Services\GitProviders\GenericGitProvider;
use App\Domains\Repository\Services\GitProviders\GitHubProvider;
use App\Domains\Repository\Services\GitProviders\GitLabProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

it('reads branches, files and history from GitLab', function () {
    Http::fake([
        'gitlab.com/api/v4/projects/acme%2Fshop/repository/branches/main' => Http::response(['commit' => ['id' => 'c0ffee']]),
        'gitlab.com/api/v4/projects/acme%2Fshop/repository/tree*&page=2' => Http::response([['type' => 'blob', 'name' => 'composer.lock', 'path' => 'app/composer.lock']]),
        'gitlab.com/api/v4/projects/acme%2Fshop/repository/tree*' => Http::response(array_fill(0, 100, ['type' => 'blob', 'name' => 'a.php', 'path' => 'a.php'])),
        'gitlab.com/api/v4/projects/acme%2Fshop/repository/commits*' => Http::response([['id' => 'abc', 'committed_date' => '2026-11-01T12:00:00.000+02:00']]),
        'gitlab.com/api/v4/projects/acme%2Fshop' => Http::response(['default_branch' => 'main']),
    ]);
    $provider = new GitLabProvider('acme/shop', ['token' => 'token']);

    expect($provider->resolveBranch())->name->toBe('main')->commit->toBe('c0ffee')
        ->and($provider->findFiles('c0ffee', 'composer.lock'))->toBe(['app/composer.lock'])
        ->and($provider->getLastCommit('c0ffee', 'app/composer.lock')?->committedAt?->toIso8601String())->toBe('2026-11-01T10:00:00+00:00');
});

it('reads branches, files and history from Bitbucket', function () {
    Http::fake([
        'api.bitbucket.org/2.0/repositories/acme/shop/refs/branches/release/2' => Http::response(['target' => ['hash' => 'c0ffee']]),
        'api.bitbucket.org/2.0/repositories/acme/shop/src/c0ffee/?page=2' => Http::response(['values' => [['type' => 'commit_file', 'path' => 'app/composer.lock']]]),
        'api.bitbucket.org/2.0/repositories/acme/shop/src/*' => Http::response([
            'values' => [['type' => 'commit_file', 'path' => 'composer.lock'], ['type' => 'commit_file', 'path' => 'old-composer.lock']],
            'next' => 'https://api.bitbucket.org/2.0/repositories/acme/shop/src/c0ffee/?page=2',
        ]),
        'api.bitbucket.org/2.0/repositories/acme/shop/commits/*' => Http::response(['values' => [['hash' => 'abc', 'date' => '2026-11-01T10:00:00+00:00']]]),
    ]);
    $provider = new BitbucketProvider('acme/shop', ['email' => 'user@example.com', 'api_token' => 'token']);

    expect($provider->resolveBranch('release/2')->commit)->toBe('c0ffee')
        ->and($provider->findFiles('c0ffee', 'composer.lock'))->toBe(['composer.lock', 'app/composer.lock'])
        ->and($provider->getLastCommit('c0ffee', 'composer.lock')?->sha)->toBe('abc');
});

it('asks GitHub for the raw file when it is over 1 MB', function () {
    Http::fake(fn (Request $request) => $request->hasHeader('Accept', 'application/vnd.github.raw+json')
        ? Http::response('the lock file')
        : Http::response(['content' => '', 'encoding' => 'none']));

    expect((new GitHubProvider('acme/shop', ['token' => 'token']))->getFileContent('main', 'composer.lock'))->toBe('the lock file');
});

it('finds the default branch of any Git server', function () {
    $commit = str_repeat('a', 40);
    Process::fake(["*'ls-remote'*'HEAD'*" => "ref: refs/heads/trunk\tHEAD\n{$commit}\tHEAD\n", '*' => '']);
    $provider = new GenericGitProvider('https://git.example.com/acme/shop.git', []);

    expect($provider->resolveBranch())->name->toBe('trunk')->commit->toBe($commit)
        ->and(fn () => $provider->resolveBranch('gone'))->toThrow(GitProviderException::class, 'gone');
});
