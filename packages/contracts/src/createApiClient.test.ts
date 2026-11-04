import { describe, expect, it } from 'vitest';
import { createApiClient } from './index.ts';

/** Klient s falešným `fetch`, který si zapamatuje odeslané požadavky. */
function recordingClient(options: Parameters<typeof createApiClient>[1] = {}) {
  const requests: Request[] = [];
  const api = createApiClient('http://api.test/api', {
    ...options,
    fetch: async (request: Request) => {
      requests.push(request);

      return Response.json({ status: 'ok' });
    },
  });

  return { api, requests };
}

describe('klient API posílá Accept: application/json (#382)', () => {
  it('u požadavku bez vlastních hlaviček', async () => {
    const { api, requests } = recordingClient();
    await api.GET('/health');

    expect(requests[0]?.headers.get('Accept')).toBe('application/json');
  });

  it('i když požadavek nese vlastní hlavičky, ty zůstanou', async () => {
    const { api, requests } = recordingClient();
    await api.POST('/auth/phone/code', { body: { phone: '+420603118427' }, headers: { 'Idempotency-Key': 'key-1' } });

    expect(requests[0]?.headers.get('Accept')).toBe('application/json');
    expect(requests[0]?.headers.get('Idempotency-Key')).toBe('key-1');
    expect(requests[0]?.headers.get('Content-Type')).toBe('application/json');
  });

  it('nahrání souboru (FormData) dál dostane multipart Content-Type s hranicí', async () => {
    const { api, requests } = recordingClient();
    await api.POST('/auth/phone/code', {
      body: { phone: '+420603118427' },
      bodySerializer: (body) => {
        const form = new FormData();
        form.append('phone', body.phone);

        return form;
      },
    });

    expect(requests[0]?.headers.get('Accept')).toBe('application/json');
    expect(requests[0]?.headers.get('Content-Type')).toMatch(/^multipart\/form-data; boundary=/);
  });

  it('hlavičky z nastavení klienta se přidají a Accept smí přepsat', async () => {
    const { api, requests } = recordingClient({ headers: { 'X-Client': 'gateway' } });
    await api.GET('/health');
    await api.GET('/health', { headers: { Accept: 'text/plain' } });

    expect(requests[0]?.headers.get('X-Client')).toBe('gateway');
    expect(requests[0]?.headers.get('Accept')).toBe('application/json');
    expect(requests[1]?.headers.get('Accept')).toBe('text/plain');
  });

  it('Accept z nastavení klienta přepíše výchozí', async () => {
    const { api, requests } = recordingClient({ headers: { Accept: 'application/problem+json' } });
    await api.GET('/health');

    expect(requests[0]?.headers.get('Accept')).toBe('application/problem+json');
  });
});
