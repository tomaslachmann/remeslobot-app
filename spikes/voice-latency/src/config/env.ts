// Tajné hodnoty spiku: čte jen vyjmenované proměnné z apps/api/.env, až když je kód potřebuje.
// Hodnoty se nikam nevypisují; chyba říká jen název chybějící proměnné.
import { readFileSync } from 'node:fs';
import { homedir } from 'node:os';

export type SecretName =
  | 'VONAGE_APPLICATION_ID'
  | 'VONAGE_PRIVATE_KEY_PATH'
  | 'DEEPGRAM_API_KEY'
  | 'ANTHROPIC_API_KEY'
  | 'AZURE_SPEECH_KEY'
  | 'AZURE_SPEECH_REGION'
  | 'AZURE_MAI_SPEECH_KEY'
  | 'AZURE_MAI_SPEECH_REGION'
  | 'OPENAI_API_KEY'
  | 'SONIOX_API_KEY'
  | 'SPEECHMATICS_API_KEY';

const DEFAULT_ENV_FILE = '/Users/tomaslachmann/Desktop/work/Personal/Standaweb/apps/api/.env';
const cache = new Map<SecretName, string>();

export function secret(name: SecretName): string {
  const cached = cache.get(name);
  if (cached !== undefined) return cached;
  // Proměnná prostředí má přednost před souborem (spike #109).
  const fromEnv = process.env[name];
  if (fromEnv !== undefined && fromEnv !== '') {
    cache.set(name, fromEnv);
    return fromEnv;
  }
  const file = process.env.VOICE_ENV_FILE ?? DEFAULT_ENV_FILE;
  const line = readFileSync(file, 'utf8')
    .split('\n')
    .find((candidate) => candidate.startsWith(`${name}=`));
  const value = line?.slice(name.length + 1).trim().replace(/^["']|["']$/g, '') ?? '';
  if (value === '') throw new Error(`V ${file} chybí ${name}`);
  cache.set(name, value);
  return value;
}

/** Cesta z .env smí začínat `~`. */
export function expandHome(path: string): string {
  return path.startsWith('~/') ? `${homedir()}${path.slice(1)}` : path;
}
