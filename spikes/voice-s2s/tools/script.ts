// Scénáře lokálního testu: věty volajícího pro `say -v Zuzana`. `barge` = větu pustit 1 s poté,
// co Bára začne odpovídat na předchozí (test skákání do řeči). `long` (13 výměn) měří růst kontextu a cache.
export type ScriptLine = { text: string; barge?: true };

const short: readonly ScriptLine[] = [
  { text: 'Dobrý den, potřeboval bych opravit kapající kohoutek v kuchyni.' },
  { text: 'Jmenuju se Ferenc Lakatoš.' },
  { text: 'Bydlím na adrese Vinohradská 123, Praha 2.' },
  { text: 'Kolik by to tak stálo a kdy byste mohli přijít?' },
  { text: 'Počkejte, ještě jedna věc, je to spíš v koupelně než v kuchyni.', barge: true },
  { text: 'Hodil by se mi čtvrtek dopoledne. Moje číslo je 777 123 456.' },
  { text: 'Děkuju, to je všechno, na shledanou.' },
];

const long: readonly ScriptLine[] = [
  { text: 'Dobrý den, potřeboval bych opravit kapající kohoutek v kuchyni.' },
  { text: 'Jmenuju se Ferenc Lakatoš.' },
  { text: 'Bydlím na adrese Vinohradská 123, Praha 2.' },
  { text: 'Je to ve čtvrtém patře, výtah tam je.' },
  { text: 'Kolik by to tak stálo?' },
  { text: 'A kdy byste mohli přijít?' },
  { text: 'Čtvrtek dopoledne by mi vyhovoval.' },
  { text: 'Moje číslo je 777 123 456.' },
  { text: 'Ještě bych potřeboval vyměnit baterii ve sprše, jde to udělat najednou?' },
  { text: 'Je to taková ta páková baterie, asi deset let stará.' },
  { text: 'Můžu platit kartou?' },
  { text: 'A přijede pan řemeslník sám, nebo s pomocníkem?' },
  { text: 'Dobře, děkuju moc, na shledanou.' },
];

export const scripts: Record<string, readonly ScriptLine[]> = { short, long };

export function scriptNamed(name: string): readonly ScriptLine[] {
  const script = scripts[name];
  if (script === undefined) throw new Error(`Neznámý scénář ${name} (${Object.keys(scripts).join(', ')})`);
  return script;
}

export const sampleName = (index: number) => `${String(index + 1).padStart(2, '0')}.raw`;
