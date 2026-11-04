import { afterEach, describe, expect, it } from 'vitest';
import { COMPANY, delta, post, SECRET, start, stopAll, USER } from './testing/harness.ts';

afterEach(stopAll);

describe('interní vstup relé', () => {
  it('bez tajemství nebo se zprávou mimo slovník odmítne', async () => {
    const { internal } = await start();

    expect((await post(internal, COMPANY, USER, delta, 'Bearer spatne')).status).toBe(401);
    expect((await post(internal, COMPANY, USER, { type: 'tool_call_start' })).status).toBe(422);
    expect((await fetch(`http://127.0.0.1:${internal}/internal/conversation/${COMPANY}/${USER}`)).status).toBe(404);
  });

  it('tajemství jako předpona, kratší nebo bez Bearer neprojde', async () => {
    const { internal } = await start();

    expect((await post(internal, COMPANY, USER, delta, `Bearer ${SECRET}x`)).status).toBe(401);
    expect((await post(internal, COMPANY, USER, delta, SECRET)).status).toBe(401);
    expect((await post(internal, COMPANY, USER, delta, `Bearer ${SECRET.slice(0, -1)}`)).status).toBe(401);
  });

  it('bez tajemství je vstup vypnutý, i pro prázdný Bearer', async () => {
    expect((await post((await start({})).internal, COMPANY, USER, delta)).status).toBe(503);
    expect((await post((await start({ relaySecret: '' })).internal, COMPANY, USER, delta, 'Bearer ')).status).toBe(503);
  });

  it('na veřejném portu interní vstup není', async () => {
    const { app } = await start();

    expect((await post(app, COMPANY, USER, delta)).status).toBe(404);
  });
});
