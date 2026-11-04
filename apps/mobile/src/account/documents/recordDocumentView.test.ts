import { describe, expect, it } from 'vitest';
import { requestKey } from '../../api/idempotency/RequestKey';
import type { ReadableDocument } from '../../consents/RegistrationTexts';
import { fakeServer } from '../../testSupport/fakeServer';
import { recordDocumentView } from './recordDocumentView';

const notice: ReadableDocument = {
  name: 'privacy_notice',
  version: '2026-11-03.1',
  hash: 'd'.repeat(64),
  title: 'Zásady ochrany osobních údajů',
  content: '# Informace o zpracování osobních údajů uživatele',
};

describe('otevření dokumentu přihlášeným uživatelem', () => {
  it('pošle jen jméno, verzi a otisk ukázaného znění, s tokenem a idempotenčním klíčem', async () => {
    const server = fakeServer(() => ({ status: 204 }));
    server.setToken('t-1');

    expect(await recordDocumentView(server.api, notice, requestKey(() => 'view-key'))).toBe(true);
    expect(server.requests).toHaveLength(1);
    expect(server.requests[0]).toMatchObject({
      method: 'POST',
      path: '/me/document-views',
      body: { name: 'privacy_notice', version: '2026-11-03.1', hash: 'd'.repeat(64) },
    });
    expect(server.requests[0]?.body).not.toHaveProperty('content');
    expect(server.requests[0]?.headers.get('Authorization')).toBe('Bearer t-1');
    expect(server.requests[0]?.headers.get('Idempotency-Key')).toBe('view-key');
  });

  it('odmítnuté znění vrátí neúspěch a nic se neopakuje', async () => {
    const server = fakeServer(() => ({ status: 422, body: { code: 'unknown_document_text', message: 'Znění dokumentu nesedí.' } }));

    expect(await recordDocumentView(server.api, notice, requestKey(server.newKey))).toBe(false);
    expect(server.requests).toHaveLength(1);
  });
});
