// Lokální log provozu s OpenAI: každá událost našeho serveru (out) i OpenAI (in) celá do
// data/openai-<datum>.jsonl. Base64 zvuk nahradí `{ audio_bytes }`, usage zůstává celé. Hlavičky
// (Authorization s klíčem) se nezapisují vůbec. Vypnutí: OPENAI_LOG=0. Z logu bere report cenu.
import { appendFileSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { settings } from '../../config/settings.ts';
import { withoutAudio } from './redact-audio.ts';

export type TrafficTag = { call: string; mode: string };
export type Direction = 'out' | 'in';

const enabled = process.env.OPENAI_LOG !== '0';
const file = () => join(settings.dataDir, `openai-${new Date().toISOString().slice(0, 10)}.jsonl`);

function write(entry: Record<string, unknown>): void {
  if (!enabled) return;
  mkdirSync(settings.dataDir, { recursive: true });
  appendFileSync(file(), `${JSON.stringify({ at: Date.now(), ...entry })}\n`);
}

/** Událost WebSocketu v jednom směru (JSON tělo celé, jen bez base64 zvuku). */
export function logEvent(tag: TrafficTag, dir: Direction, body: Record<string, unknown>): void {
  write({ ...tag, dir, event: String(body.type ?? ''), body: withoutAudio(body) });
}

/** HTTP požadavek nebo odpověď (i otevření WebSocketu): metoda, URL, status, tělo. Bez hlaviček. */
export function logHttp(tag: TrafficTag, dir: Direction, http: { method?: string; url: string; status?: number | undefined; body?: unknown }): void {
  write({ ...tag, dir, event: 'http', ...http });
}
