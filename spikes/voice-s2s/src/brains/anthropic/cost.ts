// Cena jednoho volání Messages API z usage: vstup mimo cache, čtení a zápis cache, výstup (za 1M tokenů).
import type { AnthropicUsage } from './message-stream.ts';

type Prices = { input: number; output: number; cacheRead: number; cacheWrite: number };

export const anthropicCostUsd = (price: Prices, usage: AnthropicUsage): number =>
  (usage.input_tokens * price.input +
    usage.cache_read_input_tokens * price.cacheRead +
    usage.cache_creation_input_tokens * price.cacheWrite +
    usage.output_tokens * price.output) /
  1e6;
