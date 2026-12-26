import { readFileSync } from 'node:fs';
import { createApiClient } from '@remeslobot/contracts';
import { log } from '../logging/logger.ts';
import { voiceModule } from './app/modules.ts';
import { voiceServer } from './app/server.ts';
import { speechReporter } from './app/spend.ts';
import { developmentRecording } from './telephony/recording/development.ts';
import { expireRecordings } from './telephony/recording/retention.ts';
import { vonage } from './telephony/vonage/adapter.ts';
import { geminiSpeech, type ServiceAccount } from './synthesis/gemini/gemini.ts';

/** Bez povinné hodnoty služba nenastartuje; výchozí hodnoty jsou v docker-compose.yml. */
function required(name: string): string {
  const value = process.env[name];
  if (!value?.trim()) throw new Error(`Služba voice potřebuje ${name}.`);

  return value;
}

// Chyba JSON.parse může obsahovat úryvek klíče, chyba čtení zase cestu na disku.
function serviceAccount(path: string): ServiceAccount {
  try {
    const data = JSON.parse(readFileSync(path, 'utf8')) as Partial<ServiceAccount> | null;
    const { project_id, client_email, private_key } = data ?? {};
    if (typeof project_id === 'string' && typeof client_email === 'string' && typeof private_key === 'string') {
      return { project_id, client_email, private_key };
    }
  } catch {
    // Stejná bezpečná chyba jako u neúplného JSON.
  }
  throw new Error('Zkontroluj servisní účet v GOOGLE_APPLICATION_CREDENTIALS.');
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
const speech = voiceModule('speech', required('VOICE_SYNTHESIZER'), {
  gemini: () => geminiSpeech(serviceAccount(required('GOOGLE_APPLICATION_CREDENTIALS')), {
    model, region: required('VOICE_REGION'), style: required('VOICE_STYLE'),
  }),
});

const record = developmentRecording(process.env);
const phone = process.env.VOICE_TELEPHONY ? voiceModule('telephony', process.env.VOICE_TELEPHONY, {
  vonage: () => vonage({
    origin: required('VOICE_PUBLIC_ORIGIN'),
    apiKey: required('VONAGE_API_KEY'),
    signatureSecret: required('VONAGE_SIGNATURE_SECRET'),
    applicationId: required('VONAGE_APPLICATION_ID'),
    privateKey: required('VONAGE_PRIVATE_KEY_BASE64'),
    record,
  }, () => {
    // TODO(#252): připojit automat hovoru, zatím jen transport.
  }),
}) : undefined;

const server = voiceServer(createApiClient(apiUrl, { redirect: 'error' }), speech, sampleRate, report, phone);
expireRecordings();
server.listen(port, () => {
  log.info('voice_listening', { port });
});
