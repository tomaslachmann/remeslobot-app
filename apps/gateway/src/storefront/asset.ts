import { readFileSync } from 'node:fs';
import type { ServerResponse } from 'node:http';
import { stripTypeScriptTypes } from 'node:module';

let script: string | undefined;

/** Skript výlohy. Chyba čtení nebo překladu je 500 tohoto požadavku, gateway běží dál. */
export function storefrontAsset(response: ServerResponse): void {
  try {
    script ??= stripTypeScriptTypes(readFileSync(new URL('./client.ts', import.meta.url), 'utf8'));
  } catch {
    response.writeHead(500).end();
    return;
  }
  response.writeHead(200, {
    'content-type': 'text/javascript; charset=utf-8',
    'x-content-type-options': 'nosniff',
    'cache-control': 'no-cache',
  }).end(script);
}
