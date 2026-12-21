import SecurityDismissalController from '@/actions/App/Domains/Security/Http/Controllers/SecurityDismissalController';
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
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

type SecurityRemedyData =
    App.Domains.Security.Contracts.Data.SecurityRemedyData;

interface DismissAdvisoriesDialogProps {
    organizationSlug: string;
    packageUuid: string;
    remedy: SecurityRemedyData;
    reasons: Record<string, string>;
    onClose: () => void;
}

const DURATIONS = {
    '30': '30 days',
    '90': '90 days',
    '365': '1 year',
    never: 'Until restored',
};

export default function DismissAdvisoriesDialog({
    organizationSlug,
    packageUuid,
    remedy,
    reasons,
    onClose,
}: DismissAdvisoriesDialogProps) {
    const form = useForm({
        package: packageUuid,
        dependency_name: remedy.dependencyName,
        advisories: remedy.advisories.map(({ uuid }) => uuid),
        reason: '',
        note: '',
        duration: '90',
    });
    const count = form.data.advisories.length;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform(({ duration, ...data }) => ({
            ...data,
            expires_in_days: duration === 'never' ? null : Number(duration),
        }));
        form.post(SecurityDismissalController.store.url(organizationSlug), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    const toggle = (uuid: string, checked: boolean) =>
        form.setData(
            'advisories',
            checked
                ? [...form.data.advisories, uuid]
                : form.data.advisories.filter((other) => other !== uuid),
        );

    return (
        <Dialog open onOpenChange={onClose}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Dismiss advisories</DialogTitle>
                    <DialogDescription>
                        For {remedy.dependencyName ?? 'the package itself'} in{' '}
                        {remedy.packageName}. They no longer count or send
                        email. New advisories still do.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="space-y-5">
                    <div className="space-y-2">
                        <div className="max-h-52 space-y-2 overflow-y-auto rounded-lg border p-3">
                            {remedy.advisories.map((advisory) => (
                                <div
                                    key={advisory.uuid}
                                    className="flex items-start gap-2"
                                >
                                    <Checkbox
                                        id={advisory.uuid}
                                        className="mt-0.5"
                                        checked={form.data.advisories.includes(
                                            advisory.uuid,
                                        )}
                                        onCheckedChange={(checked) =>
                                            toggle(
                                                advisory.uuid,
                                                checked === true,
                                            )
                                        }
                                    />
                                    <Label
                                        htmlFor={advisory.uuid}
                                        className="block leading-snug font-normal"
                                    >
                                        {advisory.title}{' '}
                                        <span className="text-muted-foreground">
                                            {advisory.severity}
                                            {advisory.cve &&
                                                !advisory.title.includes(
                                                    advisory.cve,
                                                ) &&
                                                `, ${advisory.cve}`}
                                        </span>
                                    </Label>
                                </div>
                            ))}
                        </div>
                        {form.errors.advisories && (
                            <p className="text-destructive">
                                {form.errors.advisories}
                            </p>
                        )}
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-2">
                            <Label htmlFor="reason">Reason</Label>
                            <Select
                                value={form.data.reason}
                                onValueChange={(value) =>
                                    form.setData('reason', value)
                                }
                            >
                                <SelectTrigger id="reason" className="w-full">
                                    <SelectValue placeholder="Choose a reason" />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(reasons).map(
                                        ([value, label]) => (
                                            <SelectItem
                                                key={value}
                                                value={value}
                                            >
                                                {label}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                            {form.errors.reason && (
                                <p className="text-destructive">
                                    {form.errors.reason}
                                </p>
                            )}
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="duration">Dismiss for</Label>
                            <Select
                                value={form.data.duration}
                                onValueChange={(value) =>
                                    form.setData('duration', value)
                                }
                            >
                                <SelectTrigger id="duration" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(DURATIONS).map(
                                        ([value, label]) => (
                                            <SelectItem
                                                key={value}
                                                value={value}
                                            >
                                                {label}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="note">Note (optional)</Label>
                        <Textarea
                            id="note"
                            value={form.data.note}
                            maxLength={1000}
                            onChange={(event) =>
                                form.setData('note', event.target.value)
                            }
                        />
                        {form.errors.note && (
                            <p className="text-destructive">
                                {form.errors.note}
                            </p>
                        )}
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
                                form.processing ||
                                count === 0 ||
                                !form.data.reason
                            }
                        >
                            Dismiss {count}{' '}
                            {count === 1 ? 'advisory' : 'advisories'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
