import type { Href } from 'expo-router';

/** Adresa obrazovky předávacího protokolu `protocolId` s podpisem zákazníka (#280). */
export const protocolHref = (companyId: string, protocolId: string): Href => ({ pathname: '/(app)/companies/[company]/drawer/handover-protocols/[protocol]', params: { company: companyId, protocol: protocolId } });
