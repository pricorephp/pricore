type AdvisorySyncStatusData =
    App.Domains.Security.Contracts.Data.AdvisorySyncStatusData;

/**
 * Why vulnerabilities may be missing, or null when the advisories are current.
 */
export function advisorySyncWarning(
    status: AdvisorySyncStatusData,
    auditsEnabled: boolean,
): { title: string; description: string } | null {
    if (!auditsEnabled) {
        return {
            title: 'Security scanning is turned off',
            description:
                'Packages are not checked for new vulnerabilities. An admin can turn scanning on in the organization settings.',
        };
    }

    if (!status.lastSyncedAt) {
        return {
            title: 'Packages have not been checked yet',
            description: status.lastSyncFailed
                ? 'Downloading the security advisories failed. Pricore tries again every 4 hours, and the logs show the cause.'
                : 'The security advisories have not been downloaded yet. This happens automatically within 4 hours.',
        };
    }

    if (status.isStale || status.lastSyncFailed) {
        return {
            title: status.isStale
                ? 'Security advisories are out of date'
                : 'The last advisory sync failed',
            description: status.lastSyncFailed
                ? 'Recent vulnerabilities may be missing. Pricore tries again every 4 hours, and the logs show the cause.'
                : 'Recent vulnerabilities may be missing. Check that the scheduler and queue workers are running.',
        };
    }

    if (status.isMalwareListStale) {
        return {
            title: 'The malware list is out of date',
            description:
                'Recently reported malware may not be blocked. Pricore updates the list every 15 minutes, and the logs show why that fails.',
        };
    }

    return null;
}
