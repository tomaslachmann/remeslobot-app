import { useLocalSearchParams } from 'expo-router';
import { PhoneNumberScreen } from '../../signIn/phone/PhoneNumberScreen';

export default function PhoneRoute() {
  const { purpose } = useLocalSearchParams<{ purpose: string }>();

  return <PhoneNumberScreen purposeName={purpose} codeRoute="/code" />;
}
