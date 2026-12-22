import { useLocalSearchParams } from 'expo-router';
import { HandoverProtocolScreen } from '@/handover/HandoverProtocolScreen';

/** Předávací protokol `protocol` firmy `company` s podpisem zákazníka (`/companies/{company}/drawer/handover-protocols/{protocol}`), #280. */
export default function HandoverProtocolRoute() {
  const { company, protocol } = useLocalSearchParams<{ company: string; protocol: string }>();

  return <HandoverProtocolScreen key={`${company}/${protocol}`} companyId={company} protocolId={protocol} />;
}
