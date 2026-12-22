import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

// Check the AWS Compose contract directly, without loading any environment files.
const compose = readFileSync(new URL('../../deploy/aws/compose.yml', import.meta.url), 'utf8');
const app = compose.match(/^  ms3-agenda:\r?\n((?:^ {4}.*\r?\n|^\r?\n)*)/m)?.[1] ?? '';
const environment = app.match(/^    environment:\r?\n((?:^      - .*\r?\n)*)/m)?.[1] ?? '';

for (const name of ['SUPERVISOR_STOCK_AZP', 'SUPERVISOR_STOCK_SUBJECT']) {
  test(`${name} is passed through to ms3-agenda and defaults to empty`, () => {
    const entries = environment.split(/\r?\n/).filter((line) =>
      line === `      - ${name}` || line.startsWith(`      - ${name}=`),
    );

    assert.deepEqual(entries, [`      - ${name}=\${${name}:-}`]);
  });
}
