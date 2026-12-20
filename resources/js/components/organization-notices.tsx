import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';

type OrganizationNoticeData =
    App.Domains.Organization.Contracts.Data.OrganizationNoticeData;

const toneClasses: Record<OrganizationNoticeData['tone'], string> = {
    info: 'bg-blue-500/10 text-blue-700 dark:bg-blue-500/15 dark:text-blue-400',
    warning:
        'bg-amber-500/10 text-amber-700 dark:bg-amber-500/15 dark:text-amber-400',
    danger: 'bg-destructive/10 text-destructive',
};

function NoticeAction({ label, url }: { label: string; url: string }) {
    const className =
        'font-medium underline underline-offset-4 hover:no-underline';

    if (/^https?:\/\//.test(url)) {
        return (
            <a href={url} className={className}>
                {label}
            </a>
        );
    }

    return (
        <Link href={url} className={className}>
            {label}
        </Link>
    );
}

export function OrganizationNotices({
    notices,
}: {
    notices: OrganizationNoticeData[];
}) {
    return notices.map((notice, index) => (
        <div
            key={index}
            role={notice.tone === 'danger' ? 'alert' : 'status'}
            className={cn(
                'border-b px-4 py-2.5 text-center text-sm',
                toneClasses[notice.tone],
            )}
        >
            {notice.message}
            {notice.actionLabel && notice.actionUrl && (
                <>
                    {' '}
                    <NoticeAction
                        label={notice.actionLabel}
                        url={notice.actionUrl}
                    />
                </>
            )}
        </div>
    ));
}
