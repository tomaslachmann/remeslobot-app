import { createApiClient } from '@remeslobot/contracts';
import { log } from '../logging/logger.ts';
import { voiceModule } from './app/modules.ts';
import { voiceServer } from './app/server.ts';
import { speechReporter } from './app/spend.ts';
import { attachCallMedia } from './media/socket.ts';
import { geminiFromEnv } from './synthesis/gemini/env.ts';

/** Bez povinné hodnoty služba nenastartuje; výchozí hodnoty jsou v docker-compose.yml. */
function required(name: string): string {
  const value = process.env[name];
  if (!value?.trim()) throw new Error(`Služba voice potřebuje ${name}.`);

  return value;
}

const sampleRate = Number(required('VOICE_SAMPLE_RATE'));
// Agent Platform vrací PCM jen v těchto frekvencích.
if (sampleRate !== 24_000 && sampleRate !== 48_000) throw new Error('VOICE_SAMPLE_RATE smí být 24000 nebo 48000.');
const port = Number(required('PORT'));
if (!Number.isInteger(port) || port < 1 || port > 65535) throw new Error('PORT musí být celé číslo od 1 do 65535.');
const model = required('VOICE_MODEL');
const apiUrl = required('API_URL');
if (!URL.canParse(apiUrl) || !['https:', 'http:'].includes(new URL(apiUrl).protocol)) {
  throw new Error('API_URL musí být adresa HTTP nebo HTTPS.');
}
const report = speechReporter(apiUrl, required('VOICE_SPEND_SECRET'), model);
const speech = voiceModule('VOICE_SYNTHESIZER', required('VOICE_SYNTHESIZER'), {
  gemini: () => geminiFromEnv(required, model),
});

const server = voiceServer(createApiClient(apiUrl, { redirect: 'error' }), speech, sampleRate, report);
// TODO(#250): předat vydávání jednorázových cest obsluze answer_url.
attachCallMedia(server);
server.listen(port, () => {
  log.info('voice_listening', { port });
});
