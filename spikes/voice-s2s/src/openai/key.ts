// Klíč OpenAI z apps/api/.env přes sdílenou čtečku tajných hodnot spiku voice-latency (jen čtení).
// Hodnota se nikam nevypisuje ani nelogguje.
import { secret } from '../../../voice-latency/src/config/env.ts';

export const openAiKey = (): string => secret('OPENAI_API_KEY');
