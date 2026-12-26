// Lokální prostředí pro `pnpm dev` (#219): chybějící `.env` založí z `.env.example` (kořen pro
// docker compose, apps/api pro Laravel) a prázdná tajemství doplní náhodnou hodnotou.
// Existující hodnoty nemění. Spouští se z kořene repa: `node scripts/dev-env.ts [kořen]`.
import { randomBytes } from 'node:crypto';
import { copyFileSync, existsSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

/** Tajemství, která si `pnpm dev` vygeneruje sám (sdílí je compose mezi API a gateway nebo voice). */
export const GENERATED_SECRETS = ['GATEWAY_RELAY_SECRET', 'VOICE_SPEND_SECRET', 'VOICE_REQUEST_SECRET'];

const ENV_FILES = ['.env', 'apps/api/.env'];

/** Prázdné řádky `JMÉNO=` tajemství nahradí vygenerovanou hodnotou. */
export function fillSecrets(content: string, generate: () => string): string {
  return content
    .split('\n')
    .map((line) => GENERATED_SECRETS.some((name) => line === `${name}=`) ? `${line}${generate()}` : line)
    .join('\n');
}

export function prepare(root: string, generate = () => randomBytes(32).toString('hex')): void {
  for (const file of ENV_FILES) {
    const target = join(root, file);
    if (!existsSync(target)) copyFileSync(join(root, `${file}.example`), target);
  }
  const compose = join(root, '.env');
  writeFileSync(compose, fillSecrets(readFileSync(compose, 'utf8'), generate));
}

if (process.argv[1] === fileURLToPath(import.meta.url)) prepare(process.argv[2] ?? process.cwd());
