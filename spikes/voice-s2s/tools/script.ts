// Scénář lokálního testu: věty volajícího pro `say -v Zuzana`. `barge` = větu pustit 1 s poté,
// co Bára začne odpovídat na předchozí (test skákání do řeči).
export type ScriptLine = { text: string; barge?: true };

export const script: readonly ScriptLine[] = [
  { text: 'Dobrý den, potřeboval bych opravit kapající kohoutek v kuchyni.' },
  { text: 'Jmenuju se Ferenc Lakatoš.' },
  { text: 'Bydlím na adrese Vinohradská 123, Praha 2.' },
  { text: 'Kolik by to tak stálo a kdy byste mohli přijít?' },
  { text: 'Počkejte, ještě jedna věc, je to spíš v koupelně než v kuchyni.', barge: true },
  { text: 'Hodil by se mi čtvrtek dopoledne. Moje číslo je 777 123 456.' },
  { text: 'Děkuju, to je všechno, na shledanou.' },
];
