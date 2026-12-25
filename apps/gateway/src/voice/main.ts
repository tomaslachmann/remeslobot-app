import { createApiClient } from '@remeslobot/contracts';
import { googleSpeech } from './gemini.ts';
import { voiceServer } from './server.ts';

const { API_URL, GOOGLE_APPLICATION_CREDENTIALS } = process.env;
if (!API_URL || !GOOGLE_APPLICATION_CREDENTIALS) throw new Error('Voice potřebuje API_URL a GOOGLE_APPLICATION_CREDENTIALS.');
const api = createApiClient(API_URL, { redirect: 'error' });
voiceServer(api, googleSpeech(GOOGLE_APPLICATION_CREDENTIALS)).listen(8082);
