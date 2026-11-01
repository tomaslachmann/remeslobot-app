/**
 * Najde prázdná schémata `{}` v kontraktu OpenAPI. Scramble tak exportuje typ
 * `mixed` a `--fail-on-unknown` ho nechytí. Hlídá vlastnosti (`properties`),
 * prvky polí (`items`) a schémata odpovědí, a to v cestách i v `components`.
 *
 * Vrací JSON Pointery (RFC 6901) na místa, kde prázdné schéma je.
 */
export function prazdnaSchemata(dokument: unknown): string[] {
  const nalezy: string[] = [];
  if (!jeObjekt(dokument)) return nalezy;

  const komponenty = dokument['components'];
  if (jeObjekt(komponenty)) {
    for (const [nazev, schema] of polozky(komponenty['schemas'])) {
      projdiSchema(schema, ['components', 'schemas', nazev], nalezy);
    }
    for (const [nazev, odpoved] of polozky(komponenty['responses'])) {
      projdiOdpoved(odpoved, ['components', 'responses', nazev], nalezy);
    }
  }

  for (const [cesta, polozka] of polozky(dokument['paths'])) {
    for (const [metoda, operace] of polozky(polozka)) {
      if (!jeObjekt(operace)) continue;
      for (const [status, odpoved] of polozky(operace['responses'])) {
        projdiOdpoved(odpoved, ['paths', cesta, metoda, 'responses', status], nalezy);
      }
    }
  }

  return nalezy;
}

const NA_MISTE = ['allOf', 'anyOf', 'oneOf', 'prefixItems'] as const;
const POTOMEK = ['not', 'if', 'then', 'else', 'additionalProperties', 'contains', 'unevaluatedItems'] as const;

function projdiOdpoved(odpoved: unknown, cesta: string[], nalezy: string[]): void {
  if (!jeObjekt(odpoved)) return;
  for (const [typ, obsah] of polozky(odpoved['content'])) {
    if (!jeObjekt(obsah) || !('schema' in obsah)) continue;
    const misto = [...cesta, 'content', typ, 'schema'];
    if (jePrazdne(obsah['schema'])) nalezy.push(ukazatel(misto));
    projdiSchema(obsah['schema'], misto, nalezy);
  }
}

function projdiSchema(schema: unknown, cesta: string[], nalezy: string[]): void {
  if (!jeObjekt(schema)) return;

  for (const [nazev, vlastnost] of polozky(schema['properties'])) {
    const misto = [...cesta, 'properties', nazev];
    if (jePrazdne(vlastnost)) nalezy.push(ukazatel(misto));
    projdiSchema(vlastnost, misto, nalezy);
  }

  if ('items' in schema) {
    const misto = [...cesta, 'items'];
    if (jePrazdne(schema['items'])) nalezy.push(ukazatel(misto));
    projdiSchema(schema['items'], misto, nalezy);
  }

  for (const klic of NA_MISTE) {
    const cleny = schema[klic];
    if (Array.isArray(cleny)) cleny.forEach((clen, i) => projdiSchema(clen, [...cesta, klic, String(i)], nalezy));
  }
  for (const klic of POTOMEK) {
    projdiSchema(schema[klic], [...cesta, klic], nalezy);
  }
}

function jeObjekt(hodnota: unknown): hodnota is Record<string, unknown> {
  return typeof hodnota === 'object' && hodnota !== null && !Array.isArray(hodnota);
}

function jePrazdne(hodnota: unknown): boolean {
  return jeObjekt(hodnota) && Object.keys(hodnota).length === 0;
}

function polozky(hodnota: unknown): [string, unknown][] {
  return jeObjekt(hodnota) ? Object.entries(hodnota) : [];
}

function ukazatel(segmenty: string[]): string {
  return '#/' + segmenty.map((s) => s.replaceAll('~', '~0').replaceAll('/', '~1')).join('/');
}
