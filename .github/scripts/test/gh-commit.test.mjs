// node --test '.github/scripts/test/*.test.mjs' (job "PHP Tests" di test.yml)
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { allowedMatcher, buildFileChanges } from '../gh-commit.mjs';

const read = (p) => Buffer.from(`contenuto di ${p}`);

test('allowlist: * vale un solo segmento', () => {
  const ok = allowedMatcher(['package-lock.json', 'docker/*/Dockerfile']);
  assert.equal(ok('package-lock.json'), true);
  assert.equal(ok('docker/php/Dockerfile'), true);
  assert.equal(ok('docker/php/x/Dockerfile'), false);
  assert.equal(ok('sub/package-lock.json'), false);
  assert.equal(ok('package-lockXjson'), false, 'il punto è letterale');
});

test('allowlist vuota rifiutata', () => {
  assert.throws(() => allowedMatcher([]), /almeno un --allow/);
});

test('modifiche, nuovi file e cancellazioni', () => {
  const status = ' M package-lock.json\0?? composer.lock\0 D composer.json\0';
  const r = buildFileChanges(status, read, ['package-lock.json', 'composer.*']);
  assert.deepEqual(r.additions.map((a) => a.path), ['package-lock.json', 'composer.lock']);
  assert.equal(Buffer.from(r.additions[0].contents, 'base64').toString(), 'contenuto di package-lock.json');
  assert.deepEqual(r.deletions, [{ path: 'composer.json' }]);
});

test('file fuori allowlist: errore con tutti i percorsi', () => {
  const status = ' M package-lock.json\0 M .github/workflows/test.yml\0?? src/x.php\0';
  assert.throws(() => buildFileChanges(status, read, ['package-lock.json']),
    /fuori allowlist: \.github\/workflows\/test\.yml, src\/x\.php/);
});

test('rinomina: sorgente cancellata e controllata anch\'essa', () => {
  const status = 'R  package-lock.json\0.github/workflows/test.yml\0';
  assert.throws(() => buildFileChanges(status, read, ['package-lock.json']), /test\.yml/);
  const ok = buildFileChanges('R  b.json\0a.json\0', read, ['*.json']);
  assert.deepEqual(ok.deletions, [{ path: 'a.json' }]);
  assert.deepEqual(ok.additions.map((a) => a.path), ['b.json']);
});
