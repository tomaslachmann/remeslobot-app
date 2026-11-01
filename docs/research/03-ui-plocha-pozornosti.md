# 03 – UI research: plocha pozornosti

*Stav k 31. 10. 2026. Podklad k vizi v4, sekce 5.1 a otázce Q27 z grillingu („hlavní obrazovka a tváře: samostatný UI research“). Vizi tento dokument nemění. Kde výzkum vizi odporuje, je to v sekci 10 jako otázka pro zakladatele.*

**Jak číst značky u zdrojů**

- **[P]** primární zdroj (paper, dokumentace, oficiální blog, právní text), dohledaný při rešerši.
- **[P\*]** primární zdroj citovaný bibliograficky (autoři, rok, časopis, DOI) bez otevření plného textu; standardní literatura, ale před citací v ADR ověřit DOI.
- **[S]** sekundární zdroj (tisk, blog, recenze, benchmark firmy).
- **[N]** nenalezeno nebo neověřeno; jde o naši inferenci nebo hypotézu.
- **[!]** známý replikační nebo metodický problém.

Rešerši provedlo šest paralelních průchodů (agentní rozhraní, hlas, terén a důvěra, konkurence, psychologie návyku a nákupu, nekonvenční HCI paradigmata). Zadání zakladatele k tomu: *vizionářské UI, ne kopie; každý bod opřený o výzkum a navržený několika variantami; myslet na to, proč se uživatel vrátí a proč zaplatí.*

---

## 1. Shrnutí

1. **Mezera je reálná.** Žádný český ani zahraniční nástroj pro řemeslníky nemá hlavní obrazovku postavenou na lidech a rozhodnutích. Jobber a Housecall Pro mají pořád dashboard (mapa, to-do podle *typu dokumentu*, tržba); AI je schovaná za ikonou jiskry nebo v záložce Inbox. Nejblíž naší vizi je ServiceTitan Atlas (konverzace místo alertů, hlídací pravidla), ale je v uzavřené alfě a pro majitele středních firem (sekce 8).
2. **Kruhy jako radiální rozložení nemají v literatuře oporu, tváře ano.** Rychlé rozpoznání tváří a obrázků je jeden z nejrobustnějších nálezů psychologie vnímání. Kruhové rozložení ale zrychluje výběr jen u *pevných, naučených* směrů (pie menu); u měnící se sady lidí výhoda mizí a Apple od „honeycombu“ ve watchOS 10 ustoupil. Kruhy proto navrhujeme v podobě, která výzkum respektuje: **každý člověk má stálé místo, mění se jen vzdálenost od středu** (varianta A „Orbit“).
3. **Nejsilnější výzkumná opora je pro stabilitu, ne pro adaptivitu.** Rozhraní, která přesouvají prvky, jsou pomalejší a méně oblíbená než statická; adaptace pomáhá jen jako *kopie navíc* a jen při vysoké přesnosti. Uživatelem řízená změna („adaptovatelné“) se preferuje před změnou, kterou dělá systém. To potvrzuje vizi 5.7 („rozhraní se mění jen větou“) a vylučuje plochu, která se sama přeskupuje.
4. **Plocha má mít pevnou kostru a jednu proměnlivou zónu.** Mikrofon, proužek dne a gesto dolů se nikdy nehýbou; proměnlivé jsou jen bubliny u lidí.
5. **Každá bublina je jeden ze tří typů: oznámení, otázka, schválení.** Je to vzor ambientních agentů 2025 (LangChain) a odpovídá vizi 4.2. Typ určuje vzhled, haptiku i to, zda smí sama vyblednout.
6. **Prázdná obrazovka musí být explicitní stav, ne chyba.** ChatGPT Pulse končil obrazovkou „That's all for today“ a inbox zero znamená „o všem je rozhodnuto“. Prázdná plocha má říct, kdy se Bára ozve příště a co dnes vyřídila.
7. **Krystalizace je odlišující.** Všichni konkurenti s hlasem (Jobber Voice 6/2026, Housecall Pro 9/2025) fungují „nahraj → zkontroluj návrh“. Živé plnění slotů během řeči nemá nikdo. Průmyslový standard streaming STT (měnitelný ocas + neměnný finalizovaný prefix) se dá na „šedý kandidát → ztuhlý slot“ namapovat 1 : 1. Pro češtinu ve streamingu zbývá Deepgram Nova-3, Soniox, Azure, Google Chirp 3 (preview).
8. **Do terénu: větší cíle, světlý režim, žádná skrytá gesta.** Hlavní akce 64–72 pt, ostatní ≥ 56 pt, kontrast textu 7 : 1. Výzkum polarity říká, že tmavý text na světlém pozadí je čitelnější a na jasném světle se rozdíl zmenšuje, ne obrací; vize 5.8 chce tmavý základ, to je otázka k testu (sekce 10).
9. **Proč se vrátí a zaplatí:** ne streaky, body ani variabilní odměny (podkopávají vnitřní motivaci, jsou v rozporu s ústavou a v krajní podobě s AI Act čl. 5). Ale: **kotvení na existující rutinu** (odjezd ze stavby, večer), **uzavření dne s dobrým koncem** (peak-end), **viditelná práce parťáka** (labor illusion) a **pravdivá měsíční účtenka hodnoty** proti ceně předplatného (mental accounting). Sekce 7.
10. **Doporučení pro fázi 0:** klikací prototyp v **Expo (React Native) na skutečném telefonu**, ne jen Figma, protože testujeme palec, rukavice, slunce a hlas. Tři varianty plochy (A Orbit, B Lidé s bublinami, C Jedna věc) na stejných datech, Bára a krystalizace jako Wizard of Oz. Rozhodovací pravidlo a metriky v sekci 9.

---

## 2. Co říká výzkum (podklad pro všechna rozhodnutí)

### 2.1 Agentní a „attention-first“ rozhraní 2025–2026

| Zjištění | Zdroj |
|---|---|
| ChatGPT Pulse (9/2025): přes noc 5–10 karet, palec nahoru/dolů, feed s koncem „That's all for today“. **Ukončen 17. 6. 2026**, nahrazen Scheduled Tasks. | [P] openai.com/index/introducing-chatgpt-pulse (9/2025); [S] alternativeto.net/news/2026/6 (6/2026) |
| ChatGPT agent žádá potvrzení před akcí, která „mění stav světa“, ale v system card si o něj řekl jen v ~91 % případů, kdy měl. **Potvrzovací bránu musí vynutit kód, ne model.** | [P] OpenAI ChatGPT agent system card (17. 7. 2025) |
| Gemini Daily Brief (I/O 19. 5. 2026): „skimmable briefing“ z Gmailu a Kalendáře; agent Spark je „designed to ask you first“ před platbou nebo odesláním. | [P] blog.google, „next evolution of Gemini app“ (19. 5. 2026) |
| Pixel 10 Daily Hub: proaktivní feed, Google veřejný preview **pozastavil**. Feed bez akce neobstál. | [S] androidauthority.com (8/2025) |
| Apple souhrny notifikací: po chybném souhrnu BBC (12/2024) vypnuty pro zprávy; v iOS 26 vráceny s kurzívou, štítkem „Summarized by Apple Intelligence“, vypínáním po kategoriích a tlačítkem pro nahlášení. **Ztráta důvěry se léčí označením AI, vypnutím kategorie a kontrolou v rukou uživatele.** | [S] macrumors.com (16. 1. 2025); appleinsider.com (22. 7. 2025) |
| Humane AI Pin ukončen 2/2025: hlas jako jediný kanál bez obrazovky selhal. | [S] petapixel.com (19. 2. 2025) |
| Ambientní agent vyrušuje člověka jen třemi způsoby: **notify** (oznámí), **question** (potřebuje odpověď), **review** (schválení před akcí). Vzor „agent inbox“. | [P] Chase, LangChain blog „Introducing ambient agents“ (14. 1. 2025) |
| Smíšená iniciativa: agent má vážit cenu vyrušení proti přínosu, správně načasovat a nejasnost řešit krátkým dotazem. | [P\*] Horvitz, CHI 1999, doi:10.1145/302979.303030 |
| Microsoft HAX, 18 zásad (ověřeno na 20 produktech): mimo jiné G2 ukaž, jak dobře to umí; G3 načasuj podle kontextu; G8 snadné zahození; G9 snadná oprava; G10 při nejistotě zmenši rozsah; G11 vysvětli proč; G14 adaptuj opatrně; G17 globální ovládání; G18 oznam změny. | [P] Amershi et al., CHI 2019, doi:10.1145/3290605.3300233 |
| Google PAIR: jistotu ukazuj jen tam, kde mění rozhodnutí; kategorie místo procent; při nízké jistotě N-best varianty; u vysokých sázek nikdy „co“ bez „proč“. | [P] pair.withgoogle.com/chapter/explainability-trust (ověřeno 31. 10. 2026) |
| Apple HIG Generative AI: před významnou akcí potvrzení; neautomatizovat destruktivní a těžko vratné; Edit/Undo/Retry u vygenerovaného obsahu. | [P] developer.apple.com/design/human-interface-guidelines/generative-ai |
| Smashing (2/2026): Intent Preview (proceed / edit / udělám sám), **Autonomy Dial** po typech úloh, Action Audit & Undo. Protipól (9/2026): bezpečí přesunout od modálních potvrzení k vratnosti; potvrzovat jen vysoké sázky, matice vratnost × dopad. | [P] smashingmagazine.com/2026/02/designing-agentic-ai-practical-ux-patterns; …/2026/09/death-button…; …/2026/04/identifying-necessary-transparency-moments… |
| Inbox zero (Merlin Mann): „zero“ není počet zpráv, ale „o každé zprávě je rozhodnuto“. | [P] blog.superhuman.com/inbox-zero-method (10/2026) |
| HEY Screener: nový odesílatel se jednou schválí ano/ne; Reply Later + „Focus & Reply“ (jedna po druhé). Linear Triage: Accept / Decline / Duplicate / Snooze; snooze se zruší při nové aktivitě. | [P] hey.com/how-it-works; linear.app/docs/triage (ověřeno 31. 10. 2026) |
| Dávkování notifikací 3× denně zlepšilo pozornost, náladu a pocit kontroly; hodinové dávkování skoro nepomohlo; **úplné vypnutí zvýšilo úzkost a FoMO**. | [P] Fitz, Kushlev et al., *Computers in Human Behavior* 101 (2019), RCT n = 237, 2 týdny |
| Rušivost notifikace závisí na vztahu odesílatel–příjemce a na aktuální činnosti; i důležitá ruší. Vyrušení v přirozeném předělu úkolu škodí méně. | [P] Mehrotra et al., CHI 2016; [P\*] Adamczyk & Bailey, CHI 2004 |

### 2.2 Lidé, tváře, prostor a čas

| Zjištění | Zdroj |
|---|---|
| Tváře mají v mozku specializovanou oblast (FFA); sakáda k tváři trvá ~100–110 ms. Jméno se při rozpoznání vybavuje až jako poslední. | [P\*] Kanwisher et al., *J. Neurosci.* 1997; Crouzet et al., *J. Vision* 2010; Bruce & Young, *BJP* 1986 |
| Známé tváře se rozpoznávají rychleji než jména. Studie, která by srovnala fotky, iniciály a jména v kontaktech, **neexistuje nebo nebyla nalezena**. | [P] Moret-Tatay et al., *Entropy* 2021; [N] |
| Picture superiority: rozpoznání 612 obrázků ~98 %. | [P\*] Shepard 1967; Standing 1973 |
| Pracovní paměť drží 3–5 celků, ne 7 ± 2. | [P\*] Cowan, *BBS* 2001 |
| Dunbarovy vrstvy 5/15/50/150. **[!]** Reanalýza dává 95% CI 4–520; pro limit „~8 rozdělaných“ je lepší argument pracovní paměť a vrstva ~5 nejbližších. | [P\*] Zhou et al., *Proc. R. Soc. B* 2005; Lindenfors et al., *Biol. Lett.* 2021 |
| Pie menu ~15 % rychlejší než lineární, protože vzdálenost ke všem cílům je stejná. **Platí jen pro pevné, naučené směry.** | [P] Callahan et al., CHI 1988 |
| watchOS 10: primární pohled se přesunul z honeycomb mřížky na kontextový Smart Stack; mřížka je svislá, je i List View. | [P] apple.com/newsroom (5. 6. 2023) |
| NN/g: mřížka obrázků pomáhá, když obrázek rozlišuje; pro porovnávání atributů je lepší svislý seznam s pevnou pozicí údajů. | [P] nngroup.com/articles/image-vs-list-mobile-navigation |
| Prostorová paměť je silná a vydrží měsíce (Data Mountain). Rozhraní, která přeskupují položky, brzdí cestu k expertnímu ovládání. | [P\*] Robertson et al., UIST 1998; Scarr et al., CHI 2011, CHI 2012 (CommandMaps); Scarr, Cockburn, Gutwin, *FnT HCI* 2013 |
| Dynamická menu podle frekvence pomalejší a méně oblíbená než statická. Split menu (kopie nahoře, originál na místě) pomáhají. | [P\*] Mitchell & Shneiderman 1989; Sears & Shneiderman, *TOCHI* 1994 |
| Statické menu rychlejší než adaptivní; **adaptovatelné (mění si uživatel) většina preferovala**. | [P] Findlater & McGrenere, CHI 2004 |
| Adaptace pomáhá, když přidá kopii a originál nechá na místě; přesnost adaptace ovlivňuje výkon víc než předvídatelnost; nepřesná adaptace je horší než žádná. | [P] Gajos et al., AVI 2006; Gajos et al., CHI 2008 |
| Plná adaptivita pomáhá v rutině (zvlášť starším), mezistupně škodí v nerutinních situacích. | [P\*] Lavie & Meyer, *IJHCS* 2010 |
| ContactMap: lidé jako hlavní jednotka místo zpráv; uživatelé plnili úkoly lépe a většinou mu dávali přednost. | [P\*] Whittaker et al., *TOCHI* 2004 |
| Windows Phone People Hub zanikl, protože stál na cizích sociálních API (Facebook Graph 2015). **Plocha lidí nesmí stát na cizích datech.** | [S] betanews.com (9. 6. 2015) |
| Lifestreams: čas místo složek, pohledy vznikají dotazem, připomínky leží v budoucí části proudu. | [P\*] Freeman & Gelernter, *SIGMOD Record* 1996 |
| Při hledání si lidé pamatují *kdy* a *od koho*; osobní orientační body (kalendář, fotky) na časové ose hledání zrychlí. | [P\*] Dumais et al., SIGIR 2003; [P] Ringel et al., INTERACT 2003 |
| Pečlivé třídění do složek nezlepšuje nalezení; ~40 % hledání je opětovné hledání už viděného; lidé se k cíli „proklikávají“ přes kontext. | [P\*] Whittaker et al., CHI 2011; Teevan et al., SIGIR 2007; Teevan et al., CHI 2004 |
| Úplný záznam bez účelu je nepoužitelný; paměť navrhovat pro konkrétní funkce, hlavně **připomínání úmyslů** („co jsem slíbil“). | [P\*] Gemmell et al., *CACM* 2006; Sellen & Whittaker, *CACM* 2010 |
| Epizodická paměť ukládá co, kde, kdy, s kým; vybavení funguje, když vodítko odpovídá kontextu zapamatování. | [P\*] Tulving, *Annu. Rev. Psychol.* 2002 |

### 2.3 Vnímání, klid a pohyb

| Zjištění | Zdroj |
|---|---|
| Odlišný rys (barva, velikost, pohyb) „vyskočí“ preattentivně; kombinace rysů už se hledá postupně. | [P\*] Treisman & Gelade 1980; Healey & Enns, *IEEE TVCG* 2012 |
| Pohyb v periferii se zachytí nejlépe, ale nejvíc ruší. | [P\*] Bartram, Ware, Calvert, *IJHCS* 2003 |
| Změnová slepota: změnu během přechodu nebo mimo pozornost přehlédneme. **Bublina, která zmizí, když se uživatel nedívá, neexistovala.** | [P\*] Simons & Rensink, *TICS* 2005 |
| Phosphor: změna hned + krátký dosvit, který ji vysvětlí; stejně dobré nebo lepší než animace a nenutí čekat. | [P] Baudisch et al., UIST 2006 |
| Calm technology: informace žije na periferii a do středu pozornosti jde, jen když vyžaduje akci. | [P] Weiser & Brown 1995/1996, calmtech.com |
| Ambientní displeje: čtyři osy (kapacita informace, úroveň notifikace od ignorovatelné po akci, věrnost reprezentace, estetika). | [P\*] Pousman & Stasko, AVI 2006; Mankoff et al., CHI 2003 |
| Bret Victor, *Magic Ink*: většina softwaru je informační, interakce je „kletba“; software má kontext odvodit z prostředí a historie. | [P] worrydream.com/MagicInk (2006) |
| Wattenberger: prázdné textové pole nic nenabízí, kontext patří do rozhraní, ne do promptu. | [P] wattenberger.com/thoughts/boo-chatbots |
| Appleton: „daemoni“, podněty v pozadí, které **vyblednou, když je člověk ignoruje**. | [P] maggieappleton.com/lm-sketchbook |
| Google Generative UI (11/2025): model píše rozhraní na dotaz, hodnoceno jen o málo hůř než weby expertů; slabiny latence a nepřesnosti. Vercel AI SDK: model vybírá z bezpečné sady komponent. | [P] research.google/blog/generative-ui… (18. 11. 2025); ai-sdk.dev |
| Malleable software: úprava s pozvolným sklonem od uživatele k tvůrci. | [P] Litt et al., Ink & Switch (6/2025) |

### 2.4 Hlas a průběžný výsledek

| Zjištění | Zdroj |
|---|---|
| Všechna streaming STT rozlišují **měnitelný ocas a neměnný finalizovaný prefix**: Soniox `is_final` („nikdy se nezmění“), Apple SpeechAnalyzer volatile × finalized, ElevenLabs partial × committed, Deepgram `is_final` / `speech_final`, Google `stability`, Azure `StablePartialResultThreshold`. AssemblyAI vrací rovnou immutable přepisy. | [P] docs.soniox.com; developer.apple.com/videos/play/wwdc2025/277; developers.deepgram.com; learn.microsoft.com (vše přístup 31. 10. 2026) |
| Čeština ve streamingu: **Deepgram Nova-3** (přidána 11/2025, vylepšena 8/2026), **Soniox**, **Azure cs-CZ**, Google Chirp 3 jen preview. Bez češtiny: Deepgram Flux Multilingual (4/2026), AssemblyAI multilingual streaming, Apple SpeechTranscriber. OpenAI `languages` češtinu výslovně neuvádí. | [P] developers.deepgram.com/changelog/2026/8/27; businesswire.com (29. 4. 2026); docs.cloud.google.com chirp_3 |
| OpenAI realtime guide výslovně radí naplánovat, jak UI reviduje partial text — delty nejsou zaručeně append-only. | [P] developers.openai.com/api/docs/guides/realtime-transcription |
| Google Live Transcribe: barvení podle jistoty testovali a **zavrhli** (rozptylovalo); ponechali jen stav „čerstvý text“. | [P] research.google/blog/real-time-continuous-transcription-with-live-transcribe (4. 2. 2019) |
| Neslyšící uživatelé po vyzkoušení preferovali titulky **bez** vyznačení jistoty. | [S] Berke et al., ASSETS 2017 |
| Revize partials ruší a frustrují; zlepšení kvality může snížit stabilitu. Přeřazení hypotéz ve prospěch zobrazeného prefixu zhruba poloviční flicker. | [P] Shangguan et al., Interspeech 2020 (arXiv 2006.01416); [S] SLT 2022 |
| Oprava přemluvením je méně přesná a pomalejší než oprava dotykem/výběrem; zkušení uživatelé přecházejí na nejpřesnější modalitu. | [P] Suhm, Myers, Waibel, *TOCHI* 8(1) 2001 |
| Hlasoví asistenti: přehnaná očekávání, chybí zpětná vazba o schopnostech, po neúspěchu lidé přestanou zkoušet; drží se jednoduché úkony s plnýma rukama. | [P\*] Luger & Sellen, CHI 2016; Porcheron et al., CHI 2018 |
| V průmyslovém hluku trpí hlavně diktát (WER), povely méně. | [P] MTI 2024, mdpi.com/2414-4088/8/2/8 |
| Partial JSON z LLM nelze validovat; Vercel `elementStream` emituje jen kompletní prvky; Anthropic `eager_input_streaming` dává nevalidované fragmenty. | [P] ai-sdk.dev; platform.claude.com/docs/…/fine-grained-tool-streaming |
| iOS `AudioRecordingIntent` vyžaduje Live Activity po celou dobu nahrávání; studený start mikrofonu ze zamčené obrazovky na iOS 26 hlášeně selhává. Android 14+: FGS typu `microphone`. | [P] developer.apple.com/documentation/appintents/audiorecordingintent; [S] developer.apple.com/forums/thread/836958; [P] developer.android.com |

### 2.5 Terén: palec, rukavice, slunce, auto

| Zjištění | Zdroj |
|---|---|
| Minimum: Apple 44 pt (~7,3 mm), Material 48 dp (~7,6 mm), WCAG 2.2 AA 24 px, AAA 44 px. | [P\*] Apple HIG; m3.material.io; w3.org/WAI/WCAG22 |
| Palec jednou rukou: 9,2 mm pro jednotlivé cíle, 9,6 mm sekvenčně; nad tím se chybovost už výrazně nesnižuje. | [P] Parhi, Karlson, Bederson, MobileHCI 2006, doi:10.1145/1152215.1152260 |
| 49 % lidí drží telefon v jedné ruce, úchop často mění; přesnost nejlepší uprostřed obrazovky, méně časté funkce do rohů. | [P] Hoober, uxmatters.com (2013, 2017) |
| Rukavice: první dotyk méně přesný; větší a oddělené cíle omylné aktivace odstranily (n = 6). Průmyslové „15 mm / 25 mm kritické“ jen z blogu. Velká studie rukavic × kapacitní displej **nenalezena**. | [P] HCII 2016, doi:10.1007/978-3-319-40406-6_7; [S/N] |
| Samsung: v rukavicích je třeba držet prst déle; iPhone režim pro rukavice nemá. | [P] samsung.com support; [N] |
| Tmavý text na světlém pozadí čitelnější; na jasném světle se rozdíl zmenšuje. NN/g: světlý režim pro normální zrak obecně lépe. Výkon čtení roste s jasem displeje. | [P] Dobres et al., *Applied Ergonomics* 2017; [P\*] Piepenbrock et al., *Ergonomics* 2014; [P] nngroup.com/articles/dark-mode (2020) |
| Situační postižení: chlad zhoršuje jemnou motoriku na telefonu; nesení předmětů snižuje přesnost jednou rukou. | [P] Wobbrock 2019 (SIID); Sarsenbayeva et al., UbiComp 2016; [P\*] Ng, Brewster, Williamson, CHI 2014 |
| Auto: § 7 odst. 1 písm. c) z. 361/2000 Sb. zakazuje držet telefon; NHTSA pohled ≤ 2 s, úloha ≤ 12 s (dobrovolné). CarPlay komunikační aplikace jen šablony + SiriKit/CallKit; Android Auto jen krátké zprávy. | [P\*] zakonyprolidi.cz/cs/2000-361; 78 FR 24817 (2013); [P] Apple CarPlay App Programming Guide; developer.android.com/docs/quality-guidelines/car-app-quality |
| NN/g senioři (65–89): posuvníky a rozbalovací seznamy dělají potíže. Náš řemeslník je 40–65, tedy jen přiblížení. | [P] nngroup.com/reports/senior-citizens-on-the-web |

### 2.6 Důvěra v automatizaci

| Zjištění | Zdroj |
|---|---|
| Důvěra má být kalibrovaná (odpovídat spolehlivosti); systém má ukazovat výkon, postup a účel. Misuse (přílišné spoléhání) × disuse (odmítání). | [P\*] Lee & See, *Human Factors* 2004; Parasuraman & Riley, *Human Factors* 1997 |
| Algorithm aversion: po viděné chybě lidé algoritmus přestanou používat. **Když ho mohou trochu upravit, nedokonalý algoritmus přijmou.** | [P\*] Dietvorst et al., *JEP:G* 2015; [P] Dietvorst et al., *Management Science* 64(3) 2018 |
| Zobrazení jistoty kalibraci pomáhá; lokální vysvětlení ne. | [P] Zhang, Liao, Bellamy, FAT\* 2020 (arXiv 2001.02114) |
| Jméno a hlas zvyšují důvěru: autonomní auto „Iris“ dostalo víc důvěry a méně viny po nehodě. | [P\*] Waytz, Heafner, Epley, *JESP* 52 (2014) |
| Uncanny valley se projevila v sympatii i v důvěře (investiční hra) na 80 tvářích robotů. | [P\*] Mathur & Reichling, *Cognition* 146 (2016) |
| Lidé na počítače automaticky uplatňují sociální pravidla (zdvořilost, reciprocitu). | [P\*] Reeves & Nass 1996; Nass & Moon, *J. Soc. Issues* 2000 |
| Vyšší denní používání chatbota souviselo s osamělostí a emoční závislostí (4týdenní RCT). | [P, preprint] Fang et al. 2025, MIT Media Lab / OpenAI, arXiv |

---

## 3. Dvanáct zásad plochy pozornosti

Každá zásada je odvozená z výzkumu výše a platí pro všechny varianty v sekci 4.

| # | Zásada | Opora |
|---|---|---|
| Z1 | **Plocha je informační grafika, ne aplikace.** Výchozí stav se čte bez ťuknutí; každé ťuknutí je výjimka. | Victor 2006; Weiser & Brown |
| Z2 | **Pevná kostra, jedna proměnlivá zóna.** Mikrofon, proužek dne a gesto dolů se nikdy nehýbou. Mění se jen bubliny. | Scarr 2011–2013; Findlater 2004; Gajos 2006 |
| Z3 | **Člověk má na ploše stálé místo.** Neskáče podle priority; priorita se vyjadřuje jinou osou (velikost, vzdálenost, sytost). | Robertson 1998; Mitchell & Shneiderman 1989 |
| Z4 | **Každá bublina je oznámení, otázka, nebo schválení.** Nic jiného na plochu nepatří. Prázdná plocha = Bára nic nepotřebuje. | LangChain 2025; Horvitz 1999; vize 4.2 |
| Z5 | **Úroveň vyrušení podle typu.** Schválení > otázka > oznámení ve velikosti, sytosti a haptice. Pohyb jen pro to, co nesnese odklad. | Pousman & Stasko 2006; Bartram 2003; Healey & Enns 2012 |
| Z6 | **Bublina neodchází potichu.** Po rozhodnutí sklouzne do proužku dne a zanechá stopu („Novák · faktura odeslána · 14:02“). | Simons & Rensink 2005; Baudisch 2006 |
| Z7 | **Každé tvrzení v bublině má původ a AI text je označený.** | Ústava 6; Apple iOS 26; PAIR |
| Z8 | **Potvrzení podle vratnosti × dopadu.** Vratné s viditelným „zpět“; vůči zákazníkovi, peníze a doklady vždy náhled + potvrzení. Bránu vynucuje kód. | Smashing 2026; ChatGPT agent card; HAX G8, G9 |
| Z9 | **Adaptovatelné, ne adaptivní.** Rozložení mění jen Franta větou; Bára navrhuje bublinou. Výjimka: jen pořadí *uvnitř* bubliny. | Findlater 2004; Dietvorst 2018; vize 5.7 |
| Z10 | **Lidé z vlastních dat.** Plochu skládáme z výlohy, hovorů, mailu parťáka a Frantova hlasu, ne z cizích API. Local-first cache, protože na stavbě není signál. | People Hub 2015; Kleppmann 2019 |
| Z11 | **Čas je proud i do budoucna.** Proužek dne nese minulé stopy i budoucí závazky s osobními orientačními body („u Nováků“). | Freeman & Gelernter 1996; Ringel 2003 |
| Z12 | **Nikdy netřídit, vždy se zeptat.** Šuplík je dotaz, odpověď je epizoda (kdo, kde, kdy), ne výpis. | Whittaker 2011; Teevan 2004, 2007; Tulving 2002 |

---

## 4. Čtyři varianty hlavní obrazovky

Všechny čtyři sdílejí kostru ze zásady Z2: **mikrofon dole uprostřed** (zóna palce, Hoober), **proužek dne** nad ním, **tah dolů** pro paměť. Liší se jen proměnlivou zónou. Proto je jde testovat proti sobě na stejných datech a vyměnit bez zásahu do čehokoli pod nimi (vize 5.1).

Žádná varianta nekopíruje existující produkt: dashboard (Jobber, Housecall Pro) ani AI chat v inboxu (Housecall Pro AI Team, Jobber AI) jsme vyřadili předem (sekce 8).

### 4.A Orbit (kruhy, které respektují prostorovou paměť)

```
   čtvrtek · Bára potřebuje 2 věci
                 ·
        Dvořák ○           ○ Svoboda
                 ·
           ◉ Horáková
          „čt 14:00?“     ◉ Novák
               ( 🎙 Bára )  „faktura
                            odeslat?“
     Kučerová ○
                 ·          ○ Malý
   ── dnes ── 8:00 Svoboda · 14:00 Horáková ──
                (  drž a mluv  )
```

**Co to je.** Uprostřed je Bára (zároveň mikrofon nebo jeho zrcadlo). Lidé kolem ní obíhají. **Úhel je stálý**: Novák má od první poptávky své místo „na dvou hodinách“ a nikdy se nepřesune. **Mění se jen vzdálenost od středu**: kdo od Franty něco potřebuje, přiblíží se k Báře a zvětší se. Kdo nic nepotřebuje, odpluje k okraji a zmenší se. Prstenec kolem tváře ukazuje fázi epizody (poptávka → termín → práce → doklad → zaplaceno).

**Proč je to vizionářské a ne kopie.** Honeycomb watchOS ani pie menu nemají dvě osy oddělené podle významu. Tady **úhel = identita** (prostorová paměť) a **poloměr = pozornost** (preattentivní velikost). Plocha se „mění“, aniž by se cokoli přeskupilo.

**Opora.**
- Stálý úhel: prostorová paměť a cena přeskupování (Robertson 1998; Scarr 2011–2013; Mitchell & Shneiderman 1989).
- Poloměr a velikost jako jediná proměnná: velikost je preattentivní rys, jedna proměnná = paralelní vyhledání (Treisman 1980; Healey & Enns 2012).
- Tváře: FFA, picture superiority (Kanwisher 1997; Shepard 1967).
- Střed s Bárou: jméno a „přítomnost“ zvyšují důvěru (Waytz 2014), ale bez lidské tváře, aby nevznikla uncanny valley (Mathur & Reichling 2016).

**Výhody.** Nejsilnější „wow“ pro distribuci (vize 9: „řemeslník kolegovi, deset sekund“). Čte se na jeden pohled a z periferie (Weiser). Prázdný stav je přirozený: všichni na okraji, Bára sama uprostřed.

**Rizika.**
- **Radiální výhoda nemá oporu u proměnlivé sady** (Callahan 1988 platí pro pevné směry) a Apple od honeycombu ustoupil. Orbit sází na to, že stálý úhel tuto podmínku splní; to je hypotéza [N].
- Texty bublin se v kruhu špatně skládají; na úzkém telefonu se vejde ~2 velké bubliny.
- Nové osoby: kam přidat člověka, aby nepřekryl jiného? Volné úhly dojdou kolem 8–10 lidí.
- Palec dosáhne na horní polovinu kruhu hůř (Hoober).

**Varianty uvnitř A.**
- **A1 Bára uprostřed jako mikrofon.** Drž-a-mluv je přímo na ní. Riziko: tlačítko v horní polovině displeje mimo zónu palce.
- **A2 Bára uprostřed jen jako „slunce“, mikrofon dole.** Bezpečnější ergonomicky.
- **A3 Půlorbit.** Lidé na oblouku nad mikrofonem (jako duha), všechny v dosahu palce. Méně „wow“, víc ergonomie.

**Jak testovat ve fázi 0.** Úkol „najdi Nováka“ a za týden znovu bez nápovědy „kde má Novák místo?“ (test prostorové paměti). Měřit čas a chyby proti B. Úkol „co po tobě Bára chce?“ za 5 s. Měřit dosah palce v A1/A3 jednou rukou v rukavici.

### 4.B Lidé s bublinami (svislý stůl)

```
   čtvrtek · Bára potřebuje 2 věci

   ┌───────────────────────────────┐
   │ (HO) Horáková   ●●●○○ termín  │
   │      „čt 14:00, beru?“        │
   │      [ ano ]     [ jinak ]    │
   ├───────────────────────────────┤
   │ (NO) Novák      ●●●●○ doklad  │
   │      „faktura 2 375, odeslat?“│
   │      [ odeslat ] [ ukázat ]   │
   └───────────────────────────────┘
     Dvořák · Svoboda · Kučerová · Malý   ← klidní, jedna řádka

   ── dnes ── 8:00 Svoboda · 14:00 Horáková ──
                (  drž a mluv  )
```

**Co to je.** Svislý seznam *lidí*, ne dokumentů. Nahoře jen ti, kdo něco potřebují, s bublinou a dvěma tlačítky přímo v řádku. Pod nimi jedna řádka „klidných“ jmen. Pořadí je stálé podle data, kdy člověk přišel na plochu, ne podle priority (Z3); priorita se ukazuje jen tím, zda má bublinu.

**Proč není kopie.** Jobber i Housecall Pro řadí to-do podle *typu dokumentu* (nabídky, faktury). Nikdo neseskupuje podle člověka (sekce 8). Výsledek je navíc „konečný“: pod bublinami nic není.

**Opora.** NN/g: svislý seznam s pevnou pozicí údajů je pro porovnávání nejrychlejší. ContactMap (Whittaker 2004): lidé jako jednotka. Jobber Receptionist: stav „potřebuje akci / ke kontrole / vyřízeno“ u každé AI interakce. Split menu (Sears & Shneiderman 1994): nahoře kopie toho, co potřebuje pozornost, ostatní zůstává.

**Výhody.** Nejnižší riziko, nejvíc textu na bublinu, celé v dosahu palce, funguje i při 15 lidech. Je to záložní řešení z vize 10 („kruhy → seznam lidí s bublinami“).

**Rizika.** Snadno zdegeneruje v inbox a s ním v pocit „seznamu úkolů“. Méně distribuční „wow“. Menší role tváří.

**Varianty uvnitř B.**
- **B1 Pevné pořadí podle příchodu** (doporučeno, Z3).
- **B2 Pořadí podle času termínu** (kdo je dřív na řadě). Smysluplné pro řemeslníka, ale přeskupuje se.
- **B3 Pořadí podle naléhavosti.** Přirozené, ale porušuje prostorovou stabilitu; testovat jen jako kontrolu.

**Jak testovat.** Stejné úkoly jako A. Navíc podíl rozhodnutí přímo z řádku bez otevření vlákna (vize 12: > 50 %).

### 4.C Jedna věc (fronta rozhodnutí s koncem)

```
   čtvrtek · 1 ze 2

        (HO)
      Horáková
   „Chce čtvrtek 14:00.
    Kalendář je volný,
    10 min od Dvořáků.“
     původ: hovor 9:32

   ┌─────────────┐ ┌─────────────┐
   │    BERU     │ │   JINAK…    │
   └─────────────┘ └─────────────┘
         ← později        zahodit →

   ── dnes ── 8:00 Svoboda · 14:00 Horáková ──
                (  drž a mluv  )
```

Po poslední kartě:

```
          Všechno vyřízeno.
   Dnes jsem za tebe udělala 7 věcí. ▸
   Ozvu se v 18:10 s uzávěrkou.
```

**Co to je.** Na ploše je vždy **jen jedno rozhodnutí**, přes celou šířku, s obřími tlačítky. Lidé jsou vidět jen v kontextu karty a v proužku dne. Po poslední kartě plocha řekne, že je hotovo, co Bára vyřídila sama a kdy se ozve. Plochu lidí si Franta otevře tahem nahoru, jako výjimku.

**Proč není kopie.** HEY „Focus & Reply“ a Linear Triage jsou fronty pro kancelář s klávesnicí. Tady je fronta pro rukavice a semafor: jedna věc, dvě tlačítka, konec.

**Opora.**
- Pracovní paměť 3–5 celků (Cowan 2001): jedna věc nezatěžuje.
- Rukavice a palec: největší možné cíle (Parhi 2006; HCII 2016).
- Uzavření a dobrý konec: peak-end (Kahneman 1993; Redelmeier 2003); konkrétní plán pro nedokončené věci uvolní hlavu (Masicampo & Baumeister 2011).
- Labor illusion: „udělala jsem 7 věcí“ zvyšuje vnímanou hodnotu (Buell & Norton 2011).
- Krátká vyrušení v předělu úkolu (Adamczyk & Bailey 2004): na semaforu nebo na žebříku je čas na jednu věc, ne na plochu.

**Výhody.** Nejrychlejší rozhodnutí, nejlepší pro auto a rukavice. Nejčistší naplnění ústavy 3. Přirozeně měří „podíl rozhodnutí bez otevření vlákna“.

**Rizika.**
- Franta ztratí přehled „s kým mám co rozdělané“; to musí nést proužek dne nebo tah nahoru.
- Pořadí fronty volí Bára, takže ukazuje rozhodnutí, ne lidi. Jde to proti 5.1 („lidé, ne databáze“), pokud karta není jasně o člověku.
- Fronta svádí k mačkání „beru“ bez čtení: automation bias (Goddard 2012). Pojistka: u peněz a dokladů jiný tvar tlačítka a náhled (Z8).

**Varianty uvnitř C.**
- **C1 Swipe** (vpravo ano, vlevo později). Rychlé, ale v rukavicích a jednou rukou je swipe méně spolehlivý a skrytý (NN/g senioři; rukavice). Jen jako zkratka, nikdy jediná cesta.
- **C2 Jen tlačítka** (doporučeno pro pilot).
- **C3 Hlasová fronta.** Bára kartu přečte („Horáková chce čtvrtek ve dvě, beru?“) a Franta odpoví „beru“. Pro auto přes CarPlay/Android Auto šablony (sekce 5.6).

**Jak testovat.** Čas na rozhodnutí, chyby v rukavicích, test porozumění: po 3 kartách „co jsi právě schválil?“ (měří, zda nevzniká slepé mačkání).

### 4.D Řeka dne (čas jako hlavní osa)

```
   ┌ včera ─────────── TEĎ 11:40 ─────────── zítra ┐
   │  ✓Malý   ✓Kubát │ ◉ Svoboda    ◉Horáková  ○Kučerová
   │  zaplaceno       │ „sifon +1 200?“ 14:00     út 9:00
   │                  │                „čt 14:00?“ „beru?“
   └──────────────────┴─────────────────────────────────┘
          ↑ minulé stopy       ↑ teď   → budoucí závazky

        Novák · „faktura hotová, odeslat?“  (bez času)

                (  drž a mluv  )
```

**Co to je.** Proužek dne z vize 5.4 se zvětší na celou plochu. Svislá čára „teď“ stojí na místě a čas teče pod ní. Lidé jsou tam, kam patří časem: kdo je dnes na programu, kdo čeká na termín. Bubliny visí u lidí v čase. Co čas nemá (faktura k odeslání), plave nad řekou. Vlevo jsou stopy vyřízeného, vpravo budoucí závazky.

**Proč je to vizionářské.** Lifestreams a TimeScape byly desktopové a pro dokumenty. Tady je čas osou pro *lidi a rozhodnutí* a budoucnost je součástí proudu (Freeman & Gelernter 1996). Paměť (táhni doleva → archiv) je stejná osa.

**Opora.** Lifestreams (1996), Time-Machine computing (Rekimoto 1999), orientační body v čase (Ringel 2003), epizodická paměť kdy/kde/s kým (Tulving 2002), Sellen & Whittaker 2010 (paměť hlavně pro úmysly, „co jsem slíbil“). Řemeslníkův den je **trasa**, ne seznam (vize 5.4; KALKULite také staví na trase).

**Výhody.** Nejlépe odpovídá tomu, jak řemeslník myslí („dopoledne Svoboda, odpoledne Horáková“). Plynule navazuje na archiv. Stopy vyřízeného jsou vidět, takže Bářina práce je vidět (labor illusion).

**Rizika.** Na šířku telefonu se vejdou ~3 časové sloty; posouvání je skrytá interakce. Věci bez času (faktury, dluhy) do řeky nepasují. Nejvyšší složitost vývoje.

**Varianty uvnitř D.**
- **D1 Vodorovná řeka** (vize 5.4).
- **D2 Svislá řeka**, „teď“ nahoře, dolů budoucnost. Víc místa pro text, přirozený scroll palcem.
- **D3 Řeka jen jako spodní třetina**, nahoře A nebo B. To je vlastně vize 5.1 + 5.4; doporučujeme jako výchozí kombinaci.

**Jak testovat.** Úkol „kdy jsi byl u Malého?“ a „kdo je na řadě po obědě?“. Porovnat s proužkem v A/B.

### 4.E Srovnání

| | A Orbit | B Lidé s bublinami | C Jedna věc | D Řeka dne |
|---|---|---|---|---|
| Opora ve výzkumu | střední (tváře, prostor; radiální rozložení slabé) | vysoká (seznam, stabilita) | vysoká (paměť, peak-end, palec) | střední (čas, epizody; mobil neověřen) |
| Lidé jako jednotka | ano, silně | ano | slabě (jen v kartě) | ano, v čase |
| Rukavice / jedna ruka | slabší (horní polovina) | dobré | nejlepší | slabší (posouvání) |
| Distribuční „wow“ | nejvyšší | nízké | střední | vysoké |
| Riziko vývoje do 1. 4. 2027 | vysoké | nízké | nízké | nejvyšší |
| Prázdný stav | Bára sama ve středu | „Všechno vyřízeno“ | „Všechno vyřízeno“ + účtenka | prázdná řeka s plánem |
| Náhrada při selhání | → B | – | → B | → proužek v B |

**Doporučení pro test:** A, B a C jako tři plnohodnotné varianty; D jako varianta D3 (spodní třetina) uvnitř všech tří. Pravděpodobný vítěz podle výzkumu je **hybrid: B nebo A pro přehled lidí + režim C pro „rychlé vyřízení“ z notifikace a v autě**. Rozhodnou data z fáze 0 (sekce 9).

---

## 5. Prvky napříč variantami

Každý prvek má dvě až čtyři varianty, oporu a doporučení k testu.

### 5.1 Tváře, iniciály, nebo místo?

Řemeslník si zákazníka často pamatuje podle **místa a práce** („ta koupelna v Dejvicích“), ne podle tváře. Epizodická paměť ukládá co, kde, kdy a s kým (Tulving 2002) a vybavení funguje, když vodítko odpovídá kontextu. Fotky zákazníků navíc v datech nemáme (Z10) a brát je z kontaktů je soukromé (vize 3.1, „do soukromí nelezeme“).

| Varianta | Popis | Opora | Riziko |
|---|---|---|---|
| **T1 Iniciály v barevném kruhu** | „HO“ s barvou odvozenou ze jména | rychlé, bez dat, bez soukromí | dvě „NO“ (Novák, Nováková) se pletou; barva sama nenese význam (WCAG: nikdy jen barvou) |
| **T2 Fotka z kontaktů telefonu** | jen když ji Franta v kontaktech má | rozpoznání tváří (Kanwisher, Moret-Tatay) | většina kontaktů fotku nemá; míchá soukromé a pracovní; reakce na „tváře zákazníků“ je otevřená otázka fáze 0 (vize 11) |
| **T3 Fotka práce nebo místa** | první fotka z epizody (rozbitý sifon, podlaha), jinak mapová dlaždice ulice | picture superiority (Shepard 1967); epizodická paměť „kde“ (Tulving); Dumais 2003 | fotka práce se mění s epizodou; mapová dlaždice je obecná |
| **T4 Kombinace** | iniciály velké, malý kulatý výřez fotky práce v rohu | obojí | vizuální šum na malé ploše |

**Doporučení:** T1 jako výchozí (vždy funguje) a T3 jako varianta k testu. **T3 je náš vizionářský tip:** „tvář“ vztahu je to, co jste spolu dělali. T2 jen ukázat a zeptat se („Chtěl bys tu vidět fotky lidí?“), protože ověřit tuto reakci je výslovný úkol fáze 0.

### 5.2 Shlukování nad osm lidí

Vize počítá „nejvýš kolem osmi rozdělaných“. Pracovní paměť drží 3–5 celků (Cowan 2001), nejbližší sociální vrstva je ~5 (Zhou 2005, [!] široký interval). Velké tváře proto dáme jen ~5 lidem s bublinou.

| Varianta | Popis | Opora | Riziko |
|---|---|---|---|
| **S1 Dva prstence / dvě vrstvy** | vnitřní: kdo něco potřebuje (max 5); vnější: klidní, malí, bez textu | Cowan; Dunbar vrstvy | vnější vrstva se při 15 lidech přeplní |
| **S2 Shluk podle fáze** | „3 čekají na platbu“ jako jeden kruh se třemi iniciálami | Gestalt: společná oblast, podobnost (Wagemans 2012) | skrývá lidi za kategorií, „databáze“ se vrací |
| **S3 Shluk podle místa** | „Dejvice · 3“, užitečné pro trasu | epizodická paměť „kde“; řemeslník myslí trasou | jen když máme adresy |
| **S4 Hromádka „ostatní · 6“** | klidní lidé jako jedna hromádka, rozbalí se ťuknutím | split menu; Mankoff (snadný přechod k detailu) | ztrácí se jejich stálé místo |

**Doporučení:** S1 jako základ (shoduje se s A i B). Nad ~12 lidí v klidu S4. **Kdo má bublinu, se nikdy neshlukuje.** S2 testovat jen pro „Kdo mi dluží“ (připnutá věta, vize 3.4), kde je skupina přímo dotaz.

### 5.3 Bublina rozhodnutí

Anatomie (pro všechny typy):

```
  [typ]  Horáková · „Chce čtvrtek 14:00, beru?“
         původ: hovor 9:32 · kalendář volný       ← Z7
         [ BERU ]   [ JINAK… ]        ⋯ později
```

| Typ (Z4) | Příklad | Tvar | Haptika [N] | Smí vyblednout? |
|---|---|---|---|---|
| **Schválení** | „Faktura 2 375 Kč, odeslat?“ | plná, akcentová, náhled dokladu | dvojité ťuknutí | nikdy |
| **Otázka** | „Novák zaplatil? [ano] [ne, připomeň]“ | obrysová | jedno ťuknutí | ne; po 3 dnech jde do večerní uzávěrky |
| **Oznámení** | „Horáková zaplatila, poděkovala jsem.“ | jen text, bez tlačítek | žádná | ano, po přečtení sklouzne do proužku (Z6) |

**Varianty umístění bubliny.**
- **U1 U člověka** (vize 5.1). Silná vazba na osobu, v orbitu málo místa.
- **U2 Pod plochou lidí, s tváří v bublině.** Víc místa, vazba přes tvář.
- **U3 Jen jedna rozbalená**, ostatní jako tečka u tváře. Kombinace A + C.

**Tlačítka.** Dvě primární („beru“, „jinak…“) a třetí skryté „později“. „Jinak…“ otevře hlas: Franta řekne, co chce jinak (Dietvorst 2018: možnost upravit zvyšuje přijetí). „Později“ funguje jako snooze, který se zruší při nové aktivitě zákazníka (Linear).

**Vyblednutí (daemon, Appleton).** Oznámení, která Franta ignoruje, vyblednou a přesunou se do uzávěrky. Peníze a zákazníci nikdy nevyblednou potichu (ústava 7). Tento rozdíl je pojistka proti tomu, aby se z „klidu“ stalo „ztratilo se“.

### 5.4 Vlákno s epizodami

Ťuknutí na člověka otevře celý vztah (vize 3.2, 5.2). Výzkum říká: lidé hledají „orienteeringem“ přes kontext (Teevan 2004), pamatují si kdy a s kým (Dumais 2003) a hlavní funkce paměti je připomínání úmyslů (Sellen & Whittaker 2010).

| Varianta | Popis | Opora | Riziko |
|---|---|---|---|
| **V1 Kapitoly** | epizody jako nadpisy („Koupelna 2026“, „WC 2027“), starší sbalené, aktuální rozbalená | orienteering; Tulving | dlouhé vlákno při mnoha drobných epizodách |
| **V2 „Teď“ nahoře** | nahoře co je otevřené (slíbeno, čeká, dluží), pod tím rozhovor | Sellen & Whittaker: úmysly první | dvě místa, kde něco hledat |
| **V3 Osa s pečetěmi** | rozhovor + doklady jako výrazné pečeti na ose (vize 3.4), ťuk na pečeť = doklad | landmarks (Ringel 2003); pečeť jako orientační bod | vizuálně těžší |

**Doporučení:** V2 + V1: nahoře „co mezi námi visí“ (max 3 řádky), pod tím rozhovor po kapitolách, doklady jako pečeti (V3 prvek). Zprávy parťáka v rozhovoru vždy označené jako AI (Z7). Nahoře přepínač „mluvím jen já“ (vize 3.2).

### 5.5 Šuplík jako „zeptej se paměti“

| Varianta | Popis | Opora | Riziko |
|---|---|---|---|
| **P1 Tah dolů, jedno pole a mikrofon** (vize 3.4) | odpověď = karty skutečných záznamů + jedna citující věta | Whittaker 2011 (hledání > třídění); Teevan 2007 (~40 % hledání je opětovné) | prázdné pole nic nenabízí (Wattenberger) |
| **P2 Pole s návrhy z kontextu** | pod polem 3 věty podle situace („Kdo mi dluží“, „Co jsem slíbil Horákové“, „Kde jsem byl v září“) | Wattenberger; HAX G1 (ukaž, co systém umí); Luger & Sellen (chybí zpětná vazba o schopnostech) | návrhy se mění, ale jsou kopie, ne přesuny (Gajos 2006) |
| **P3 Odpověď jako epizoda, ne výpis** | „U Dvořáků jsi byl 12. 9. (fotky, 6 h), faktura 8 400, zaplaceno 20. 9.“ s odkazy | Tulving; Sellen & Whittaker | složitější sestavení dotazu |
| **P4 Uložené věty jako připínáčky** | „ulož si to“ připne otázku na plochu (vize 3.4) | adaptovatelné rozhraní (Findlater 2004); malleable software | připínáčky zaplní plochu; strop 2 |

**Doporučení:** P1 + P2 + P3, P4 se stropem dva. Odpověď vždy končí řádkem „našla jsem 3 záznamy“ s trvalou adresou: model sestavuje dotaz, nevyrábí odpověď (vize 3.4, ústava 5 a 6). Sem patří i „Jak to dělám já“ (pravidla) a deník.

### 5.6 Mluvení s Bárou: hlas, text a krystalizace

**Kde Bára „je“.** Bez chatovací obrazovky (vize 5.6, Q21). Varianty:

| Varianta | Popis | Opora | Riziko |
|---|---|---|---|
| **B-1 Bára jako střed orbitu** | jméno, jemná pulzující značka, žádná tvář | Waytz 2014 (jméno → důvěra); Mathur & Reichling (tvář → uncanny) | jen ve variantě A |
| **B-2 Bára jako podpis** | každá bublina končí „— Bára“; mluví jen v bublinách a v odpovědích | CASA (Nass): stačí jméno a role | slabší „přítomnost“ |
| **B-3 Bára jako hlas** | ranní a večerní souhrn hlasem, v autě | Porcheron 2018; Luger & Sellen (hlas při plných rukou) | hlas na veřejnosti trapný (vize 7) |

Všechny tři sdílí pravidla: Bára je vůči Frantovi AI s rolí (asistentka), ne kamarádka. Nepředstírá emoce („bude mi smutno“). Výzkum spojuje intenzivní citový vztah k chatbotu s osamělostí a závislostí (Fang 2025) a AI Act čl. 5 zakazuje manipulativní techniky.

**Drž a mluv.**

| Varianta | Opora | Riziko |
|---|---|---|
| **H1 Drž a mluv** (vize) | přesný konec = vynucená finalizace (Soniox `finalize`, Flux `ForceEndTurn`, OpenAI commit); žádné spoléhání na VAD při pauzách „baterie… čtrnáct set“ | držet palcem v rukavici 10 s je únavné |
| **H2 Ťukni-start / ťukni-stop** | Wispr Flow nabízí obojí (hold + double-tap lock) | konec záleží na druhém ťuknutí |
| **H3 Drž, a pro dlouhé „zamkni“ posunem nahoru** | kombinace H1 a H2 | skryté gesto |

**Doporučení:** H1 jako výchozí a H3 pro dlouhé diktáty. Mikrofon ≥ 72 pt, dole uprostřed.

**Krystalizace: pravidla z výzkumu.**
1. **Dvě vrstvy:** šedý kandidát z partials a ztuhlý slot až z finálního textu. Mapuje se 1 : 1 na `is_final` / finalized ve všech STT (sekce 2.4).
2. **Ztuhnutí na puštění tlačítka**, ne na pauze. Pauzy v řeči rozbijí VAD.
3. **Žádné procentní jistoty ani barvy po slovech** (Live Transcribe, Berke 2017). Jen binární stav kandidát × ztuhlý. Výjimka: jeden zvýrazněný slot, kde je nejednoznačná entita („Horáková: Jana, nebo Marie?“).
4. **Proti blikání** neměnit slot při každé hypotéze, ale až když se po parsování změní *hodnota*. U čísel čekat na final („čtrnáct“ → „čtrnáct set“).
5. **Oprava dotykem, ne přemluvením** (Suhm 2001): ťuk na slot → 2–3 alternativy (N-best, PAIR). Hlasová oprava („teda dvě hodiny“) jako druhá cesta (vize 5.3).
6. **Partial JSON z modelu se nezobrazuje.** Sloty z kompletních prvků (Vercel `elementStream`), deterministické výpočty (celkem, DPH) až z ztuhlých slotů (ústava 5).
7. **Čeština:** streaming jen Deepgram Nova-3, Soniox, Azure; jména zákazníků přes bias slovník (`contextualStrings`, keyterms). Spike fáze 0 (vize 11) musí změřit WER a latenci v hluku brusky.

**Varianty vizualizace krystalizace.**
- **K1 Sloty jako řádky dokladu** (kdo, co, kolik, celkem). Rovnou vypadá jako faktura.
- **K2 Sloty jako „kostky“, které padají do dokladu.** Víc „wow“, ale pohyb ruší (Bartram 2003).
- **K3 Přepis + sloty vedle sebe.** Transparentní, ale dvojnásobek textu.

Doporučení: K1, přepis malým písmem pod ním (ověření původu).

**Text.** Stejné pole jako paměť (P1) slouží i pro větu Báře, když mluvit nejde (vize 5.6). Odpověď Báry jsou karty, ne bubliny chatu.

**Auto.** Za jízdy žádná interakce s displejem (§ 7 z. 361/2000 Sb.). Jen režim C3 přes CarPlay a Android Auto šablony: Bára přečte jednu otázku, Franta odpoví hlasem. Zprávy zákazníkovi z auta jen podle scénáře (vize 3.1).

**Zamčená obrazovka.** Na iOS počítat s Live Activity při nahrávání a s tím, že studený start mikrofonu ze zamčené obrazovky nemusí projít. Action button může otevřít aplikaci. Na Androidu dlaždice v rychlém nastavení a FGS typu `microphone` (sekce 2.4). Ověřit ve spiku.

### 5.7 Prázdná obrazovka

Prázdná obrazovka je úspěch (ústava 3), ale bez vysvětlení působí jako chyba nebo výpadek. Úplné ticho zvyšuje úzkost (Fitz 2019).

| Varianta | Text | Opora |
|---|---|---|
| **E1 Klid s časem** | „Nic tě nečeká. Ozvu se v 18:10.“ | Pulse „That's all for today“; Fitz (předvídatelné dávky) |
| **E2 Klid s účtenkou** | „Dnes jsem za tebe udělala 7 věcí ▸“ (rozbalí se seznam s původem) | labor illusion (Buell & Norton 2011); peak-end |
| **E3 Klid s plánem** | „Zítra Svoboda 8:00. Vzít sifon 40.“ | implementační záměry (Gollwitzer 2006) |

**Doporučení:** E1 vždy + E2 večer + E3 po 17:00. Žádná ilustrace maskota, žádná oslava, žádné konfety (overjustification, Deci 1999).

### 5.8 Vzhled pro terén

| Prvek | Doporučení | Opora |
|---|---|---|
| Hlavní akce (mikrofon, „beru“) | **64–72 pt/dp** (≈ 10–12 mm) | Parhi 2006 (≥ 9,6 mm); rukavice HCII 2016 |
| Ostatní cíle | **≥ 56 pt** (vize 5.8), rozestup ≥ 8 dp, u nevratných ≥ 16 dp | Material; HCII 2016 |
| Spouštění | na puštění prstu; delší kontakt nesmí znamenat dlouhý stisk; dlouhý stisk nikdy pro kritické akce | Samsung (rukavice = delší kontakt) |
| Kontrast | text **≥ 7 : 1**, ikony a ovládací prvky ≥ 4,5 : 1 | WCAG 1.4.6, 1.4.11 (navýšeno pro slunce) |
| Polarita | **otázka k testu:** světlý vs. tmavý základ venku | Dobres 2017; NN/g 2020 vs. vize 5.8 |
| Písmo | základ 18 (vize), podpora Dynamic Type / font scale | NN/g senioři |
| Stav | nikdy jen barvou (prstenec fáze má i počet teček nebo text) | WCAG 1.4.1 |
| Gesta | žádné skryté gesto jako jediná cesta; swipe jen zkratka | NN/g senioři; rukavice |
| Pohyb | jediná animace: bublina po rozhodnutí sklouzne do proužku (vize 5.8 + Z6) | Phosphor; Bartram |

### 5.9 Notifikace a rytmus

Vize už má rytmus (6:40 ráno, průběžně, 18:10 uzávěrka; 17:00 a 20:00 u nepotvrzených rezervací). Výzkum ho podporuje: dávky 3× denně pomáhají, hodinové ne a úplné ticho škodí (Fitz 2019).

- **N1 Okamžitě jen časově kritické:** nová poptávka s termínem, zákazník čeká na odpověď ve scénáři mimo Bářiny možnosti. Analogie Android Live Updates (jen probíhající a časově citlivé).
- **N2 Ráno, poledne, večer:** všechno ostatní jako jeden souhrn.
- **N3 Haptický jazyk** [N, hypotéza]: schválení, otázka a oznámení mají odlišnou vibraci, takže Franta ví bez podívání, jestli je potřeba vytáhnout telefon (calm technology: periferie, neverbální kanál). Ověřit ve fázi 0, zda to rozliší v práci.
- Notifikace na zamčené obrazovce s akcemi „beru / později“ přímo z notifikace = režim C bez otevření aplikace.

---

## 6. První spuštění

Vize 7: rozhovor textem s možností hlasu, deset minut, na konci první odeslaná věc. Výzkum k tomu: aktivace v prvním týdnu předpovídá retenci ve 3. měsíci (Amplitude 2025 [S]) a retence z trialu závisí na tom, zda se používání zabydlí (Datta, Foubert, Van Heerde, *JMR* 2015 [P\*]). Mobilní aplikace kategorie Business: D1 ~25 %, D7 ~17 %, D30 ~7 % (AppsFlyer/Adjust 2025 [S]).

**Tři varianty prvního dojmu.**

| Varianta | Průběh | Opora | Riziko |
|---|---|---|---|
| **O1 Rozhovor podle vize** | ARES → obor → ceník z fotky → otázky → „Co máš rozdělaného?“ → výloha → první odeslaná věc | IKEA efekt (Norton 2012): co si Franta „postaví“ rozhovorem, si cení víc; efekt zmizí, když se to nepovede | 10 minut je dlouho, odpadnutí uprostřed |
| **O2 Plocha nejdřív** | 1. věta: „Co máš teď rozdělaného?“ → hned se objeví první lidé na ploše → ARES a ceník až potom, po bublinách | endowed progress (Nunes & Drèze 2006: 34 % vs. 19 % dokončení s předvyplněným pokrokem); time-to-value | ceník chybí v první krystalizaci |
| **O3 Ukázkový den** | 60 s video nebo hraný den s vymyšlenými lidmi, pak vlastní data | učení vzorem; nízké riziko trapnosti | ukázkové lidi pak Franta musí „vyhodit“; působí jako demo |

**Doporučení: O2.** Po první diktované větě Franta během minuty vidí na ploše své lidi a jednu Bářinu otázku. To je skutečný, ne fiktivní pokrok (endowed progress jen u reálných kroků, sekce 7.3). Kroky z O1 pak přicházejí jako bubliny ve chvíli, kdy jsou potřeba: „Kolik bereš za m² vinylu? Ať Horákové můžu říct cenu.“ Stejný princip má vize 7 pro kalendář a polohu („až parťák něco dokáže“).

Pravidla prvního spuštění:
- Žádné oprávnění před první hodnotou (vize 7; 01-konkurence anti-pattern 9).
- Pojmenování parťáka hned na začátku (vize 3.1), protože jméno zvyšuje důvěru (Waytz 2014). Výchozí bez jména.
- Text, ne hlas, s mikrofonem vedle (vize 7: mluvit poprvé je trapné).
- Měřit: čas k první odeslané věci (< 10 min, vize 12) a čas k prvním lidem na ploše (cíl < 2 min [N]).

---

## 7. Proč se Franta vrátí a proč zaplatí

Ústava říká, že prázdná obrazovka je úspěch. Cílem tedy není čas v aplikaci, ale **návrat ve správnou chvíli a ochota platit, protože to vydělává**. Pro předplatné 390–990 Kč měsíčně to znamená: Franta musí každý měsíc *vidět*, že mu parťák vydělal víc, než stojí.

### 7.1 Mechanismy návratu (smíme)

| # | Mechanismus | Jak ho použijeme | Opora |
|---|---|---|---|
| R1 | **Kotvení na existující rutinu** | Bára se ozývá v předělech, které Franta už má: ráno v kuchyni, odjezd ze stavby, večer doma. Ne v náhodných časech. | Wood & Neal 2007 (návyk spouští kontext); Judah et al. 2013; Adamczyk & Bailey 2004 |
| R2 | **Implementační záměr řečený Frantou** | Při onboardingu: „Kdy chceš dělat uzávěrku?“ → „Po poslední zakázce, v autě.“ Bára si to uloží jako pravidlo. | Gollwitzer & Sheeran 2006 (d = 0,65); SDT autonomie |
| R3 | **Uzávěrka s dobrým koncem** | Večer 3–5 karet, pak vždy „Všechno vyřízeno“. Den končí uzavřením, ne seznamem dluhů. | peak-end (Kahneman 1993; Redelmeier 2003); Masicampo & Baumeister 2011 |
| R4 | **Viditelná práce parťáka** | „Dnes jsem za tebe udělala 7 věcí“ s rozbalením a původem. Stopy v proužku dne (Z6). | labor illusion (Buell & Norton 2011); operační transparentnost (Buell, Kim, Tsay 2017) |
| R5 | **Kompetenční zpětná vazba slovy** | „Horáková zaplatila do 2 dnů, nejrychleji letos.“ Žádné body. | Deci, Koestner, Ryan 1999 (slovní zpětná vazba d = +0,33) |
| R6 | **Vlastní dílo** | „Jak to dělám já“ (pravidla, tón, ceník) roste z Frantových vět a je vidět jako jeho dílo. | IKEA efekt (Norton 2012); malleable software |
| R7 | **Vztah s pojmenovaným parťákem** | jméno, stálý tón, paměť na Frantova slova („kolínko“) | Waytz 2014; CASA (Nass & Moon 2000) |
| R8 | **Reciprocita v pořadí kroků** | Bára nejdřív něco dokáže (vyřídí poptávku), pak si řekne o kalendář nebo polohu (vize 3.3, 7). | Cialdini; Regan 1971 |
| R9 | **Zákazník jako důvod otevřít** | Návrat netáhne aplikace, ale skutečný člověk („Kučerová čeká od včera“). | Mehrotra 2016 (vztah odesílatel–příjemce určuje vnímanou důležitost) |

### 7.2 Mechanismy nákupu (smíme)

| # | Mechanismus | Jak ho použijeme | Opora |
|---|---|---|---|
| K1 | **Měsíční účtenka hodnoty** | Na konci měsíce jedna karta: „Tento měsíc: 4 poptávky vyřízené bez tebe, 3 faktury do 48 h, 1 připomínka vrátila 8 400 Kč. Parťák stál 690 Kč.“ **Každé číslo má původ** (ústava 6). | mental accounting (Thaler 1985, 1999); effort heuristic (Kruger 2004); vize 9 „zaplatí se první zakázkou“ |
| K2 | **Kotva v reálné ztrátě, ne ve strachu** | „Jedna ztracená zakázka za 15 tisíc zaplatí rok“ (vize 9) jen jako fakt z Frantových dat, nikdy jako hrozba. | anchoring (Tversky & Kahneman 1974; Many Labs Klein 2014); loss aversion [!] u malých částek slabá (Gal & Rucker 2018) |
| K3 | **Trial s tím hlavním** | Launch: měsíc zdarma s telefonem a 30 minutami (vize 9). Nejdelší trialy konvertují nejlépe (medián 42,5 % u 17+ dní vs. 25,5 % u ≤ 4 dnů). | [S] RevenueCat, State of Subscription Apps 2026 |
| K4 | **Účtenka před koncem trialu** | 3 dny před koncem trialu účtenka K1 a jasná připomínka ceny a data. Žádný automatický přechod bez upozornění. | Datta et al. 2015 (retence z trialu závisí na zabydlení); právní hranice 7.4 |
| K5 | **Platba oddělená od používání** | roční platba = 2 měsíce zdarma (vize 9); platba mimo každodenní interakci | pain of paying (Prelec & Loewenstein 1998) |
| K6 | **Vlastnictví výlohy** | výloha `remeslobot.cz/franta` na vizitce a v Google profilu přivádí poptávky; to je skutečná hodnota, kterou Franta nechce ztratit | endowment (Kahneman, Knetsch, Thaler 1990); switching costs (Burnham 2003). **Hranice:** „Odnes si to“ musí platit vždy (vize 3.4), takže zámek je hodnota, ne rukojmí. |

### 7.3 Co nesmíme (a proč)

| # | Zakázáno | Proč |
|---|---|---|
| X1 | **Variabilní odměny a „slot machine“ notifikace** (překvapivé odměny, nejistá novinka při otevření) | využívají dopaminovou chybu predikce bez vazby na hodnotu (Schultz 1997; Fiorillo 2003; Zendle & Cairns 2018); proti ústavě 3; v krajní podobě AI Act čl. 5 |
| X2 | **Streaky, odznaky, žebříčky, „přijdeš o sérii“** | podkopávají vnitřní motivaci (Hanus & Fox 2015; Deci 1999 d = −0,34); vyrábějí návrat, který nic nevydělá |
| X3 | **Ztížené rušení, confirmshaming, opt-out trial bez upomínky** | obstruction a forced action (Gray et al. CHI 2018); mírné dark patterns uživatelé nepoznají a zdvojnásobí konverzi (Luguri & Strahilevitz 2021: 11,3 → 25,8 %), agresivní vyvolají odpor; riziko § 2976 OZ, budoucí Digital Fairness Act |
| X4 | **Citová závislost na Báře** („bude mi smutno“, „chyběl jsi mi“) | osamělost a závislost (Fang 2025); manipulace podle AI Act; Bára je nástroj s rolí |
| X5 | **Fiktivní pokrok a předstíraná práce** (falešné „přemýšlím…“, nafouknutá čísla v účtence, decoy tarif) | klamavé (UCPD, § 2976 OZ); zničí důvěru v účtenku K1, na které stojí celý model; decoy u realistických podnětů slabý [!] (Frederick et al. 2014) |
| X6 | **Notifikace kvůli návratu, ne kvůli rozhodnutí** („Dlouho jsi tu nebyl“) | proti ústavě 3 a Z4; Pixel Daily Hub a Pulse (feed bez akce) neobstály |

### 7.4 Právní hranice (stav 31. 10. 2026)

- **AI Act čl. 5 odst. 1 písm. a)** zakazuje manipulativní nebo klamavé techniky, které podstatně narušují rozhodování a způsobují významnou újmu. Platí od 2. 2. 2025 i v B2B. [P] Nařízení (EU) 2024/1689; pokyny Komise C(2025) 884.
- **AI Act čl. 50 odst. 1:** povinnost oznámit, že jde o AI, od 2. 8. 2026 (vize 13).
- **UCPD a pokyny Komise 2021 (2021/C 526/01, 4.2.7)** řadí dark patterns pod nekalé praktiky. **OSVČ jednající v podnikání ale není spotřebitel** (§ 419 OZ); kryje ji generální klauzule nekalé soutěže (§ 2976 OZ). [P\*]
- **DSA čl. 25** platí pro online platformy; na Remeslobota se nejspíš přímo nevztahuje. [P\*]
- **Digital Fairness Act:** konzultace 7–10/2025, návrh očekávaný kolem 11. 11. 2026 (dark patterns, návykový design, rušení předplatného). [S] mlex.com, lexgo.be (10/2026). Sledovat.
- **FTC Click-to-Cancel** zrušen soudem 8. 7. 2025, FTC 11. 3. 2026 zahájila nové řízení (ANPRM). Pro nás jen jako signál směru. [S]

**Pravidlo pro produkt:** zrušení předplatného jednou větou nebo dvěma ťuknutími, stejně snadné jako nákup. Je to i prodejní argument („Odnes si to“, vize 3.4).

---

## 8. Konkurence: co dělají s hlavní obrazovkou a s AI

| Kdo | Hlavní obrazovka | AI a schvalování | Co z toho plyne |
|---|---|---|---|
| **Jobber** | Home: mapa a „Up Next“, **To do podle typu dokumentu**, Business health, Discover. [P] help.getjobber.com/en/articles/home-in-the-jobber-app (29. 10. 2026) | Receptionist: každá konverzace má stav *Needs action / For review / No action / Resolved* a „Mark as resolved“. [P] (28. 10. 2026). Jobber AI (dříve Copilot) za ikonou jiskry, hlas jen v mobilu, nové položky jen hlasem. [P] (28. 10. 2026). Marketing Suite: „final approval before anything goes out“. [P] (6/2026) | převzít stavový model AI interakce; vyhnout se to-do podle dokumentů a AI za ikonou |
| **ServiceM8** | Dispatch board, Inbox, job card | **Office Agent** „prepares supported actions for your approval. Approving carries out the action.“ Hlas přímo ze zakázky. Phone Agent: souhrn hovoru do Inboxu. [P] support.servicem8.com; servicem8.com/updates (9/2025) | nejčistší vzor „připrav → schval“, ale schovaný v job card a inboxu |
| **Housecall Pro** | přepsaná app (jaro 2026): tržba, stav techniků [P] housecallpro.com/resources/may-2026-product-updates | AI Team jako **jedno vlákno v záložce Inbox**, členové přes @. CSR AI rezervuje rovnou do kalendáře bez schválení. [P] help.housecallpro.com (1/2026, 7/2026) | AI jako chat v inboxu = antivzor pro nás; automatická rezervace bez schválení = proti vizi 3.1 |
| **ServiceTitan Atlas** | samostatná app pro majitele, má nahradit Office app; konverzace místo alertů, hlas na cestě, hlídací pravidla („notifies you when a rule trips“) | uzavřená alfa, jen pro adminy [P] servicetitan.com/blog (26. 10. 2026) | nejbližší vizi; potvrzuje směr; cílí na střední firmy, ne sólo |
| **Workiz Genius** | dispatch board | AI dispečer rezervuje, volitelně jako „nepřiřazené“ (měkké schválení) [P, úryvek] | – |
| **KALKULite** (CZ) | pozdrav, trasa dne, poslední nabídka, „KALKULite Index 0–100“; „Do rukavic: velká tlačítka, jedna ruka, hlas“ | diktát → AI dopočítá; **jen web, nativní app „připravujeme“** [P] kalkulite.cz (2026) | jediný český hlas; obrazovka stojí na zakázkách a trase, ne na lidech |
| **Fakturoid** (CZ) | nativní app bez AI chatu i hlasu | MCP server (4/2026) do ChatGPT, Claude…; AI nesmí mazat ani měnit nastavení; vytěžování dokladů „zkontroluje a potvrdí“ [P] fakturoid.cz/blog (29. 4. 2026, 25. 8. 2026) | AI mimo vlastní app |
| **Doklad.ai, iDoklad** (CZ) | web / nativní bez asistenta | faktura z věty (Doklad.ai), AI na přijaté doklady (iDoklad) [S] | – |

**Recenze mobilních aplikací (anekdotické).** „Why do I have to click on ten different things just to accomplish one task?“ (Jobber, App Store); mobil jako „zmenšený admin“ (ServiceTitan, Capterra); točící se sync při slabém signálu (Jobber, Capterra); „feature-dense but cluttered“ (Housecall Pro, TechRadar). [P/S] Proto: offline cache, velké cíle a žádný dashboard (Z10, 5.8).

**Kde je mezera:**
1. Nikdo neseskupuje plochu podle člověka.
2. Nikdo nemá živou krystalizaci; všichni „nahraj → zkontroluj“.
3. V ČR nikdo nemá nativní aplikaci s hlasem a kartami k potvrzení.
4. AI je všude doplněk vedle (jiskra, inbox, add-on), nikde hlavní tvar produktu.

---

## 9. Co prototypovat ve fázi 0 a jak rozhodnout

### 9.1 Doporučení: Expo prototyp na skutečném telefonu, Figma jen na začátek

| Možnost | Pro | Proti | Rozhodnutí |
|---|---|---|---|
| **Figma klikací prototyp** | rychlý, levný, 5vteřinové testy porozumění | neověří palec v rukavici, haptiku, slunce, hlas, výkon; Figma mirror na telefonu má malé latence a gesta jinak | **týden 1:** porozumění a první dojem variant A, B, C |
| **Expo (React Native) prototyp** | skutečné cíle v mm, haptika (`expo-haptics`), světlo/tma na slunci, mikrofon, notifikace, offline; kód z velké části přežije do fáze 1 (stack podle `02-stack-a-framework.md`) | víc práce | **týden 2–3:** terénní testy |

**Co v Expo prototypu bude:**
1. Tři plochy A, B, C přepínatelné skrytým gestem moderátora, všechny se spodní třetinou D3.
2. Stejná data: **reálný den testovaného řemeslníka**, ručně zadaný moderátorem z rozhovoru (se souhlasem, data jen v telefonu, po testu smazat), aby tváře, místa a jména byly jeho.
3. Bubliny tří typů s tlačítky, „později“ a dosvitem do proužku.
4. Vlákno (V2 + V1) pro dva lidi.
5. **Krystalizace jako Wizard of Oz:** moderátor na druhém telefonu ťuká sloty podle toho, co řemeslník říká (šedě, pak ztuhlé po puštění). Současně nahrát audio pro spike STT (Deepgram Nova-3, Soniox, Azure) a změřit skutečný WER na těchto nahrávkách.
6. „Zeptej se paměti“ se třemi připravenými odpověďmi (Wizard of Oz pro ostatní).
7. Prázdná obrazovka E1 + E2 a uzávěrka se 3 kartami.
8. Varianty tváří T1 a T3 a světlý/tmavý režim jako přepínač.
9. Výloha: jedna statická stránka z pohledu zákazníka (vize 11).

**Co v prototypu nebude:** skutečný model, skutečné odesílání, telefon, platby. Bára mluví jen tím, co připraví moderátor.

### 9.2 Protokol testu

**Kdo:** podlahář (tchán) a instalatér jako hlavní dva, opakovaně; dalších 8 řemeslníků z rozhovorů fáze 0 (vize 11) jednou. Deset lidí na formativní test stačí k nalezení většiny problémů; na statistiku ne. Čísla níže jsou rozhodovací prahy, ne důkaz.

**Kde:** u nich v práci, ne v kanceláři. Čtyři podmínky:
1. uvnitř, holé ruce (základ),
2. venku na slunci,
3. pracovní rukavice (vlastní řemeslníka; jako kontrolu dotykové, např. Ansell HyFlex),
4. jedna ruka + hluk (puštěná nahrávka brusky nebo míchačky).

**Úkoly** (každá varianta, pořadí variant prostřídat):

| # | Úkol | Měří |
|---|---|---|
| U1 | „Co po tobě Bára teď chce?“ po 5 s pohledu | porozumění plochy |
| U2 | „Najdi Nováka a zjisti, jestli zaplatil.“ | čas k nalezení člověka (vize 5.1) |
| U3 | Vyřiď 3 bubliny (termín, faktura, otázka „zaplatil?“) | čas na rozhodnutí, chyby, podíl bez otevření vlákna |
| U4 | Po U3: „Co jsi právě schválil?“ | slepé mačkání (automation bias) |
| U5 | Nadiktuj fakturu („Horáková, hodina a půl, baterie čtrnáct set“) | pocit z krystalizace, oprava slotu |
| U6 | „Kdy jsi byl naposledy u Dvořáků?“ (paměť) | úspěch dotazu |
| U7 | Prázdná obrazovka: „Co to znamená?“ | zda prázdno čte jako úspěch |
| U8 | Za týden bez telefonu v ruce: „Kde na obrazovce byl Novák?“ | prostorová paměť (jen A a B) |

**Po testu** (krátce, ústně):
- preference „kterou bys chtěl mít zítra“,
- „Ukázal bys to kolegovi? Co bys mu řekl?“ (distribuční věta, vize 9),
- reakce na tváře zákazníků (T2): „Chtěl bys tu vidět fotky lidí?“,
- ochota platit na třech bodech 390 / 690 / 990 (vize 11) s ukázkou měsíční účtenky K1 a bez ní (zjistí, zda účtenka mění ochotu platit),
- strach z parťáka, který mluví se zákazníky (vize 11).

### 9.3 Metriky a rozhodovací pravidla

| Metrika | Práh pro „funguje“ | Rozhoduje o |
|---|---|---|
| U1 porozumění za 5 s | ≥ 8 z 10 řekne správně, co Bára chce | zda varianta vůbec projde |
| U2 čas k nalezení člověka | medián ≤ 3 s [N, náš práh] | A vs. B |
| U3 podíl rozhodnutí bez otevření vlákna | ≥ 50 % (vize 12) | bubliny a jejich text |
| U3 chybné ťuknutí v rukavicích | ≤ 1 chyba na 10 ťuknutí | velikosti cílů, swipe |
| U4 slepé mačkání | ≤ 1 z 10 neví, co schválil | tvar potvrzení u peněz |
| U5 krystalizace | ≥ 8 z 10 hodnotí jako „vidím, co vzniká, a věřím tomu“; oprava slotu dotykem ≤ 5 s | K1–K3, oprava |
| U8 prostorová paměť | v A lepší než v B o ≥ 1 osobu správně z 5 | zda má Orbit smysl |
| Preference | – | kvalitativní, rozhoduje jen při remíze |
| Světlo/tma na slunci | počet chyb a čas U3 venku | polarita (sekce 10) |
| Ochota platit s účtenkou K1 vs. bez | rozdíl ve zvoleném cenovém bodu | návrh účtenky, cena |

**Rozhodovací pravidlo pro kruhy** (vize 5.1, 10):
- **Orbit (A) zůstává**, jen když v U2 a U3 není horší než B (čas ani chyby) a v U8 je lepší, nebo ho ≥ 6 z 10 preferuje a vysvětlí proč.
- Jinak **B** a Orbit jako volitelné „Složení“ později.
- **C** se v každém případě přidá jako režim „rychlé vyřízení“ z notifikace a v autě, pokud v U3 vyjde nejrychlejší a U4 nepřekročí práh.

**Metriky do pilotu (navazují na vizi 12):** podíl rozhodnutí z bubliny, čas k nalezení člověka, počet otevření aplikace denně vs. počet vyřízených věcí („otevřel 3×, vyřídilo se 13“, vize 8), délka uzávěrky, podíl oznámení, která vybledla bez přečtení (příliš mnoho = šum), a D1/D7/D30 retence proti benchmarku Business aplikací (D1 ~25 %, D7 ~17 %, D30 ~7 % [S]); cíl pilotu je samozřejmě mnohem vyšší (vize 12: retence po 3 měsících > 70 %).

### 9.4 Harmonogram (3 týdny fáze 0)

| Týden | Co |
|---|---|
| 1 | Figma A/B/C: 5vteřinové testy se 4–5 řemeslníky při rozhovorech. Mezitím Expo kostra (plocha, bubliny, proužek, přepínač variant). |
| 2 | Expo prototyp s daty z rozhovorů; testy s podlahářem a instalatérem ve všech čtyřech podmínkách; nahrávky pro STT spike. |
| 3 | Testy s dalšími řemeslníky; opakovaný U8 s podlahářem a instalatérem; vyhodnocení; rozhodnutí A / B (+ C). |

---

## 10. Kde výzkum naráží na vizi (otázky pro zakladatele, vize se nemění)

1. **Tmavý základ (vize 5.8).** Výzkum polarity a NN/g favorizují světlý režim jako výchozí; venku se rozdíl zmenšuje, ale neobrací. Návrh: rozhodnout testem na slunci (9.3), do té doby nezamykat.
2. **„Kruhy“ (vize 5.1).** Radiální rozložení proměnlivé sady lidí nemá v literatuře oporu. Vize počítá s náhradou; tento research navrhuje Orbit se stálým úhlem jako jedinou podobu kruhů, kterou má smysl testovat.
3. **„Velikost podle naléhavosti“ (vize 5.1)** je v souladu s výzkumem, jen pokud se nemění poloha (Z3). Přeskupování podle naléhavosti výzkum nepodporuje.
4. **„Jediná animace: bublina zmizí“ (vize 5.8).** Výzkum změnové slepoty doporučuje, aby bublina nezmizela, ale sklouzla do proužku a zanechala stopu (Z6). Je to stále jedna animace, jen s cílem.
5. **„Pořadí na hlavní obrazovce se učí samo“ (vize 4.2, měkké věci).** Učení pořadí výzkum adaptivních rozhraní nepodporuje (Mitchell & Shneiderman; Findlater; Gajos). Návrh: učit se smí pořadí *bublin* v uzávěrce a ve frontě C, ne poloha lidí na ploše.
6. **Tváře zákazníků (vize 11).** Fotky v datech nemáme a z kontaktů jsou soukromé. Návrh T3 (fotka práce nebo místa) jako alternativa k otestování.
7. **Swipe a skrytá gesta (vize 5.4, 5.5).** Táhni doleva/doprava a dolů jsou skrytá gesta; pro rukavice a starší uživatele rizikové. Návrh: ponechat, ale každé mít i jako viditelný prvek (šipka „zítra ›“, ikona paměti).

---

## 11. Zdroje

### Agentní rozhraní, notifikace, guidelines
- OpenAI, Introducing ChatGPT Pulse (9/2025): https://openai.com/index/introducing-chatgpt-pulse/ · ukončení [S]: https://alternativeto.net/news/2026/6/chatgpt-launches-new-scheduled-tasks-and-prepares-to-sunset-pulse/
- OpenAI, ChatGPT agent system card (17. 7. 2025): https://cdn.openai.com/pdf/6bcccca6-3b64-43cb-a66e-4647073142d7/chatgpt_agent_system_card_launch.pdf · help: https://help.openai.com/en/articles/11752874-chatgpt-agent
- Google, Gemini app (19. 5. 2026): https://blog.google/innovation-and-ai/products/gemini-app/next-evolution-gemini-app/ · Gemini Agent: https://support.google.com/gemini/answer/16596215
- Pixel Daily Hub [S]: https://www.androidauthority.com/pixel-10-daily-hub-3589355/
- Apple souhrny notifikací [S]: https://www.macrumors.com/2025/01/16/ios-18-3-news-notifications-removed/ · https://appleinsider.com/articles/25/07/22/apple-brings-back-notification-summaries-for-news-in-ios-26
- Humane [S]: https://petapixel.com/2025/02/19/humanes-ai-pin-is-dead-and-all-devices-will-stop-working-in-10-days
- LangChain, Introducing ambient agents (14. 1. 2025): https://blog.langchain.com/introducing-ambient-agents · https://github.com/langchain-ai/agent-inbox
- Amershi et al., Guidelines for Human-AI Interaction, CHI 2019: https://www.microsoft.com/en-us/research/publication/guidelines-for-human-ai-interaction/
- Google PAIR, Explainability + Trust: https://pair.withgoogle.com/chapter/explainability-trust/
- Apple HIG, Generative AI: https://developer.apple.com/design/human-interface-guidelines/generative-ai
- Shape of AI: https://www.shapeof.ai/
- Smashing Magazine: https://www.smashingmagazine.com/2026/02/designing-agentic-ai-practical-ux-patterns/ · https://www.smashingmagazine.com/2026/09/death-button-why-best-interface-is-no-interface/ · https://www.smashingmagazine.com/2026/04/identifying-necessary-transparency-moments-agentic-ai-part1/
- NN/g: https://www.nngroup.com/articles/definition-ai-agent/ · https://www.nngroup.com/articles/generative-ui/ · https://www.nngroup.com/articles/image-vs-list-mobile-navigation/ · https://www.nngroup.com/articles/dark-mode/ · https://www.nngroup.com/reports/senior-citizens-on-the-web/
- Superhuman: https://blog.superhuman.com/inbox-zero-method/ · HEY: https://www.hey.com/how-it-works/ · Linear: https://linear.app/docs/triage
- Google Inbox shutdown: https://blog.google/products/gmail/inbox-signing-find-your-favorite-features-new-gmail/
- Fitz et al. 2019, Batching smartphone notifications, CHB 101, doi:10.1016/j.chb.2019.07.016
- Pielot et al., MobileHCI 2014 · Mehrotra et al., CHI 2016: https://discovery.ucl.ac.uk/1502364/1/CHI16.pdf
- Weiser & Brown, Designing Calm Technology: https://calmtech.com/papers/designing-calm-technology
- Android Live Updates: https://developer.android.com/develop/ui/views/notifications/live-update · Android Bubbles: https://developer.android.com/develop/ui/views/notifications/conversations
- watchOS 10: https://www.apple.com/newsroom/2023/06/introducing-watchos-10-a-milestone-update-for-apple-watch/

### HCI paradigmata, prostor, čas, lidé
- Freeman & Gelernter 1996, Lifestreams: https://dl.acm.org/doi/10.1145/381854.381893
- Rekimoto 1999, Time-Machine Computing: https://dl.acm.org/doi/10.1145/320719.322581
- Dumais et al. 2003, Stuff I've Seen: https://dl.acm.org/doi/10.1145/860435.860451 · Ringel et al. 2003: https://erichorvitz.com/landmark.pdf
- Gemmell, Bell, Lueder 2006: https://dl.acm.org/doi/10.1145/1107458.1107460 · Sellen & Whittaker 2010: https://dl.acm.org/doi/10.1145/1735223.1735243
- Teevan et al. 2004: https://dl.acm.org/doi/10.1145/985692.985745 · 2007: https://dl.acm.org/doi/10.1145/1277741.1277770 · Whittaker et al. 2011: https://dl.acm.org/doi/10.1145/1978942.1979457
- Tulving 2002: https://doi.org/10.1146/annurev.psych.53.100901.135114
- Robertson et al. 1998, Data Mountain: https://dl.acm.org/doi/10.1145/288392.288596 · Scarr et al. 2011: https://dl.acm.org/doi/10.1145/1978942.1979348 · 2012: https://dl.acm.org/doi/10.1145/2207676.2207761
- Findlater & McGrenere 2004: https://www.cs.ubc.ca/labs/edapt/papers/findlater2004.pdf · Gajos et al. 2006: https://dl.acm.org/doi/10.1145/1133265.1133306 · Gajos et al. 2008: https://kgajos.seas.harvard.edu/papers/kgajos-chi08-predictability.pdf
- Mankoff et al. 2003: https://dl.acm.org/doi/10.1145/642611.642642 · Pousman & Stasko 2006: https://dl.acm.org/doi/10.1145/1133265.1133277
- Whittaker et al. 2004, ContactMap: https://doi.org/10.1145/1035575.1035580 · Neustaedter et al. 2005, SNARF: https://dl.acm.org/doi/10.1145/1054972.1055013
- People Hub [S]: https://betanews.com/2015/06/09/major-microsoft-products-lose-facebook-integration
- Google Research, Generative UI (18. 11. 2025): https://research.google/blog/generative-ui-a-rich-custom-visual-interactive-user-experience-for-any-prompt/ · Vercel AI SDK: https://ai-sdk.dev/docs/ai-sdk-ui/generative-user-interfaces
- Victor, Magic Ink: https://worrydream.com/MagicInk/ · Wattenberger: https://wattenberger.com/thoughts/boo-chatbots · Appleton: https://maggieappleton.com/lm-sketchbook · Litt et al., Malleable software: https://www.inkandswitch.com/essay/malleable-software/ · Kleppmann et al., Local-first: https://www.inkandswitch.com/local-first/
- Horvitz 1999: https://dl.acm.org/doi/10.1145/302979.303030 · Mark et al. 2008: https://dl.acm.org/doi/10.1145/1357054.1357072 · Adamczyk & Bailey 2004: https://dl.acm.org/doi/10.1145/985692.985715
- Porcheron et al. 2018: https://dl.acm.org/doi/10.1145/3173574.3174214 · Luger & Sellen 2016: https://dl.acm.org/doi/10.1145/2858036.2858288
- Treisman & Gelade 1980: https://doi.org/10.1016/0010-0285(80)90005-5 · Healey & Enns 2012: https://doi.org/10.1109/TVCG.2011.127 · Bartram et al. 2003: https://doi.org/10.1016/S1071-5819(03)00021-1 · Wagemans et al. 2012: https://doi.org/10.1037/a0029333 · Simons & Rensink 2005: https://doi.org/10.1016/j.tics.2004.11.006 · Baudisch et al. 2006, Phosphor
- Callahan et al. 1988, pie menus: https://sites.umiacs.umd.edu/node/16962 · Moret-Tatay et al. 2021: https://pmc.ncbi.nlm.nih.gov/articles/PMC8151452/

### Hlas
- Google STT StreamingRecognitionResult: https://docs.cloud.google.com/speech-to-text/docs/reference/rest/v2/StreamingRecognitionResult · Chirp 3: https://docs.cloud.google.com/speech-to-text/v2/docs/chirp_3-model
- Deepgram: https://developers.deepgram.com/docs/understand-endpointing-interim-results · changelog čeština: https://developers.deepgram.com/changelog/2026/8/27 · Flux: https://developers.deepgram.com/docs/flux/quickstart
- AssemblyAI: https://assemblyai.com/docs/streaming/universal-streaming
- Azure Speech: https://learn.microsoft.com/azure/ai-services/speech-service/how-to-recognize-speech · jazyky: https://learn.microsoft.com/azure/ai-services/speech-service/language-support?tabs=stt
- OpenAI realtime transcription: https://developers.openai.com/api/docs/guides/realtime-transcription
- ElevenLabs Scribe v2 Realtime: https://elevenlabs.io/blog/how-scribe-v2-realtime-works
- Soniox: https://docs.soniox.com/speech-to-text/core-concepts/final-vs-non-final-tokens
- Apple WWDC25 SpeechAnalyzer: https://developer.apple.com/videos/play/wwdc2025/277/ · DictationTranscriber: https://developer.apple.com/documentation/speech/dictationtranscriber · AudioRecordingIntent: https://developer.apple.com/documentation/appintents/audiorecordingintent
- Android SpeechRecognizer: https://developer.android.com/reference/android/speech/SpeechRecognizer
- Google Live Transcribe (2019): https://research.google/blog/real-time-continuous-transcription-with-live-transcribe/
- Shangguan et al. 2020: https://arxiv.org/abs/2006.01416 · Suhm, Myers, Waibel 2001, TOCHI 8(1), doi:10.1145/371127.371166
- Vercel AI SDK structured data: https://ai-sdk.dev/docs/ai-sdk-core/generating-structured-data · Anthropic fine-grained tool streaming: https://platform.claude.com/docs/en/agents-and-tools/tool-use/fine-grained-tool-streaming
- Jobber Voice (26. 6. 2026): https://productupdates.getjobber.com/149891-jobber-voice-is-now-available-for-your-whole-team · Housecall Pro hlasová fakturace (16. 9. 2025): https://contractingbusiness.com/industry-news/press-release/55316860/housecall-pro-brings-ai-powered-voice-activated-invoicing-to-the-trades

### Terén a důvěra
- Parhi, Karlson, Bederson 2006, doi:10.1145/1152215.1152260 · Hoober 2013: https://www.uxmatters.com/mt/archives/2013/02/how-do-users-really-hold-mobile-devices.php · 2017: https://www.uxmatters.com/mt/archives/2017/07/design-for-fingers-touch-and-people-part-3.php
- Rukavice, HCII 2016, doi:10.1007/978-3-319-40406-6_7 · Samsung: https://www.samsung.com/ca/support/mobile-devices/activate-touch-sensitivity-on-your-samsung-galaxy/
- WCAG 2.2: https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum.html · https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html
- Dobres et al. 2017: https://pubmed.ncbi.nlm.nih.gov/28166901/ · Piepenbrock et al. 2014, doi:10.1080/00140139.2014.948496
- Wobbrock 2019, SIID: https://faculty.washington.edu/wobbrock/pubs/siids-19.pdf · Sarsenbayeva et al. 2016 · Ng, Brewster, Williamson 2014, doi:10.1145/2556288.2557312
- Hlas v průmyslovém hluku, MTI 2024: https://www.mdpi.com/2414-4088/8/2/8
- CarPlay: https://developer.apple.com/carplay/documentation/CarPlay-App-Programming-Guide.pdf · Android Auto: https://developer.android.com/docs/quality-guidelines/car-app-quality · zákon 361/2000 Sb.: https://www.zakonyprolidi.cz/cs/2000-361
- Lee & See 2004, doi:10.1518/hfes.46.1.50_30392 · Parasuraman & Riley 1997, doi:10.1518/001872097778543886 · Dietvorst et al. 2015, doi:10.1037/xge0000033 · Dietvorst et al. 2018: https://ideas.repec.org/a/inm/ormnsc/v64y2018i3p1155-1170.html · Zhang, Liao, Bellamy 2020: https://arxiv.org/abs/2001.02114 · Goddard et al. 2012, doi:10.1136/amiajnl-2011-000089
- Mitchell & Shneiderman 1989, doi:10.1145/67243.67247 · Sears & Shneiderman 1994, doi:10.1145/174630.174632 · Lavie & Meyer 2010, doi:10.1016/j.ijhcs.2010.01.004 · Scarr, Cockburn, Gutwin 2013, doi:10.1561/1100000046

### Psychologie návyku, motivace a nákupu
- Wood & Neal 2007, Psych. Review 114(4) · Wood & Rünger 2016, Annu. Rev. Psychol. 67 · Lally et al. 2010, EJSP 40(6) · Singh et al. 2024, Healthcare 12(23)
- Fogg 2009, Persuasive '09 · Eyal 2014, *Hooked* [kniha, !]
- Schultz, Dayan, Montague 1997, Science 275 · Fiorillo, Tobler, Schultz 2003, Science 299 · Zendle & Cairns 2018, PLOS ONE
- Gollwitzer 1999, Am. Psychologist 54 · Gollwitzer & Sheeran 2006, AESP 38 · Judah, Gardner, Aunger 2013, BJHP 18
- Ryan & Deci 2000, Am. Psychologist 55 · Deci, Koestner, Ryan 1999, Psych. Bulletin 125 · Sailer & Homner 2020, EPR 32 · Hamari et al. 2014, HICSS · Hanus & Fox 2015, Computers & Education 80
- Kivetz, Urminsky, Zheng 2006, JMR 43 · Nunes & Drèze 2006, JCR 32 · Ghibellini & Meier 2025, HSSC 12:962, doi:10.1057/s41599-025-05000-w · Masicampo & Baumeister 2011, JPSP 101
- Kahneman et al. 1993, Psych. Science 4 · Redelmeier, Katz, Kahneman 2003, Pain 104 · Alaybek et al. 2022, OBHDP 170
- Norton, Mochon, Ariely 2012, JCP 22 · Buell & Norton 2011, Management Science 57 · Buell, Kim, Tsay 2017, Management Science 63 · Kruger et al. 2004, JESP 40
- Reeves & Nass 1996 · Nass & Moon 2000 · Waytz, Heafner, Epley 2014, JESP 52 · Mathur & Reichling 2016, Cognition 146 · Fang et al. 2025, arXiv (MIT Media Lab / OpenAI)
- Kanwisher et al. 1997, J. Neurosci. 17 · Crouzet et al. 2010, J. Vision · Bruce & Young 1986, BJP · Shepard 1967 · Cowan 2001, BBS 24 · Zhou et al. 2005, Proc. R. Soc. B 272 · Lindenfors et al. 2021, Biol. Lett.
- Kahneman & Tversky 1979 · Brown et al. 2024, JEL · Gal & Rucker 2018, JCP 28 · Thaler 1985, 1999 · Prelec & Loewenstein 1998, Marketing Science 17 · Shampanier et al. 2007 · Huber et al. 1982 · Frederick et al. 2014, JMR 51 · Tversky & Kahneman 1974 · Klein et al. 2014 · Kahneman, Knetsch, Thaler 1990, JPE 98 · Burnham et al. 2003, JAMS 31 · Datta, Foubert, Van Heerde 2015, JMR 52
- RevenueCat, State of Subscription Apps 2026 [S]: https://www.revenuecat.com/blog/growth/free-trial-length · Amplitude 2025 [S]: https://amplitude.com/blog/7-percent-retention-rule
- Mathur et al. 2019, PACM HCI (CSCW) 3 · Gray et al. 2018, CHI · Luguri & Strahilevitz 2021, J. Legal Analysis 13
- Nařízení (EU) 2024/1689 (AI Act) · pokyny Komise C(2025) 884 · Nařízení (EU) 2022/2065 (DSA) · Směrnice 2005/29/ES a pokyny 2021/C 526/01 · Digital Fairness Act [S]: mlex.com/mlex/articles/2529049 · FTC [S]: https://natlawreview.com/article/ftc-seeks-resuscitate-click-cancel-rule

### Konkurence
- Jobber Home: https://help.getjobber.com/en/articles/home-in-the-jobber-app/ · Receptionist v app: https://help.getjobber.com/hc/en-us/articles/38642097101591-Receptionist-in-the-Jobber-App · Jobber AI: https://help.getjobber.com/en/articles/jobber-ai-voice-and-chat-beta/ · Marketing Suite: https://productupdates.getjobber.com/148754-marketing-suite-just-got-more-powerful · App Store: https://apps.apple.com/us/app/jobber/id1014146758
- ServiceM8 updates: https://www.servicem8.com/updates · Phone Agent: https://www.servicem8.com/updates/servicem8-phone-agent · Office Agent: https://support.servicem8.com/help-center/servicem8-add-ons/office-agent/introducing-office-agent
- Housecall Pro AI Team: https://help.housecallpro.com/en/articles/9311875 · na mobilu: https://help.housecallpro.com/en/articles/12859608-ai-team-on-mobile · CSR AI: https://help.housecallpro.com/en/articles/9740104-csr-ai-overview · 5/2026: https://www.housecallpro.com/resources/may-2026-product-updates/
- ServiceTitan Atlas: https://www.servicetitan.com/blog/pantheon-max-atlas-homh-next-steps · https://www.servicetitan.com/press/servicetitan-announcing-new-and-expanded-capabilities-at-pantheon-2026
- Workiz Genius: https://help.workiz.com/hc/en-us/articles/30176041143697-Genius-Answering-FAQ
- KALKULite: https://www.kalkulite.cz/ · Fakturoid MCP: https://www.fakturoid.cz/blog/2026/04/29/mcp-server · AI funkce: https://www.fakturoid.cz/blog/2026/08/25/ai-funkce · Doklad.ai [S]: https://cnn.iprima.cz/faktura-jednou-vetou-cesky-doklad-ai-nabizi-kompletni-fakturaci-zdarma-524881 · iDoklad: https://www.idoklad.cz/mobilni-aplikace

### Mezery rešerše (k doplnění)
- Studie fotky × iniciály × jména při hledání osoby na mobilu: nenalezena.
- Velká studie přesnosti dotyku v rukavicích na kapacitním displeji: nenalezena.
- Tmavý vs. světlý režim na přímém slunci v praxi: nenalezeno.
- Push-to-talk vs. hands-free v hluku: přímá studie nenalezena.
- On-device čeština (iOS DictationTranscriber, Android): ověřit na zařízení (spike fáze 0).
- Haptické rozlišení typů notifikací v práci: hypotéza, bez zdroje.
- Primární UI vzory Gemini Live, ChatGPT Voice, Granola, Superwhisper: neověřeno.
