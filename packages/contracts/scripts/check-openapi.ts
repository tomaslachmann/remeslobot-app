// Selže, když kontrakt obsahuje neomezené schéma (typ `mixed` v API).
// Spouští se po exportu z API v `pnpm contracts` i v CI.
import { readFileSync } from 'node:fs';
import { findUnspecifiedSchemas } from './unspecified-schemas.ts';

const file = new URL('../openapi.json', import.meta.url);
const findings = findUnspecifiedSchemas(JSON.parse(readFileSync(file, 'utf8')));

if (findings.length > 0) {
  console.error(
    'Kontrakt obsahuje neomezené schéma: API tu vrací mixed a klient by dostal unknown.\n' +
      'Doplň v API konkrétní typ (návratový typ, @return, Resource) a spusť pnpm contracts.\n' +
      'Otevřený objekt dá i PHPDoc typ s neznámou třídou (překlep, chybějící use u @var).\n' +
      findings.map((location) => `  ${location}`).join('\n'),
  );
  process.exit(1);
}
