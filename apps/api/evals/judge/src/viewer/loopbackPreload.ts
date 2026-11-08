import { Server } from 'node:net';

/**
 * Preload pro `promptfoo view` (#717): ten v 0.125.1 volbu hostitele nemá a poslouchá na všech rozhraních.
 * Každý TCP poslech vnutí na 127.0.0.1 a po startu to ověří na skutečné adrese: jiná adresa proces ukončí.
 * Rodič otevře prohlížeč až po zprávě odsud, bez ní příkaz skončí chybou (`viewer.ts`).
 */

const LOOPBACK = '127.0.0.1';

const original = Server.prototype.listen as (this: Server, ...args: unknown[]) => Server;

function onLoopback(args: unknown[]): unknown[] {
  const [first, second] = args;
  if (typeof first === 'function') {
    return [0, LOOPBACK, ...args];
  }
  if (typeof first === 'object' && first !== null) {
    return 'port' in first ? [{ ...first, host: LOOPBACK }, ...args.slice(1)] : args;
  }
  if (typeof first === 'string' && Number.isNaN(Number(first))) {
    return args;
  }

  return [first ?? 0, LOOPBACK, ...args.slice(typeof second === 'string' ? 2 : 1)];
}

function verify(server: Server): void {
  const address = server.address();
  if (address === null || typeof address === 'string') {
    return;
  }
  if (address.address !== LOOPBACK) {
    process.stderr.write(`Rozhraní poslouchá na ${address.address}, ne na ${LOOPBACK}. Končím.\n`);
    process.exit(1);
  }
  process.send?.({ address: address.address, port: address.port });
}

Server.prototype.listen = function listen(this: Server, ...args: unknown[]): Server {
  this.once('listening', () => verify(this));

  return original.apply(this, onLoopback(args));
} as typeof Server.prototype.listen;
