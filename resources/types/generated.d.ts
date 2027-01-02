declare namespace App {
namespace Domains {
namespace Activity {
namespace Contracts {
namespace Data {
export type ActivityLogData = {
uuid: string,
type: App.Domains.Activity.Contracts.Enums.ActivityType,
typeLabel: string,
icon: string,
category: string,
actorName: string | null,
actorAvatar: string | null,
subjectType: string | null,
subjectUuid: string | null,
properties: Record<string, any> | null,
createdAt: string | null,
};
}
namespace Enums {
export type ActivityType = 'repository.added' | 'repository.removed' | 'repository.synced' | 'repository.sync_failed' | 'package.created' | 'package.removed' | 'package.version_uploaded' | 'member.added' | 'member.removed' | 'member.role_changed' | 'invitation.sent' | 'token.created' | 'token.updated' | 'token.revoked' | 'ssh_key.generated' | 'ssh_key.deleted' | 'mirror.added' | 'mirror.removed' | 'mirror.synced' | 'mirror.sync_failed' | 'project.added' | 'project.removed' | 'security.vulnerabilities_detected' | 'settings.anonymous_access_enabled' | 'settings.anonymous_access_disabled';
export type SecurityEventType = 'access_token.first_used' | 'access_token.scopes_changed' | 'organization.settings_changed' | 'ssh_key.added' | 'ssh_key.removed' | 'package_version.uploaded' | 'package_version.deleted' | 'package.deleted' | 'vulnerabilities.dismissed' | 'vulnerabilities.restored';
}
}
}
namespace Auth {
namespace Contracts {
namespace Data {
export type PasskeyData = {
id: number,
name: string,
authenticator: string | null,
createdAt: string | null,
lastUsedAt: string | null,
};
}
namespace Enums {
export type GitHubOAuthIntent = 'login' | 'connect';
export type GitLabOAuthIntent = 'login' | 'connect';
}
}
}
namespace Composer {
namespace Contracts {
namespace Data {
export type DownloadNotificationData = {
name: string,
version: string,
};
export type SourceData = {
type: string,
url: string,
reference: string | null,
shasum: string | null,
};
export type VersionMetadataData = {
name: string,
version: string,
versionNormalized: string,
composerJson: Record<string, any>,
source: App.Domains.Composer.Contracts.Data.SourceData | null,
dist: App.Domains.Composer.Contracts.Data.SourceData | null,
time: string | null,
publishedTime: string | null,
};
}
}
}
namespace Mcp {
namespace Contracts {
namespace Data {
export type ConnectedAppData = {
clientId: string,
name: string,
authorizedAt: string | null,
lastActiveAt: string | null,
};
}
}
}
namespace Mirror {
namespace Contracts {
namespace Data {
export type MirrorData = {
uuid: string,
name: string,
url: string,
syncMode: App.Domains.Mirror.Contracts.Enums.MirrorSyncMode,
authType: App.Domains.Mirror.Contracts.Enums.MirrorAuthType,
mirrorDist: boolean,
lazyDist: boolean,
syncStatus: App.Domains.Repository.Contracts.Enums.RepositorySyncStatus | null,
lastSyncedAt: string | null,
packagesCount: number,
createdAt: string,
};
export type MirrorSyncLogData = {
uuid: string,
status: App.Domains.Repository.Contracts.Enums.SyncStatus,
statusLabel: string,
startedAt: string,
completedAt: string | null,
errorMessage: string | null,
versionsAdded: number,
versionsUpdated: number,
versionsRemoved: number,
details: Record<string, any> | null,
};
}
namespace Enums {
export type MirrorAuthType = 'none' | 'basic' | 'bearer';
export type MirrorSyncMode = 'full' | 'on_demand';
export type SyncVersionResult = 'added' | 'updated' | 'skipped' | 'failed' | 'dist_failed';
}
}
}
namespace Organization {
namespace Contracts {
namespace Data {
export type DailyDownloadData = {
date: string,
downloads: number,
};
export type GitCredentialData = {
uuid: string,
provider: string,
providerLabel: string,
name: string | null,
label: string,
baseUrl: string | null,
isConfigured: boolean,
repositoriesCount: number,
};
export type OnboardingChecklistData = {
hasGitProvider: boolean,
hasRepository: boolean,
hasPersonalToken: boolean,
hasOrgToken: boolean,
isDismissed: boolean,
};
export type OrganizationData = {
uuid: string,
name: string,
slug: string,
ownerUuid: string,
composerRepositoryUrl: string,
permissions: App.Domains.Organization.Contracts.Data.OrganizationPermissionsData | null,
badge: string | null,
securityAuditsEnabled: boolean,
securityNotificationsEnabled: boolean,
anonymousAccessEnabled: boolean,
malwareBlockingEnabled: boolean,
};
export type OrganizationInvitationData = {
uuid: string,
email: string,
role: App.Domains.Organization.Contracts.Enums.OrganizationRole,
status: string,
invitedByName: string | null,
createdAt: string | null,
expiresAt: string | null,
};
export type OrganizationMemberData = {
uuid: string,
name: string,
email: string,
avatar: string | null,
role: App.Domains.Organization.Contracts.Enums.OrganizationRole,
joinedAt: string | null,
};
export type OrganizationNoticeData = {
message: string,
tone: App.Domains.Organization.Contracts.Enums.OrganizationNoticeTone,
actionLabel: string | null,
actionUrl: string | null,
};
export type OrganizationPermissionsData = {
canViewSettings: boolean,
canManageMembers: boolean,
canDeleteOrganization: boolean,
canUpdateSlug: boolean,
canManageRepository: boolean,
};
export type OrganizationSettingsNavigationItemData = {
group: string,
title: string,
href: string,
icon: string,
badge: string | null,
};
export type OrganizationSshKeyData = {
uuid: string,
name: string,
publicKey: string,
fingerprint: string,
createdAt: string,
};
export type OrganizationStatsData = {
packagesCount: number,
repositoriesCount: number,
tokensCount: number,
membersCount: number,
totalDownloads: number,
dailyDownloads: App.Domains.Organization.Contracts.Data.DailyDownloadData[],
};
export type OrganizationWithRoleData = {
organization: App.Domains.Organization.Contracts.Data.OrganizationData,
role: App.Domains.Organization.Contracts.Enums.OrganizationRole,
isOwner: boolean,
pivotUuid: string,
};
}
namespace Enums {
export type OrganizationNoticeTone = 'info' | 'warning' | 'danger';
export type OrganizationRole = 'owner' | 'admin' | 'member' | 'viewer';
}
}
}
namespace Package {
namespace Contracts {
namespace Data {
export type ArtifactContentsData = {
composerJson: Record<string, any>,
readme: string | null,
};
export type FrequentPackageData = {
uuid: string,
name: string,
latestVersion: string | null,
};
export type PackageData = {
uuid: string,
name: string,
description: string | null,
type: string | null,
visibility: string,
isProxy: boolean,
isArtifact: boolean,
versionsCount: number,
latestVersion: string | null,
updatedAt: string,
repositoryName: string | null,
repositoryIdentifier: string | null,
repositoryUuid: string | null,
repositoryProvider: string | null,
repositorySyncStatus: App.Domains.Repository.Contracts.Enums.RepositorySyncStatus | null,
repositoryLastSyncedAt: string | null,
sourcePath: string | null,
mirrorName: string | null,
mirrorUuid: string | null,
};
export type PackageDownloadStatsData = {
totalDownloads: number,
currentPeriodDownloads: number,
previousPeriodDownloads: number,
dailyDownloads: App.Domains.Organization.Contracts.Data.DailyDownloadData[],
};
export type PackageFacetsData = {
total: number,
sources: App.Domains.Package.Contracts.Data.PackageSourceOptionData[],
vulnerable: number,
syncFailed: number,
};
export type PackageFiltersData = {
query: string,
source: App.Domains.Package.Contracts.Enums.PackageSource | null,
mirror: string | null,
status: App.Domains.Package.Contracts.Enums.PackageStatus | null,
};
export type PackageSourceOptionData = {
source: App.Domains.Package.Contracts.Enums.PackageSource,
mirror: string | null,
label: string,
count: number,
};
export type PackageVersionData = {
uuid: string,
version: string,
normalizedVersion: string,
releasedAt: string | null,
sourceUrl: string | null,
sourceReference: string | null,
sourceTag: string | null,
sourcePath: string | null,
commitUrl: string | null,
tagUrl: string | null,
distSize: number | null,
vulnerabilityCount: number,
highestSeverity: App.Domains.Security.Contracts.Enums.AdvisorySeverity | null,
affectedCount: number,
highestAffectedSeverity: App.Domains.Security.Contracts.Enums.AdvisorySeverity | null,
};
export type PackageVersionDetailData = {
uuid: string,
version: string,
normalizedVersion: string,
releasedAt: string | null,
sourceUrl: string | null,
sourceReference: string | null,
sourceTag: string | null,
sourcePath: string | null,
commitUrl: string | null,
tagUrl: string | null,
description: string | null,
type: string | null,
license: string | null,
require: Record<string, string> | null,
requireDev: Record<string, string> | null,
conflict: Record<string, string> | null,
provide: Record<string, string> | null,
replace: Record<string, string> | null,
suggest: Record<string, string> | null,
autoload: Record<string, string> | null,
authors: {
name?: string,
email?: string,
homepage?: string,
}[] | null,
keywords: string[] | null,
isStable: boolean,
isDev: boolean,
readmeHtml: string | null,
advisoryMatches: App.Domains.Security.Contracts.Data.SecurityAdvisoryMatchData[] | null,
};
export type VersionDailyDownloadData = {
version: string,
dailyDownloads: App.Domains.Organization.Contracts.Data.DailyDownloadData[],
};
}
namespace Enums {
export type ArtifactPublishResult = 'added' | 'replaced' | 'unchanged';
export type PackageSource = 'repository' | 'mirror' | 'upload';
export type PackageStatus = 'vulnerable' | 'sync_failed';
}
}
}
namespace Project {
namespace Contracts {
namespace Data {
export type MatchedPackageData = {
name: string,
version: string,
};
export type PackageBlockerData = {
name: string | null,
constraint: string,
as: string | null,
ownPackageUuid: string | null,
};
export type PackageUsageData = {
projectUuid: string,
projectName: string,
version: string,
normalizedVersion: string,
isDev: boolean,
constraint: string | null,
via: string | null,
isBehind: boolean,
};
export type ProjectAdvisoryData = {
uuid: string,
title: string,
link: string | null,
cve: string | null,
severity: App.Domains.Security.Contracts.Enums.AdvisorySeverity,
};
export type ProjectData = {
uuid: string,
name: string,
path: string,
provider: string,
repositoryIdentifier: string,
repositoryUrl: string | null,
branch: string | null,
syncedBranch: string | null,
syncStatus: App.Domains.Project.Contracts.Enums.ProjectSyncStatus,
syncStatusLabel: string,
syncError: string | null,
lockChangedAt: string | null,
lastSyncedAt: string | null,
problemCounts: App.Domains.Project.Contracts.Data.ProjectProblemCountsData | null,
matchedPackages: App.Domains.Project.Contracts.Data.MatchedPackageData[],
matchedPackagesCount: number,
};
export type ProjectPackageData = {
name: string,
version: string,
isDev: boolean,
constraint: string | null,
dependencyPath: (string | null)[],
hasProblem: boolean,
packageUuid: string | null,
isOwn: boolean,
latestVersion: string | null,
isBehind: boolean,
};
export type ProjectProblemCountsData = {
total: number,
updatable: number,
malware: number,
critical: number,
high: number,
medium: number,
low: number,
unknown: number,
};
export type ProjectProblemData = {
uuid: string,
name: string,
version: string,
isDev: boolean,
dependencyPath: (string | null)[],
severity: App.Domains.Security.Contracts.Enums.AdvisorySeverity | null,
advisories: App.Domains.Project.Contracts.Data.ProjectAdvisoryData[],
malwareUrl: string | null,
resolution: App.Domains.Project.Contracts.Enums.PackageResolution | null,
fixedIn: string | null,
isMajorUpdate: boolean,
projectConstraint: string | null,
blockers: App.Domains.Project.Contracts.Data.PackageBlockerData[],
abandoned: string | null,
command: string | null,
};
export type ProjectProblemsData = {
problems: App.Domains.Project.Contracts.Data.ProjectProblemData[],
updateAllCommand: string | null,
uncheckable: App.Domains.Project.Contracts.Data.MatchedPackageData[],
};
}
namespace Enums {
export type PackageResolution = 'update' | 'raise_constraint' | 'blocked' | 'no_fix' | 'unknown';
export type ProjectSyncStatus = 'pending' | 'ok' | 'missing_lock_file' | 'failed';
}
}
}
namespace Release {
namespace Contracts {
namespace Data {
export type ReleaseData = {
name: string,
tagName: string,
version: string,
htmlUrl: string,
publishedAt: string | null,
bodyHtml: string,
};
export type ReleaseInfoData = {
currentVersion: string | null,
latestVersion: string | null,
isOutdated: boolean,
releases: App.Domains.Release.Contracts.Data.ReleaseData[],
};
}
}
}
namespace Repository {
namespace Contracts {
namespace Data {
export type BulkImportResultData = {
created: number,
skipped: number,
webhooksFailed: number,
};
export type ComposerMetadataData = {
name: string,
version: string,
normalizedVersion: string,
composerJson: Record<string, any>,
type: string,
description: string | null,
};
export type DistArchiveData = {
path: string,
shasum: string,
size: number,
};
export type ExistingVersionData = {
version: string,
sourceReference: string,
distFailed: boolean,
sourceTag: string | null,
};
export type RecentSyncData = {
uuid: string,
status: App.Domains.Repository.Contracts.Enums.SyncStatus,
statusLabel: string,
startedAt: string,
};
export type RefData = {
name: string,
commit: string,
isTag: boolean,
packageTags: Record<string, string>,
};
export type RefTargetData = {
version: string,
packageKey: string | null,
};
export type RefsCollectionData = {
tags: App.Domains.Repository.Contracts.Data.RefData[],
branches: App.Domains.Repository.Contracts.Data.RefData[],
all: App.Domains.Repository.Contracts.Data.RefData[],
};
export type RepositoryData = {
uuid: string,
name: string,
provider: string,
providerLabel: string,
repoIdentifier: string,
url: string | null,
syncStatus: App.Domains.Repository.Contracts.Enums.RepositorySyncStatus | null,
syncStatusLabel: string | null,
lastSyncedAt: string | null,
packagesCount: number,
packagePaths: string[] | null,
tagFormat: string | null,
supportsWebhooks: boolean,
supportsAutomaticWebhooks: boolean,
webhookActive: boolean,
webhookUrl: string | null,
webhookSecret: string | null,
};
export type RepositoryHealthData = {
uuid: string,
name: string,
provider: string,
repoIdentifier: string,
syncStatus: App.Domains.Repository.Contracts.Enums.RepositorySyncStatus | null,
syncStatusLabel: string | null,
lastSyncedAt: string | null,
packagesCount: number,
recentSyncs: App.Domains.Repository.Contracts.Data.RecentSyncData[],
};
export type RepositorySuggestionData = {
name: string,
fullName: string,
isPrivate: boolean,
description: string | null,
isConnected: boolean,
};
export type SyncLogData = {
uuid: string,
status: App.Domains.Repository.Contracts.Enums.SyncStatus,
statusLabel: string,
startedAt: string,
completedAt: string | null,
errorMessage: string | null,
versionsAdded: number,
versionsUpdated: number,
versionsRemoved: number,
details: Record<string, any> | null,
};
export type SyncRefResultData = {
added: number,
updated: number,
skipped: number,
removed: number,
packagesFound: number,
empty: boolean,
distFailures: {
package: string,
version: string,
reference: string,
error: string,
}[],
distRateLimited: boolean,
};
export type SyncResultData = {
added: number,
updated: number,
skipped: number,
};
export type TagFormatPreviewData = {
tag: string,
release: App.Domains.Repository.Contracts.Enums.TagRelease,
version: string | null,
package: string | null,
packageKnown: boolean,
};
export type UpdatePackagePathsResultData = {
changed: boolean,
packagesRemoved: number,
};
}
namespace Enums {
export type GitProvider = 'github' | 'gitlab' | 'bitbucket' | 'git';
export type RepositorySyncStatus = 'ok' | 'failed' | 'pending';
export type SyncStatus = 'pending' | 'success' | 'failed';
export type TagRelease = 'package' | 'shared' | 'ignored';
export type WebhookRegistrationStatus = 'registered' | 'queued' | 'failed';
}
}
}
namespace Search {
namespace Contracts {
namespace Data {
export type SearchPackageData = {
uuid: string,
name: string,
description: string | null,
organizationName: string,
organizationSlug: string,
};
export type SearchProjectData = {
uuid: string,
name: string,
organizationSlug: string,
};
export type SearchRepositoryData = {
uuid: string,
name: string,
provider: string,
providerLabel: string,
organizationName: string,
organizationSlug: string,
};
}
}
}
namespace Security {
namespace Contracts {
namespace Data {
export type AdvisorySyncResultData = {
advisoriesAdded: number,
advisoriesUpdated: number,
advisoriesRemoved: number,
};
export type AdvisorySyncStatusData = {
lastSyncedAt: string | null,
isStale: boolean,
lastSyncFailed: boolean,
isMalwareListStale: boolean,
};
export type ComposerAdvisoryData = {
advisoryId: string,
packageName: string,
title: string,
link: string | null,
cve: string | null,
affectedVersions: string,
sources: {
name: string,
remoteId: string,
}[],
reportedAt: string | null,
composerRepository: string | null,
severity: string,
};
export type MalwarePackageData = {
packageUuid: string,
packageName: string,
versions: string[],
downloadCount: number,
lastDownloadedAt: string | null,
url: string,
};
export type PackageSecuritySummaryData = {
packageUuid: string,
packageName: string,
criticalCount: number,
highCount: number,
mediumCount: number,
lowCount: number,
unknownCount: number,
totalCount: number,
otherCount: number,
remedies: App.Domains.Security.Contracts.Data.SecurityRemedyData[],
mirrorName: string | null,
};
export type RemedyAdvisoryData = {
uuid: string,
title: string,
cve: string | null,
severity: App.Domains.Security.Contracts.Enums.AdvisorySeverity,
};
export type SecurityAdvisoryData = {
uuid: string,
advisoryId: string,
packageName: string,
title: string,
link: string | null,
cve: string | null,
affectedVersions: string,
severity: App.Domains.Security.Contracts.Enums.AdvisorySeverity,
reportedAt: string | null,
};
export type SecurityAdvisoryMatchData = {
uuid: string,
advisory: App.Domains.Security.Contracts.Data.SecurityAdvisoryData,
matchType: App.Domains.Security.Contracts.Enums.AdvisoryMatchType,
dependencyName: string | null,
exposure: App.Domains.Security.Contracts.Enums.AdvisoryExposure,
fixedIn: string | null,
isDismissed: boolean,
};
export type SecurityDismissalData = {
uuids: string[],
packageUuid: string,
packageName: string,
dependencyName: string | null,
advisoryTitles: string[],
reasonLabel: string,
note: string | null,
dismissedBy: string | null,
dismissedAt: string,
expiresAt: string | null,
};
export type SecurityRemedyData = {
packageName: string,
dependencyName: string | null,
fixedIn: string | null,
summary: string,
highestSeverity: App.Domains.Security.Contracts.Enums.AdvisorySeverity,
advisories: App.Domains.Security.Contracts.Data.RemedyAdvisoryData[],
versions: string[],
};
export type SecurityStatsData = {
affectedPackages: number,
totalVulnerabilities: number,
criticalCount: number,
highCount: number,
mediumCount: number,
lowCount: number,
unknownCount: number,
otherCount: number,
};
export type VersionExposureData = {
isAvoidable: boolean,
fixedVersions: string[],
};
}
namespace Enums {
export type AdvisoryExposure = 'affected' | 'avoidable' | 'development';
export type AdvisoryMatchType = 'direct' | 'dependency';
export type AdvisorySeverity = 'critical' | 'high' | 'medium' | 'low' | 'unknown';
export type DismissalReason = 'not_affected' | 'accepted_risk' | 'fix_planned';
}
}
}
namespace Telemetry {
namespace Contracts {
namespace Data {
export type TelemetryReportData = {
schema: number,
instance_id: string,
pricore_version: string,
php_version: string,
install_method: string,
os: string,
arch: string,
database: string,
queue: string,
dist_disk: string,
features: {
dist: boolean,
mcp: boolean,
reverb: boolean,
mail: boolean,
github_oauth: boolean,
gitlab_oauth: boolean,
on_demand_mirrors: boolean,
},
counts: {
users: string,
organizations: string,
repositories: {
github: string,
gitlab: string,
bitbucket: string,
git: string,
},
packages: {
repository: string,
mirror: string,
upload: string,
},
versions: string,
downloads_30d: string,
access_tokens: string,
},
};
}
}
}
namespace Token {
namespace Contracts {
namespace Data {
export type AccessTokenData = {
uuid: string,
name: string,
canPublish: boolean,
lastUsedAt: string | null,
expiresAt: string | null,
createdAt: string,
scopes: string[],
};
export type TokenCreatedData = {
plainToken: string,
name: string,
expiresAt: string | null,
organizationUuid: string | null,
scopes: string[],
};
}
namespace Enums {
export type TokenScope = 'composer' | 'read:organizations' | 'write:organizations' | 'delete:organizations' | 'read:repositories' | 'write:repositories' | 'delete:repositories' | 'read:packages' | 'write:packages' | 'delete:packages' | 'read:members' | 'write:members' | 'read:mirrors' | 'write:mirrors' | 'delete:mirrors' | 'read:tokens' | 'write:tokens';
}
}
}
}
namespace Http {
namespace Data {
export type AuthData = {
user: App.Http.Data.UserData | null,
organizations: App.Domains.Organization.Contracts.Data.OrganizationData[],
};
export type FlashData = {
status: string | null,
error: string | null,
};
export type LinkData = {
label: string,
url: string,
};
export type RecentlyVisitedData = {
packages: App.Domains.Search.Contracts.Data.SearchPackageData[],
repositories: App.Domains.Search.Contracts.Data.SearchRepositoryData[],
};
export type RegistrationCopyData = {
title: string | null,
description: string | null,
highlights: string[],
homeUrl: string | null,
links: App.Http.Data.LinkData[],
termsUrl: string | null,
privacyUrl: string | null,
};
export type SearchData = {
packages: App.Domains.Search.Contracts.Data.SearchPackageData[],
repositories: App.Domains.Search.Contracts.Data.SearchRepositoryData[],
projects: App.Domains.Search.Contracts.Data.SearchProjectData[],
};
export type SharedData = {
name: string,
version: string | null,
auth: App.Http.Data.AuthData,
recentlyVisited: App.Http.Data.RecentlyVisitedData | null,
organizationNotices: App.Domains.Organization.Contracts.Data.OrganizationNoticeData[],
sidebarOpen: boolean,
schedulerMissing: boolean,
flash: App.Http.Data.FlashData | null,
};
export type UserData = {
uuid: string,
name: string,
email: string,
avatar: string | null,
hasPassword: boolean,
emailVerifiedAt: string | null,
twoFactorEnabled: boolean,
createdAt: string | null,
updatedAt: string | null,
};
}
}
}
declare namespace Illuminate {
export type CursorPaginator<TKey, TValue> = {
data: TKey extends string ? Record<TKey, TValue> : TValue[],
links: {
url: string | null,
label: string,
active: boolean,
}[],
meta: {
path: string,
per_page: number,
next_cursor: string | null,
next_page_url: string | null,
prev_cursor: string | null,
prev_page_url: string | null,
},
};
export type CursorPaginatorInterface<TKey, TValue> = Illuminate.CursorPaginator<TKey, TValue>;
export type LengthAwarePaginator<TKey, TValue> = {
data: TKey extends string ? Record<TKey, TValue> : TValue[],
links: {
url: string | null,
label: string,
active: boolean,
}[],
meta: {
total: number,
current_page: number,
first_page_url: string,
from: number | null,
last_page: number,
last_page_url: string,
next_page_url: string | null,
path: string,
per_page: number,
prev_page_url: string | null,
to: number | null,
},
};
export type LengthAwarePaginatorInterface<TKey, TValue> = Illuminate.LengthAwarePaginator<TKey, TValue>;
}
declare namespace Spatie {
namespace LaravelData {
export type CursorPaginatedDataCollection<TKey, TValue> = Illuminate.CursorPaginator<TKey, TValue>;
export type PaginatedDataCollection<TKey, TValue> = Illuminate.LengthAwarePaginator<TKey, TValue>;
}
}
