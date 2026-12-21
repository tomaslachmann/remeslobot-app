import { useLocalSearchParams } from 'expo-router';
import { CalendarDetailScreen } from '@/calendar/detail/CalendarDetailScreen';

/** Detail po klepnutí na kalendář firmy `company` (`/companies/{company}/calendar/{kind}`), #606: `kind` je termín, nebo okno. */
export default function CalendarDetailRoute() {
  const { company, kind, ...params } = useLocalSearchParams<{ company: string; kind: string; id?: string; starts_at?: string; ends_at?: string }>();

  return <CalendarDetailScreen key={`${company}/${kind}/${params.id ?? params.starts_at ?? ''}`} companyId={company} kind={kind} params={params} />;
}
