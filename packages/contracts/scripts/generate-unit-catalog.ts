// Katalog je generovaný z OpenAPI, jehož zdrojem je PHP Unit. Neměnit ručně.
import { readFileSync, writeFileSync } from 'node:fs';

const document = JSON.parse(readFileSync(new URL('../openapi.json', import.meta.url), 'utf8'));
const schema = document.components.schemas.Unit;
const units = schema.enum as string[];
const catalog = schema['x-unit-catalog'] as Record<string, { label: string; documentCode: string }>;
if (!Array.isArray(units) || !catalog || units.length !== Object.keys(catalog).length || units.some((unit) =>
  typeof catalog[unit]?.label !== 'string' || typeof catalog[unit]?.documentCode !== 'string')) {
  throw new Error('Katalog jednotek v OpenAPI neodpovídá výčtu Unit.');
}
const output = `// Generováno z OpenAPI. Neměnit ručně; spusť pnpm --filter @remeslobot/contracts generate:client.\nimport type { components } from './schema.ts';\n\nexport const unitCatalog = ${JSON.stringify(catalog, null, 2)} as const satisfies Record<components['schemas']['Unit'], { label: string; documentCode: string }>;\n`;
writeFileSync(new URL('../src/unit-catalog.ts', import.meta.url), output);
