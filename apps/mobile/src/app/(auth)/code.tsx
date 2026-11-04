import { useLocalSearchParams } from 'expo-router';
import { PhoneCodeScreen } from '../../signIn/phone/PhoneCodeScreen';
import { sentPhoneCode, type PhoneCodeParams } from '../../signIn/phone/phoneCodeParams';

export default function CodeRoute() {
  const params = useLocalSearchParams<{ purpose: string; phone: string } & PhoneCodeParams>();

  return <PhoneCodeScreen purposeName={params.purpose} phone={params.phone} sent={sentPhoneCode(params)} consentsRoute="/consents" />;
}
