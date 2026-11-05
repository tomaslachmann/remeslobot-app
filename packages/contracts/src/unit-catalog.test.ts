import { readFileSync } from 'node:fs';
import { expect, it } from 'vitest';
import { unitCatalog } from './index.ts';

it('značky a exportní kódy klienta odpovídají katalogu v OpenAPI', () => {
  const openapi = JSON.parse(readFileSync(new URL('../openapi.json', import.meta.url), 'utf8'));
  const unit = openapi.components.schemas.Unit;
  expect(Object.keys(unitCatalog)).toEqual(unit.enum);
  expect(unitCatalog).toEqual(unit['x-unit-catalog']);
  expect(unitCatalog.kilometre.documentCode).toBe('KMT');
  expect(unitCatalog.package.label).toBe('bal.');
});
