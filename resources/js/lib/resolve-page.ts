import type { ResolvedComponent } from '@inertiajs/react';

type PageLoaders = Record<string, () => Promise<ResolvedComponent>>;

/**
 * Resolve an Inertia page from Pricore's own pages, falling back to the
 * `resources/js/pages` directory of installed packages.
 */
export async function resolvePage(
    name: string,
    pages: PageLoaders,
    packagePages: PageLoaders,
): Promise<ResolvedComponent> {
    const packagePagePath = Object.keys(packagePages).find((path) =>
        path.endsWith(`/resources/js/pages/${name}.tsx`),
    );

    const page =
        pages[`./pages/${name}.tsx`] ??
        (packagePagePath ? packagePages[packagePagePath] : undefined);

    if (!page) {
        throw new Error(`Page not found: ${name}`);
    }

    return page();
}
