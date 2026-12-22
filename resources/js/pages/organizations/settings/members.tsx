import {
    destroy,
    store,
    update,
} from '@/actions/App/Domains/Organization/Http/Controllers/MemberController';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useInitials } from '@/hooks/use-initials';
import { withOrganizationSettingsLayout } from '@/layouts/organization-settings-layout';
import { Form, router, usePage } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    ChevronsUpDown,
    Mail,
    RefreshCw,
    Search,
    Trash2,
    UserPlus,
} from 'lucide-react';
import { useMemo, useState } from 'react';

type OrganizationData =
    App.Domains.Organization.Contracts.Data.OrganizationData;
type OrganizationMemberData =
    App.Domains.Organization.Contracts.Data.OrganizationMemberData;
type OrganizationInvitationData =
    App.Domains.Organization.Contracts.Data.OrganizationInvitationData;

interface Props {
    members: OrganizationMemberData[];
    invitations: OrganizationInvitationData[];
    roleOptions: Record<string, string>;
}

type SortKey = 'name' | 'role' | 'joined';
type SortDirection = 'asc' | 'desc';

const sortOptions: Record<`${SortKey}:${SortDirection}`, string> = {
    'name:asc': 'Name (A–Z)',
    'name:desc': 'Name (Z–A)',
    'role:asc': 'Role (highest first)',
    'role:desc': 'Role (lowest first)',
    'joined:desc': 'Joined (newest first)',
    'joined:asc': 'Joined (oldest first)',
};

const roleOrder: Record<string, number> = { owner: 0, admin: 1, member: 2 };

export default function Members({ members, invitations, roleOptions }: Props) {
    const page = usePage<{ organization: OrganizationData }>();
    const { organization } = page.props;
    const [addDialogOpen, setAddDialogOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [roleFilter, setRoleFilter] = useState('all');
    const [sortKey, setSortKey] = useState<SortKey>('name');
    const [sortDirection, setSortDirection] = useState<SortDirection>('asc');
    const getInitials = useInitials();

    const toggleSort = (key: SortKey) => {
        if (sortKey === key) {
            setSortDirection((direction) =>
                direction === 'asc' ? 'desc' : 'asc',
            );
        } else {
            setSortKey(key);
            setSortDirection('asc');
        }
    };

    const visibleMembers = useMemo(() => {
        const query = search.trim().toLowerCase();

        const filtered = members.filter((member) => {
            const matchesSearch =
                query === '' ||
                member.name.toLowerCase().includes(query) ||
                member.email.toLowerCase().includes(query);
            const matchesRole =
                roleFilter === 'all' || member.role === roleFilter;

            return matchesSearch && matchesRole;
        });

        const sorted = [...filtered].sort((a, b) => {
            let comparison: number;

            if (sortKey === 'name') {
                comparison = a.name.localeCompare(b.name);
            } else if (sortKey === 'role') {
                comparison =
                    (roleOrder[a.role] ?? 99) - (roleOrder[b.role] ?? 99);
            } else {
                const aTime = a.joinedAt ? new Date(a.joinedAt).getTime() : 0;
                const bTime = b.joinedAt ? new Date(b.joinedAt).getTime() : 0;
                comparison = aTime - bTime;
            }

            return sortDirection === 'asc' ? comparison : -comparison;
        });

        return sorted;
    }, [members, search, roleFilter, sortKey, sortDirection]);

    const handleRoleChange = (memberUuid: string, role: string) => {
        router.patch(
            update.url([organization.slug, memberUuid]),
            { role },
            {
                preserveScroll: true,
            },
        );
    };

    const handleRemoveMember = (memberUuid: string) => {
        if (confirm('Are you sure you want to remove this member?')) {
            router.delete(destroy.url([organization.slug, memberUuid]), {
                preserveScroll: true,
            });
        }
    };

    const handleCancelInvitation = (invitationUuid: string) => {
        if (confirm('Are you sure you want to cancel this invitation?')) {
            router.delete(
                `/organizations/${organization.slug}/settings/invitations/${invitationUuid}`,
                { preserveScroll: true },
            );
        }
    };

    const handleResendInvitation = (invitationUuid: string) => {
        router.post(
            `/organizations/${organization.slug}/settings/invitations/${invitationUuid}/resend`,
            {},
            { preserveScroll: true },
        );
    };

    const getRoleBadgeVariant = (role: string) => {
        switch (role) {
            case 'owner':
                return 'default';
            case 'admin':
                return 'secondary';
            default:
                return 'outline';
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between gap-4">
                <div>
                    <h3 className="text-lg font-medium">Members</h3>
                    <p className="text-muted-foreground">
                        Manage who has access to this organization
                    </p>
                </div>

                <Dialog open={addDialogOpen} onOpenChange={setAddDialogOpen}>
                    <DialogTrigger asChild>
                        <Button>
                            <UserPlus className="h-4 w-4" />
                            Invite
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>Invite Member</DialogTitle>
                            <DialogDescription>
                                Invite a user by email. They'll receive an
                                invitation email they need to accept.
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            action={store.url(organization.slug)}
                            method="post"
                            onSuccess={() => setAddDialogOpen(false)}
                        >
                            {({ processing, errors }) => (
                                <div className="space-y-4">
                                    <div className="grid space-y-2">
                                        <Label htmlFor="email">Email</Label>
                                        <Input
                                            id="email"
                                            name="email"
                                            type="email"
                                            placeholder="user@example.com"
                                            required
                                        />
                                        {errors.email && (
                                            <p className="text-red-600 dark:text-red-400">
                                                {errors.email}
                                            </p>
                                        )}
                                    </div>

                                    <div className="grid space-y-2">
                                        <Label htmlFor="role">Role</Label>
                                        <Select
                                            name="role"
                                            defaultValue="member"
                                            required
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Select a role" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {Object.entries(
                                                    roleOptions,
                                                ).map(([value, label]) => (
                                                    <SelectItem
                                                        key={value}
                                                        value={value}
                                                    >
                                                        {label}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        {errors.role && (
                                            <p className="text-red-600 dark:text-red-400">
                                                {errors.role}
                                            </p>
                                        )}
                                    </div>

                                    <div className="flex justify-end gap-2">
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            onClick={() =>
                                                setAddDialogOpen(false)
                                            }
                                        >
                                            Cancel
                                        </Button>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing
                                                ? 'Inviting...'
                                                : 'Invite'}
                                        </Button>
                                    </div>
                                </div>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            </div>

            <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                <div className="relative flex-1">
                    <Search className="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        type="search"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Search by name or email"
                        className="pl-9"
                    />
                </div>
                <Select value={roleFilter} onValueChange={setRoleFilter}>
                    <SelectTrigger className="w-full sm:w-44">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">All roles</SelectItem>
                        <SelectItem value="owner">Owner</SelectItem>
                        {Object.entries(roleOptions).map(([value, label]) => (
                            <SelectItem key={value} value={value}>
                                {label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <Select
                    value={`${sortKey}:${sortDirection}`}
                    onValueChange={(value) => {
                        const [key, direction] = value.split(':');
                        setSortKey(key as SortKey);
                        setSortDirection(direction as SortDirection);
                    }}
                >
                    <SelectTrigger
                        className="w-full sm:hidden"
                        aria-label="Sort members"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {Object.entries(sortOptions).map(([value, label]) => (
                            <SelectItem key={value} value={value}>
                                {label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </div>

            <Table className="bg-card max-sm:block">
                <TableHeader className="max-sm:hidden">
                    <TableRow>
                        <TableHead>
                            <SortButton
                                label="Member"
                                sortKey="name"
                                activeKey={sortKey}
                                direction={sortDirection}
                                onSort={toggleSort}
                            />
                        </TableHead>
                        <TableHead>
                            <SortButton
                                label="Role"
                                sortKey="role"
                                activeKey={sortKey}
                                direction={sortDirection}
                                onSort={toggleSort}
                            />
                        </TableHead>
                        <TableHead>
                            <SortButton
                                label="Joined"
                                sortKey="joined"
                                activeKey={sortKey}
                                direction={sortDirection}
                                onSort={toggleSort}
                            />
                        </TableHead>
                        <TableHead className="text-right">Actions</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody className="max-sm:block">
                    {visibleMembers.length === 0 && (
                        <TableRow>
                            <TableCell
                                colSpan={4}
                                className="py-8 text-center text-muted-foreground max-sm:block"
                            >
                                No members match your filters.
                            </TableCell>
                        </TableRow>
                    )}
                    {visibleMembers.map((member) => (
                        <TableRow
                            key={member.uuid}
                            className="max-sm:flex max-sm:flex-wrap max-sm:items-center"
                        >
                            <TableCell className="max-sm:basis-full max-sm:pb-0">
                                <div className="flex items-center gap-3">
                                    <Avatar className="h-8 w-8 shrink-0">
                                        <AvatarImage
                                            src={member.avatar ?? undefined}
                                            alt={member.name}
                                        />
                                        <AvatarFallback className="bg-gradient-to-br from-neutral-200 to-neutral-300 text-xs text-neutral-600 dark:from-neutral-600 dark:to-neutral-700 dark:text-neutral-300">
                                            {getInitials(member.name)}
                                        </AvatarFallback>
                                    </Avatar>
                                    <div className="flex min-w-0 flex-col wrap-anywhere">
                                        <span className="font-medium">
                                            {member.name}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {member.email}
                                        </span>
                                        {member.joinedAt && (
                                            <span className="text-sm text-muted-foreground sm:hidden">
                                                Joined{' '}
                                                {new Date(
                                                    member.joinedAt,
                                                ).toLocaleDateString()}
                                            </span>
                                        )}
                                    </div>
                                </div>
                            </TableCell>
                            <TableCell className="max-sm:flex-1">
                                <Select
                                    value={member.role}
                                    onValueChange={(role) =>
                                        handleRoleChange(member.uuid, role)
                                    }
                                    disabled={member.role === 'owner'}
                                >
                                    <SelectTrigger className="w-32">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {Object.entries(
                                            member.role === 'owner'
                                                ? { owner: 'Owner' }
                                                : roleOptions,
                                        ).map(([value, label]) => (
                                            <SelectItem
                                                key={value}
                                                value={value}
                                            >
                                                {label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </TableCell>
                            <TableCell className="max-sm:hidden">
                                {member.joinedAt
                                    ? new Date(
                                          member.joinedAt,
                                      ).toLocaleDateString()
                                    : '-'}
                            </TableCell>
                            <TableCell className="text-right">
                                {member.role !== 'owner' && (
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() =>
                                            handleRemoveMember(member.uuid)
                                        }
                                    >
                                        <Trash2 className="h-4 w-4 text-red-600 dark:text-red-400" />
                                    </Button>
                                )}
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>

            {invitations.length > 0 && (
                <div className="space-y-3">
                    <h4 className="text-sm font-medium text-muted-foreground">
                        Pending Invitations
                    </h4>
                    <Table className="bg-card max-sm:block">
                        <TableHeader className="max-sm:hidden">
                            <TableRow>
                                <TableHead>Email</TableHead>
                                <TableHead>Role</TableHead>
                                <TableHead>Sent</TableHead>
                                <TableHead className="text-right">
                                    Actions
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody className="max-sm:block">
                            {invitations.map((invitation) => (
                                <TableRow
                                    key={invitation.uuid}
                                    className="max-sm:flex max-sm:flex-wrap max-sm:items-center"
                                >
                                    <TableCell className="max-sm:basis-full max-sm:pb-0">
                                        <div className="flex items-center gap-2 text-muted-foreground">
                                            <Mail className="h-4 w-4 shrink-0" />
                                            <span className="min-w-0 wrap-anywhere">
                                                {invitation.email}
                                            </span>
                                        </div>
                                    </TableCell>
                                    <TableCell className="max-sm:flex-1">
                                        <Badge
                                            variant={getRoleBadgeVariant(
                                                invitation.role,
                                            )}
                                        >
                                            {roleOptions[invitation.role]}
                                        </Badge>
                                    </TableCell>
                                    <TableCell className="max-sm:hidden">
                                        {invitation.createdAt
                                            ? new Date(
                                                  invitation.createdAt,
                                              ).toLocaleDateString()
                                            : '-'}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <div className="flex items-center justify-end gap-1">
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    handleResendInvitation(
                                                        invitation.uuid,
                                                    )
                                                }
                                                title="Resend invitation"
                                            >
                                                <RefreshCw className="h-4 w-4" />
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    handleCancelInvitation(
                                                        invitation.uuid,
                                                    )
                                                }
                                                title="Cancel invitation"
                                            >
                                                <Trash2 className="h-4 w-4 text-red-600 dark:text-red-400" />
                                            </Button>
                                        </div>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}
        </div>
    );
}

interface SortButtonProps {
    label: string;
    sortKey: SortKey;
    activeKey: SortKey;
    direction: SortDirection;
    onSort: (key: SortKey) => void;
}

function SortButton({
    label,
    sortKey,
    activeKey,
    direction,
    onSort,
}: SortButtonProps) {
    const isActive = activeKey === sortKey;

    return (
        <button
            type="button"
            onClick={() => onSort(sortKey)}
            className="-mx-1 inline-flex items-center gap-1 rounded px-1 py-0.5 font-semibold tracking-wider uppercase transition-colors hover:text-foreground"
        >
            {label}
            {isActive ? (
                direction === 'asc' ? (
                    <ArrowUp className="h-3.5 w-3.5" />
                ) : (
                    <ArrowDown className="h-3.5 w-3.5" />
                )
            ) : (
                <ChevronsUpDown className="h-3.5 w-3.5 opacity-50" />
            )}
        </button>
    );
}

Members.layout = withOrganizationSettingsLayout;
