// Cena jedné odpovědi Responses backendu z `response.usage` podle ceníku v nastavení (za 1M tokenů).
import { settings } from '../../../config/settings.ts';

export function responsesCostUsd(model: string, usage: any): number | null {
  if (usage === undefined || usage === null) return null;
  const price = Object.entries(settings.responsesBackend.usdPerMillion).find(([name]) => model.startsWith(name))?.[1];
  if (price === undefined) return null;
  const cached = usage.input_tokens_details?.cached_tokens ?? 0;
  const total = ((usage.input_tokens ?? 0) - cached) * price.input + cached * price.cached + (usage.output_tokens ?? 0) * price.output;
  return total / 1e6;
}
