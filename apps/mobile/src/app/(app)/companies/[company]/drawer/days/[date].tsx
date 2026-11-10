import { useLocalSearchParams } from 'expo-router';
import { originOf } from '@/drawer/records/row/recordOrigin';
import { DayDetailScreen } from '@/drawer/sections/days/detail/DayDetailScreen';

/** Detail dne `date` (`2026-11-05`) firmy `company` (`/companies/{company}/drawer/days/{date}`), #290. */
export default function DayDetailRoute() {
  const { company, date, from } = useLocalSearchParams<{ company: string; date: string; from?: string }>();

  return <DayDetailScreen key={`${company}/${date}`} companyId={company} date={date} origin={originOf(from)} />;
}
