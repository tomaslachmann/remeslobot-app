import { describe, expect, expectTypeOf, it } from 'vitest';
import { createApiClient } from './index.ts';

describe('kontakty: kontrakt pro telefon (#236 A)', () => {
  it('načte jen klíč člena ve vybrané firmě', async () => {
    let sent: Request | undefined;
    const api = createApiClient('http://api.test/api', { fetch: async (request: Request) => {
      sent = request;
      return Response.json({ key_hex: 'ab'.repeat(32), algorithm: 'HMAC-SHA256' });
    } });
    const { data } = await api.GET('/companies/{company}/contacts/key', { params: { path: { company: 'company-a' } } });
    expect(sent?.url).toBe('http://api.test/api/companies/company-a/contacts/key');
    expect(data?.key_hex).toHaveLength(64);
    expect(data?.algorithm).toBe('HMAC-SHA256');
  });

  it('posílá pouze rozdíly hashů, stav přístupu, verzi a klíč idempotence', async () => {
    let sent: Request | undefined;
    const api = createApiClient('http://api.test/api', { fetch: async (request: Request) => {
      sent = request;
      return Response.json({ access: 'limited', version: 3 });
    } });
    const body = { access: 'limited' as const, added: ['ab'.repeat(32)], removed: [], version: 2, reset: true };
    const { data } = await api.PUT('/companies/{company}/contacts', {
      params: { path: { company: 'company-a' }, header: { 'Idempotency-Key': 'sync-3' } }, body,
    });
    expect(await sent?.json()).toEqual(body);
    expect(sent?.headers.get('Idempotency-Key')).toBe('sync-3');
    expect(data).toEqual({ access: 'limited', version: 3 });
    // Přístup je v kontraktu výčet, mobil ho nepřetypovává (#238).
    expectTypeOf(data?.access).toEqualTypeOf<'all' | 'limited' | 'none' | undefined>();
  });
});
