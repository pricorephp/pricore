<?php

use App\Domains\Repository\Actions\CollectRefsAction;
use App\Domains\Repository\Services\GitProviders\GenericGitProvider;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

it('uses one advertisement for the access check and both ref lists', function () {
    $sha = str_repeat('a', 40);
    $tag = str_repeat('b', 40);
    Process::fake(['*' => Process::result(output: "{$sha}\trefs/heads/feature/dev\n{$tag}\trefs/tags/v1.0.0\n")]);
    $provider = new GenericGitProvider('git@git.example.test:acme/package.git', []);

    $provider->ensureRepositoryAccess();
    $refs = app(CollectRefsAction::class)->handle($provider);

    expect($refs->tags->toCollection()->sole()->commit)->toBe($tag)
        ->and($refs->branches->toCollection()->sole()->name)->toBe('feature/dev')
        ->and($refs->branches->toCollection()->sole()->commit)->toBe($sha);

    Process::assertRanTimes(fn (PendingProcess $process) => true, 1);
    Process::assertRan(fn (PendingProcess $process) => $process->command === [
        'git', 'ls-remote', '--refs', '--heads', '--tags', '--', 'git@git.example.test:acme/package.git',
    ]);
});

it('accepts an empty advertisement and checks access again on the next sync', function () {
    Process::fake(['*' => Process::sequence()
        ->push(Process::result())
        ->push(Process::result(output: str_repeat('a', 40)."\trefs/heads/main\n"))]);
    $provider = new GenericGitProvider('git@git.example.test:acme/package.git', []);

    $provider->ensureRepositoryAccess();
    expect($provider->getTags())->toBe([])->and($provider->getBranches())->toBe([]);

    $provider->ensureRepositoryAccess();
    expect(array_column($provider->getBranches(), 'name'))->toBe(['main']);
});
