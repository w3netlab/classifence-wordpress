import test from 'node:test';
import assert from 'node:assert/strict';
import { isSecretPath, isSecretGlob, checkCommand } from './protect-secrets.mjs';

test('secret files are recognised, ordinary files are not', () => {
  for (const p of ['.env', 'a/.env.local', '.secrets/key.txt', 'secrets/x', 'id.pem', 'site.key', 'auth.json', 'gcp-credentials.json']) {
    assert.ok(isSecretPath(p), p);
  }
  for (const p of ['.env.example', 'classifence.php', 'src/Api/Client.php', 'composer.json', 'keys.md']) {
    assert.ok(!isSecretPath(p), p);
  }
  assert.ok(isSecretGlob('**/.env*'));
  assert.ok(isSecretGlob('.secrets/**'));
  assert.ok(!isSecretGlob('src/**/*.php'));
});

test('commands that read secrets or dump the environment are refused', () => {
  assert.match(checkCommand('cat .env'), /mentions/);
  assert.match(checkCommand('type auth.json'), /mentions/);
  assert.match(checkCommand('printenv'), /environment/);
  assert.match(checkCommand('Get-ChildItem env:'), /environment/);
  assert.match(checkCommand('grep -r key .'), /recursive grep/);
  assert.equal(checkCommand('composer lint'), '');
  assert.equal(checkCommand('npx wp-env run cli wp plugin list'), '');
});
