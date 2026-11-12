// Růst kontextu u gpt-realtime: po odpovědích vstupní tokeny (text/audio), kolik z nich šlo z cache,
// výstup a cena. Ukazuje, kolik stojí opakovaný kontext a kolik prompt s nástroji.
import type { Row } from '../../../../../voice-latency/src/report/load.ts';

export function usageLines(rows: readonly Row[]): string[] {
  const done = rows.filter((row) => row.type === 'response_done' && row.usage);
  const lines = done.map((row, index) => {
    const input = row.usage.input_token_details ?? {};
    const cached = input.cached_tokens_details ?? {};
    const output = row.usage.output_token_details ?? {};
    return (
      `  usage #${index + 1}: vstup text ${input.text_tokens ?? 0} (cache ${cached.text_tokens ?? 0}), ` +
      `audio ${input.audio_tokens ?? 0} (cache ${cached.audio_tokens ?? 0}); výstup text ${output.text_tokens ?? 0}, ` +
      `audio ${output.audio_tokens ?? 0}; ${(row.cost_usd ?? 0).toFixed(5)} USD`
    );
  });
  const total = done.reduce((sum, row) => sum + (row.cost_usd ?? 0), 0);
  return done.length === 0 ? [] : [...lines, `  odpovědi celkem ${total.toFixed(4)} USD`];
}
