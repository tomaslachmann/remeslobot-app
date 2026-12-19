import type { CompanyDetails } from './useCompanyDetails';

/** Firma z registru, plátce DPH, dva účty (výchozí první): ukázka pro Storybook a testy. */
export const registered: CompanyDetails = {
  name: 'Hájek podlahy s.r.o.',
  ico: '12345678',
  dic: 'CZ12345678',
  vat_payer: true,
  legal_form: '112',
  legal_form_name: 'Společnost s ručením omezeným',
  economic_activities: null,
  address: { street: 'Krátká', building_number: '3', city: 'Brno', postal_code: '602 00', country: 'Česko' },
  registry_entry: 'Zapsána u Krajského soudu v Brně, oddíl C, vložka 12345',
  registry_entry_source: 'register',
  source: 'register',
  confirmed_at: '2026-12-01T09:00:00+01:00',
  version: 3,
  bank_accounts: [
    { number: '19-2000145399/0800', iban: 'CZ6508000000192000145399', default: true },
    { number: '123456789/2010', iban: 'CZ6920100000000123456789', default: false },
  ],
};

/** Živnost neplátce, údaje řekl řemeslník sám, bez účtu. */
export const toldByHand: CompanyDetails = {
  ...registered,
  name: 'Josef Novák',
  dic: null,
  vat_payer: false,
  registry_entry: 'Zapsán u ÚMČ Praha 6',
  registry_entry_source: 'manual',
  source: 'manual',
  bank_accounts: [],
};
