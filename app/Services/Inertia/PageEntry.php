<?php

namespace App\Services\Inertia;

class PageEntry
{
    /**
     * The Vite entry of an Inertia page: one of Pricore's own pages, or one shipped
     * in the `resources/js/pages` directory of an installed package (see resolve-page.ts).
     */
    public static function path(string $component): string
    {
        $path = "resources/js/pages/{$component}.tsx";

        if (file_exists(base_path($path))) {
            return $path;
        }

        $packagePages = glob(base_path("vendor/pricorephp/*/{$path}")) ?: [];

        if ($packagePages === []) {
            return $path;
        }

        return ltrim(str_replace(base_path(), '', $packagePages[0]), '/');
    }
}
