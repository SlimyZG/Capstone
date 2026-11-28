export const MAX_WORD_CLOUD_THEMES = 10;

/**
 * Normalizes, validates, sorts in descending frequency order, and limits
 * word cloud theme items to the Top N (default: Top 10) for presentation.
 *
 * - Does not mutate the input array or underlying records.
 * - Filters out invalid entries (missing text or non-positive frequency).
 * - Sorts strictly by frequency/occurrence count descending (most frequent first).
 * - Preserves deterministic ordering when frequencies are tied.
 * - Returns at most `maxItems` (10) themes, or fewer if fewer valid themes exist.
 *
 * @param {Array<Object>} rawThemes
 * @param {number} maxItems
 * @returns {Array<Object>}
 */
export function getTopWordCloudThemes(rawThemes, maxItems = MAX_WORD_CLOUD_THEMES) {
  if (!Array.isArray(rawThemes) || rawThemes.length === 0) {
    return [];
  }

  const limit = Number.isInteger(maxItems) && maxItems > 0 ? maxItems : MAX_WORD_CLOUD_THEMES;

  const validEntries = [];
  for (let i = 0; i < rawThemes.length; i += 1) {
    const item = rawThemes[i];
    if (!item || typeof item !== 'object') continue;

    const rawText =
      typeof item.text === 'string'
        ? item.text.trim()
        : typeof item.word === 'string'
          ? item.word.trim()
          : '';
    if (!rawText) continue;

    const rawFreq = item.count ?? item.value;
    const freq = typeof rawFreq === 'number' ? rawFreq : Number(rawFreq);
    if (!Number.isFinite(freq) || freq <= 0) continue;

    validEntries.push({
      originalIndex: i,
      normalized: {
        ...item,
        text: rawText,
        word: item.word ?? rawText,
        value: freq,
        count: freq,
      },
    });
  }

  validEntries.sort((a, b) => {
    const freqDiff = b.normalized.count - a.normalized.count;
    if (freqDiff !== 0) return freqDiff;

    const concernCountA = Number(a.normalized.concern_count ?? 0);
    const concernCountB = Number(b.normalized.concern_count ?? 0);
    if (concernCountB !== concernCountA) return concernCountB - concernCountA;

    return a.originalIndex - b.originalIndex;
  });

  return validEntries.slice(0, limit).map((entry) => entry.normalized);
}
