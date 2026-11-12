// Klíč Gemini API z apps/api/.env přes sdílenou čtečku tajných hodnot spiku voice-latency (jen čtení).
// Její výčet názvů GEMINI_API_KEY nezná a měnit ho nesmíme, proto přetypování; čtení je stejné.
// Hodnota se nikam nevypisuje ani nelogguje a jde jen v hlavičce x-goog-api-key, ne v URL.
import { secret, type SecretName } from '../../../voice-latency/src/config/env.ts';

export const geminiKey = (): string => secret('GEMINI_API_KEY' as SecretName);
