import { connect as tcp } from 'node:net';
import { createApiClient } from '@remeslobot/contracts';
import { afterEach, describe, expect, it } from 'vitest';
import { identifyWith, type Identify } from './identify.ts';
import { COMPANY, connect, SECRET, start, stopAll, tick, TOKEN, USER } from './testing/harness.ts';

afterEach(stopAll);

describe('připojení aplikace', () => {
  it('bez přihlášení, s neplatným tokenem nebo mimo firmu se nepřipojí', async () => {
    const { app } = await start();

    expect(await connect(app, COMPANY)).toBe(401);
    expect(await connect(app, COMPANY, 'Bearer cizi')).toBe(401);
    expect(await connect(app, '0195dddd-0000-7000-8000-000000000004', TOKEN)).toBe(403);
  });

  it('token v adrese aplikaci nepřihlásí', async () => {
    const { app } = await start();

    expect(await connect(app, COMPANY, undefined, {}, `?token=${encodeURIComponent(TOKEN)}`)).toBe(401);
  });

  it('když API na `GET /me` neodpoví včas, gateway spojení odmítne (503)', async () => {
    const silent = createApiClient('http://api.test/api', {
      fetch: (request: Request) => new Promise<Response>((_resolve, reject) => {
        request.signal.addEventListener('abort', () => reject(request.signal.reason));
      }),
    });
    const { app } = await start({ relaySecret: SECRET, identify: identifyWith(silent, 50) });

    expect(await connect(app, COMPANY, TOKEN)).toBe(503);
  });

  it('klient, který spojení shodí během ověření, gateway neshodí', async () => {
    let release: () => void = () => {};
    const slow: Identify = () => new Promise((resolve) => {
      release = () => resolve({ user: USER });
    });
    const { app } = await start({ relaySecret: SECRET, identify: slow });
    const crashes: unknown[] = [];
    const onUncaught = (error: unknown) => crashes.push(error);
    process.on('uncaughtException', onUncaught);

    const socket = tcp(app, '127.0.0.1');
    await new Promise<void>((done) => socket.on('connect', () => done()));
    socket.write(`GET /conversation/${COMPANY} HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\nAuthorization: ${TOKEN}\r\n\r\n`);
    await tick();
    socket.resetAndDestroy();
    await tick();
    release();
    await tick();
    process.off('uncaughtException', onUncaught);

    expect(crashes).toEqual([]);
    expect((await fetch(`http://127.0.0.1:${app}/health`)).status).toBe(200);
  });
});
