import { readFileSync } from 'node:fs';
import { createApiClient } from '@remeslobot/contracts';
import { log } from '../logging/logger.ts';
import { voiceServer } from './app/server.ts';
import { speechReporter } from './app/spend.ts';
import { geminiSpeech, type ServiceAccount } from './synthesis/gemini/gemini.ts';

/** Bez povinné hodnoty služba nenastartuje; výchozí hodnoty jsou v docker-compose.yml. */
function required(name: string): string {
  const value = process.env[name];
  if (!value) throw new Error(`Služba voice potřebuje ${name}.`);

  return value;
}

const sampleRate = Number(required('VOICE_SAMPLE_RATE'));
// Agent Platform vrací PCM jen v těchto frekvencích.
if (sampleRate !== 24_000 && sampleRate !== 48_000) throw new Error('VOICE_SAMPLE_RATE smí být 24000 nebo 48000.');
const port = Number(required('PORT'));
const account = JSON.parse(readFileSync(required('GOOGLE_APPLICATION_CREDENTIALS'), 'utf8')) as ServiceAccount;
const model = required('VOICE_MODEL');
const apiUrl = required('API_URL');
const report = speechReporter(apiUrl, required('VOICE_SPEND_SECRET'), model);
const speech = geminiSpeech(account, { model, region: required('VOICE_REGION'), style: required('VOICE_STYLE') });

voiceServer(createApiClient(apiUrl, { redirect: 'error' }), speech, sampleRate, report).listen(port, () => {
  log.info('voice_listening', { port });
});
