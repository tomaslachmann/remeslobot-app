import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { afterEach, describe, expect, it } from 'vitest';
import { appSockets } from './app-socket.ts';
import { identifyWith } from './identify.ts';
import { ConversationRelay } from './relay.ts';
import { access, COMPANY, COMPANY_B, connected, delta, fakeApi, post, start, stopAll, tick, USER } from './testing/harness.ts';

afterEach(stopAll);

describe('relé rozhovoru', () => {
  it('zpráva od API dojde do aplikace řemeslníka, který je členem firmy', async () => {
    const ports = await start();
    const app = await connected(ports.app);

    expect((await post(ports.internal, COMPANY, USER, delta)).status).toBe(202);
    expect((await post(ports.internal, COMPANY, USER, { type: 'entry_added', seq: 3 })).status).toBe(202);
    await tick();

    expect(app.received).toEqual([delta, { type: 'entry_added', seq: 3 }]);
  });

  it('zpráva o novém návrhu mimo rozhovor dojde do aplikace', async () => {
    const ports = await start();
    const app = await connected(ports.app);

    expect((await post(ports.internal, COMPANY, USER, { type: 'proposal_raised' })).status).toBe(202);
    await tick();

    expect(app.received).toEqual([{ type: 'proposal_raised' }]);
  });

  it('zpráva o výmazu dojde do aplikace', async () => {
    const ports = await start();
    const app = await connected(ports.app);

    expect((await post(ports.internal, COMPANY, USER, { type: 'entries_erased' })).status).toBe(202);
    await tick();

    expect(app.received).toEqual([{ type: 'entries_erased' }]);
  });

  it('zpráva jinému uživateli do aplikace nedojde', async () => {
    const ports = await start();
    const app = await connected(ports.app);

    await post(ports.internal, COMPANY, '0195cccc-0000-7000-8000-000000000003', delta);
    await tick();

    expect(app.received).toEqual([]);
  });

  it('stejný uživatel ve dvou firmách: zpráva z firmy B nedojde do spojení firmy A', async () => {
    const ports = await start();
    const app = await connected(ports.app, COMPANY);

    expect((await post(ports.internal, COMPANY_B, USER, delta)).status).toBe(202);
    await tick();

    expect(app.received).toEqual([]);
  });

  it('po odpojení relé spojení zapomene', async () => {
    const relay = new ConversationRelay();
    const sockets = appSockets(relay, identifyWith(fakeApi(access())));
    const server = createServer();
    server.on('upgrade', (req, socket, head) => void sockets.upgrade(req, socket, head));
    await new Promise<void>((done) => server.listen(0, done));
    const app = await connected((server.address() as AddressInfo).port);
    expect(relay.publish(COMPANY, USER, delta)).toBe(1);

    app.ws.close();
    await tick();

    expect(relay.publish(COMPANY, USER, delta)).toBe(0);
    sockets.close();
    await new Promise<void>((done) => server.close(() => done()));
  });
});
