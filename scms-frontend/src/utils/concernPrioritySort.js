/**
 * Priority importance ranking (lower number = higher urgency):
 *   0: Critical (including CRITICAL – SLA ESCALATED)
 *   1: High
 *   2: Medium
 *   3: Low
 *   4: Unknown / missing
 */
export function getPriorityRank(concernOrPriority) {
  if (concernOrPriority && typeof concernOrPriority === 'object') {
    if (concernOrPriority.is_critical_sla_escalated) {
      return 0;
    }
  }

  const raw =
    concernOrPriority && typeof concernOrPriority === 'object'
      ? (concernOrPriority.effective_priority || concernOrPriority.priority || '')
      : (concernOrPriority || '');

  const normalized = String(raw).trim().toLowerCase();
  if (!normalized) return 4;

  if (normalized.startsWith('critical')) return 0;
  if (normalized.startsWith('high')) return 1;
  if (normalized.startsWith('medium')) return 2;
  if (normalized.startsWith('low')) return 3;

  return 4;
}

function getSubmittedTimestamp(concern) {
  const rawDate = concern?.submitted_at ?? concern?.created_at ?? null;
  if (!rawDate) return -Infinity;
  const ms = Date.parse(rawDate);
  return Number.isFinite(ms) ? ms : -Infinity;
}

/**
 * Return a new array of concerns sorted by descending priority importance
 * (Critical -> High -> Medium -> Low -> Unknown), with newest submitted_at
 * first for equal priorities. Never mutates the input array.
 */
export function sortConcernsByPriority(concerns) {
  if (!Array.isArray(concerns)) return [];

  return [...concerns].sort((a, b) => {
    const rankDiff = getPriorityRank(a) - getPriorityRank(b);
    if (rankDiff !== 0) return rankDiff;

    const timeA = getSubmittedTimestamp(a);
    const timeB = getSubmittedTimestamp(b);
    if (timeA === timeB) return 0;
    return timeB - timeA;
  });
}
