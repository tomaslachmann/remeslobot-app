import type { Href } from 'expo-router';

/** Adresa detailu dne `date` (`2026-11-05`) firmy `companyId` v aplikaci. */
export const dayHref = (companyId: string, date: string): Href => ({ pathname: '/(app)/companies/[company]/drawer/days/[date]', params: { company: companyId, date } });
