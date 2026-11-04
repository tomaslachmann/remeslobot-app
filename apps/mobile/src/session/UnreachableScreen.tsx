import { useState } from 'react';
import { useServices } from '../services/ServicesContext';
import { Button } from '../ui/controls/button/Button';
import { Screen } from '../ui/screen/Screen';

/**
 * Uživatel je přihlášený, ale server teď neodpovídá. Moje rozhodnutí (implementace): jen
 * „zkusit znovu“; lišta „nejsi online“ a poslední data z cache jsou v #112.
 */
export function UnreachableScreen() {
  const { session } = useServices();
  const [busy, setBusy] = useState(false);

  const retry = async () => {
    setBusy(true);
    await session.refresh();
    setBusy(false);
  };

  return (
    <Screen
      title="Nepodařilo se spojit se serverem."
      subtitle="Zkontroluj signál a zkus to znovu."
      actions={<Button label="Zkusit znovu" onPress={() => void retry()} busy={busy} />}
    />
  );
}
