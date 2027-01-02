import type Echo from 'laravel-echo';

export type Subscription = {
    page:
        | 'dashboard'
        | 'repositories'
        | 'repository'
        | 'mirrors'
        | 'mirror'
        | 'projects'
        | 'project'
        | 'security';
    uuid?: string;
    onScanComplete?: () => void;
};

type SyncEvent = {
    syncStatus: App.Domains.Repository.Contracts.Enums.RepositorySyncStatus;
    repositoryUuid?: string;
    mirrorUuid?: string;
};

type ProjectEvent = {
    projectUuid: string;
};

type ActivityEvent = {
    activityType: App.Domains.Activity.Contracts.Enums.ActivityType;
};

export function listenForOrganizationUpdates(
    channel: ReturnType<Echo<'reverb'>['private']>,
    { page, uuid, onScanComplete }: Subscription,
    reload: (only: string[], onFinish: () => void) => void,
) {
    let timer: ReturnType<typeof setTimeout> | undefined;
    let loading = false;
    const pending = new Set<string>();

    // A batch can emit several activities alongside its status changes.
    // Keep updates arriving during a reload for the next one.
    function schedule(...props: string[]) {
        props.forEach((prop) => pending.add(prop));
        if (loading || timer !== undefined || !pending.size) return;

        timer = setTimeout(() => {
            timer = undefined;
            const only = [...pending];
            pending.clear();
            loading = true;
            reload(only, () => {
                loading = false;
                schedule();
            });
        }, 200);
    }

    const repositories = () => {
        if (page === 'dashboard' || page === 'repositories') {
            schedule('repositories');
        }
    };

    if (page === 'repository' || page === 'mirror') {
        channel.listen(`.${page}.sync.status-updated`, (event: SyncEvent) => {
            const id =
                page === 'repository' ? event.repositoryUuid : event.mirrorUuid;
            if (!id || id !== uuid) return;

            schedule(page, 'syncLogs');
            if (event.syncStatus !== 'pending') schedule('packages');
        });
    }

    if (page === 'dashboard' || page === 'repositories') {
        channel.listen('.repository.sync.status-updated', repositories);
    }

    if (page === 'mirrors') {
        channel.listen('.mirror.sync.status-updated', () =>
            schedule('mirrors'),
        );
    }

    if (page === 'dashboard' || page === 'repositories' || page === 'mirrors') {
        channel.listen(
            '.activity.recorded',
            ({ activityType }: ActivityEvent) => {
                if (page === 'dashboard') {
                    schedule('activityLogs');
                    if (activityType === 'security.vulnerabilities_detected')
                        schedule('securityStats');
                }
                if (
                    activityType === 'repository.added' ||
                    activityType === 'repository.removed'
                ) {
                    repositories();
                    if (page === 'dashboard') schedule('stats');
                }
                if (
                    page === 'mirrors' &&
                    (activityType === 'mirror.added' ||
                        activityType === 'mirror.removed')
                ) {
                    schedule('mirrors');
                }
            },
        );
    }

    if (page === 'projects' || page === 'project') {
        channel.listen('.project.updated', ({ projectUuid }: ProjectEvent) => {
            if (page === 'projects') schedule('projects');
            else if (projectUuid === uuid)
                schedule('project', 'problems', 'packages');
        });
    }

    if (page === 'dashboard' || page === 'security') {
        channel.listen('.security.advisories-updated', () => {
            if (page === 'dashboard') schedule('securityStats');
            else {
                onScanComplete?.();
                schedule('stats', 'packages', 'advisorySyncStatus');
            }
        });
    }

    return () => {
        clearTimeout(timer);
        pending.clear();
    };
}
