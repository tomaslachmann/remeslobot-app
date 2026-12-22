import { companyTimeZone } from '@/time/company/companyTimeZone';
import { weekdaysShort } from '@/time/weekdays';
import { dayNumber, zonedDate } from '@/time/zone/zonedDate';

/**
 * Čas zprávy nad bublinou v místnosti, v časovém pásmu firmy (#686), ne telefonu: dnešní „dnes 15:20“
 * a z posledního týdne den a čas „út 9:38“ (návrh 17a). Starší, které návrh nekreslí, mají datum
 * „29. 10. 9:38“ a z jiného roku i rok (volba agenta k #183). „Dnes“ i rok se určují v pásmu firmy.
 * Bez pásma firmy (`null`: před přihlášením, uživatel bez firmy) platí pásmo telefonu.
 */
export function messageTime(at: Date, now: Date, timeZone: string | null = companyTimeZone()): string {
  const sent = zonedDate(at, timeZone);
  const today = zonedDate(now, timeZone);
  const clock = `${sent.hour}:${String(sent.minute).padStart(2, '0')}`;
  const days = dayNumber(today) - dayNumber(sent);

  if (days === 0) return `dnes ${clock}`;
  if (days > 0 && days < 7) return `${weekdaysShort[sent.weekday]} ${clock}`;
  const year = sent.year === today.year ? '' : ` ${sent.year}`;

  return `${sent.day}. ${sent.month}.${year} ${clock}`;
}
