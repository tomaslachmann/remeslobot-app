/** Zkratky dnů v týdnu od neděle, jak je návrh píše nad bublinou („út 9:38“). */
const weekdays = ['ne', 'po', 'út', 'st', 'čt', 'pá', 'so'] as const;

const DAY = 24 * 60 * 60 * 1000;

/**
 * Čas zprávy nad bublinou v místnosti, v časovém pásmu telefonu: dnešní „dnes 15:20“ a z
 * posledního týdne den a čas „út 9:38“ (návrh 17a). Starší, které návrh nekreslí, mají datum
 * „29. 10. 9:38“ a z jiného roku i rok (volba agenta k #183).
 */
export function messageTime(at: Date, now: Date): string {
  const clock = `${at.getHours()}:${String(at.getMinutes()).padStart(2, '0')}`;
  const days = Math.round((startOfDay(now) - startOfDay(at)) / DAY);

  if (days === 0) return `dnes ${clock}`;
  if (days > 0 && days < 7) return `${weekdays[at.getDay()]} ${clock}`;
  const year = at.getFullYear() === now.getFullYear() ? '' : ` ${at.getFullYear()}`;

  return `${at.getDate()}. ${at.getMonth() + 1}.${year} ${clock}`;
}

function startOfDay(at: Date): number {
  return new Date(at.getFullYear(), at.getMonth(), at.getDate()).getTime();
}
