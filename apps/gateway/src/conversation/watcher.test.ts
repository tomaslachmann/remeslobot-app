import { afterEach, describe, expect, it } from 'vitest';
import { identifyWith } from './identify.ts';
import { access, COMPANY, connected, delta, fakeApi, post, SECRET, start, stopAll, tick, USER } from './testing/harness.ts';
import { CLOSE_UNAUTHORIZED } from '../connection/handshake.ts';

afterEach(stopAll);

describe('hygiena spojení', () => {
  it('spojení, které neodpovídá na ping, gateway ukončí; živé nechá', async () => {
    const { app } = await start({ relaySecret: SECRET, identify: identifyWith(fakeApi(access())), heartbeatMs: 20 });
    const dead = await connected(app, COMPANY, { autoPong: false });
    const alive = await connected(app);

    expect(await dead.closed).toBe(1006);
    await tick(60);
    expect(alive.ws.readyState).toBe(alive.ws.OPEN);
  });

  it('po odebrání z firmy nebo odhlášení stream přestane', async () => {
    const known = access();
    const ports = await start({ relaySecret: SECRET, identify: identifyWith(fakeApi(known)), recheckMs: 20 });
    const app = await connected(ports.app);
    await tick(60);
    expect(app.ws.readyState).toBe(app.ws.OPEN);

    known.companies = [];
    expect(await app.closed).toBe(CLOSE_UNAUTHORIZED);
    await post(ports.internal, COMPANY, USER, delta);
    await tick();
    expect(app.received).toEqual([]);

    known.companies = [COMPANY];
    const again = await connected(ports.app);
    known.token = 'Bearer jiny';
    expect(await again.closed).toBe(CLOSE_UNAUTHORIZED);
  });

  it('když token mezitím patří jinému uživateli, stream přestane', async () => {
    const known = access();
    const ports = await start({ relaySecret: SECRET, identify: identifyWith(fakeApi(known)), recheckMs: 20 });
    const app = await connected(ports.app);
    await tick(60);
    expect(app.ws.readyState).toBe(app.ws.OPEN);

    known.user = '0195bbbb-0000-7000-8000-000000000009';

    expect(await app.closed).toBe(CLOSE_UNAUTHORIZED);
  });

  it('příliš velkou zprávu od aplikace gateway nepřijme', async () => {
    const { app } = await start();
    const conn = await connected(app);

    conn.ws.send('x'.repeat(2048));

    expect(await conn.closed).toBe(1009);
  });
});
