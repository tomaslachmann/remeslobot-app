import { useLocalSearchParams } from 'expo-router';
import { PhoneCodeScreen } from '../../signIn/phone/PhoneCodeScreen';

export default function MissingPhoneCodeRoute() {
  const params = useLocalSearchParams<{ phone: string; resendAfter: string }>();

  return <PhoneCodeScreen purposeName="addPhone" phone={params.phone} resendAfter={Number(params.resendAfter)} />;
}
