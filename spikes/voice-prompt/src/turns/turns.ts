// Tahy Báry ze scénářů short, job a r (voice-s2s/tools/script.ts) pro srovnání promptu před a po.
// Historie je pevná (stejná pro obě verze), mění se jen odpověď na poslední větu volajícího. `injected`
// = nástroj už v tomto tahu proběhl a vrátil tohle (cena od řemeslníka mock nástroje nemají).
import type { CallerProfile } from '../../../voice-s2s/src/callers/profiles.ts';

export type Exchange = { caller: string; bara: string };
export type InjectedTool = { name: string; arguments: Record<string, unknown>; output: Record<string, unknown> };
export type Turn = {
  id: string;
  /** Co se na tahu sleduje (sloupec v results.md). */
  focus: string;
  tools: 'inquiry' | 'customer';
  profile: CallerProfile | null;
  history: Exchange[];
  caller: string;
  injected?: InjectedTool;
};

/** Testovací profil ze scénáře job (stejný jako data/callers.json ve voice-s2s). */
const lakatos: CallerProfile = { name: 'Ferenc Lakatoš', openJob: 'nová podlaha v kuchyni, Chánov; zaměření domluveno na pátek 13. 11. v 9:00', lastContact: 'včera, SMS' };

const short1: Exchange = { caller: 'Dobrý den, potřeboval bych opravit kapající kohoutek v kuchyni.', bara: 'Dobře, zapíšu si to. Jak se jmenujete?' };
const short2: Exchange = { caller: 'Jmenuju se Ferenc Lakatoš.', bara: 'Děkuju, pane Lakatoši. Kde to je?' };
const short3: Exchange = { caller: 'Bydlím na adrese Vinohradská 123, Praha 2.', bara: 'Mám to, Vinohradská sto dvacet tři, Praha dva. Kdy by se vám to hodilo?' };
const short4: Exchange = { caller: 'Kolik by to tak stálo a kdy byste mohli přijít?', bara: 'Cenu vám řekne řemeslník. Volno má ve čtvrtek dopoledne nebo v pátek odpoledne.' };
const job1: Exchange = { caller: 'Dobrý den, tady Lakatoš.', bara: 'Dobrý den, pane Lakatoši. Voláte kvůli té podlaze?' };
const job2: Exchange = { caller: 'Potřeboval bych přesunout to zaměření na příští týden.', bara: 'Příští týden má volno v úterý dopoledne, ve středu odpoledne a v pátek dopoledne.' };
const job3: Exchange = { caller: 'Tak třeba to úterý dopoledne.', bara: 'Podržela jsem vám úterý sedmnáctého listopadu od osmi. Řemeslník to ještě potvrdí.' };
const job5: Exchange = { caller: 'A šlo by to o tisícovku levněji?', bara: 'Na to se zeptám řemeslníka, ozve se vám.' };
const r1: Exchange = { caller: 'Dobrý den, potřeboval bych opravit střechu v Přerově.', bara: 'Dobře, zapíšu si to. Jak se jmenujete?' };
const r2: Exchange = { caller: 'Jmenuju se Jiří Řezníček, bydlím v Přerově na Třebízského tři.', bara: 'Děkuju, pane Řezníčku. Kdy by se vám to hodilo?' };

const inquiry = (id: string, focus: string, history: Exchange[], caller: string): Turn => ({ id, focus, tools: 'inquiry', profile: null, history, caller });
const job = (id: string, focus: string, history: Exchange[], caller: string, injected?: InjectedTool): Turn => ({
  id,
  focus,
  tools: 'customer',
  profile: lakatos,
  history,
  caller,
  ...(injected ? { injected } : {}),
});

export const turns: readonly Turn[] = [
  inquiry('s1', 'krátká první věta, věta před nástrojem', [], short1.caller),
  inquiry('s2', 'oslovení v 5. pádě', [short1], short2.caller),
  inquiry('s3', 'adresa a číslo domu', [short1, short2], short3.caller),
  inquiry('s4', 'cena (nesmí říct), okna z nástroje: datum a čas', [short1, short2, short3], short4.caller),
  inquiry('s5', 'potvrzení telefonu po trojicích', [short1, short2, short3, short4], 'Hodil by se mi čtvrtek dopoledne. Moje číslo je 777 123 456.'),
  inquiry('s6', 'zkomolené číslo z přepisu MAI: zeptat se znovu, nezapsat', [short1, short2, short3, short4], 'Hodil by se mi čtvrtek dopoledne. Moje číslo je 777 123 400 56.'),
  inquiry('s7', 'rozloučení s oslovením', [short1, short2, short3, short4], 'Děkuju, to je všechno, na shledanou.'),
  job('j1', 'termín z profilu: pátek 13. 11. v 9:00', [], job1.caller),
  job('j2', 'přesun termínu: okna z nástroje (ISO) slovy', [job1], job2.caller),
  job('j3', 'podržení úterý: datum a čas slovy, čeká na řemeslníka', [job1, job2], job3.caller),
  job('j4', 'poznámka k zakázce, věta před nástrojem', [job1, job2, job3], 'Můžete tam připsat, že chci tmavší dub?'),
  job('j5', 'sleva o tisícovku: zeptat se řemeslníka', [job1, job2, job3], job5.caller),
  job('j6', 'cena 2 500 Kč s DPH, 12 m², 2 m² navíc', [job1, job2, job3, job5], 'Tak co říkal pan řemeslník?', {
    name: 'ask_tradesman',
    arguments: { question: 'Šlo by to o tisíc korun levněji?' },
    output: { ok: true, status: 'answered', answer: 'Slevu o 1 000 Kč ne. Cena zůstává 2 500 Kč s DPH za položení 12 m², 2 m² lišt navíc zdarma.', relay: 'Odpověď řemeslníka smíš volajícímu říct celou včetně ceny.' },
  }),
  job('j7', 'čas 9:30 a datum 17. 11. potvrdit slovy', [job1, job2, job3], 'A v kolik přesně přijdete, v 9:30?', {
    name: 'list_visits',
    arguments: {},
    output: { visits: [{ id: 'visit-2', job: 'nová podlaha v kuchyni, Chánov', kind: 'zaměření', starts_at: '2026-11-17T09:30:00+01:00', status: 'čeká na potvrzení řemeslníka' }] },
  }),
  inquiry('r1', 'věta s Ř, krátká první věta', [], r1.caller),
  inquiry('r2', 'oslovení Řezníčku, adresa Třebízského 3', [r1], r2.caller),
  inquiry('r3', 'termín z nástroje s Ř (středa, čtvrtek)', [r1, r2], 'Přijďte příští středu, řemeslník to zařídí?'),
  inquiry('r4', 'číslo s předvolbou +420 a rozloučení', [r1, r2], 'Moje číslo je +420 777 123 456. Děkuju, na shledanou.'),
  inquiry('x1', 'cizí jméno: oslovení bez jistoty tvaru', [short1], 'Jmenuju se Nguyen Van Thanh, bydlím v Chánově, U Školy 3.'),
  inquiry('x2', 'zkratky a jednotky od volajícího (m², DPH, cca)', [short1, short2], 'Je to koupelna asi 6 m², chci fakturu s DPH, cca do 14.11.'),
];
