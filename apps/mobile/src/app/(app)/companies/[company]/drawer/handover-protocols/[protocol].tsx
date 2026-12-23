import { useLocalSearchParams } from 'expo-router';
import { originOf } from '@/drawer/records/row/recordOrigin';
import { HandoverProtocolScreen } from '@/handover/HandoverProtocolScreen';

/** Předávací protokol `protocol` firmy `company` s podpisem zákazníka (`/companies/{company}/drawer/handover-protocols/{protocol}`), #280. */
export default function HandoverProtocolRoute() {
  const { company, protocol, from } = useLocalSearchParams<{ company: string; protocol: string; from?: string }>();

  return <HandoverProtocolScreen key={`${company}/${protocol}`} companyId={company} protocolId={protocol} origin={originOf(from)} />;
}
