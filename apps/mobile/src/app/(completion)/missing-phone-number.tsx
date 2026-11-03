import { PhoneNumberScreen } from '../../signIn/phone/PhoneNumberScreen';

export default function MissingPhoneNumberRoute() {
  return <PhoneNumberScreen purposeName="addPhone" codeRoute="/missing-phone-code" />;
}
