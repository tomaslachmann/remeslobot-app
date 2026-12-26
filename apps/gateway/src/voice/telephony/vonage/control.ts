import { createPrivateKey, randomUUID, sign } from 'node:crypto';

const encode = (data: object) => Buffer.from(JSON.stringify(data)).toString('base64url');

export function vonageControl(applicationId: string, privateKey: string) {
  const key = createPrivateKey(Buffer.from(privateKey, 'base64'));
  if (key.asymmetricKeyType !== 'rsa') throw new Error('Vonage vyžaduje RSA klíč aplikace.');

  async function update(id: string, body: object) {
    const iat = Math.floor(Date.now() / 1000);
    const unsigned = encode({ alg: 'RS256', typ: 'JWT' }) + '.' + encode({
      application_id: applicationId, iat, exp: iat + 60, jti: randomUUID(),
    });
    const jwt = unsigned + '.' + sign('RSA-SHA256', Buffer.from(unsigned), key).toString('base64url');
    const result = await fetch('https://api.nexmo.com/v1/calls/' + encodeURIComponent(id), {
      method: 'PUT', redirect: 'error', signal: AbortSignal.timeout(5000),
      headers: { authorization: 'Bearer ' + jwt, 'content-type': 'application/json' },
      body: JSON.stringify(body),
    });
    await result.body?.cancel();
    if (!result.ok) throw new Error(`Řízení hovoru selhalo (HTTP ${result.status}).`);
  }

  return (id: string, line: string) => ({
    hangup: () => update(id, { action: 'hangup' }),
    transfer(number: string) {
      if (!/^\+?[1-9]\d{6,14}$/.test(number)) throw new Error('Neplatné číslo pro přepojení.');
      return update(id, {
        action: 'transfer',
        destination: { type: 'ncco', ncco: [
          { action: 'connect', from: line, endpoint: [{ type: 'phone', number: number.replace(/^\+/, '') }] },
        ] },
      });
    },
  });
}
