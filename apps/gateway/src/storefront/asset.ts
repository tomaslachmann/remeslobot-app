import { readFileSync } from 'node:fs';
import type { ServerResponse } from 'node:http';
import { stripTypeScriptTypes } from 'node:module';

let script: string | undefined;

export function storefrontAsset(response: ServerResponse): void {
  script ??= stripTypeScriptTypes(readFileSync(new URL('./client.ts', import.meta.url), 'utf8'));
  response.writeHead(200, {
    'content-type': 'text/javascript; charset=utf-8',
    'x-content-type-options': 'nosniff',
    'cache-control': 'no-cache',
  }).end(script);
}
