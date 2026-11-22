import type { Href } from 'expo-router';

/** Adresa detailu člověka `personId` firmy `companyId` v aplikaci (návrh 11b). */
export const personHref = (companyId: string, personId: string): Href => ({ pathname: '/(app)/companies/[company]/drawer/people/[person]', params: { company: companyId, person: personId } });
