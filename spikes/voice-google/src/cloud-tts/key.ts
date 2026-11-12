// Klíč Cloud Text-to-Speech z apps/api/.env přes sdílenou čtečku tajných hodnot (jen čtení). Její výčet názvů
// GOOGLE_TTS_API_KEY nezná a měnit ho nesmíme, proto přetypování. Hodnota jde jen v hlavičce x-goog-api-key, ne v URL.
import { secret, type SecretName } from '../../../voice-latency/src/config/env.ts';

export const cloudTtsKey = (): string => secret('GOOGLE_TTS_API_KEY' as SecretName);
