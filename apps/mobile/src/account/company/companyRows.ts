import { addressLine } from '@/drawer/sections/people/detail/personContactRows';
import { companyTexts as texts } from './companyTexts';
import type { CompanyDetails } from './useCompanyDetails';

/** Jeden údaj firmy: popisek, hodnota a odkud je (`null`, když to API neříká nebo zdroj nezná). */
export type CompanyRow = { readonly key: string; readonly label: string; readonly value: string; readonly source: string | null };

const sourceWord = (source: string | null): string | null => (source !== null && Object.hasOwn(texts.sources, source) ? (texts.sources[source] ?? null) : null);

/**
 * Údaje firmy v pořadí na dokladu: jméno, IČO, DIČ, DPH, sídlo a údaj o zápisu. Údaj, který firma nemá,
 * řádek nemá. „Odkud je“ jen tam, kde ho API nese: `source` platí pro údaje potvrzené najednou
 * (jméno, IČO, DIČ, DPH, sídlo), údaj o zápisu má vlastní `registry_entry_source`.
 */
export function companyRows(details: CompanyDetails): CompanyRow[] {
  const confirmed = sourceWord(details.source);
  const rows: (CompanyRow | null)[] = [
    { key: 'name', label: texts.fields.name, value: details.name, source: confirmed },
    details.ico === null ? null : { key: 'ico', label: texts.fields.ico, value: details.ico, source: confirmed },
    details.dic === null ? null : { key: 'dic', label: texts.fields.dic, value: details.dic, source: confirmed },
    { key: 'vat', label: texts.fields.vat, value: details.vat_payer ? texts.vatPayer : texts.vatNonPayer, source: confirmed },
    details.address === null ? null : { key: 'address', label: texts.fields.address, value: addressLine(details.address), source: confirmed },
    details.registry_entry === null ? null : { key: 'registry', label: texts.fields.registryEntry, value: details.registry_entry, source: sourceWord(details.registry_entry_source) },
  ];

  return rows.filter((row): row is CompanyRow => row !== null && row.value !== '');
}
