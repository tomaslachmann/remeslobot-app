// Normalizace jen pro měření (nejde do produktu): malá písmena, bez interpunkce, výplňová slova mimo WER.
// Čísla se nepřevádějí; o přijatelných zápisech rozhodují ručně psané varianty ve skriptech.
const FILLERS = new Set(['ehm', 'hm', 'hmm', 'mhm', 'eh']);

export const normalize = (text: string): string => text.normalize('NFC').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();

export const words = (text: string): string[] => {
  const normalized = normalize(text);
  return normalized === '' ? [] : normalized.split(' ');
};

export const withoutFillers = (tokens: readonly string[]): string[] => tokens.filter((token) => !FILLERS.has(token));
export const countFillers = (tokens: readonly string[]): number => tokens.filter((token) => FILLERS.has(token)).length;
