<?php

use App\Domains\Package\Http\Controllers\Api\ArtifactUploadController;
use App\Http\Controllers\Composer\DistController;
use App\Http\Controllers\Composer\MalwareSummaryController;
use App\Http\Controllers\Composer\MetadataController;
use App\Http\Controllers\Composer\NotifyBatchController;
use App\Http\Controllers\Composer\PackageController;
use App\Http\Controllers\Composer\SecurityAdvisoryApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('{organization:slug}')
    ->middleware('composer.token:allow-anonymous')
    ->group(function () {
        // Root packages.json - returns metadata-url template
        Route::get('packages.json', [PackageController::class, 'index'])
            ->name('composer.packages.index');

        // Individual package metadata (Composer v2 format)
        Route::get('p2/{vendor}/{package}.json', [MetadataController::class, 'show'])
            ->name('composer.metadata.show')
            ->where(['vendor' => '[a-z0-9_.-]+', 'package' => '[a-z0-9_.-]+']);

        // Dev versions metadata
        Route::get('p2/{vendor}/{package}~dev.json', [MetadataController::class, 'showDev'])
            ->name('composer.metadata.showDev')
            ->where(['vendor' => '[a-z0-9_.-]+', 'package' => '[a-z0-9_.-]+']);

        // Dist archive download
        Route::get('dists/{vendor}/{package}/{version}/{reference}.zip', [DistController::class, 'download'])
            ->name('composer.dist.download')
            ->where(['vendor' => '[a-z0-9_.-]+', 'package' => '[a-z0-9_.-]+', 'version' => '[a-zA-Z0-9_./-]+', 'reference' => '[a-f0-9]+']);

        // Download notification endpoint
        Route::post('notify-batch', NotifyBatchController::class)
            ->name('composer.notify-batch');

        // Malware list (Composer 2.10+ blocks what is on it)
        Route::get('malware-summary.json', MalwareSummaryController::class)
            ->name('composer.malware-summary');

        // Security advisories endpoint (Composer audit support)
        Route::post('api/security-advisories', [SecurityAdvisoryApiController::class, 'index'])
            ->name('composer.security-advisories');
    });

// Publishing always requires a token, even when anonymous access is allowed
Route::prefix('{organization:slug}')
    ->middleware('composer.token')
    ->group(function () {
        Route::post('api/packages/upload', ArtifactUploadController::class)
            ->middleware(['json', 'composer.publish', 'throttle:artifact-uploads'])
            ->name('composer.packages.upload');
    });
