import { useLocalSearchParams } from 'expo-router';
import { PhoneCodeScreen } from '../../signIn/phone/PhoneCodeScreen';

export default function CodeRoute() {
  const params = useLocalSearchParams<{ purpose: string; phone: string; resendAfter: string }>();

  return <PhoneCodeScreen purposeName={params.purpose} phone={params.phone} resendAfter={Number(params.resendAfter)} consentsRoute="/consents" />;
}
