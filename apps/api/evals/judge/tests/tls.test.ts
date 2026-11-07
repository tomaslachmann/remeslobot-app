import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:https';
import type { AddressInfo } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { main } from '../src/main.ts';
import { COMPLETE, offlinePromptfoo } from './fixtures.ts';

/*
 * Klíč nesmí odejít na server, jehož certifikát nejde ověřit. Promptfoo ve výchozím stavu certifikát
 * neověřuje, `PROMPTFOO_INSECURE_SSL=false` z jobu to zapíná. Server je místní, klíč vymyšlený.
 */

offlinePromptfoo();

test('server se self-signed certifikátem klíč nedostane a položka je neposouzeno', async (t) => {
  const directory = mkdtempSync(join(tmpdir(), 'sol-tls-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const keyPath = join(directory, 'key.pem');
  const certPath = join(directory, 'cert.pem');
  const openssl = spawnSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', keyPath, '-out', certPath, '-days', '1', '-subj', '/CN=127.0.0.1', '-addext', 'subjectAltName=IP:127.0.0.1']);
  if (openssl.status !== 0) {
    t.skip('openssl není k dispozici');

    return;
  }
  const authorizations: (string | undefined)[] = [];
  let handshakes = 0;
  const server = createServer({ key: readFileSync(keyPath), cert: readFileSync(certPath) }, (request, response) => {
    authorizations.push(request.headers.authorization);
    response.writeHead(500).end();
  });
  server.on('tlsClientError', () => {
    handshakes += 1;
  });
  await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => {
    server.closeAllConnections();
    server.close();
  });
  process.env.OPENAI_API_KEY = 'test-not-a-key';
  process.env.OPENAI_BASE_URL = `https://127.0.0.1:${(server.address() as AddressInfo).port}/v1`;
  process.env.PROMPTFOO_REQUEST_BACKOFF_MS = '1';
  const exportPath = join(directory, 'run.judgments.json');
  const verdicts = join(directory, 'sol-verdicts.json');
  writeFileSync(exportPath, JSON.stringify(COMPLETE));

  const code = await main([exportPath, verdicts], { OPENAI_API_KEY: process.env.OPENAI_API_KEY });

  assert.equal(code, 1);
  assert.ok(handshakes > 0, 'volání na server má dojít až k TLS');
  assert.deepEqual(authorizations, []);
  assert.deepEqual(JSON.parse(readFileSync(verdicts, 'utf8')).rows.map((row: { status: string }) => row.status), ['not_judged', 'not_judged']);
});
