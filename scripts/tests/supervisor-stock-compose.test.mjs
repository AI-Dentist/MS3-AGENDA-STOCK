import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

// Check the AWS Compose contract directly, without loading any environment files.
const compose = readFileSync(new URL('../../deploy/aws/compose.yml', import.meta.url), 'utf8');
const app = compose.match(/^  ms3-agenda:\r?\n((?:^ {4}.*\r?\n|^\r?\n)*)/m)?.[1] ?? '';
const environment = app.match(/^    environment:\r?\n((?:^      - .*\r?\n)*)/m)?.[1] ?? '';

test('AWS requires an issuer key and passes the container environment to the HTTP worker', () => {
  assert.match(environment, /KEYCLOAK_PUBLIC_KEY=\${KEYCLOAK_PUBLIC_KEY:\?[^}]+}/);
  const command = JSON.parse(app.match(/^    command: (.*)$/m)[1]);
  assert.deepEqual(command, ['php', 'artisan', 'serve', '--host=0.0.0.0', '--port=8001', '--no-reload']);
});

test('Docker excludes runtime configuration from the application build', () => {
  const ignored = readFileSync(new URL('../../.dockerignore', import.meta.url), 'utf8').split(/\r?\n/);
  for (const pattern of ['**/.env', '**/.env.*', '.git', 'application-backups']) {
    assert.ok(ignored.includes(pattern), pattern);
  }
});

for (const name of ['SUPERVISOR_STOCK_AZP', 'SUPERVISOR_STOCK_SUBJECT']) {
  test(`${name} is passed through to ms3-agenda and defaults to empty`, () => {
    const entries = environment.split(/\r?\n/).filter((line) =>
      line === `      - ${name}` || line.startsWith(`      - ${name}=`),
    );

    assert.deepEqual(entries, [`      - ${name}=\${${name}:-}`]);
  });
}
