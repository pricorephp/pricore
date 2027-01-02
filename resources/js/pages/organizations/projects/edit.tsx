import {
    destroy,
    edit,
    index,
    show,
    update,
} from '@/actions/App/Domains/Project/Http/Controllers/ProjectController';
import SyncProjectController from '@/actions/App/Domains/Project/Http/Controllers/SyncProjectController';
import { CommandLine } from '@/components/command-line';
import HeadingSmall from '@/components/heading-small';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { createOrganizationBreadcrumb } from '@/lib/breadcrumbs';
import { Form, Head, router, usePage } from '@inertiajs/react';
import { Search, Trash2 } from 'lucide-react';

type OrganizationData =
    App.Domains.Organization.Contracts.Data.OrganizationData;

interface ProjectEditProps {
    organization: OrganizationData;
    project: App.Domains.Project.Contracts.Data.ProjectData;
    repository: App.Domains.Repository.Contracts.Data.RepositoryData;
}

export default function ProjectEdit({
    organization,
    project,
    repository,
}: ProjectEditProps) {
    const { auth } = usePage<{
        auth: { organizations: OrganizationData[] };
    }>().props;
    const route = [organization.slug, project.uuid] as [string, string];

    const breadcrumbs = [
        createOrganizationBreadcrumb(organization, auth.organizations),
        { title: 'Projects', href: index.url(organization.slug) },
        { title: project.name, href: show.url(route) },
        { title: 'Settings', href: edit.url(route) },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${project.name} settings - ${organization.name}`} />

            <div className="mx-auto w-full max-w-7xl space-y-6 p-4 sm:p-6">
                <HeadingSmall
                    title={`${project.name} settings`}
                    description={`${project.repositoryIdentifier}${project.path ? `, in ${project.path}` : ''}`}
                />

                <Card>
                    <CardContent>
                        <Form
                            action={update.url(route)}
                            method="patch"
                            className="space-y-5"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="grid space-y-2">
                                        <Label htmlFor="name">Name</Label>
                                        <Input
                                            id="name"
                                            name="name"
                                            defaultValue={project.name}
                                            required
                                        />
                                        {errors.name && (
                                            <p className="text-destructive">
                                                {errors.name}
                                            </p>
                                        )}
                                    </div>
                                    <div className="grid space-y-2">
                                        <Label htmlFor="branch">Branch</Label>
                                        <Input
                                            id="branch"
                                            name="branch"
                                            defaultValue={project.branch ?? ''}
                                            placeholder="Default branch"
                                        />
                                        <p className="text-muted-foreground">
                                            Use the branch you deploy. Leave
                                            empty to follow the default branch.
                                        </p>
                                        {errors.branch && (
                                            <p className="text-destructive">
                                                {errors.branch}
                                            </p>
                                        )}
                                    </div>
                                    <div className="flex justify-end">
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing ? 'Saving...' : 'Save'}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </CardContent>
                </Card>

                {!repository.supportsAutomaticWebhooks &&
                    repository.webhookUrl &&
                    repository.webhookSecret && (
                        <Card>
                            <CardHeader>
                                <CardTitle>Webhook</CardTitle>
                                <CardDescription>
                                    Have your Git server send a POST request to
                                    this URL on every push, with the secret in
                                    the <code>X-Webhook-Token</code> header.
                                    Pricore then reads the lock file again.
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="space-y-2">
                                <CommandLine command={repository.webhookUrl} />
                                <CommandLine
                                    command={repository.webhookSecret}
                                />
                            </CardContent>
                        </Card>
                    )}

                {repository.supportsAutomaticWebhooks &&
                    !repository.webhookActive && (
                        <Card>
                            <CardHeader>
                                <CardTitle>Not updated on push</CardTitle>
                                <CardDescription>
                                    Pricore could not add a webhook to this
                                    repository, so it only reads the lock file
                                    when you ask for it. Check that your Git
                                    credentials may manage webhooks, then choose
                                    Read Again on the project page.
                                </CardDescription>
                            </CardHeader>
                        </Card>
                    )}

                <Card>
                    <CardContent className="flex flex-col items-start gap-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-1">
                            <p className="font-medium">
                                More projects in this repository
                            </p>
                            <p className="text-muted-foreground">
                                Look for other composer.lock files on the
                                default branch and add a project for each.
                            </p>
                        </div>
                        <Button
                            variant="outline"
                            onClick={() =>
                                router.post(SyncProjectController.url(route), {
                                    discover: true,
                                })
                            }
                        >
                            <Search className="size-4" />
                            Find Lock Files
                        </Button>
                    </CardContent>
                </Card>

                <Card className="border-destructive/50 bg-destructive/2.5">
                    <CardContent className="flex flex-col items-start gap-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-1">
                            <p className="font-medium text-destructive">
                                Delete project
                            </p>
                            <p className="text-muted-foreground">
                                Removes what Pricore knows about this project.
                                Your repository stays as it is.
                            </p>
                        </div>
                        <Dialog>
                            <DialogTrigger asChild>
                                <Button variant="destructive">
                                    <Trash2 className="size-4" />
                                    Delete Project
                                </Button>
                            </DialogTrigger>
                            <DialogContent>
                                <DialogHeader>
                                    <DialogTitle>
                                        Delete {project.name}?
                                    </DialogTitle>
                                    <DialogDescription>
                                        Pricore no longer checks this project
                                        for vulnerabilities. You can add it
                                        again later.
                                    </DialogDescription>
                                </DialogHeader>
                                <DialogFooter>
                                    <DialogClose asChild>
                                        <Button variant="secondary">
                                            Cancel
                                        </Button>
                                    </DialogClose>
                                    <Button
                                        variant="destructive"
                                        onClick={() =>
                                            router.delete(destroy.url(route))
                                        }
                                    >
                                        Delete Project
                                    </Button>
                                </DialogFooter>
                            </DialogContent>
                        </Dialog>
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
