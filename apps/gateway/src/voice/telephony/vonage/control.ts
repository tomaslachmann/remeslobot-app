import { createPrivateKey, randomUUID, sign } from 'node:crypto';
import { log } from '../../../logging/logger.ts';

const encode = (data: object) => Buffer.from(JSON.stringify(data)).toString('base64url');

/** Regionální adresy podle dokumentace Vonage (Regions), např. `https://api-eu-3.vonage.com`. */
const regional = /^https:\/\/api-(us|eu|ap)(-\d+)?\.vonage\.com$/;

/**
 * Hovor řídí jen region, kde běží; jinde Vonage vrací 404. Adresa přišla zvenčí a posíláme na ni
 * JWT aplikace, proto smí být jen od Vonage. Bez regionu nebo s cizí adresou platí výchozí.
 */
function regionOrigin(region: unknown): string {
  if (region !== undefined) {
    const origin = typeof region === 'string' && URL.canParse(region) ? new URL(region).origin : '';
    if (regional.test(origin)) return origin;
    log.warn('call_region_refused');
  }
  return 'https://api.nexmo.com';
}

export function vonageControl(applicationId: string, privateKey: string) {
  const key = createPrivateKey(Buffer.from(privateKey, 'base64'));
  if (key.asymmetricKeyType !== 'rsa') throw new Error('Vonage vyžaduje RSA klíč aplikace.');

  async function update(url: string, body: object) {
    const iat = Math.floor(Date.now() / 1000);
    const unsigned = encode({ alg: 'RS256', typ: 'JWT' }) + '.' + encode({
      application_id: applicationId, iat, exp: iat + 60, jti: randomUUID(),
    });
    const jwt = unsigned + '.' + sign('RSA-SHA256', Buffer.from(unsigned), key).toString('base64url');
    const result = await fetch(url, {
      method: 'PUT', redirect: 'error', signal: AbortSignal.timeout(5000),
      headers: { authorization: 'Bearer ' + jwt, 'content-type': 'application/json' },
      body: JSON.stringify(body),
    });
    await result.body?.cancel();
    if (!result.ok) throw new Error(`Řízení hovoru selhalo (HTTP ${result.status}).`);
  }

  return (id: string, line: string, region: unknown) => {
    const url = regionOrigin(region) + '/v1/calls/' + encodeURIComponent(id);
    return {
      hangup: () => update(url, { action: 'hangup' }),
      async transfer(number: string) {
        if (!/^\+?[1-9]\d{6,14}$/.test(number)) throw new Error('Neplatné číslo pro přepojení.');
        return update(url, {
          action: 'transfer',
          destination: { type: 'ncco', ncco: [
            { action: 'connect', from: line, endpoint: [{ type: 'phone', number: number.replace(/^\+/, '') }] },
          ] },
        });
      },
    };
  };
}
