import type { Href } from 'expo-router';

/** Adresa celého šuplíku firmy `companyId` (`/companies/{company}/drawer/all`), jedna pro všechny obrazovky šuplíku. */
export const wholeDrawerHref = (companyId: string): Href => ({ pathname: '/(app)/companies/[company]/drawer/all', params: { company: companyId } });
