import { RelativeTime } from '@/components/relative-time';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import {
    Activity,
    AlertCircle,
    AppWindow,
    Copy,
    GitBranch,
    Globe,
    KeyRound,
    Lock,
    type LucideIcon,
    Mail,
    Package,
    PackageMinus,
    PackagePlus,
    RefreshCw,
    Shield,
    ShieldAlert,
    Upload,
    UserMinus,
    UserPlus,
} from 'lucide-react';
import type { ReactNode } from 'react';

type ActivityLogData = App.Domains.Activity.Contracts.Data.ActivityLogData;

const iconMap: Record<string, LucideIcon> = {
    'git-branch-plus': GitBranch,
    'git-branch': GitBranch,
    'refresh-cw': RefreshCw,
    'alert-circle': AlertCircle,
    'app-window': AppWindow,
    'package-plus': PackagePlus,
    'package-minus': PackageMinus,
    'user-plus': UserPlus,
    'user-minus': UserMinus,
    shield: Shield,
    mail: Mail,
    'key-round': KeyRound,
    'shield-alert': ShieldAlert,
    copy: Copy,
    upload: Upload,
    globe: Globe,
    lock: Lock,
};

const categoryStyles: Record<string, { badge: string; standalone: string }> = {
    repository: {
        badge: 'bg-gradient-to-b from-blue-400 to-blue-600 text-white shadow-sm shadow-blue-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
        standalone:
            'bg-gradient-to-b from-blue-400 to-blue-600 text-white shadow-sm shadow-blue-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
    },
    package: {
        badge: 'bg-gradient-to-b from-purple-400 to-purple-600 text-white shadow-sm shadow-purple-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
        standalone:
            'bg-gradient-to-b from-purple-400 to-purple-600 text-white shadow-sm shadow-purple-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
    },
    member: {
        badge: 'bg-gradient-to-b from-emerald-400 to-emerald-600 text-white shadow-sm shadow-emerald-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
        standalone:
            'bg-gradient-to-b from-emerald-400 to-emerald-600 text-white shadow-sm shadow-emerald-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
    },
    token: {
        badge: 'bg-gradient-to-b from-amber-400 to-amber-600 text-white shadow-sm shadow-amber-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
        standalone:
            'bg-gradient-to-b from-amber-400 to-amber-600 text-white shadow-sm shadow-amber-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
    },
    security: {
        badge: 'bg-gradient-to-b from-red-400 to-red-600 text-white shadow-sm shadow-red-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
        standalone:
            'bg-gradient-to-b from-red-400 to-red-600 text-white shadow-sm shadow-red-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
    },
    settings: {
        badge: 'bg-gradient-to-b from-neutral-400 to-neutral-600 text-white shadow-sm shadow-neutral-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
        standalone:
            'bg-gradient-to-b from-neutral-400 to-neutral-600 text-white shadow-sm shadow-neutral-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
    },
    project: {
        badge: 'bg-gradient-to-b from-indigo-400 to-indigo-600 text-white shadow-sm shadow-indigo-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
        standalone:
            'bg-gradient-to-b from-indigo-400 to-indigo-600 text-white shadow-sm shadow-indigo-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
    },
    mirror: {
        badge: 'bg-gradient-to-b from-cyan-400 to-cyan-600 text-white shadow-sm shadow-cyan-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
        standalone:
            'bg-gradient-to-b from-cyan-400 to-cyan-600 text-white shadow-sm shadow-cyan-500/30 [text-shadow:0_1px_0_rgba(0,0,0,0.2)]',
    },
};

function getInitials(name: string): string {
    const parts = name.trim().split(' ');
    if (parts.length === 0) return '';
    if (parts.length === 1) return parts[0].charAt(0).toUpperCase();
    return `${parts[0].charAt(0)}${parts[parts.length - 1].charAt(0)}`.toUpperCase();
}

function getSubjectUrl(
    organizationSlug: string,
    subjectType: string | null,
    subjectUuid: string | null,
): string | null {
    if (!subjectType || !subjectUuid) return null;

    switch (subjectType) {
        case 'repository':
            return `/organizations/${organizationSlug}/repositories/${subjectUuid}`;
        case 'package':
            return `/organizations/${organizationSlug}/packages/${subjectUuid}`;
        case 'project':
            return `/organizations/${organizationSlug}/projects/${subjectUuid}`;
        case 'access_token':
            return `/organizations/${organizationSlug}/settings/tokens`;
        case 'user':
            return `/organizations/${organizationSlug}/settings/members`;
        case 'mirror':
            return `/organizations/${organizationSlug}/settings/mirrors/${subjectUuid}`;
        case 'organization_ssh_key':
            return `/organizations/${organizationSlug}/settings/ssh-keys`;
        default:
            return null;
    }
}

function formatDescription(
    activity: ActivityLogData,
    organizationSlug: string,
): { actor: string | null; action: ReactNode } {
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const props = (activity.properties ?? {}) as Record<string, any>;
    const actor = activity.actorName ?? null;
    const subjectUrl = getSubjectUrl(
        organizationSlug,
        activity.subjectType,
        activity.subjectUuid,
    );

    const subject = (text: string) => {
        if (subjectUrl) {
            return (
                <Link
                    href={subjectUrl}
                    className="font-medium text-foreground underline decoration-foreground/20 underline-offset-2 hover:decoration-foreground/50"
                >
                    {text}
                </Link>
            );
        }
        return <span className="font-medium text-foreground">{text}</span>;
    };

    const bold = (text: string) => (
        <span className="font-medium text-foreground">{text}</span>
    );

    const verb = (text: string) =>
        actor ? text : text.charAt(0).toUpperCase() + text.slice(1);

    switch (activity.type) {
        case 'repository.added':
            return {
                actor,
                action: (
                    <>
                        {verb('added')} repository {subject(props.name)}
                    </>
                ),
            };
        case 'repository.removed':
            return {
                actor,
                action: (
                    <>
                        {verb('removed')} repository {bold(props.name)}
                    </>
                ),
            };
        case 'project.added':
            return {
                actor,
                action: (
                    <>
                        {verb('added')} project {subject(props.name)}
                    </>
                ),
            };
        case 'project.removed':
            return {
                actor,
                action: (
                    <>
                        {verb('removed')} project {bold(props.name)}
                    </>
                ),
            };
        case 'repository.synced': {
            const parts: string[] = [];
            if (props.versions_added > 0) {
                parts.push(
                    `${props.versions_added} ${props.versions_added === 1 ? 'version' : 'versions'} added`,
                );
            }
            if (props.versions_updated > 0) {
                parts.push(`${props.versions_updated} updated`);
            }
            if (props.versions_removed > 0) {
                parts.push(`${props.versions_removed} removed`);
            }
            return {
                actor: null,
                action: (
                    <>
                        {subject(props.name)} synced successfully
                        {parts.length > 0 && (
                            <span className="text-muted-foreground">
                                {' '}
                                &mdash; {parts.join(', ')}
                            </span>
                        )}
                    </>
                ),
            };
        }
        case 'repository.sync_failed':
            return {
                actor: null,
                action: (
                    <>
                        {subject(props.name)} sync{' '}
                        <span className="text-destructive">failed</span>
                    </>
                ),
            };
        case 'package.created':
            return {
                actor,
                action: (
                    <>
                        {verb('added')} package {subject(props.name)}
                    </>
                ),
            };
        case 'package.version_uploaded':
            return {
                actor,
                action: (
                    <>
                        {verb(props.replaced ? 'replaced' : 'uploaded')}{' '}
                        {bold(props.version)} of {subject(props.name)}
                        {props.token_name && (
                            <> using token {bold(props.token_name)}</>
                        )}
                    </>
                ),
            };
        case 'package.removed':
            return {
                actor,
                action: (
                    <>
                        {verb('removed')} package {bold(props.name)}
                    </>
                ),
            };
        case 'member.added':
            return {
                actor: null,
                action: (
                    <>
                        {subject(props.member_name)} joined as{' '}
                        {bold(props.role)}
                    </>
                ),
            };
        case 'member.removed':
            return {
                actor,
                action: (
                    <>
                        {verb('removed')} {bold(props.member_name)}
                    </>
                ),
            };
        case 'member.role_changed':
            return {
                actor,
                action: (
                    <>
                        {verb('changed')} {subject(props.member_name)}&apos;s
                        role to {bold(props.new_role)}
                    </>
                ),
            };
        case 'invitation.sent':
            return {
                actor,
                action: (
                    <>
                        {verb('invited')} {bold(props.email)} as{' '}
                        {bold(props.role)}
                    </>
                ),
            };
        case 'token.created':
            return {
                actor,
                action: (
                    <>
                        {verb('created')} token {subject(props.name)}
                    </>
                ),
            };
        case 'token.revoked':
            return {
                actor,
                action: (
                    <>
                        {verb('revoked')} token {bold(props.name)}
                    </>
                ),
            };
        case 'ssh_key.generated':
            return {
                actor,
                action: (
                    <>
                        {verb('generated')} SSH key {subject(props.name)}
                    </>
                ),
            };
        case 'ssh_key.deleted':
            return {
                actor,
                action: (
                    <>
                        {verb('deleted')} SSH key {bold(props.name)}
                    </>
                ),
            };
        case 'mirror.added':
            return {
                actor,
                action: (
                    <>
                        {verb('added')} mirror {subject(props.name)}
                    </>
                ),
            };
        case 'mirror.removed':
            return {
                actor,
                action: (
                    <>
                        {verb('removed')} mirror {bold(props.name)}
                    </>
                ),
            };
        case 'mirror.synced': {
            const parts: string[] = [];
            if (props.versions_added > 0) {
                parts.push(
                    `${props.versions_added} ${props.versions_added === 1 ? 'version' : 'versions'} added`,
                );
            }
            if (props.versions_updated > 0) {
                parts.push(`${props.versions_updated} updated`);
            }
            if (props.versions_removed > 0) {
                parts.push(`${props.versions_removed} removed`);
            }
            return {
                actor: null,
                action: (
                    <>
                        {subject(props.name)} synced successfully
                        {parts.length > 0 && (
                            <span className="text-muted-foreground">
                                {' '}
                                &mdash; {parts.join(', ')}
                            </span>
                        )}
                    </>
                ),
            };
        }
        case 'mirror.sync_failed':
            return {
                actor: null,
                action: (
                    <>
                        {subject(props.name)} sync{' '}
                        <span className="text-destructive">failed</span>
                    </>
                ),
            };
        case 'security.vulnerabilities_detected':
            return {
                actor: null,
                action: (
                    <>
                        <span className="text-destructive">
                            {props.matches_created} vulnerabilit
                            {props.matches_created === 1 ? 'y' : 'ies'}
                        </span>{' '}
                        detected in {subject(props.name)}
                    </>
                ),
            };
        case 'settings.anonymous_access_enabled':
            return {
                actor,
                action: <>{verb('enabled')} anonymous access</>,
            };
        case 'settings.anonymous_access_disabled':
            return {
                actor,
                action: <>{verb('disabled')} anonymous access</>,
            };
        default:
            return { actor, action: <>{activity.typeLabel}</> };
    }
}

function ActivityAvatar({ activity }: { activity: ActivityLogData }) {
    const Icon = iconMap[activity.icon] ?? Package;
    const styles =
        categoryStyles[activity.category] ?? categoryStyles.repository;
    const hasActor = !!activity.actorName;

    if (hasActor) {
        return (
            <div className="relative shrink-0">
                <Avatar className="size-9">
                    <AvatarImage
                        src={activity.actorAvatar ?? undefined}
                        alt={activity.actorName ?? ''}
                    />
                    <AvatarFallback className="bg-gradient-to-br from-neutral-200 to-neutral-300 text-xs text-neutral-600 dark:from-neutral-600 dark:to-neutral-700 dark:text-neutral-300">
                        {getInitials(activity.actorName ?? '')}
                    </AvatarFallback>
                </Avatar>
                <div
                    className={cn(
                        'absolute -right-0.5 bottom-1.5 flex size-4.5 items-center justify-center rounded-full ring-2 ring-background',
                        styles.badge,
                    )}
                >
                    <Icon className="size-2.5" />
                </div>
            </div>
        );
    }

    return (
        <div
            className={cn(
                'flex size-9 shrink-0 items-center justify-center rounded-full',
                styles.standalone,
            )}
        >
            <Icon className="size-4.5" />
        </div>
    );
}

function ActivityTimelineItem({
    activity,
    organizationSlug,
}: {
    activity: ActivityLogData;
    organizationSlug: string;
}) {
    const { actor, action } = formatDescription(activity, organizationSlug);

    return (
        <div className="flex gap-3.5 py-3">
            <ActivityAvatar activity={activity} />
            <div className="min-w-0 flex-1 pt-0.5">
                <p className="leading-snug text-muted-foreground">
                    {actor && (
                        <span className="font-medium text-foreground">
                            {actor}{' '}
                        </span>
                    )}
                    {action}
                </p>
                <RelativeTime
                    datetime={activity.createdAt as unknown as string}
                    className="mt-1 block text-sm text-muted-foreground/70"
                />
            </div>
        </div>
    );
}

function ActivityTimelineSkeleton() {
    return (
        <div className="divide-y divide-border">
            {Array.from({ length: 5 }).map((_, i) => (
                <div key={i} className="flex gap-3.5 py-3">
                    <Skeleton className="size-9 shrink-0 rounded-full" />
                    <div className="flex-1 pt-0.5">
                        <Skeleton className="h-5 w-4/5" />
                        <Skeleton className="mt-1 h-4 w-16" />
                    </div>
                </div>
            ))}
        </div>
    );
}

interface ActivityTimelineProps {
    organizationSlug: string;
    activities: ActivityLogData[] | undefined;
}

export function ActivityTimeline({
    organizationSlug,
    activities,
}: ActivityTimelineProps) {
    return (
        <div>
            <div className="flex items-center gap-2 px-2 pb-3">
                <Activity className="h-4 w-4 text-muted-foreground" />
                <h3 className="text-base font-semibold">Activity Feed</h3>
            </div>
            {activities === undefined ? (
                <ActivityTimelineSkeleton />
            ) : activities.length === 0 ? (
                <p className="px-2 text-muted-foreground">
                    No activity yet. Activity will appear here as you add
                    repositories, invite members, and manage tokens.
                </p>
            ) : (
                <div className="divide-y divide-border">
                    {activities.map((activity) => (
                        <ActivityTimelineItem
                            key={activity.uuid}
                            activity={activity}
                            organizationSlug={organizationSlug}
                        />
                    ))}
                </div>
            )}
        </div>
    );
}
