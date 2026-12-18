import { useLocalSearchParams } from 'expo-router';
import { AccountScreen } from '@/account/AccountScreen';

/** Účet firmy `company` (`/companies/{company}/account`), #315. */
export default function AccountRoute() {
  const { company } = useLocalSearchParams<{ company: string }>();

  return <AccountScreen key={company} companyId={company} />;
}
