import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { router } from '@inertiajs/react';
import {
    Globe,
    KeyRound,
    LockOpen,
    type LucideIcon,
    ShieldCheck,
} from 'lucide-react';
import { useState } from 'react';

interface EnableAnonymousAccessDialogProps {
    organizationName: string;
    updateUrl: string;
    isOpen: boolean;
    onClose: () => void;
}

function Consequence({
    icon: Icon,
    tone,
    children,
}: {
    icon: LucideIcon;
    tone: 'warning' | 'neutral';
    children: React.ReactNode;
}) {
    return (
        <li className="flex gap-3">
            <Icon
                className={
                    tone === 'warning'
                        ? 'mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400'
                        : 'mt-0.5 size-4 shrink-0 text-muted-foreground'
                }
            />
            <span className="leading-relaxed">{children}</span>
        </li>
    );
}

export default function EnableAnonymousAccessDialog({
    organizationName,
    updateUrl,
    isOpen,
    onClose,
}: EnableAnonymousAccessDialogProps) {
    const [processing, setProcessing] = useState(false);

    const enable = () => {
        router.patch(
            updateUrl,
            { anonymous_access_enabled: true },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: onClose,
            },
        );
    };

    return (
        <Dialog open={isOpen} onOpenChange={onClose}>
            <DialogContent className="gap-5">
                <DialogHeader className="items-center sm:items-start">
                    <div className="mb-1 flex size-10 items-center justify-center rounded-full bg-amber-500/10">
                        <Globe className="size-5 text-amber-600 dark:text-amber-400" />
                    </div>
                    <DialogTitle>Allow anonymous access?</DialogTitle>
                    <DialogDescription>
                        Composer will install {organizationName}&apos;s packages
                        without asking for a token.
                    </DialogDescription>
                </DialogHeader>

                <ul className="space-y-3 rounded-lg border bg-muted/30 p-4 dark:bg-muted/10">
                    <Consequence icon={LockOpen} tone="warning">
                        Anyone who can reach this registry can download the
                        source code of every package.
                    </Consequence>
                    <Consequence icon={ShieldCheck} tone="neutral">
                        Publishing and the REST API still require a token.
                    </Consequence>
                    <Consequence icon={KeyRound} tone="neutral">
                        Existing tokens keep working.
                    </Consequence>
                </ul>

                <p className="text-muted-foreground">
                    Only turn this on when the registry is protected another
                    way, such as a private network, or when the packages
                    aren&apos;t confidential.
                </p>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        disabled={processing}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        onClick={enable}
                        disabled={processing}
                    >
                        {processing && <Spinner />}
                        Allow anonymous access
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
