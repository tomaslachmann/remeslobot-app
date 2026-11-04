// Selže, když kontrakt obsahuje neomezené schéma (typ `mixed` v API).
// Spouští se po exportu z API v `pnpm contracts` i v CI.
import { readFileSync } from 'node:fs';
import { findUnspecifiedSchemas } from './prazdna-schemata.ts';

const soubor = new URL('../openapi.json', import.meta.url);
const nalezy = findUnspecifiedSchemas(JSON.parse(readFileSync(soubor, 'utf8')));

if (nalezy.length > 0) {
  console.error(
    'Kontrakt obsahuje neomezené schéma: API tu vrací mixed a klient by dostal unknown.\n' +
      'Doplň v API konkrétní typ (návratový typ, @return, Resource) a spusť pnpm contracts.\n' +
      'Otevřený objekt dá i PHPDoc typ s neznámou třídou (překlep, chybějící use u @var).\n' +
      nalezy.map((misto) => `  ${misto}`).join('\n'),
  );
  process.exit(1);
}
