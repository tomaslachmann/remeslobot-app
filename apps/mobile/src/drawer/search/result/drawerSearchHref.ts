import type { Href } from 'expo-router';

/** Adresa výsledku hledání `searchId` v šuplíku firmy `companyId` (`/companies/{company}/drawer/searches/{search}`). */
export const drawerSearchHref = (companyId: string, searchId: string): Href => ({ pathname: '/(app)/companies/[company]/drawer/searches/[search]', params: { company: companyId, search: searchId } });
