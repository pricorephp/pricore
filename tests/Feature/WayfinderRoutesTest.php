<?php

use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;

uses(WithConsoleEvents::class);

it('generates frontend routes without the application url of the build', function () {
    $path = storage_path('framework/testing/wayfinder-'.uniqid());
    URL::useOrigin('http://build.example');

    try {
        $this->artisan('wayfinder:generate', [
            '--path' => $path,
            '--with-form' => true,
            '--skip-database' => true,
        ])->assertSuccessful();

        $files = collect(File::allFiles($path));

        expect($files->map->getContents()->implode("\n"))
            ->toContain("url: '/login'")
            ->not->toContain('build.example');
    } finally {
        File::deleteDirectory($path);
    }
});
