import { store } from '@/actions/App/Domains/Repository/Http/Controllers/RepositoryController';
import GitCredentialSelect from '@/components/git-credential-select';
import GitProviderIcon from '@/components/git-provider-icon';
import RateLimitMessage from '@/components/rate-limit-message';
import { Button } from '@/components/ui/button';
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
import { Textarea } from '@/components/ui/textarea';
import { Form, Link } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

type OrganizationSshKeyData =
    App.Domains.Organization.Contracts.Data.OrganizationSshKeyData;

interface AddRepositoryDialogProps {
    organizationSlug: string;
    isOpen: boolean;
    onClose: () => void;
    configuredProviders?: string[];
    gitCredentials?: GitCredentialData[];
    sshKeys?: OrganizationSshKeyData[];
}

const gitProviders = {
    github: 'GitHub',
    gitlab: 'GitLab',
    bitbucket: 'Bitbucket',
    git: 'Generic Git',
};

type GitCredentialData =
    App.Domains.Organization.Contracts.Data.GitCredentialData;

type RepositorySuggestion =
    App.Domains.Repository.Contracts.Data.RepositorySuggestionData;

export default function AddRepositoryDialog({
    organizationSlug,
    isOpen,
    onClose,
    configuredProviders = [],
    gitCredentials = [],
    sshKeys = [],
}: AddRepositoryDialogProps) {
    return (
        <Dialog open={isOpen} onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Add Repository</DialogTitle>
                    <DialogDescription>
                        Connect a Git repository to automatically discover and
                        sync Composer packages. Packages will be created
                        automatically when versions are synced.
                    </DialogDescription>
                </DialogHeader>
                {isOpen && (
                    <AddRepositoryDialogBody
                        organizationSlug={organizationSlug}
                        onClose={onClose}
                        configuredProviders={configuredProviders}
                        gitCredentials={gitCredentials}
                        sshKeys={sshKeys}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

interface AddRepositoryDialogBodyProps {
    organizationSlug: string;
    onClose: () => void;
    configuredProviders: string[];
    gitCredentials?: GitCredentialData[];
    sshKeys: OrganizationSshKeyData[];
}

function readRememberedWorkspace(provider: string, storageKey: string): string {
    if (provider !== 'bitbucket' || typeof window === 'undefined') {
        return '';
    }
    return window.localStorage.getItem(storageKey) ?? '';
}

function AddRepositoryDialogBody({
    organizationSlug,
    onClose,
    configuredProviders,
    gitCredentials = [],
    sshKeys,
}: AddRepositoryDialogBodyProps) {
    const availableProviders =
        configuredProviders.length > 0
            ? Object.fromEntries(
                  Object.entries(gitProviders).filter(
                      ([key]) =>
                          configuredProviders.includes(key) || key === 'git',
                  ),
              )
            : { git: gitProviders.git };

    const defaultProvider =
        configuredProviders.length > 0 ? configuredProviders[0] : 'git';
    const workspaceStorageKey = `pricore.bitbucket.workspace.${organizationSlug}`;
    const initialWorkspace = readRememberedWorkspace(
        defaultProvider,
        workspaceStorageKey,
    );

    const [provider, setProvider] = useState<string>(defaultProvider);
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
    const [selectedOwner, setSelectedOwner] =
        useState<string>(initialWorkspace);
    const [workspaceInput, setWorkspaceInput] =
        useState<string>(initialWorkspace);
    const [loadingOwners, setLoadingOwners] = useState(false);
    const [repositories, setRepositories] = useState<RepositorySuggestion[]>(
        [],
    );
    const [loadingRepos, setLoadingRepos] = useState(false);
    const [rateLimitError, setRateLimitError] = useState<string | null>(null);
    const [ownersAttempt, setOwnersAttempt] = useState(0);
    const [reposAttempt, setReposAttempt] = useState(0);
    const [selectedRepo, setSelectedRepo] = useState<string>('');
    const [repoIdentifier, setRepoIdentifier] = useState<string>('');
    const [searchQuery, setSearchQuery] = useState<string>('');
    // Providers may leave repositories the token can reach out of their
    // listings, such as private repositories of a fine-grained GitHub token.
    const [isManualRepoEntry, setIsManualRepoEntry] = useState(false);
    const repoListContainerRef = useRef<HTMLDivElement>(null);
    const showsRepoInput = provider === 'git' || isManualRepoEntry;

    const toggleManualRepoEntry = (): void => {
        setIsManualRepoEntry(!isManualRepoEntry);
        setSelectedRepo('');
        setRepoIdentifier('');
    };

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
        setSelectedRepo('');
        setRepoIdentifier('');
        setSearchQuery('');
        setIsManualRepoEntry(false);
    };

    useEffect(() => {
        if (provider === 'git' || isManualOwnerEntry) {
            return;
        }

        const controller = new AbortController();

        const fetchOwners = async (): Promise<void> => {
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
        // Loading a list clears the selection, which would erase a typed identifier
        if (provider === 'git' || !selectedOwner || isManualRepoEntry) {
            return;
        }

        const controller = new AbortController();

        const fetchRepositories = async (): Promise<void> => {
            setLoadingRepos(true);
            setRateLimitError(null);
            setRepositories([]);
            setSelectedRepo('');
            setRepoIdentifier('');
            try {
                const url = `/organizations/${organizationSlug}/repositories/suggest?provider=${encodeURIComponent(provider)}&owner=${encodeURIComponent(selectedOwner)}${credentialQuery}`;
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
        isManualRepoEntry,
        reposAttempt,
    ]);

    const handleRepoSelect = (
        fullName: string,
        event?: React.ChangeEvent<HTMLInputElement>,
    ): void => {
        if (event) {
            event.preventDefault();
        }
        setSelectedRepo(fullName);
        setRepoIdentifier(fullName);
        // Don't clear search query to maintain scroll position
    };

    const filteredRepositories = repositories.filter((repo) => {
        if (!searchQuery) {
            return true;
        }
        const query = searchQuery.toLowerCase();
        return (
            repo.fullName.toLowerCase().includes(query) ||
            repo.name.toLowerCase().includes(query) ||
            (repo.description && repo.description.toLowerCase().includes(query))
        );
    });

    const getRepoIdentifierPlaceholder = (): string => {
        switch (provider) {
            case 'github':
                return 'owner/repo';
            case 'gitlab':
                return 'owner/repo';
            case 'bitbucket':
                return 'workspace/repo-slug';
            case 'git':
                return 'git@example.com:owner/repo.git';
            default:
                return 'owner/repo';
        }
    };

    const getRepoIdentifierHelp = (): string => {
        switch (provider) {
            case 'github':
                return 'Enter the repository identifier in the format "owner/repo" (e.g., "laravel/laravel")';
            case 'gitlab':
                return 'Enter the repository identifier in the format "owner/repo" (e.g., "gitlab-org/gitlab")';
            case 'bitbucket':
                return 'Enter the repository identifier in the format "workspace/repo-slug" (e.g., "atlassian/python-bitbucket")';
            case 'git':
                return 'Enter the Git repository URL (e.g., "git@github.com:owner/repo.git" or "https://example.com/repo.git")';
            default:
                return '';
        }
    };

    return (
        <Form
            action={store.url(organizationSlug)}
            method="post"
            onSuccess={onClose}
            resetOnSuccess
            className="space-y-4"
        >
            {({ processing, errors, wasSuccessful }) => (
                <>
                    <div className="grid space-y-2">
                        <Label htmlFor="provider">
                            Git Provider <span className="text-red-500">*</span>
                        </Label>
                        <Select
                            name="provider"
                            defaultValue={provider}
                            onValueChange={handleProviderChange}
                            required
                        >
                            <SelectTrigger>
                                <SelectValue placeholder="Select a provider" />
                            </SelectTrigger>
                            <SelectContent>
                                {Object.entries(availableProviders).map(
                                    ([value, label]) => (
                                        <SelectItem key={value} value={value}>
                                            <GitProviderIcon
                                                provider={value}
                                                className="size-4"
                                            />
                                            {label}
                                        </SelectItem>
                                    ),
                                )}
                            </SelectContent>
                        </Select>
                        {errors.provider && !processing && !wasSuccessful && (
                            <p className="text-destructive">
                                {errors.provider}
                            </p>
                        )}
                        <p className="text-sm text-muted-foreground">
                            Need to add more providers? Configure them in{' '}
                            <Link
                                href="/settings/git-credentials"
                                className="font-medium text-primary underline underline-offset-4 hover:no-underline"
                            >
                                your settings
                            </Link>
                            .
                        </p>
                    </div>

                    {provider !== 'git' && (
                        <>
                            <GitCredentialSelect
                                credentials={providerCredentials}
                                value={credentialUuid}
                                onValueChange={setCredentialUuid}
                            />
                            {credentialUuid && (
                                <input
                                    type="hidden"
                                    name="git_credential_uuid"
                                    value={credentialUuid}
                                />
                            )}
                            {errors.git_credential_uuid &&
                                !processing &&
                                !wasSuccessful && (
                                    <p className="text-destructive">
                                        {errors.git_credential_uuid}
                                    </p>
                                )}
                        </>
                    )}

                    <div className="grid space-y-2">
                        <Label htmlFor="repo_identifier">
                            Repository <span className="text-red-500">*</span>
                        </Label>
                        {!showsRepoInput ? (
                            loadingOwners ? (
                                <div className="flex items-center gap-2 rounded-md border border-input bg-transparent px-3 py-2">
                                    <Spinner className="size-4" />
                                    <span className="text-muted-foreground">
                                        Loading...
                                    </span>
                                </div>
                            ) : isManualOwnerEntry || owners.length > 0 ? (
                                <div className="space-y-3">
                                    <div className="flex gap-2">
                                        {isManualOwnerEntry ? (
                                            <div className="flex w-full flex-col gap-2">
                                                <div className="flex w-full gap-2">
                                                    <Input
                                                        placeholder="Bitbucket workspace slug (e.g. pricorephp)"
                                                        value={workspaceInput}
                                                        onChange={(e) =>
                                                            setWorkspaceInput(
                                                                e.target.value,
                                                            )
                                                        }
                                                        onKeyDown={(e) => {
                                                            if (
                                                                e.key ===
                                                                'Enter'
                                                            ) {
                                                                e.preventDefault();
                                                                const trimmed =
                                                                    workspaceInput.trim();
                                                                if (trimmed) {
                                                                    setSearchQuery(
                                                                        '',
                                                                    );
                                                                    setSelectedOwner(
                                                                        trimmed,
                                                                    );
                                                                }
                                                            }
                                                        }}
                                                        className="flex-1"
                                                    />
                                                    <Button
                                                        type="button"
                                                        variant="secondary"
                                                        size="lg"
                                                        className="shrink-0"
                                                        disabled={
                                                            !workspaceInput.trim() ||
                                                            workspaceInput.trim() ===
                                                                selectedOwner
                                                        }
                                                        onClick={() => {
                                                            const trimmed =
                                                                workspaceInput.trim();
                                                            if (!trimmed)
                                                                return;
                                                            setSearchQuery('');
                                                            setSelectedOwner(
                                                                trimmed,
                                                            );
                                                        }}
                                                    >
                                                        Load
                                                    </Button>
                                                </div>
                                                <Input
                                                    placeholder="Search repositories..."
                                                    value={searchQuery}
                                                    onChange={(e) =>
                                                        setSearchQuery(
                                                            e.target.value,
                                                        )
                                                    }
                                                    disabled={!selectedOwner}
                                                />
                                            </div>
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
                                                        setSearchQuery(
                                                            e.target.value,
                                                        )
                                                    }
                                                    disabled={!selectedOwner}
                                                />
                                            </>
                                        )}
                                    </div>
                                    {loadingRepos ? (
                                        <div className="flex items-center gap-2 rounded-md border border-input bg-transparent px-3 py-2">
                                            <Spinner className="size-4" />
                                            <span className="text-muted-foreground">
                                                Loading repositories...
                                            </span>
                                        </div>
                                    ) : selectedOwner &&
                                      repositories.length > 0 ? (
                                        <div
                                            ref={repoListContainerRef}
                                            className="max-h-64 space-y-2 overflow-y-auto rounded-md border p-2"
                                        >
                                            {filteredRepositories.length > 0 ? (
                                                filteredRepositories.map(
                                                    (repo) => {
                                                        const handleLabelClick =
                                                            (
                                                                e: React.MouseEvent<HTMLLabelElement>,
                                                            ): void => {
                                                                // If clicking directly on the radio button, let it handle it
                                                                if (
                                                                    e.target instanceof
                                                                    HTMLInputElement
                                                                ) {
                                                                    return;
                                                                }
                                                                // Otherwise, programmatically trigger the radio button
                                                                e.preventDefault();
                                                                const scrollTop =
                                                                    repoListContainerRef
                                                                        .current
                                                                        ?.scrollTop ??
                                                                    0;
                                                                handleRepoSelect(
                                                                    repo.fullName,
                                                                );
                                                                // Restore scroll position after state update
                                                                setTimeout(
                                                                    () => {
                                                                        repoListContainerRef.current?.scrollTo(
                                                                            {
                                                                                top: scrollTop,
                                                                                behavior:
                                                                                    'instant',
                                                                            },
                                                                        );
                                                                    },
                                                                    0,
                                                                );
                                                            };

                                                        return (
                                                            <label
                                                                key={
                                                                    repo.fullName
                                                                }
                                                                onClick={
                                                                    handleLabelClick
                                                                }
                                                                className="flex cursor-pointer items-start gap-3 rounded-md p-2 hover:bg-accent"
                                                            >
                                                                <input
                                                                    type="radio"
                                                                    name="selected_repo"
                                                                    value={
                                                                        repo.fullName
                                                                    }
                                                                    checked={
                                                                        selectedRepo ===
                                                                        repo.fullName
                                                                    }
                                                                    onChange={(
                                                                        e,
                                                                    ) => {
                                                                        const scrollTop =
                                                                            repoListContainerRef
                                                                                .current
                                                                                ?.scrollTop ??
                                                                            0;
                                                                        handleRepoSelect(
                                                                            repo.fullName,
                                                                            e,
                                                                        );
                                                                        // Restore scroll position after state update
                                                                        setTimeout(
                                                                            () => {
                                                                                repoListContainerRef.current?.scrollTo(
                                                                                    {
                                                                                        top: scrollTop,
                                                                                        behavior:
                                                                                            'instant',
                                                                                    },
                                                                                );
                                                                            },
                                                                            0,
                                                                        );
                                                                    }}
                                                                    className="mt-1 size-4"
                                                                    required
                                                                />
                                                                <div className="flex flex-1 flex-col">
                                                                    <span className="font-medium">
                                                                        {
                                                                            repo.fullName
                                                                        }
                                                                    </span>
                                                                    {repo.description && (
                                                                        <span className="text-xs text-muted-foreground">
                                                                            {
                                                                                repo.description
                                                                            }
                                                                        </span>
                                                                    )}
                                                                </div>
                                                            </label>
                                                        );
                                                    },
                                                )
                                            ) : (
                                                <div className="px-2 py-4 text-center text-muted-foreground">
                                                    No repositories found
                                                </div>
                                            )}
                                        </div>
                                    ) : selectedOwner &&
                                      repositories.length === 0 ? (
                                        <div className="px-2 py-4 text-center text-muted-foreground">
                                            {rateLimitError ? (
                                                <RateLimitMessage
                                                    message={rateLimitError}
                                                    onRetry={() =>
                                                        setReposAttempt(
                                                            (attempt) =>
                                                                attempt + 1,
                                                        )
                                                    }
                                                />
                                            ) : (
                                                'No repositories found for this owner.'
                                            )}
                                        </div>
                                    ) : isManualOwnerEntry && !selectedOwner ? (
                                        <div className="px-2 py-4 text-center text-sm text-muted-foreground">
                                            Enter a Bitbucket workspace slug to
                                            load its repositories. You can find
                                            it in your Bitbucket URL:
                                            bitbucket.org/{'{'}
                                            workspace{'}'}/...
                                        </div>
                                    ) : null}
                                    <input
                                        type="hidden"
                                        name="repo_identifier"
                                        value={repoIdentifier}
                                        required
                                    />
                                </div>
                            ) : (
                                <>
                                    <div className="rounded-md border border-destructive bg-destructive/10 p-3 text-destructive">
                                        {rateLimitError ? (
                                            <RateLimitMessage
                                                message={rateLimitError}
                                                onRetry={() =>
                                                    setOwnersAttempt(
                                                        (attempt) =>
                                                            attempt + 1,
                                                    )
                                                }
                                            />
                                        ) : (
                                            'No repositories found. Please configure your credentials in settings.'
                                        )}
                                    </div>
                                    <input
                                        type="hidden"
                                        name="repo_identifier"
                                        value=""
                                        required
                                    />
                                </>
                            )
                        ) : (
                            <>
                                <Input
                                    id="repo_identifier"
                                    name="repo_identifier"
                                    required
                                    placeholder={getRepoIdentifierPlaceholder()}
                                    value={repoIdentifier}
                                    onChange={(e) =>
                                        setRepoIdentifier(e.target.value)
                                    }
                                />
                                <p className="text-xs text-muted-foreground">
                                    {getRepoIdentifierHelp()}
                                </p>
                            </>
                        )}
                        {provider !== 'git' && !loadingOwners && (
                            <button
                                type="button"
                                onClick={toggleManualRepoEntry}
                                className="justify-self-start text-sm font-medium text-primary underline underline-offset-4 hover:no-underline"
                            >
                                {isManualRepoEntry
                                    ? 'Choose from the list instead'
                                    : "Can't find your repository? Enter it manually"}
                            </button>
                        )}
                        {errors.repo_identifier &&
                            !processing &&
                            !wasSuccessful && (
                                <p className="text-destructive">
                                    {errors.repo_identifier}
                                </p>
                            )}
                    </div>

                    {provider === 'git' && (
                        <div className="grid space-y-2">
                            <Label htmlFor="ssh_key_uuid">SSH Key</Label>
                            {sshKeys.length > 0 ? (
                                <Select name="ssh_key_uuid">
                                    <SelectTrigger>
                                        <SelectValue placeholder="No SSH key (public repos only)" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {sshKeys.map((sshKey) => (
                                            <SelectItem
                                                key={sshKey.uuid}
                                                value={sshKey.uuid}
                                            >
                                                {sshKey.name}
                                                <span className="ml-2 text-xs text-muted-foreground">
                                                    {sshKey.fingerprint}
                                                </span>
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    No SSH keys configured.{' '}
                                    <Link
                                        href={`/organizations/${organizationSlug}/settings/ssh-keys`}
                                        className="font-medium text-primary underline underline-offset-4 hover:no-underline"
                                    >
                                        Generate one
                                    </Link>{' '}
                                    to authenticate with private repositories.
                                </p>
                            )}
                            {errors.ssh_key_uuid &&
                                !processing &&
                                !wasSuccessful && (
                                    <p className="text-destructive">
                                        {errors.ssh_key_uuid}
                                    </p>
                                )}
                        </div>
                    )}

                    <div className="grid space-y-2">
                        <Label htmlFor="default_branch">
                            Default Branch (optional)
                        </Label>
                        <Input
                            id="default_branch"
                            name="default_branch"
                            placeholder="main"
                        />
                        {errors.default_branch &&
                            !processing &&
                            !wasSuccessful && (
                                <p className="text-destructive">
                                    {errors.default_branch}
                                </p>
                            )}
                        <p className="text-sm text-muted-foreground">
                            The default branch to sync from. If not specified,
                            the repository's default branch will be used.
                        </p>
                    </div>

                    <div className="grid space-y-2">
                        <Label htmlFor="package_paths">
                            Package paths (optional)
                        </Label>
                        <Textarea
                            id="package_paths"
                            name="package_paths"
                            rows={3}
                            className="font-mono"
                            placeholder="packages/*"
                        />
                        {!processing &&
                            !wasSuccessful &&
                            Object.entries(errors)
                                .filter(([key]) =>
                                    key.startsWith('package_paths'),
                                )
                                .map(([key, message]) => (
                                    <p key={key} className="text-destructive">
                                        {message}
                                    </p>
                                ))}
                        <p className="text-sm text-muted-foreground">
                            For monorepos: directories holding a{' '}
                            <code>composer.json</code>, one per line.{' '}
                            <code>packages/*</code> selects every directory
                            under <code>packages</code>, and <code>.</code>{' '}
                            keeps the root package. Leave empty for a single
                            package at the root.
                        </p>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                processing ||
                                (isManualRepoEntry && !repoIdentifier.trim()) ||
                                (!showsRepoInput &&
                                    (!selectedRepo ||
                                        repositories.length === 0))
                            }
                        >
                            {processing ? 'Adding...' : 'Add Repository'}
                        </Button>
                    </DialogFooter>
                </>
            )}
        </Form>
    );
}
