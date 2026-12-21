<?php

use App\Services\Inertia\PageEntry;
use Illuminate\Support\Facades\File;

it('uses the page from Pricore itself', function () {
    expect(PageEntry::path('dashboard'))->toBe('resources/js/pages/dashboard.tsx');
});

it('falls back to a page shipped by an installed package', function () {
    $directory = base_path('vendor/pricorephp/zz-page-entry-test');
    File::ensureDirectoryExists("{$directory}/resources/js/pages/extra");
    File::put("{$directory}/resources/js/pages/extra/page.tsx", 'export default () => null;');

    try {
        expect(PageEntry::path('extra/page'))
            ->toBe('vendor/pricorephp/zz-page-entry-test/resources/js/pages/extra/page.tsx');
    } finally {
        File::deleteDirectory($directory);
    }
});

it('keeps the default path for an unknown page', function () {
    expect(PageEntry::path('does/not-exist'))->toBe('resources/js/pages/does/not-exist.tsx');
});
