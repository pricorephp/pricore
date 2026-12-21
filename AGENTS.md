# AGENTS.md

Guidance for AI coding agents working in this repository. Human contributors should start with [CONTRIBUTING.md](CONTRIBUTING.md).

## Project Overview

Pricore is an open-source private Composer registry for teams to host and distribute PHP packages. Core features: private package hosting, Git integration (GitHub, GitLab, Bitbucket, generic Git), package mirroring from external registries, uploaded zip packages, organizations with role-based membership, token-based Composer authentication, automatic version discovery via webhooks, security advisory scanning, a REST API, an MCP server for AI clients, and a Composer v2-compatible registry API.

## Git Conventions

- Use [Conventional Commits](https://www.conventionalcommits.org/) for commit messages and PR titles (e.g. `feat(ui):`, `fix:`, `refactor:`)
- Keep commit messages to a single-line title

## Development Commands

### Setup

```bash
composer setup              # Install dependencies, copy .env, generate keys, migrate, build frontend
php artisan pricore:install # Create the first user and organization (registration is invite-only by default)
composer worktree:setup     # In a git worktree: own .env, seeded SQLite database, ports and Redis prefixes
```

Personal startup hooks can run `bin/worktree-setup --quiet-if-ready` automatically (see [CONTRIBUTING.md](CONTRIBUTING.md)). The seeded login is `test@example.com` / `password`; the app URL is `APP_URL` in the worktree's `.env`. Use `bin/worktree-setup --force` to start over.

### Development Server

```bash
composer run dev      # Server, queue (Horizon), logs (Pail), Vite and WebSockets (Reverb) concurrently
composer run dev:ssr  # Same, with Inertia SSR
```

### Testing

```bash
composer test                                   # Run all tests (clears config first)
php artisan test tests/Feature/ExampleTest.php  # Run one file
php artisan test --filter=testName              # Run one test by name
```

Tests use **Pest** (`it('does something', function () { ... })`). Create new tests with `php artisan make:test --pest <name>`. Add or update tests for every behaviour change.

### Code Quality

Run these before finishing a change:

```bash
vendor/bin/pint --dirty    # Format changed PHP files
composer run phpstan       # Larastan, level 8
npm run lint               # ESLint
npm run format             # Prettier (resources/)
npm run types              # TypeScript type check
```

### Code Generation

```bash
composer ts                     # Regenerate resources/types/generated.d.ts from PHP DTOs and enums
php artisan wayfinder:generate  # Regenerate typed route functions (runs automatically via the Vite plugin)
```

Commit `resources/types/generated.d.ts` when DTOs or enums marked `#[TypeScript]` change. Wayfinder output (`resources/js/actions`, `resources/js/routes`, `resources/js/wayfinder`) is generated and git-ignored.

### Documentation

User-facing docs live in `docs/` (VitePress): `npm run docs:dev`. Update them when a change affects users or self-hosters. Regenerate the OpenAPI spec with `composer api:docs` after changing the REST API. The REST reference under `docs/api/rest` is generated from that spec, so describe endpoints in the docblocks of the API controllers. New pages need a `description` in their frontmatter and a place in the sidebar (`docs/.vitepress/config.ts`).

## Architecture

### Tech Stack

- **Backend**: Laravel 13, PHP 8.4
- **Frontend**: React 19, Inertia.js v3, TypeScript, Tailwind CSS v4
- **UI components**: Radix UI primitives (shadcn/ui pattern) with CVA variants and Lucide icons
- **Routing**: Laravel Wayfinder generates TypeScript functions for all routes (`@/actions/...`, `@/routes/...`)
- **Queue**: Laravel Horizon (Redis)
- **WebSockets**: Laravel Reverb + Echo
- **Auth**: Laravel Fortify (headless) and Socialite (GitHub/GitLab OAuth); Passport is the OAuth server for MCP clients only
- **MCP**: `laravel/mcp`; tools in `app/Domains/Mcp/Tools` authorize through `OrganizationPolicy`, like controllers
- **DTOs**: Spatie Laravel Data, exported to TypeScript with Spatie TypeScript Transformer
- **Static analysis**: Larastan, level 8

### Domain Model

Multi-tenant organization model with UUID primary keys on all core models:

- **Organizations**: tenant boundary, owner plus members with roles, identified by slug
- **Repositories**: Git connections (github/gitlab/bitbucket/git) with sync status
- **Packages**: Composer packages with private/public visibility, synced from a repository or a mirror, or uploaded as zip archives (`is_artifact`)
- **Package Versions**: full `composer.json` metadata per version, with a normalized version for comparison
- **Access Tokens**: hashed tokens with optional expiry, owned by an organization or a user. Scopes (`TokenScope`) control access: `composer` to install packages, `write:packages` to publish uploaded versions, and `read:*`/`write:*`/`delete:*` scopes for the REST API. Tokens without stored scopes can only install packages. There is no per-package access control.
- **Organization Members**: many-to-many with role-based access

### Route Files

| File | Purpose | Middleware |
|------|---------|------------|
| `routes/web.php` | Web app (dashboard, organizations, packages, repositories) | `web` |
| `routes/settings.php` | User settings (included from `web.php`) | `web` |
| `routes/api.php` | REST API under `/api/v1` | `api`, `api.token`, `scope:*` |
| `routes/composer.php` | Composer v2 API (`packages.json`, `p2/`, `dists/`, `notify-batch`, advisories) | `api`, `composer.token` |
| `routes/webhooks.php` | Git provider webhooks for repository sync | `api` |
| `routes/ai.php` | MCP server (`/mcp`) and OAuth discovery/registration; disabled with `MCP_ENABLED=false` | `/mcp`: `auth:api` (Passport), `throttle:mcp`; OAuth routes: `throttle:mcp-oauth` (public) |
| `routes/console.php` | Scheduled tasks and console routes | - |
| `routes/channels.php` | Broadcasting channels | - |

Middleware aliases are registered in `bootstrap/app.php`: `composer.token`, `api.token`, `scope`, `json`, `organization.member`, `track.organization`.

### Backend Structure

Laravel's streamlined structure: no HTTP or console kernel; middleware, routing and exceptions are configured in `bootstrap/app.php`, service providers in `bootstrap/providers.php`.

- Shared controllers live in `app/Http/Controllers` (including `Api/V1` for the REST API); domain-specific controllers live in `app/Domains/{Domain}/Http/Controllers`
- Fortify actions live in `app/Actions/Fortify/`
- Authorization goes through `app/Policies/OrganizationPolicy.php`

### Domains

Business logic is organized under `app/Domains/{Domain}/`:

| Domain | Purpose |
|--------|---------|
| Activity | Activity logging and events |
| Auth | OAuth flows (GitHub/GitLab user sync) |
| Composer | Registry API (download recording) |
| Mcp | MCP server, tools and connected OAuth apps |
| Mirror | Package mirroring from external registries |
| Organization | Organizations, members, invitations, SSH keys, stats |
| Package | Package stats and view tracking |
| Release | Pricore release notes shown in the app |
| Repository | Git provider integration, syncing, webhooks, archives |
| Scheduler | Scheduler heartbeat and the warning when it isn't running |
| Search | Search |
| Security | Advisory fetching, vulnerability scanning, notifications |
| Token | Access token management |

A domain may contain `Actions/`, `Commands/`, `Contracts/Data/` (DTOs), `Contracts/Enums/`, `Contracts/Interfaces/`, `Events/`, `Exceptions/`, `Http/`, `Jobs/` and `Services/`. Use a domain for multi-step business logic; keep simple CRUD in controllers.

### Frontend Structure

```
resources/js/
├── components/  # React components (ui/ for reusable primitives, icons/, stats/)
├── hooks/       # Custom React hooks
├── layouts/     # Page layouts
├── lib/         # Utilities
├── pages/       # Inertia pages
├── types/       # Hand-written TypeScript types
├── app.tsx      # Client entry point
└── ssr.tsx      # SSR entry point
```

## Code Conventions

### Enums

- Backed string enums with PascalCase cases (e.g. `GitProvider::GitHub`)
- Provide `label()` for display names and `options()` for select inputs
- Add boolean helpers where useful (e.g. `isSuccess()`)
- Place in `app/Domains/{Domain}/Contracts/Enums/`

### Data Transfer Objects

- Spatie Laravel Data with constructor property promotion; computed methods for derived values
- Place in `app/Domains/{Domain}/Contracts/Data/`

### Actions

- A single public `handle()` method with explicit parameters
- Dependencies (including other actions) through constructor injection
- Verb-based names ending in `Action`, e.g. `CreateSyncLogAction`
- Name variables after the full class name, e.g. `$createSyncLogAction`
- Place in `app/Domains/{Domain}/Actions/`

### Services and Factories

- Interfaces use an `Interface` suffix and live in `app/Domains/{Domain}/Contracts/Interfaces/`
- Factories use static methods with `match` expressions, prefer `static` over `self` and return interface types (see `GitProviderFactory`)

### PHP Style

- Match over switch, constructor property promotion, typed properties and explicit return types
- PHPDoc array shapes for array parameters and return types
- Only write docblocks and comments that add information the signature and names don't already convey
