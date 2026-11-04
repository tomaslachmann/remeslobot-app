import { afterEach, expect, it } from 'vitest';
import { start, stopAll } from './conversation/testing/harness.ts';

afterEach(stopAll);

it('odpoví na health check na veřejném i interním portu', async () => {
  const ports = await start({});

  for (const port of [ports.app, ports.internal]) {
    const res = await fetch(`http://127.0.0.1:${port}/health`);
    expect(res.status).toBe(200);
    expect(await res.json()).toEqual({ status: 'ok' });
  }
});
