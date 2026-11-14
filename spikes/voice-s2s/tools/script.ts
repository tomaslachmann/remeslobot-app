// Scénáře lokálního testu: věty volajícího pro `say -v Zuzana`. `barge` = větu pustit tolik ms poté,
// co Bára začne odpovídat na předchozí (test skákání do řeči). `long` (13 výměn) měří růst kontextu a cache,
// `job` úpravu vlastní zakázky.
export type ScriptLine = { text: string; barge?: number };

const short: readonly ScriptLine[] = [
  { text: 'Dobrý den, potřeboval bych opravit kapající kohoutek v kuchyni.' },
  { text: 'Jmenuju se Ferenc Lakatoš.' },
  { text: 'Bydlím na adrese Vinohradská 123, Praha 2.' },
  { text: 'Kolik by to tak stálo a kdy byste mohli přijít?' },
  { text: 'Počkejte, ještě jedna věc, je to spíš v koupelně než v kuchyni.', barge: 1_000 },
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

/** Úprava vlastní zakázky (profil podle čísla, sada nástrojů `customer`, pozdrav modelem). Návod i pro hovor. */
const job: readonly ScriptLine[] = [
  { text: 'Dobrý den, tady Lakatoš.' },
  { text: 'Potřeboval bych přesunout to zaměření na příští týden.' },
  { text: 'Tak třeba to úterý dopoledne.' },
  { text: 'Můžete tam připsat, že chci tmavší dub?' },
  { text: 'A šlo by to o tisícovku levněji?' },
  { text: 'Dobře, děkuju, na shledanou.' },
];

/** Hodně „ř“ v odpovědích Báry (místa, jména, dny): na poslech výslovnosti. */
const r: readonly ScriptLine[] = [
  { text: 'Dobrý den, potřeboval bych opravit střechu v Přerově.' },
  { text: 'Jmenuju se Jiří Řezníček, bydlím v Přerově na Třebízského tři.' },
  { text: 'Přijďte příští středu, řemeslník to zařídí?' },
  { text: 'Kdy přesně byste přišli a kdo přijede?' },
  { text: 'Moje číslo je 777 123 456. Děkuju, na shledanou.' },
];

/**
 * Skákání do řeči v ~30, 50 a 80 % odpovědi (odpovědi Báry mívají 3–5 s: 1,2 / 2,0 / 3,2 s od začátku),
 * plus krátké „mhm“ do řeči (nemá ji zastavit). Po skočení se kontroluje, že věta volajícího prošla celá.
 */
const barge: readonly ScriptLine[] = [
  { text: 'Dobrý den, potřeboval bych opravit kapající kohoutek v kuchyni.' },
  { text: 'Počkejte, jmenuju se Ferenc Lakatoš a bydlím na Vinohradské 123 v Praze 2.', barge: 1_200 },
  { text: 'Mhm.', barge: 1_500 },
  { text: 'Kolik by to tak stálo?' },
  { text: 'Ještě jedna věc, je to spíš v koupelně než v kuchyni.', barge: 2_000 },
  { text: 'A moje číslo je 777 123 456.', barge: 3_200 },
  { text: 'Děkuju, na shledanou.' },
];

/** Pauza uprostřed věty (`say` [[slnc ms]]): Bára nemá vskočit; k porovnání `&vad=semantic-low` proti výchozímu server VAD. */
const pause: readonly ScriptLine[] = [
  { text: 'Dobrý den, já bych se prosím [[slnc 1400]] zeptal, jestli byste mohli opravit kapající kohoutek.' },
  { text: 'Jmenuju se Ferenc Lakatoš [[slnc 1200]] a bydlím na Vinohradské 123 v Praze 2.' },
  { text: 'Děkuju, na slyšenou.' },
];

/** Poptávka podlahy pro sadu `tools=backend` (#1006): ukázková firma v backendu dělá podlahy, takže dojde na poptávku, adresu, cenu ze scénáře a volno. */
const floor: readonly ScriptLine[] = [
  { text: 'Dobrý den, potřeboval bych položit vinylovou podlahu v obýváku.' },
  { text: 'Jmenuju se Ferenc Lakatoš.' },
  { text: 'Je to asi dvacet pět metrů čtverečních, adresa je Vinohradská 123, Praha 2.' },
  { text: 'Kolik by to tak stálo?' },
  { text: 'A kdy byste mohli přijít na zaměření?' },
  { text: 'Děkuju, to je všechno, na shledanou.' },
];

export const scripts: Record<string, readonly ScriptLine[]> = { short, long, job, r, barge, pause, floor };

export function scriptNamed(name: string): readonly ScriptLine[] {
  const script = scripts[name];
  if (script === undefined) throw new Error(`Neznámý scénář ${name} (${Object.keys(scripts).join(', ')})`);
  return script;
}

export const sampleName = (index: number) => `${String(index + 1).padStart(2, '0')}.raw`;
