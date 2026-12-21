import assert from 'node:assert/strict';
import test from 'node:test';
import { listenForOrganizationUpdates } from '../../resources/js/lib/organization-updates.ts';

function subscribe(t, subscription) {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const listeners = new Map();
    const visits = [];
    const leave = listenForOrganizationUpdates(
        { listen: (event, handler) => listeners.set(event, handler) },
        subscription,
        (only, finish) => visits.push({ only, finish }),
    );
    return {
        emit: (name, data) => listeners.get(name)?.(data),
        visits,
        leave,
        flush: () => t.mock.timers.tick(250),
    };
}

test('merges dashboard updates and waits for pending reloads', (t) => {
    const { emit, visits, flush } = subscribe(t, { page: 'dashboard' });
    emit('.repository.sync.status-updated');
    emit('.activity.recorded', { activityType: 'repository.added' });
    emit('.security.advisories-updated');
    flush();
    assert.equal(visits.length, 1);
    assert.deepEqual(visits[0].only, [
        'repositories',
        'repositoryCounts',
        'activityLogs',
        'stats',
        'securityStats',
    ]);

    emit('.activity.recorded', { activityType: 'package.created' });
    flush();
    assert.equal(visits.length, 1);
    visits[0].finish();
    flush();
    assert.deepEqual(visits[1].only, ['activityLogs']);
});

for (const page of ['mirror', 'repository']) {
    test(`refreshes only the current ${page} and cancels queued updates on leave`, (t) => {
        const { emit, visits, flush, leave } = subscribe(t, {
            page,
            uuid: 'selected',
        });
        const sync = (uuid, syncStatus) =>
            emit(`.${page}.sync.status-updated`, {
                [`${page}Uuid`]: uuid,
                syncStatus,
            });
        sync('other', 'ok');
        emit('.activity.recorded', { activityType: 'package.created' });
        flush();
        assert.equal(visits.length, 0);
        sync('selected', 'pending');
        flush();
        assert.deepEqual(visits[0].only, [page, 'syncLogs']);
        visits[0].finish();
        sync('selected', 'ok');
        flush();
        assert.deepEqual(visits[1].only, [page, 'syncLogs', 'packages']);
        visits[1].finish();
        sync('selected', 'failed');
        leave();
        flush();
        assert.equal(visits.length, 2);
    });
}

test('clears the scan indicator and reloads only security results', (t) => {
    const onScanComplete = t.mock.fn();
    const { emit, visits, flush } = subscribe(t, {
        page: 'security',
        onScanComplete,
    });
    emit('.security.advisories-updated');
    flush();
    assert.equal(onScanComplete.mock.calls.length, 1);
    assert.deepEqual(visits[0].only, ['stats', 'packages', 'lastSyncedAt']);
});

test('updates dashboard totals on removal but skips them during sync', (t) => {
    const { emit, visits, flush } = subscribe(t, { page: 'dashboard' });
    emit('.repository.sync.status-updated');
    flush();
    assert.deepEqual(visits[0].only, ['repositories', 'repositoryCounts']);
    visits[0].finish();

    emit('.activity.recorded', { activityType: 'repository.removed' });
    flush();
    assert.deepEqual(visits[1].only, [
        'activityLogs',
        'repositories',
        'repositoryCounts',
        'stats',
    ]);
});
