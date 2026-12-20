import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@inertiajs/react';

interface EnableAnonymousAccessDialogProps {
    organizationName: string;
    updateUrl: string;
    isOpen: boolean;
    onClose: () => void;
}

export default function EnableAnonymousAccessDialog({
    organizationName,
    updateUrl,
    isOpen,
    onClose,
}: EnableAnonymousAccessDialogProps) {
    return (
        <Dialog open={isOpen} onOpenChange={onClose}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Enable Anonymous Access</DialogTitle>
                    <DialogDescription>
                        Composer will install {organizationName}&apos;s packages
                        without a token.
                    </DialogDescription>
                </DialogHeader>

                <div className="rounded-md border border-amber-200 bg-amber-50 p-4 dark:border-amber-900 dark:bg-amber-950">
                    <p className="font-medium text-amber-900 dark:text-amber-100">
                        Anyone who can reach this registry can download the
                        source code of every package in {organizationName}.
                    </p>
                    <p className="mt-1 text-amber-700 dark:text-amber-300">
                        Only enable this when the registry is protected another
                        way, such as a private network, or when the packages
                        aren&apos;t confidential. Publishing still requires a
                        token.
                    </p>
                </div>

                <DialogFooter>
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Form
                        action={updateUrl}
                        method="patch"
                        transform={() => ({ anonymous_access_enabled: true })}
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                    >
                        {({ processing }) => (
                            <Button type="submit" disabled={processing}>
                                {processing
                                    ? 'Enabling...'
                                    : 'Enable Anonymous Access'}
                            </Button>
                        )}
                    </Form>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
