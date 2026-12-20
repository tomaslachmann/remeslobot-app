import { useLocalSearchParams } from 'expo-router';
import { originOf } from '@/drawer/records/row/recordOrigin';
import { QuoteDetailScreen } from '@/drawer/sections/documents/detail/QuoteDetailScreen';

/** Detail nabídky `quote` firmy `company` (`/companies/{company}/drawer/documents/quotes/{quote}`), #292. */
export default function QuoteDetailRoute() {
  const { company, quote, from } = useLocalSearchParams<{ company: string; quote: string; from?: string }>();

  return <QuoteDetailScreen key={`${company}/${quote}`} companyId={company} quoteId={quote} origin={originOf(from)} />;
}
