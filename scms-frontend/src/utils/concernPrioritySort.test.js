import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { getPriorityRank, sortConcernsByPriority } from './concernPrioritySort.js';

describe('concernPrioritySort', () => {
  it('ranks Critical -> High -> Medium -> Low -> Unknown regardless of casing or Priority suffix', () => {
    assert.equal(getPriorityRank({ priority: 'Critical' }), 0);
    assert.equal(getPriorityRank({ priority: 'CRITICAL – SLA ESCALATED' }), 0);
    assert.equal(getPriorityRank({ priority: 'low', is_critical_sla_escalated: true }), 0);
    assert.equal(getPriorityRank({ priority: 'High Priority' }), 1);
    assert.equal(getPriorityRank({ priority: 'MEDIUM' }), 2);
    assert.equal(getPriorityRank({ priority: 'low priority' }), 3);
    assert.equal(getPriorityRank({ priority: 'unknown' }), 4);
    assert.equal(getPriorityRank({}), 4);
  });

  it('prefers effective_priority over base priority and does not mutate input array', () => {
    const original = [
      { concern_id: 1, priority: 'low', effective_priority: 'low', submitted_at: '2026-12-08T10:00:00Z' },
      { concern_id: 2, priority: 'low', effective_priority: 'high', submitted_at: '2026-12-01T10:00:00Z' },
      { concern_id: 3, priority: 'medium', submitted_at: '2026-12-05T10:00:00Z' },
      { concern_id: 4, priority: 'critical', submitted_at: '2026-11-20T10:00:00Z' },
      { concern_id: 5, priority: null, submitted_at: '2026-12-09T10:00:00Z' },
    ];
    const snapshotIds = original.map((c) => c.concern_id);

    const sorted = sortConcernsByPriority(original);

    assert.deepEqual(
      sorted.map((c) => c.concern_id),
      [4, 2, 3, 1, 5]
    );
    // Original array must remain untouched
    assert.deepEqual(
      original.map((c) => c.concern_id),
      snapshotIds
    );
  });

  it('sorts equal-priority concerns newest submitted first and handles missing/invalid dates gracefully', () => {
    const input = [
      { concern_id: 10, priority: 'high', submitted_at: '2026-12-01T08:00:00Z' },
      { concern_id: 11, priority: 'High Priority', submitted_at: 'invalid-date' },
      { concern_id: 12, priority: 'HIGH', submitted_at: '2026-12-08T09:00:00Z' },
      { concern_id: 13, priority: 'high', submitted_at: null },
      { concern_id: 14, priority: 'high', submitted_at: '2026-12-05T12:00:00Z' },
    ];

    const sorted = sortConcernsByPriority(input);
    assert.deepEqual(
      sorted.map((c) => c.concern_id),
      [12, 14, 10, 11, 13]
    );
  });

  it('keeps higher-priority concerns ahead of lower-priority concerns across paginated slices', () => {
    const input = [
      { concern_id: 1, priority: 'low', submitted_at: '2026-12-09T01:00:00Z' },
      { concern_id: 2, priority: 'medium', submitted_at: '2026-12-09T02:00:00Z' },
      { concern_id: 3, priority: 'low', submitted_at: '2026-12-09T03:00:00Z' },
      { concern_id: 4, priority: 'high', submitted_at: '2026-12-01T01:00:00Z' },
      { concern_id: 5, priority: 'critical', submitted_at: '2026-11-01T01:00:00Z' },
    ];

    const sorted = sortConcernsByPriority(input);
    const page1 = sorted.slice(0, 2);
    const page2 = sorted.slice(2, 4);
    const page3 = sorted.slice(4, 6);

    assert.deepEqual(page1.map((c) => c.concern_id), [5, 4]);
    assert.deepEqual(page2.map((c) => c.concern_id), [2, 3]);
    assert.deepEqual(page3.map((c) => c.concern_id), [1]);
  });
});
