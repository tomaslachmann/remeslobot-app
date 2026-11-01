import type { AddressInfo } from 'node:net';
import { afterEach, expect, it } from 'vitest';
import { createGateway } from './server.ts';

const server = createGateway();
afterEach(() => new Promise<void>((done) => server.close(() => done())));

it('odpoví na health check', async () => {
  await new Promise<void>((done) => server.listen(0, done));
  const { port } = server.address() as AddressInfo;
  const res = await fetch(`http://127.0.0.1:${port}/health`);
  expect(res.status).toBe(200);
  expect(await res.json()).toEqual({ status: 'ok' });
});
