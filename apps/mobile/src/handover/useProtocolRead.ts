import { useRecordDetail } from '@/drawer/records/detail/useRecordDetail';
import type { DrawerRead } from '@/drawer/source/useDrawerRead';
import type { HandoverProtocol } from './signature/signHandoverProtocol';

/** Konec klíče cache protokolu `protocolId`; pod ním ho čte obrazovka i karta v rozhovoru a zapisuje uložený podpis. */
export const protocolTail = (protocolId: string) => ['handover-protocol', protocolId];

/** Čtení předávacího protokolu `protocolId` firmy `companyId`, stejné pro obrazovku protokolu i kartu v rozhovoru (#280). */
export function useProtocolRead(companyId: string, protocolId: string): DrawerRead<HandoverProtocol> {
  return useRecordDetail(companyId, protocolTail(protocolId), (client) => client.GET('/companies/{company}/handover-protocols/{protocol}', { params: { path: { company: companyId, protocol: protocolId } } }));
}
