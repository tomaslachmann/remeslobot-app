/** Najde schémata bez omezení, která by se do klienta přenesla jako unknown. */
export function prazdnaSchemata(dokument: unknown): string[] {
  const nalezy: string[] = [];
  if (!jeObjekt(dokument)) return nalezy;
  const komponenty = dokument['components'];
  if (jeObjekt(komponenty)) {
    for (const [nazev, schema] of polozky(komponenty['schemas'])) projdiSchema(schema, ['components', 'schemas', nazev], nalezy);
    for (const [nazev, odpoved] of polozky(komponenty['responses'])) projdiObsah(odpoved, ['components', 'responses', nazev], nalezy);
    for (const [nazev, telo] of polozky(komponenty['requestBodies'])) projdiObsah(telo, ['components', 'requestBodies', nazev], nalezy);
    for (const [nazev, parametr] of polozky(komponenty['parameters'])) projdiParametr(parametr, ['components', 'parameters', nazev], nalezy);
  }
  for (const [cesta, polozka] of polozky(dokument['paths'])) {
    if (!jeObjekt(polozka)) continue;
    projdiParametry(polozka['parameters'], ['paths', cesta, 'parameters'], nalezy);
    for (const [metoda, operace] of polozky(polozka)) {
      if (!jeObjekt(operace)) continue;
      const misto = ['paths', cesta, metoda];
      projdiParametry(operace['parameters'], [...misto, 'parameters'], nalezy);
      projdiObsah(operace['requestBody'], [...misto, 'requestBody'], nalezy);
      for (const [status, odpoved] of polozky(operace['responses'])) projdiObsah(odpoved, [...misto, 'responses', status], nalezy);
    }
  }
  return nalezy;
}

const POLE = ['allOf', 'anyOf', 'oneOf', 'prefixItems'] as const;
const POTOMEK = ['items', 'not', 'if', 'then', 'else', 'additionalProperties', 'contains', 'unevaluatedItems', 'unevaluatedProperties', 'propertyNames'] as const;
const MAPY = ['properties', 'patternProperties', '$defs', 'dependentSchemas'] as const;
const OMEZENI = new Set([
  '$ref', '$dynamicRef', 'type', 'enum', 'const', 'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else',
  'properties', 'patternProperties', 'additionalProperties', 'unevaluatedProperties', 'propertyNames',
  'required', 'minProperties', 'maxProperties', 'dependentRequired', 'dependentSchemas',
  'items', 'prefixItems', 'contains', 'minContains', 'maxContains', 'minItems', 'maxItems', 'uniqueItems',
  'unevaluatedItems', 'minLength', 'maxLength', 'pattern', 'format', 'minimum', 'maximum',
  'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
]);

function projdiParametry(parametry: unknown, cesta: string[], nalezy: string[]): void {
  if (Array.isArray(parametry)) parametry.forEach((parametr, i) => projdiParametr(parametr, [...cesta, String(i)], nalezy));
}

function projdiParametr(parametr: unknown, cesta: string[], nalezy: string[]): void {
  if (!jeObjekt(parametr)) return;
  if ('schema' in parametr) projdiSchema(parametr['schema'], [...cesta, 'schema'], nalezy);
  projdiObsah(parametr, cesta, nalezy);
}

function projdiObsah(uzel: unknown, cesta: string[], nalezy: string[]): void {
  if (!jeObjekt(uzel)) return;
  for (const [typ, obsah] of polozky(uzel['content'])) {
    if (jeObjekt(obsah) && 'schema' in obsah) projdiSchema(obsah['schema'], [...cesta, 'content', typ, 'schema'], nalezy);
  }
}

function projdiSchema(schema: unknown, cesta: string[], nalezy: string[]): void {
  if (schema === true) {
    nalezy.push(ukazatel(cesta));
    return;
  }
  if (!jeObjekt(schema)) return;
  const klice = Object.keys(schema).filter((klic) => OMEZENI.has(klic));
  const objektoveOmezeni = ['properties', 'additionalProperties', 'patternProperties', 'allOf', 'anyOf', 'oneOf', '$ref', '$dynamicRef', 'const', 'enum'];
  const type = schema['type'];
  const holyObjekt = (type === 'object' || (Array.isArray(type) && type.includes('object'))) && !objektoveOmezeni.some((klic) => klic in schema);
  if (klice.length === 0 || holyObjekt) nalezy.push(ukazatel(cesta));
  for (const klic of MAPY) {
    for (const [nazev, potomek] of polozky(schema[klic])) projdiSchema(potomek, [...cesta, klic, nazev], nalezy);
  }
  for (const klic of POLE) {
    const clenove = schema[klic];
    if (Array.isArray(clenove)) clenove.forEach((clen, i) => projdiSchema(clen, [...cesta, klic, String(i)], nalezy));
  }
  for (const klic of POTOMEK) {
    if (klic in schema) projdiSchema(schema[klic], [...cesta, klic], nalezy);
  }
}

function jeObjekt(hodnota: unknown): hodnota is Record<string, unknown> {
  return typeof hodnota === 'object' && hodnota !== null && !Array.isArray(hodnota);
}
function polozky(hodnota: unknown): [string, unknown][] {
  return jeObjekt(hodnota) ? Object.entries(hodnota) : [];
}
function ukazatel(segmenty: string[]): string {
  return '#/' + segmenty.map((s) => s.replaceAll('~', '~0').replaceAll('/', '~1')).join('/');
}
