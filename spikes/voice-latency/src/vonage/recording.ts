// Stažení nahrávky hovoru z recording_url (Voice API, JWT aplikace) do data/recordings.
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { settings } from '../config/settings.ts';
import { applicationJwt } from './jwt.ts';

export async function downloadRecording(url: string, name: string): Promise<string> {
  const allowed = new URL(url);
  if (!allowed.hostname.endsWith('.nexmo.com') && !allowed.hostname.endsWith('.vonage.com')) {
    throw new Error(`Nahrávka mimo Vonage: ${allowed.hostname}`);
  }
  const response = await fetch(url, { headers: { authorization: `Bearer ${applicationJwt()}` } });
  if (!response.ok) throw new Error(`Stažení nahrávky: HTTP ${response.status}`);
  const dir = join(settings.dataDir, 'recordings');
  mkdirSync(dir, { recursive: true });
  const file = join(dir, `${name.replace(/[^A-Za-z0-9-]/g, '_')}.wav`);
  writeFileSync(file, Buffer.from(await response.arrayBuffer()));
  return file;
}
