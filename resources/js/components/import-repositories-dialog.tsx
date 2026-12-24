import { store as storeProjects } from '@/actions/App/Domains/Project/Http/Controllers/ProjectController';
import { bulkStore } from '@/actions/App/Domains/Repository/Http/Controllers/RepositoryController';
import GitCredentialSelect from '@/components/git-credential-select';
import GitProviderIcon from '@/components/git-provider-icon';
import RateLimitMessage from '@/components/rate-limit-message';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

type GitCredentialData =
    App.Domains.Organization.Contracts.Data.GitCredentialData;

type OrganizationSshKeyData =
    App.Domains.Organization.Contracts.Data.OrganizationSshKeyData;

type RepositorySuggestion =
    App.Domains.Repository.Contracts.Data.RepositorySuggestionData;

const gitProviders: Record<string, string> = {
    github: 'GitHub',
    gitlab: 'GitLab',
    bitbucket: 'Bitbucket',
    git: 'Generic Git',
};

interface ImportRepositoriesDialogProps {
    organizationSlug: string;
    isOpen: boolean;
    onClose: () => void;
    configuredProviders: string[];
    gitCredentials?: GitCredentialData[];
    /** Whether the repositories hold packages to serve, or projects that use packages */
    purpose?: 'packages' | 'projects';
    sshKeys?: OrganizationSshKeyData[];
}

export default function ImportRepositoriesDialog({
    organizationSlug,
    isOpen,
    onClose,
    configuredProviders,
    gitCredentials = [],
    purpose = 'packages',
    sshKeys = [],
}: ImportRepositoriesDialogProps) {
    const isForProjects = purpose === 'projects';

    return (
        <Dialog open={isOpen} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {isForProjects ? 'Add Projects' : 'Import Repositories'}
                    </DialogTitle>
                    <DialogDescription>
                        {isForProjects
                            ? 'Select the repositories of your applications. Pricore finds the composer.lock files in them and reads those again on every push.'
                            : 'Select multiple repositories to import at once. Packages will be discovered automatically when versions are synced.'}
                    </DialogDescription>
                </DialogHeader>
                {isOpen && (
                    <ImportRepositoriesDialogBody
                        organizationSlug={organizationSlug}
                        onClose={onClose}
                        configuredProviders={configuredProviders}
                        gitCredentials={gitCredentials}
                        purpose={purpose}
                        sshKeys={sshKeys}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

interface ImportRepositoriesDialogBodyProps {
    organizationSlug: string;
    onClose: () => void;
    configuredProviders: string[];
    gitCredentials?: GitCredentialData[];
    purpose: 'packages' | 'projects';
    sshKeys: OrganizationSshKeyData[];
}

function readRememberedWorkspace(provider: string, storageKey: string): string {
    if (provider !== 'bitbucket' || typeof window === 'undefined') {
        return '';
    }
    return window.localStorage.getItem(storageKey) ?? '';
}

function ImportRepositoriesDialogBody({
    organizationSlug,
    onClose,
    configuredProviders,
    gitCredentials = [],
    purpose,
    sshKeys,
}: ImportRepositoriesDialogBodyProps) {
    const isForProjects = purpose === 'projects';
    const supportedProviders = [
        ...configuredProviders.filter((p) => p in gitProviders && p !== 'git'),
        ...(isForProjects ? ['git'] : []),
    ];
    const defaultProvider = supportedProviders[0] ?? '';
    const workspaceStorageKey = `pricore.bitbucket.workspace.${organizationSlug}`;
    const initialWorkspace = readRememberedWorkspace(
        defaultProvider,
        workspaceStorageKey,
    );

    const [provider, setProvider] = useState(defaultProvider);
    const firstCredentialUuid = (forProvider: string): string =>
        gitCredentials.find((credential) => credential.provider === forProvider)
            ?.uuid ?? '';
    const [credentialUuid, setCredentialUuid] = useState<string>(
        firstCredentialUuid(defaultProvider),
    );
    const providerCredentials = gitCredentials.filter(
        (credential) => credential.provider === provider,
    );
    const credentialQuery = credentialUuid
        ? `&credential=${encodeURIComponent(credentialUuid)}`
        : '';
    const [owners, setOwners] = useState<string[]>([]);
    const [selectedOwner, setSelectedOwner] = useState(initialWorkspace);
    const [workspaceInput, setWorkspaceInput] = useState(initialWorkspace);
    const [loadingOwners, setLoadingOwners] = useState(false);
    const [repositories, setRepositories] = useState<RepositorySuggestion[]>(
        [],
    );
    const [loadingRepos, setLoadingRepos] = useState(false);
    const [rateLimitError, setRateLimitError] = useState<string | null>(null);
    const [ownersAttempt, setOwnersAttempt] = useState(0);
    const [reposAttempt, setReposAttempt] = useState(0);
    const [selectedRepos, setSelectedRepos] = useState<Set<string>>(new Set());
    const [searchQuery, setSearchQuery] = useState('');
    const [processing, setProcessing] = useState(false);
    const [gitUrl, setGitUrl] = useState('');
    const [sshKeyUuid, setSshKeyUuid] = useState('');
    const [submitError, setSubmitError] = useState<string | null>(null);
    const isGenericGit = provider === 'git';

    // Bitbucket sunset its workspace enumeration API in CHANGE-2770, so the
    // user has to type their workspace slug instead of picking from a list.
    const isManualOwnerEntry = provider === 'bitbucket';

    const handleProviderChange = (newProvider: string): void => {
        const remembered = readRememberedWorkspace(
            newProvider,
            workspaceStorageKey,
        );
        setProvider(newProvider);
        setCredentialUuid(firstCredentialUuid(newProvider));
        setOwners([]);
        setSelectedOwner(remembered);
        setWorkspaceInput(remembered);
        setRepositories([]);
        setSelectedRepos(new Set());
        setSearchQuery('');
    };

    useEffect(() => {
        if (!provider || provider === 'git' || isManualOwnerEntry) {
            return;
        }

        const controller = new AbortController();

        const fetchOwners = async () => {
            setLoadingOwners(true);
            setRateLimitError(null);
            setOwners([]);
            setSelectedOwner('');
            setRepositories([]);
            try {
                const url = `/organizations/${organizationSlug}/repositories/owners?provider=${encodeURIComponent(provider)}${credentialQuery}`;
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });

                if (response.ok) {
                    const data = await response.json();
                    const fetchedOwners = data.owners || [];
                    setOwners(fetchedOwners);
                    if (fetchedOwners.length === 1) {
                        setSelectedOwner(fetchedOwners[0]);
                    }
                } else if (response.status === 429) {
                    setRateLimitError((await response.json()).error);
                }
            } catch (e) {
                if (e instanceof DOMException && e.name === 'AbortError') {
                    return;
                }
            } finally {
                if (!controller.signal.aborted) {
                    setLoadingOwners(false);
                }
            }
        };

        fetchOwners();

        return () => controller.abort();
    }, [
        provider,
        credentialQuery,
        organizationSlug,
        isManualOwnerEntry,
        ownersAttempt,
    ]);

    useEffect(() => {
        if (!provider || provider === 'git' || !selectedOwner) {
            return;
        }

        const controller = new AbortController();

        const fetchRepositories = async () => {
            setLoadingRepos(true);
            setRateLimitError(null);
            setRepositories([]);
            setSelectedRepos(new Set());
            try {
                const url = `/organizations/${organizationSlug}/repositories/suggest?provider=${encodeURIComponent(provider)}&owner=${encodeURIComponent(selectedOwner)}&for=${purpose}${credentialQuery}`;
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });

                if (response.ok) {
                    const data = await response.json();
                    const fetched = data.repositories || [];
                    setRepositories(fetched);
                    if (
                        isManualOwnerEntry &&
                        fetched.length > 0 &&
                        typeof window !== 'undefined'
                    ) {
                        window.localStorage.setItem(
                            workspaceStorageKey,
                            selectedOwner,
                        );
                    }
                } else {
                    setRepositories([]);
                    if (response.status === 429) {
                        setRateLimitError((await response.json()).error);
                    }
                }
            } catch (e) {
                if (e instanceof DOMException && e.name === 'AbortError') {
                    return;
                }
                setRepositories([]);
            } finally {
                if (!controller.signal.aborted) {
                    setLoadingRepos(false);
                }
            }
        };

        fetchRepositories();

        return () => controller.abort();
    }, [
        selectedOwner,
        provider,
        credentialQuery,
        organizationSlug,
        isManualOwnerEntry,
        workspaceStorageKey,
        purpose,
        reposAttempt,
    ]);

    const filteredRepositories = repositories.filter((repo) => {
        if (!searchQuery) return true;
        const query = searchQuery.toLowerCase();
        return (
            repo.fullName.toLowerCase().includes(query) ||
            repo.name.toLowerCase().includes(query) ||
            (repo.description && repo.description.toLowerCase().includes(query))
        );
    });

    const selectableRepos = filteredRepositories.filter((r) => !r.isConnected);
    const allSelectableSelected =
        selectableRepos.length > 0 &&
        selectableRepos.every((r) => selectedRepos.has(r.fullName));

    const toggleRepo = (fullName: string) => {
        setSelectedRepos((prev) => {
            const next = new Set(prev);
            if (next.has(fullName)) {
                next.delete(fullName);
            } else {
                next.add(fullName);
            }
            return next;
        });
    };

    const toggleAll = () => {
        if (allSelectableSelected) {
            setSelectedRepos((prev) => {
                const next = new Set(prev);
                selectableRepos.forEach((r) => next.delete(r.fullName));
                return next;
            });
        } else {
            setSelectedRepos((prev) => {
                const next = new Set(prev);
                selectableRepos.forEach((r) => next.add(r.fullName));
                return next;
            });
        }
    };

    const identifiers = isGenericGit
        ? [gitUrl.trim()].filter(Boolean)
        : Array.from(selectedRepos);

    const handleSubmit = () => {
        if (identifiers.length === 0) return;

        setProcessing(true);
        setSubmitError(null);

        router.post(
            isForProjects
                ? storeProjects.url(organizationSlug)
                : bulkStore.url(organizationSlug),
            {
                provider,
                git_credential_uuid: isGenericGit
                    ? null
                    : credentialUuid || null,
                ...(isForProjects && isGenericGit
                    ? { ssh_key_uuid: sshKeyUuid || null }
                    : {}),
                repositories: identifiers.map((repoIdentifier) => ({
                    repo_identifier: repoIdentifier,
                })),
            },
            {
                onSuccess: () => onClose(),
                onError: (errors) =>
                    setSubmitError(Object.values(errors)[0] ?? null),
                onFinish: () => setProcessing(false),
            },
        );
    };

    const noun = isForProjects
        ? identifiers.length === 1
            ? 'Project'
            : 'Projects'
        : identifiers.length === 1
          ? 'Repository'
          : 'Repositories';
    const verb = isForProjects ? 'Add' : 'Import';

    return (
        <>
            <div className="space-y-4">
                <Select value={provider} onValueChange={handleProviderChange}>
                    <SelectTrigger>
                        <SelectValue placeholder="Select a provider" />
                    </SelectTrigger>
                    <SelectContent>
                        {supportedProviders.map((p) => (
                            <SelectItem key={p} value={p}>
                                <GitProviderIcon
                                    provider={p}
                                    className="size-4"
                                />
                                {gitProviders[p]}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>

                <GitCredentialSelect
                    credentials={providerCredentials}
                    value={credentialUuid}
                    onValueChange={setCredentialUuid}
                />

                {isGenericGit ? (
                    <>
                        <div className="grid space-y-2">
                            <Label htmlFor="git_url">Repository URL</Label>
                            <Input
                                id="git_url"
                                placeholder="git@example.com:owner/app.git"
                                value={gitUrl}
                                onChange={(e) => setGitUrl(e.target.value)}
                            />
                        </div>
                        {sshKeys.length > 0 && (
                            <div className="grid space-y-2">
                                <Label htmlFor="git_ssh_key">SSH Key</Label>
                                <Select
                                    value={sshKeyUuid}
                                    onValueChange={setSshKeyUuid}
                                >
                                    <SelectTrigger id="git_ssh_key">
                                        <SelectValue placeholder="No SSH key (public repositories only)" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {sshKeys.map((sshKey) => (
                                            <SelectItem
                                                key={sshKey.uuid}
                                                value={sshKey.uuid}
                                            >
                                                {sshKey.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        )}
                        {configuredProviders.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                To pick from a list, connect GitHub, GitLab or
                                Bitbucket in{' '}
                                <Link
                                    href="/settings/git-credentials"
                                    className="font-medium text-primary underline underline-offset-4 hover:no-underline"
                                >
                                    your settings
                                </Link>
                                .
                            </p>
                        )}
                    </>
                ) : loadingOwners ? (
                    <div className="flex items-center gap-2 rounded-md border px-3 py-8">
                        <Spinner className="size-4" />
                        <span className="text-muted-foreground">
                            Loading...
                        </span>
                    </div>
                ) : isManualOwnerEntry || owners.length > 0 ? (
                    <>
                        <div className="flex gap-2">
                            {isManualOwnerEntry ? (
                                <form
                                    className="flex w-full flex-col gap-2"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        const trimmed = workspaceInput.trim();
                                        if (!trimmed) return;
                                        setSearchQuery('');
                                        setSelectedOwner(trimmed);
                                    }}
                                >
                                    <div className="flex w-full gap-2">
                                        <Input
                                            placeholder="Bitbucket workspace slug (e.g. pricorephp)"
                                            value={workspaceInput}
                                            onChange={(e) =>
                                                setWorkspaceInput(
                                                    e.target.value,
                                                )
                                            }
                                            className="flex-1"
                                        />
                                        <Button
                                            type="submit"
                                            variant="secondary"
                                            size="lg"
                                            className="shrink-0"
                                            disabled={
                                                !workspaceInput.trim() ||
                                                workspaceInput.trim() ===
                                                    selectedOwner
                                            }
                                        >
                                            Load
                                        </Button>
                                    </div>
                                    <Input
                                        placeholder="Search repositories..."
                                        value={searchQuery}
                                        onChange={(e) =>
                                            setSearchQuery(e.target.value)
                                        }
                                        disabled={!selectedOwner}
                                    />
                                </form>
                            ) : (
                                <>
                                    <Select
                                        value={selectedOwner}
                                        onValueChange={(value) => {
                                            setSelectedOwner(value);
                                            setSearchQuery('');
                                        }}
                                    >
                                        <SelectTrigger className="w-32 shrink-0 sm:w-[180px]">
                                            <SelectValue placeholder="Select owner" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {owners.map((owner) => (
                                                <SelectItem
                                                    key={owner}
                                                    value={owner}
                                                >
                                                    {owner}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <Input
                                        placeholder="Search repositories..."
                                        value={searchQuery}
                                        onChange={(e) =>
                                            setSearchQuery(e.target.value)
                                        }
                                        disabled={!selectedOwner}
                                    />
                                </>
                            )}
                        </div>

                        {loadingRepos ? (
                            <div className="flex items-center gap-2 rounded-md border px-3 py-8">
                                <Spinner className="size-4" />
                                <span className="text-muted-foreground">
                                    Loading repositories...
                                </span>
                            </div>
                        ) : selectedOwner && repositories.length > 0 ? (
                            <>
                                <div className="flex items-center justify-between text-sm">
                                    <button
                                        type="button"
                                        className="text-primary hover:underline"
                                        onClick={toggleAll}
                                    >
                                        {allSelectableSelected
                                            ? 'Deselect all'
                                            : 'Select all'}
                                    </button>
                                    <span className="text-muted-foreground">
                                        {selectedRepos.size} selected
                                    </span>
                                </div>

                                <div className="max-h-72 space-y-1 overflow-y-auto rounded-md border p-2">
                                    {filteredRepositories.length > 0 ? (
                                        filteredRepositories.map((repo) => (
                                            <label
                                                key={repo.fullName}
                                                className={`flex items-start gap-3 rounded-md p-2 ${
                                                    repo.isConnected
                                                        ? 'cursor-default opacity-60'
                                                        : 'cursor-pointer hover:bg-accent'
                                                }`}
                                            >
                                                <Checkbox
                                                    checked={
                                                        repo.isConnected ||
                                                        selectedRepos.has(
                                                            repo.fullName,
                                                        )
                                                    }
                                                    disabled={repo.isConnected}
                                                    onCheckedChange={() =>
                                                        toggleRepo(
                                                            repo.fullName,
                                                        )
                                                    }
                                                    className="mt-0.5"
                                                />
                                                <div className="flex flex-1 flex-col">
                                                    <div className="flex items-center gap-2">
                                                        <span className="font-medium">
                                                            {repo.fullName}
                                                        </span>
                                                        {repo.isConnected && (
                                                            <Badge variant="secondary">
                                                                Connected
                                                            </Badge>
                                                        )}
                                                        {repo.isPrivate &&
                                                            !repo.isConnected && (
                                                                <Badge variant="outline">
                                                                    Private
                                                                </Badge>
                                                            )}
                                                    </div>
                                                    {repo.description && (
                                                        <span className="text-xs text-muted-foreground">
                                                            {repo.description}
                                                        </span>
                                                    )}
                                                </div>
                                            </label>
                                        ))
                                    ) : (
                                        <div className="px-2 py-4 text-center text-muted-foreground">
                                            No repositories found
                                        </div>
                                    )}
                                </div>
                            </>
                        ) : selectedOwner && repositories.length === 0 ? (
                            <div className="px-2 py-4 text-center text-muted-foreground">
                                {rateLimitError ? (
                                    <RateLimitMessage
                                        message={rateLimitError}
                                        onRetry={() =>
                                            setReposAttempt(
                                                (attempt) => attempt + 1,
                                            )
                                        }
                                    />
                                ) : (
                                    'No repositories found for this owner.'
                                )}
                            </div>
                        ) : isManualOwnerEntry && !selectedOwner ? (
                            <div className="px-2 py-4 text-center text-sm text-muted-foreground">
                                Enter a Bitbucket workspace slug to load its
                                repositories. You can find it in the Bitbucket
                                URL: bitbucket.org/{'{'}
                                workspace{'}'}/...
                            </div>
                        ) : null}
                    </>
                ) : (
                    <div className="rounded-md border border-destructive bg-destructive/10 p-3 text-destructive">
                        {rateLimitError ? (
                            <RateLimitMessage
                                message={rateLimitError}
                                onRetry={() =>
                                    setOwnersAttempt((attempt) => attempt + 1)
                                }
                            />
                        ) : (
                            'No repositories found. Please configure your Git credentials in settings.'
                        )}
                    </div>
                )}

                {submitError && (
                    <p className="text-destructive">{submitError}</p>
                )}

                {isForProjects && (
                    <p className="text-sm text-muted-foreground">
                        Pricore only reads <code>composer.lock</code> and{' '}
                        <code>composer.json</code>. It stores the package names,
                        versions and requirements in them, none of your code.
                    </p>
                )}
            </div>

            <DialogFooter>
                <Button type="button" variant="secondary" onClick={onClose}>
                    Cancel
                </Button>
                <Button
                    type="button"
                    onClick={handleSubmit}
                    disabled={processing || identifiers.length === 0}
                >
                    {processing ? (
                        <>
                            <Spinner className="size-4" />
                            {isForProjects ? 'Adding...' : 'Importing...'}
                        </>
                    ) : identifiers.length > 0 ? (
                        `${verb} ${identifiers.length} ${noun}`
                    ) : (
                        `${verb} ${noun}`
                    )}
                </Button>
            </DialogFooter>
        </>
    );
}
