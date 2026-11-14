// Cache zvuku pevných vět z kódu (úvodní věta s oznámením AI, šablona předání): věta se syntetizuje jednou
// za běh serveru a hlas a další hovory ji berou hotovou. Klíč nese hlas i text, takže jiný hlas má vlastní zvuk.
const cache = new Map<string, Promise<Buffer>>();

/** PCM věty pod klíčem; první volání ji syntetizuje, souběžná i pozdější čekají na tentýž výsledek. */
export function cachedPhrase(key: string, synthesize: () => Promise<Buffer>): Promise<Buffer> {
  const hit = cache.get(key);
  if (hit !== undefined) return hit;
  const created = synthesize();
  cache.set(key, created);
  // Neúspěšná syntéza se neukládá: další hovor to zkusí znovu.
  created.catch(() => cache.delete(key));
  return created;
}

export const phraseCacheSize = (): number => cache.size;
