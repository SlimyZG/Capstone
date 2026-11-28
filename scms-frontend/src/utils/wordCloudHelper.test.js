import test from 'node:test';
import assert from 'node:assert/strict';
import { getTopWordCloudThemes, MAX_WORD_CLOUD_THEMES } from './wordCloudHelper.js';

test('getTopWordCloudThemes limits themes to Top 10 sorted descending by frequency', () => {
  const input = [
    { text: 'theme11', count: 2 },
    { text: 'theme03', count: 18 },
    { text: 'theme01', count: 35 },
    { text: 'theme08', count: 7 },
    { text: 'theme05', count: 14 },
    { text: 'theme12', count: 1 },
    { text: 'theme02', count: 24 },
    { text: 'theme09', count: 5 },
    { text: 'theme04', count: 16 },
    { text: 'theme10', count: 4 },
    { text: 'theme06', count: 11 },
    { text: 'theme07', count: 9 },
    { text: 'theme13', count: 1 },
  ];

  const snapshot = JSON.stringify(input);
  const result = getTopWordCloudThemes(input);

  assert.equal(MAX_WORD_CLOUD_THEMES, 10);
  assert.equal(result.length, 10);
  assert.equal(result[0].text, 'theme01');
  assert.equal(result[0].count, 35);
  assert.deepEqual(
    result.map((r) => r.text),
    [
      'theme01',
      'theme02',
      'theme03',
      'theme04',
      'theme05',
      'theme06',
      'theme07',
      'theme08',
      'theme09',
      'theme10',
    ]
  );
  // 11th and subsequent themes must not appear
  assert.equal(result.some((r) => r.text === 'theme11' || r.text === 'theme12' || r.text === 'theme13'), false);
  // Original array must not be mutated
  assert.equal(JSON.stringify(input), snapshot);
});

test('getTopWordCloudThemes displays only available themes when fewer than 10 exist without fabricating items', () => {
  const input = [
    { text: 'projector', value: 4 },
    { text: 'laboratory', value: 12 },
    { text: 'grades', value: 8 },
  ];

  const result = getTopWordCloudThemes(input);
  assert.equal(result.length, 3);
  assert.deepEqual(
    result.map((r) => ({ text: r.text, count: r.count })),
    [
      { text: 'laboratory', count: 12 },
      { text: 'grades', count: 8 },
      { text: 'projector', count: 4 },
    ]
  );
});

test('getTopWordCloudThemes returns empty array when no valid theme data exists', () => {
  assert.deepEqual(getTopWordCloudThemes([]), []);
  assert.deepEqual(getTopWordCloudThemes(null), []);
  assert.deepEqual(getTopWordCloudThemes(undefined), []);
  assert.deepEqual(
    getTopWordCloudThemes([
      { text: '   ', count: 5 },
      { text: 'invalid', count: 0 },
      { text: 'negative', value: -3 },
      null,
    ]),
    []
  );
});
