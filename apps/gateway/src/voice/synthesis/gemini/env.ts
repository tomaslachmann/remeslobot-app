import { readFileSync } from 'node:fs';
import { geminiSpeech, type ServiceAccount } from './gemini.ts';

const filled = (value: unknown): value is string => typeof value === 'string' && value.trim() !== '';

// Chyba JSON.parse může obsahovat úryvek klíče, chyba čtení zase cestu na disku.
function serviceAccount(path: string): ServiceAccount {
  try {
    const data = JSON.parse(readFileSync(path, 'utf8')) as Partial<ServiceAccount> | null;
    const { project_id, client_email, private_key } = data ?? {};
    if (filled(project_id) && filled(client_email) && filled(private_key)) {
      return { project_id, client_email, private_key };
    }
  } catch {
    // Stejná bezpečná chyba jako u neúplného JSON.
  }
  throw new Error('Zkontroluj servisní účet v GOOGLE_APPLICATION_CREDENTIALS.');
}

/** Syntéza Gemini z prostředí: vlastní proměnné čte a kontroluje sama, vstupní bod je nezná. */
export function geminiFromEnv(required: (name: string) => string, model: string) {
  return geminiSpeech(serviceAccount(required('GOOGLE_APPLICATION_CREDENTIALS')), {
    model, region: required('VOICE_REGION'), style: required('VOICE_STYLE'),
  });
}
