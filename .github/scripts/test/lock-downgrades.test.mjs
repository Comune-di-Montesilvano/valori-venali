import { test } from 'node:test';
import assert from 'node:assert/strict';
import { compareVersions, downgrades } from '../lock-downgrades.mjs';

test('confronto versioni', () => {
  assert.ok(compareVersions('7.29.14', '7.29.17') < 0);
  assert.ok(compareVersions('1.10.0', '1.9.9') > 0, 'numerico, non lessicografico');
  assert.equal(compareVersions('2.0.0', '2.0.0'), 0);
  assert.ok(compareVersions('1.0.0-rc.1', '1.0.0') < 0);
  assert.ok(compareVersions('1.0.0', '1.0.0-rc.1') > 0);
});

test('solo i declassamenti, pacchetti nuovi o tolti ignorati', () => {
  const before = { packages: {
    '': { version: '1.0.0' },
    'node_modules/a': { version: '7.29.17' },
    'node_modules/b': { version: '1.0.0' },
    'node_modules/x/node_modules/c': { version: '2.0.0' },
    'node_modules/tolto': { version: '1.0.0' },
  } };
  const after = { packages: {
    '': { version: '0.9.0' },
    'node_modules/a': { version: '7.29.14' },
    'node_modules/b': { version: '1.1.0' },
    'node_modules/x/node_modules/c': { version: '1.9.0' },
    'node_modules/nuovo': { version: '0.1.0' },
  } };
  assert.deepEqual(downgrades(before, after), ['a 7.29.17 -> 7.29.14', 'c 2.0.0 -> 1.9.0']);
});
