import { useLocalSearchParams } from 'expo-router';
import { EmailCodeScreen } from '@/signIn/email/EmailCodeScreen';
import { sentPhoneCode, type PhoneCodeParams } from '@/signIn/phone/phoneCodeParams';

export default function EmailCodeRoute() {
  const params = useLocalSearchParams<{ email: string } & PhoneCodeParams>();

  return <EmailCodeScreen email={params.email} sent={sentPhoneCode(params)} />;
}
