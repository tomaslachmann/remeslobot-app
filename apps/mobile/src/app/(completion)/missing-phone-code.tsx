import { useLocalSearchParams } from 'expo-router';
import { PhoneCodeScreen } from '../../signIn/phone/PhoneCodeScreen';
import { sentPhoneCode, type PhoneCodeParams } from '../../signIn/phone/phoneCodeParams';

export default function MissingPhoneCodeRoute() {
  const params = useLocalSearchParams<{ phone: string } & PhoneCodeParams>();

  return <PhoneCodeScreen purposeName="addPhone" phone={params.phone} sent={sentPhoneCode(params)} />;
}
