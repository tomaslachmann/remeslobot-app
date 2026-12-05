# 04 – Nativní plochy v React Native (Expo)

*Stav k 1. 11. 2026. Fakta jsou ověřená z primárních zdrojů: dokumentace Apple, Android a Expo, README a releasy knihoven na GitHubu, App Store a Google Play pravidla (odkazy v textu a na konci). Sekundární zdroje (fóra, blogy, vlastní čtení zdrojáku knihoven) jsou označené. Kontext: `docs/vize/ui-chybi.md` (A10, C6), `docs/vize/ui-podklady.md` (5.2, 10/#2), `docs/research/03-ui-plocha-pozornosti.md` (2.4).*

Otázka nezní, jestli to v RN jde, nebo nejde. Fallback je vždy stejný: vlastní Expo modul (Expo Modules API) nebo extension target ve Swiftu/Kotlinu, v nejhorším případě samostatná nativní aplikace. Proto u každé plochy rozlišuji: **(1) co pokryje hotová knihovna nebo config plugin**, **(2) co bude vlastní Swift**, **(3) co bude vlastní Kotlin**, **(4) rozsah** (malý do ~3 dnů, střední 3–8 dnů, velký nad 8 dnů; člověkodny zkušeného RN vývojáře s AI agenty, včetně testů na zařízení).

## TL;DR

| Plocha | Hotová knihovna | Swift (iOS) | Kotlin (Android) | Rozsah | Pilot? |
|---|---|---|---|---|---|
| 1. Další zastávka na zamčené obrazovce | **`expo-widgets`** (Live Activity v JSX, stabilní od SDK 56) nebo **Voltra** (obě platformy) | nic až málo (tlačítka, plánovaný start) | trvalá notifikace: modul, nebo Voltra | střední (9–14 dnů s backendem) | ano, Android jako obyčejná trvalá notifikace |
| 2a. Odpověď tlačítkem a textem z notifikace | `expo-notifications` (kategorie, `textInput`) | **nativní handler akce** (JS se na iOS na pozadí nedá věřit) | builder notifikace + receiver + WorkManager | střední | ano |
| 2b. Peníze s Face ID z notifikace | `expo-local-authentication` jen jako UI | **podpis klíčem ze Secure Enclave** + mini potvrzovací list | **průhledná biometrická aktivita nad zámkem** + Keystore | střední–velký | ano, ale **C6 je potřeba upravit** (viz níže) |
| 2c. Seskupení se shrnutím | `expo-notifications` 58 (`threadIdentifier`, Android summary) | nic | nic | malý | ano |
| 3. Widget „ťukni a mluv“ | `expo-widgets` (iOS i Android od SDK 58) | ovládací prvek (Control) a App Shortcut; nahrávání na pozadí je velký úkol | nahrávání na pozadí: FGS `microphone` | v1 malý–střední, na pozadí velký | **v1 = widget otevře aplikaci rovnou do nahrávání**; nahrávání bez otevření až po pilotu |
| 4. Sdílet › Bára | **`expo-share-intent`** (otevře aplikaci) | volitelně vlastní share extension s uploadem na pozadí | volitelně Direct Share cíl | malý; nativní varianta střední | ano, knihovna |
| 5. Hlasová zkratka systému | `expo-app-intents` (alpha) | App Shortcut v Swiftu | statické zkratky | malý | **Siri neumí česky.** Jen Action button a postranní tlačítko → otevřít nahrávání |
| 6a. Biometrie v aplikaci | `expo-local-authentication`, `expo-secure-store` | podpisový modul (sdílený s 2b) | podpisový modul (sdílený s 2b) | malý (nad 2b) | ano |
| 6b. Kontakty (soukromé hovory) | **`expo-contacts`** (umí i omezený přístup z iOS 18) | nic | nic | malý–střední (hlavně UX a backend) | ano |

**Závěr v jedné větě:** rozhodnutí „React Native od prvního dne“ drží. Každá z těch ploch je nativní extension, kterou by stejně potřebovala i čistě nativní aplikace. RN k tomu přidává hlavně most do JS. Pro pilot to znamená **zhruba 5–7 malých nativních modulů nebo targetů, řádově 1,5–2,5 tisíce řádků Swiftu a Kotlinu** (odhad) a **35–50 člověkodnů** na všechny plochy. Za pilot odložit: **nahrávání bez otevření aplikace** (hlavně na iOS), vlastní Swift share extension, Android Live Updates a Direct Share. Hlasová zkratka v češtině nejde vůbec.

---

## Kontext: verze a výchozí stav

- **Expo SDK 58** vyšlo 15. 10. 2026 s **React Native 0.88**. Expo Go umí jen SDK 58, takže se stejně pracuje s development buildy (CNG + `expo prebuild`), což je pro extension targety předpoklad. Balíčky Expo jsou nově číslované podle SDK (např. `expo-contacts` 58.0.10). [expo.dev/changelog/sdk-58]
- **Žádný RN runtime v iOS extensions.** Widget, Live Activity, share extension, notification extension i App Intent běží v jiném procesu než aplikace. `expo-widgets` a Voltra JSX nespouštějí jako RN views, ale **překládají ho do SwiftUI** (resp. Glance) a běží v izolovaném runtime bez hooků, stavu, async a importů. Logika jako nahrávání, upload nebo podpis tedy musí být nativní, nebo musí proběhnout v aplikaci. [docs.expo.dev/versions/v58.0.0/sdk/widgets], [docs.expo.dev/versions/latest/sdk/app-intents]
- **Nástroj pro vlastní targety:** **`@bacons/apple-targets`** (Evan Bacon, v5.0.0 z 17. 7. 2026, aktivní, poslední push 31. 10. 2026) generuje Xcode targety (widget, share, notification-service, notification-content, app-intent a další) z config pluginu, takže CNG zůstává funkční a Swift kód žije v repu vedle JS. Na Androidu stačí lokální Expo modul s Kotlinem a config plugin pro manifest. [github.com/EvanBacon/expo-apple-targets]
- **Notifee je archivovaný** (poslední release 9.1.8 z 20. 12. 2024, repo archivované 2026). README odkazuje na `expo-notifications` nebo fork **`react-native-notify-kit`** (v10.10.0, 28. 10. 2026). Na Notifee nestavět. [github.com/invertase/notifee]

---

## 1. Další zastávka: iOS Live Activity a Android trvalá notifikace

### Ověřená fakta

**iOS (ActivityKit):**
- Od iOS 16.1. UI je vždy **widget extension ve WidgetKit/SwiftUI**. Zobrazuje se na zamčené obrazovce, v Dynamic Island, ve Smart Stacku hodinek, na liště Macu a na ploše CarPlay. [developer.apple.com/documentation/activitykit]
- **Délka:** aktivní nejvýš **8 hodin**, pak ještě až 4 hodiny zůstane na zamčené obrazovce. Uživatel ji může kdykoli odstranit. **Celý pracovní den jedna aktivita nepokryje**, je potřeba alespoň jednou ukončit a spustit znovu. [developer.apple.com/documentation/activitykit/displaying-live-data-with-live-activities]
- **Data:** statická a dynamická data dohromady (včetně push payloadu) nejvýš **4 KB**. Aktivita **nemá síť ani polohu**, jen se překreslí z dat, která dostane. [tamtéž]
- **Spuštění:** aplikace v popředí, nebo z pozadí třemi cestami: `LiveActivityIntent`, **push-to-start** (iOS 17.2+), nebo **plánovaný start** (`request(…start:)`, **nové v iOS 26**: aktivita čeká ve stavu `.pending` a systém ji spustí v daný čas i bez aplikace). Aktualizovat a ukončit ji jde i z pozadí. [developer.apple.com/documentation/activitykit/activity/request(attributes:content:pushtype:style:alertconfiguration:start:)]
- **Push:** každá aktivita má vlastní push token, který se může měnit, takže server musí držet aktuální. Priorita 10 čerpá hodinový rozpočet a může být přiškrcena, priorita 5 ne. `NSSupportsLiveActivitiesFrequentUpdates` rozpočet zvedá, ale uživatel to může vypnout. Broadcast kanály (iOS 18+) aktualizují mnoho aktivit najednou, **spustit** aktivitu ale nesmí. [developer.apple.com/documentation/activitykit/starting-and-updating-live-activities-with-activitykit-push-notifications]
- **Tlačítka v aktivitě** jdou od iOS 17 přes App Intents. V CarPlay nefungují. [tamtéž, displaying-live-data]
- **Backend:** APNs přímo, `apns-push-type: liveactivity`, topic `<bundleId>.push-type.liveactivity`, autentizace tokenem (.p8). Push-to-start bez `alert` APNs přijme, ale nic se nespustí. **Expo Push Service Live Activity pushe nepodporuje** (v dokumentaci nic není a návod Expo posílá rovnou na APNs). Pro Laravel existují `laravel-notification-channels/apn` v6.4.0 (5. 5. 2026, `ApnLiveActivityMessage`) a `edamov/pushok` 0.19.1. [expo.dev/blog/live-activities-with-expo-end-to-end-client-and-backend (1. 10. 2026)]

**Android:**
- Ekvivalent je **trvalá (ongoing) notifikace**. Na Androidu 14+ ji uživatel **může zavřít** (výjimky: zamčený telefon, „Vymazat vše“, CallStyle, média, aplikace správy zařízení). Platí to i pro notifikaci foreground služby. [developer.android.com/about/versions/14/behavior-changes-all]
- **Live Updates (Android 16, API 36)** jsou „povýšené“ trvalé notifikace: čip ve stavové liště (až 96 dp), přednostní místo na zamčené obrazovce. Vyžadují oprávnění `POST_PROMOTED_NOTIFICATIONS` (ne runtime) a `setRequestPromotedOngoing`. Podmínky: notifikace musí být ongoing a mít titulek, nesmí mít vlastní RemoteViews ani být group summary, kanál nesmí mít `IMPORTANCE_MIN`. Povolené styly jsou Standard, BigText, Call, **Progress** (Android 16) a Metric (Android 17). Výrobci si mohou přidat vlastní pravidla. [developer.android.com/develop/ui/views/notifications/live-update]
- **Pozor na pravidla:** Google mezi nevhodnými případy pro Live Updates výslovně uvádí **„nadcházející události v kalendáři“**. Vhodné jsou rozvoz, jízda a probíhající činnost. „Další zastávka za tři hodiny“ je tedy na hraně. Obhajitelné je „jedu k zákazníkovi“ nebo „zakázka právě probíhá“. [tamtéž]
- Samsung One UI 8 zobrazuje Live Updates z cizích aplikací v Now Baru *(sekundární: Android Authority, SamMobile 2025)*.
- `expo-notifications` umí na Androidu jen `sticky` (`setOngoing`) a `autoDismiss`. Foreground služby, ProgressStyle ani Live Updates nepokrývá. [docs.expo.dev/versions/latest/sdk/notifications]

### Co pokryje knihovna

- **`expo-widgets`** (oficiální; alpha v SDK 55, **stabilní od SDK 56**, 18. 6. 2026): Live Activity se píše v JSX z komponent `@expo/ui`, které se renderují do SwiftUI. API: `start / update / end`, `getPushToken`, `addPushToStartTokenListener`. Config plugin vygeneruje target (`enablePushNotifications`, `frequentUpdates`). **Bez Swiftu.** Dokumentace nepopisuje broadcast kanály, plánovaný start, tlačítka v Live Activity ani vlastní obrázky (příklady mají jen SF Symbols). [docs.expo.dev/versions/v58.0.0/sdk/widgets], [expo.dev/blog/ios-widgets-and-live-activities-in-expo]
- **Voltra** (`callstackincubator/voltra`, v2.4.0 z 6. 10. 2026, ~850 hvězd, udržovaná): JSX → SwiftUI na iOS a Glance na Androidu. Umí push tokeny, push-to-start a kanály, a **na Androidu i ongoing notifikace a Live Updates** (čip, ProgressStyle, MetricStyle). Jediná knihovna, která pokryje obě platformy. Je z inkubátoru Callstacku, takže je méně zavedená než Expo. [github.com/callstackincubator/voltra]
- Vyřazené možnosti: `software-mansion-labs/expo-live-activity` je **archivovaná** a odkazuje na expo-widgets. `react-native-widget-extension` a `react-native-activity-kit` jsou malé projekty.

### Vlastní Swift

- **Pro pilot nic**, pokud stačí to, co umí expo-widgets: obsah zastávky, tlačítko otevřít aplikaci a push aktualizace.
- Málo kódu, až to bude potřeba: tlačítka v aktivitě (`LiveActivityIntent`), plánovaný start dalšího dne (iOS 26), kanály. Píše se přes `@bacons/apple-targets` nebo lokální Expo modul.

### Vlastní Kotlin

- Trvalá notifikace „další zastávka“, kterou aplikace a FCM data zprávy aktualizují. Pro pilot stačí obyčejná ongoing notifikace se stylem BigText a akcemi. Pokud ji nepokryje `expo-notifications` (`sticky` + opakované vystavení se stejným ID), jde o lokální modul o ~150–300 řádcích, nebo o Voltru.
- Live Updates (čip, ProgressStyle) až po pilotu, a jen pro stav „na cestě“ nebo „na zakázce“.

### Backend (Laravel)

- Uložení push tokenů aktivit a push-to-start tokenu s rotací. Odesílač přes `laravel-notification-channels/apn`. Ráno push-to-start (nebo start v popředí při ranním otevření aplikace), během dne update, odpoledne end. Kvůli limitu 8 hodin případně druhý start.

### Rozsah: **střední** (9–14 dnů s Voltrou nebo expo-widgets a jednoduchou Android notifikací, 13–22 dnů včetně Live Updates a nahrávací aktivity)

### Nejde

- Aktivita, která sama něco zjišťuje (síť, poloha, vlastní časovače kromě systémového odpočtu).
- Jedna aktivita na celý den, víc než 8 hodin.
- Spuštění aktivity broadcastem.
- Android ekvivalent Dynamic Island. Čip je nejblíž.
- Notifikace na Androidu 14+, kterou uživatel nemůže zavřít (s výjimkami výše).

---

## 2. Akce v notifikacích

### Ověřená fakta

**iOS:**
- **`.authenticationRequired`** (iOS 10+): „system prompts the user to unlock the device“, a teprve po odemčení systém doručí akci aplikaci. **Aplikace se neotevře.** Odemčení je tím, co má uživatel nastavené (Face ID, Touch ID, kód). **Aplikace si nevybere, že chce právě Face ID**, a **když je telefon už odemčený, žádná výzva nepřijde.** [developer.apple.com/documentation/usernotifications/unnotificationactionoptions/authenticationrequired]
- **`.foreground`** aplikaci otevře (a odemčení si vyžádá). **`.destructive`** jen zčervená tlačítko.
- **Akce na pozadí:** systém aplikaci spustí na pozadí (i když byla ukončená) a zavolá `userNotificationCenter(_:didReceive:withCompletionHandler:)`. Kolik času na to dostane, Apple u akcí neuvádí. 30 s je zdokumentováno jen pro tichý push, takže je rozumné počítat s ~30 s a práci obalit `beginBackgroundTask`. [developer.apple.com/documentation/usernotifications/handling-notifications-and-notification-related-actions]
- **`UNTextInputNotificationAction`**: systém nabídne pole, do kterého jde psát **nebo diktovat**. Diktát přijde jako text, ne jako zvuk. [developer.apple.com/documentation/usernotifications/untextinputnotificationaction] Česká diktace na klávesnici existuje, ale ne v režimu na zařízení (posílá se na server Apple). [apple.com/ios/feature-availability]
- **Face ID přímo v handleru akce bez otevření aplikace nejde.** `LAContext` potřebuje interaktivní UI (`LAError.notInteractive`). Vývojáři hlásí chybu −4 „Caller moved to background“ *(sekundární)*. [developer.apple.com/documentation/localauthentication/laerror-swift.struct/code/notinteractive]
- **Ikony akcí** jdou od iOS 15. **Notification Service Extension** (úprava obsahu, přílohy, `mutable-content: 1`) i **Content Extension** (vlastní UI po podržení) jsou samostatné nativní targety. [developer.apple.com/documentation/usernotifications/unnotificationserviceextension]
- **Seskupení:** `thread-id` / `threadIdentifier`. `summaryArgument` je **od iOS 15 zastaralý**, `relevanceScore` určuje, co je ve shrnutí nahoře. **Time Sensitive** (iOS 15+, vyžaduje capability) projde plánovaným souhrnem i Focus, pokud to uživatel nevypne. Shrnutí od Apple Intelligence (iOS 18.1+) vývojář neovlivní ani nevypne *(sekundární)*, a Apple Intelligence navíc češtinu nepodporuje. [developer.apple.com/documentation/usernotifications/unnotificationinterruptionlevel/timesensitive], [apple.com/ios/feature-availability]
- Tiché pushe jsou nízká priorita a Apple radí nejvýš 2–3 za hodinu. **Rozhodnutí vždy posílat jako viditelný push s kategorií**, nikdy jako tichý. [developer.apple.com/documentation/usernotifications/pushing-background-updates-to-your-app]

**Android:**
- **`Notification.Action.Builder.setAuthenticationRequired(true)`** (API 31): je-li zařízení zamčené, systém ukáže keyguard a intent spustí až po úspěšném ověření. Jde o obdobu iOS, tedy o odemčení zařízení, ne o biometrii aplikace. [developer.android.com/reference/android/app/Notification.Action.Builder]
- **RemoteInput** (přímá odpověď) doručí text do `BroadcastReceiveru` bez otevření aktivity. Ze zamčené obrazovky ale Google počítá s odemčením. [developer.android.com/develop/ui/views/notifications/build-notification]
- **BiometricPrompt** jde vytvořit jen z `FragmentActivity` nebo `Fragment`, tedy ne z receiveru nebo služby. Lze použít průhlednou aktivitu s `setShowWhenLocked` (API 27) a případně `KeyguardManager.requestDismissKeyguard`. [developer.android.com/reference/androidx/biometric/BiometricPrompt]
- `POST_NOTIFICATIONS` je runtime oprávnění od API 33. FCM zprávy s vysokou prioritou, které nevedou k viditelné notifikaci, se degradují. [firebase.google.com/docs/cloud-messaging/android-message-priority]

### Co pokryje knihovna

- **`expo-notifications` 58**: kategorie s volbami `opensAppToForeground`, `isAuthenticationRequired`, `isDestructive` a `textInput`, `interruptionLevel`, `threadIdentifier` (iOS od 58.0.0, Android od 58.1.1 i s automatickým InboxStyle souhrnem). [docs.expo.dev/versions/latest/sdk/notifications]
- **Mezery** (z mého čtení zdrojáku na `main`, *sekundární*):
  - Na iOS se nepoužívá inicializátor s ikonou, takže **akce nemají ikony**.
  - Na Androidu se **nikdy nevolá `setAuthenticationRequired`**, takže `isAuthenticationRequired` funguje jen na iOS.
  - Na iOS se událost pošle do JS a **`completionHandler()` se zavolá hned**. Síťové volání z JS potom systém může uspat. Pro akce, na kterých záleží, je to nespolehlivé.
  - `registerTaskAsync` reaguje na akci v ukončené aplikaci **jen na Androidu** (CHANGELOG 0.30.6).
- **Notification Service Extension:** target `notification-service` v `@bacons/apple-targets`. `expo-notification-service-extension-plugin` je od 1/2025 bez aktivity.

### Vlastní Swift (pilot)

- **Handler akcí** (~200–400 řádků): `UNUserNotificationCenterDelegate` přes Expo modul nebo AppDelegate subscriber. Přečte akci a text odpovědi, drží `beginBackgroundTask`, podepíše a odešle požadavek na API s tokenem z Keychainu (`kSecAttrAccessibleAfterFirstUnlock`, sdíleným přes App Group) a teprve pak zavolá `completionHandler`. JS se o výsledku dozví při dalším otevření aplikace.
- Ikony akcí (pár řádků, pokud kategorie registrujeme sami a ne přes expo-notifications).
- Volitelně NSE pro obrázky a zprávy ve stylu komunikace. Pro pilot není potřeba.

### Vlastní Kotlin (pilot)

- **Stavění notifikací s akcemi** (~300–500 řádků): `setAuthenticationRequired(true)`, RemoteInput, skupiny a kanály. Příchozí FCM data zprávu zobrazí nativní kód, ne expo-notifications. K tomu `BroadcastReceiver`, který akci předá do WorkManageru k odeslání.
- **Průhledná biometrická aktivita** pro peníze (viz 2b).

### Rozsah: **střední až velký** (13–21 dnů: kategorie a push 2–3, iOS handler 3–5, Android akce a biometrická aktivita 4–6, NSE 1–2, testy na zařízeních a u výrobců 3–5)

### 2b. Peníze a Face ID: rozpor s C6

> Doplněno 5. 12. 2026 (#276): podpis chce Face ID nebo kód telefonu (`.userPresence`), rozhodnutí zakladatele je v ADR 0033 (Consequences).

C6 říká: *ověření proběhne přímo na zamčené obrazovce, bez otevření aplikace*. Platformy nabízejí dvě cesty a ani jedna to nesplní celé.

| | A) Odemčení zařízení (`authenticationRequired`) | B) Biometrie aplikace + podpis |
|---|---|---|
| Otevře aplikaci | ne | **ano, na okamžik**: jen potvrzovací list, ne celá aplikace |
| Co ověří | že telefon odemkl jeho majitel (Face ID **nebo kód**) | Face ID / otisk (Class 3) **právě pro tuhle akci** |
| Když je telefon odemčený | **žádná výzva**, akce projde jedním ťuknutím | výzva vždy |
| Ochrana proti omylu „v kapse“ | ano (v kapse se telefon neodemkne) | ano |
| Ověří server, že schválil člověk | ne, jen „přišlo z jeho telefonu“ | **ano** (podpis klíčem, který bez biometrie nejde použít) |
| iOS | `.authenticationRequired` | `.foreground` + `.authenticationRequired` → list → `LAContext` → podpis klíčem ze Secure Enclave (`biometryCurrentSet`) |
| Android | `setAuthenticationRequired(true)` (jen nativně, expo-notifications to neumí) | `PendingIntent.getActivity` → průhledná `FragmentActivity` se `showWhenLocked` → BiometricPrompt `BIOMETRIC_STRONG` + `CryptoObject` → `finish()` |

**Doporučení:** pro tabulku „s ověřením“ z C6 použít **variantu B** a v C6 upravit text na: *„ověření obličejem proběhne z notifikace; telefon na okamžik ukáže jen potvrzení s částkou, ne celou aplikaci“*. Je to jediná cesta, kde Face ID opravdu proběhne pokaždé a server ho umí ověřit, a navíc dává řemeslníkovi ještě jednou vidět částku. Akce bez peněz zůstanou ve variantě A, tedy ťuknutí bez otevření. Že Android BiometricPrompt nad keyguardem funguje u všech výrobců, není jisté (Samsung, Xiaomi), takže to patří do spiku. Záložní postup je `requestDismissKeyguard` a pak výzva.

Server přijme schválení peněz **jen s platným podpisem zařízení** (nonce + hash akce). Samotné ťuknutí v notifikaci nikdy neschvaluje platbu.

### 2c. Seskupení se shrnutím

- `threadIdentifier` podle zákazníka nebo zakázky, souhrnná notifikace na Androidu (expo-notifications 58.1.1+) a `relevanceScore` u schválení. Bářina vlastní věta „a pár drobností, chceš je?“ je **náš obsah** (jedna souhrnná notifikace z backendu), ne systémové shrnutí. Systémová shrnutí přes `summaryArgument` jsou zastaralá a Apple Intelligence česky neumí.
- Time Sensitive jen pro opravdové schválení (požádat o capability). Communication notifications nepoužívat: jsou určené pro zprávy mezi lidmi a hrozí odmítnutí v App Review (můj úsudek).
- **Rozsah: malý.**

### Nejde

- Face ID, které si vyžádá aplikace, bez jakéhokoli UI aplikace (iOS i Android).
- Hlasová odpověď z notifikace jako **zvuk**: obě platformy dají jen nadiktovaný text.
- Vynucené ověření, když je telefon už odemčený (varianta A).
- Vypnout shrnutí od Apple Intelligence.

---

## 3. Widgety „ťukni a mluv“ (plocha a zamčená obrazovka)

### Ověřená fakta

**iOS:**
- Tlačítka ve widgetech (iOS 17+) spouští `perform()` intentu v procesu widgetu. V procesu aplikace běží jen intenty typu `LiveActivityIntent`, `AudioPlaybackIntent` apod. nebo s otevřením aplikace. [developer.apple.com/documentation/widgetkit/adding-interactivity-to-widgets-and-live-activities]
- **„On a locked device, buttons and toggles are inactive“**: na zamčeném telefonu tlačítka ve widgetech **nefungují**, a to ani u widgetů na zamčené obrazovce. **Ťuknutí na widget na zamčené obrazovce tedy vždy skončí odemčením a otevřením aplikace.** [tamtéž]
- Rozpočet obnovy widgetu je typicky 40–70 za den. Obnovy po ťuknutí na intent, v popředí aplikace a při aktivní audio session se nepočítají. [developer.apple.com/documentation/widgetkit/keeping-a-widget-up-to-date] Paměť extension je ~30 MB *(sekundární)*.
- **ControlWidget** (iOS 18+): ovládací prvek v Ovládacím centru, na zamčené obrazovce (místo svítilny a foťáku) a na **Action buttonu**, slouží k „quick actions, without having to open your app“. [developer.apple.com/documentation/swiftui/controlwidget], [WWDC24 10157]
- **`AudioRecordingIntent`** (iOS 18+): „you must start a Live Activity when you begin the audio recording and keep it active as long as you record audio. If you don't start a Live Activity, the audio recording stops.“ [developer.apple.com/documentation/appintents/audiorecordingintent]
- **`supportedModes`** (iOS 26) nahrazuje zastaralé `openAppWhenRun` a `ForegroundContinuableIntent`. [developer.apple.com/documentation/appintents/appintent/supportedmodes]
- **Hlášené problémy bez odpovědi Apple** *(sekundární)*: na iOS 26 v `AudioRecordingIntent` z Action buttonu na zamčeném telefonu selže `AVAudioSession.setActive(true)` (chyba 561015905) a předání do aplikace vynutí Face ID (7/2026). Start Live Activity z intentu končí „Target is not foreground“ (2/2026). Spuštění na odemčeném telefonu vypadá proveditelně, **studený start na zamčeném telefonu ověřený není**. [developer.apple.com/forums/thread/836958], [developer.apple.com/forums/thread/815725]
- Action button mají iPhone 15 Pro/Pro Max, všechny iPhone 16 (vč. 16e), všechny iPhone 17 a iPhone Air. [support.apple.com/guide/iphone/iph44c8b4227/26/ios/26]

**Android:**
- **Glance** 1.2.0 stabilní (26. 8. 2026). [developer.android.com/jetpack/androidx/releases/glance]
- Foreground službu jde spustit z pozadí, když uživatel pracuje s UI aplikace, výslovně i **s widgetem** (Android 12+). Android 14+ zakazuje vytvořit FGS typu `microphone` z pozadí (`SecurityException`), **výjimkou je ale mimo jiné „interacting with an app widget“** a notifikace. **Ťuknutí na widget tedy smí spustit nahrávací službu bez otevření aplikace.** `PendingIntent` widgetu musí mířit přímo na službu. Oklika přes receiver nebo JS task výjimku nejspíš ztratí (můj odhad, ověřit). [developer.android.com/develop/background-work/services/fgs/restrictions-bg-start (aktualizováno 28. 10. 2026)]
- **Dlaždice v rychlém nastavení** (TileService): na Androidu 14+ `startActivityAndCollapse` vyžaduje `PendingIntent`. Na zamčeném telefonu se volá `unlockAndRun()` nebo se spustí aktivita s povolením nad zámkem. Mezi výjimkami pro mikrofon dlaždice není, takže cesta vede přes malou aktivitu a teprve pak službu. [developer.android.com/develop/ui/views/quicksettings-tiles]
- **Widgety na zamčené obrazovce Androidu**: nejdřív Pixel Tablet, telefony od Android 16 QPR1/QPR2 (Pixel, 12/2025, *sekundární*). Ostatní výrobci se liší. Pro pilot s nimi nepočítat. [android-developers.googleblog.com/2025/03/widgets-on-lock-screen-faq.html]

### Co pokryje knihovna

- **`expo-widgets`**: widgety na ploše a na zamčené obrazovce iOS (`accessory*`) v JSX. **Android od SDK 58** (vlastní Hermes runtime pro widget). `onPress` tlačítka umí jen vrátit nové props widgetu. **Nahrávání ani upload nespustí**, tedy jen `widgetURL`/odkaz do aplikace. Controls v dokumentaci nejsou. [docs.expo.dev/versions/latest/sdk/widgets], [expo.dev/changelog/sdk-58]
- `react-native-android-widget` (v0.26.0, aktivní, Expo plugin) jako alternativa pro Android.
- Nahrávání v aplikaci zajistí `expo-audio`.

### Vlastní Swift

- **v1 (pilot):** `ControlWidget` „Bára poslouchá“, který jen otevře aplikaci do nahrávání (~50–100 řádků přes `@bacons/apple-targets`). Stejný intent použije App Shortcut (viz 5) a Action button.
- **v2 (po pilotu):** intent, který je zároveň `AudioRecordingIntent` i `LiveActivityIntent`: spustí Live Activity s tlačítkem Stop, nahrává přes `AVAudioRecorder` v procesu aplikace, nahraje soubor přes background `URLSession` s tokenem z App Group, `supportedModes = [.background, .foreground(.dynamic)]`, a když selže audio session, otevře aplikaci. Odhad ~500–800 řádků a hodně testů na zařízeních.

### Vlastní Kotlin

- **v1:** nic navíc (widget z expo-widgets s odkazem do aplikace, statická zkratka a dlaždice s aktivitou).
- **v2:** widget, jehož `PendingIntent` míří přímo na `RecordingService` (FGS `microphone`), trvalá notifikace s tlačítkem Stop a upload přes WorkManager. Odhad ~300–500 řádků. Na Androidu je to **oficiálně podporovaná** cesta, proto ji udělat jako první.

### Rozsah

- **v1: malý až střední** (5–7 dnů pro obě platformy).
- **Nahrávání bez otevření aplikace: velký** (iOS 8–12 dnů s nejistým výsledkem na zamčeném telefonu, Android 5–7 dnů).

### Doporučení pro pilot

Každý vstup (widget na ploše i na zamčené obrazovce, Control, Action button, zkratka na ikoně, dlaždice) vede **deep linkem rovnou na nahrávání** v aplikaci a nahrávání začne hned. Na zamčeném iPhonu to znamená Face ID a otevření, což uživatel stejně čeká. Funguje to všude a obchází všechna rizika výše. Nahrávání na pozadí bez UI přijde po pilotu, nejdřív na Androidu.

### Nejde

- Nahrávání z tlačítka widgetu na zamčeném iPhonu (tlačítka jsou neaktivní).
- Nahrávání uvnitř procesu widgetu (iOS potřebuje proces aplikace a Live Activity, JS widget na Androidu nespustí mikrofonní službu).
- Spolehlivý studený start nahrávání z Control nebo Action buttonu na zamčeném iPhonu (oficiálně povolený, hlášeně rozbitý na iOS 26).
- Widgety na zamčené obrazovce na většině Android telefonů mimo Pixel.

---

## 4. Sdílet › Bára

### Ověřená fakta

- **iOS Share Extension:** paměťový limit je podle Apple „výrazně nižší“ než u aplikace, konkrétní číslo neuvádí. Z crash logů vychází ~120 MB *(sekundární)*, takže velké obrázky v extension nedekódovat. Typy obsahu se omezují aktivačními klíči (`…ImageWithMaxCount`, `…FileWithMaxCount`, `…Text` apod.). `TRUEPREDICATE` App Review odmítá *(sekundární)*. [developer.apple.com/library/archive/…/ExtensibilityPG], [AppExtensionKeys]
- **Upload z extension na pozadí** je oficiálně podporovaný: background `URLSession` se `sharedContainerIdentifier` a **App Group**. Když extension skončí, iOS probudí aplikaci přes `handleEventsForBackgroundURLSession`. [ExtensibilityPG – ExtensionScenarios]
- **Otevřít hlavní aplikaci ze share extension oficiálně nejde.** `NSExtensionContext.open` funguje jen pro Today a iMessage extensions. Všechny knihovny typu „přesměruj do aplikace“ používají obezličku přes responder chain, což nese riziko v App Review a s příští verzí iOS. [developer.apple.com/documentation/foundation/nsextensioncontext/open(_:completionhandler:)]
- Pravidlo 4.4: extension bez reklam a bez IAP, uvedená v popisu aplikace. [developer.apple.com/app-store/review/guidelines]
- **Android:** stačí intent filtry `ACTION_SEND` / `ACTION_SEND_MULTIPLE` s MIME typy (ne `*/*`) a validace vstupu. **Direct Share** („Bára“ jako cíl v první řadě) jde od API 30 jen přes Sharing Shortcuts (`<share-target>` v `shortcuts.xml`, `pushDynamicShortcut`). [developer.android.com/training/sharing/receive], [developer.android.com/training/sharing/direct-share-targets]
- **Co posílají zdroje** *(sekundární, ověřit na zařízení)*:
  - Export chatu z WhatsAppu na iOS přijde jako **`.zip`** (`_chat.txt` + média). Android může poslat `.txt` a víc souborů naráz.
  - Jednotlivá zpráva přijde jako text, fotka jako JPEG.
  - Z Mailu se sdílejí přílohy jako soubory. Celý e-mail přes sdílení poslat nejspíš nejde, pro ten slouží přeposílací adresa.
  - **Musíme tedy přijímat zip, txt, pdf a obrázky.**

### Co pokryje knihovna

- **`expo-share-intent`** (achorein, **9.0.0 z 21. 10. 2026**, podporuje SDK 58): nejzralejší. Nastaví aktivační pravidla, Android intent filtry a App Group a obsah předá aplikaci, která se otevře. Vlastní UI v extension neumí. Verze 8.0.1 opravila path traversal v názvu souboru na Androidu. [github.com/achorein/expo-share-intent]
- **`expo-sharing` 58** nově umí sdílení i přijímat (`useIncomingShare`), ale je **experimentální**, sama dokumentace upozorňuje, že otevírání aplikace Apple oficiálně nepodporuje, a na Androidu má otevřené chyby (#51646, #51648, #51839). Sledovat, zatím nebrat. [docs.expo.dev/versions/latest/sdk/sharing]
- **`expo-share-extension`** (MaxAst, RN UI uvnitř extension): bez verze pro SDK 58, hlášené pády na SDK 57 a s New Architecture, a RN + Hermes v limitu ~120 MB je riziko. **Nebrat.** `react-native-share-menu` je mrtvý (poslední release 2022).

### Vlastní Swift

- **Pilot: nic.** Stačí expo-share-intent.
- **Po pilotu (volitelně):** nativní share extension přes `@bacons/apple-targets` s malým SwiftUI („Ke kterému zákazníkovi?“ nebo „Bára to pozná“) a uploadem na pozadí. Odpadne tím nepodporované přesměrování do aplikace. ~300–500 řádků.

### Vlastní Kotlin

- **Pilot: nic.**
- **Po pilotu:** Direct Share cíl „Bára“ (config plugin + ~100 řádků).

### Rozsah: **malý** (2–3 dny, včetně zpracování zip/txt/pdf a testů s Mailem a WhatsAppem). Nativní varianta je střední (+3–5 dnů iOS, +1–2 dny Android).

### Nejde

- Oficiálně podporované otevření aplikace ze share extension. Funguje to, ale je to obezlička.
- Sdílení celého e-mailu z Mailu (nejspíš, ověřit).

---

## 5. Hlasová zkratka systému (Siri, App Shortcuts, Action button; Android)

### Ověřená fakta

- **Siri česky neumí.** Na seznamu jazyků Siri ani Apple Intelligence čeština není. Česká diktace existuje, ale ne na zařízení. **Česká hlasová fráze typu „Hej Siri, řekni Báře…“ tedy nejde.** Uživatel by musel mít Siri v angličtině. [apple.com/ios/feature-availability]
- **App Shortcuts** (`AppShortcutsProvider`) fungují bez nastavení i mimo Siri: ve Spotlightu, v aplikaci Zkratky, na **Action buttonu** a přes Back Tap. Limit je 10 zkratek a fráze musí obsahovat název aplikace. [developer.apple.com/documentation/appintents/app-shortcuts], [docs.expo.dev/versions/latest/sdk/app-intents]
- **`expo-app-intents`** (alpha v SDK 58): intenty se píšou ve Swiftu (inline moduly) a `perform()` předává volání do JS jednosměrně přes frontu. Příklad v dokumentaci otevírá aplikaci. [expo.dev/changelog/sdk-58-beta]
- **Android:**
  - Google Assistant App Actions dokumentace nemá banner o ukončení, ale podporu češtiny se ověřit nepodařilo. Zprávy o vypínání Assistantu v 2026 si odporují *(sekundární)*.
  - Gemini + **AppFunctions** je experimentální preview (Android 16+), integrace s Gemini jen v uzavřeném programu. [developer.android.com/ai/appfunctions (22. 10. 2026)]
  - Statické a dynamické zkratky (`ShortcutManager`, podržení ikony) fungují všude.
  - Postranní tlačítko Samsungu umí otevřít aplikaci (dvojklik nebo podržení). [samsung.com/ph/support/…/side-button]

### Co pokryje knihovna

- `expo-app-intents` (alpha) nebo rovnou target `app-intent` / Control v `@bacons/apple-targets`. Statické zkratky na Androidu přes config plugin (`shortcuts.xml`).

### Vlastní Swift

- Jeden `AppIntent` „Mluvit s Bárou“ (otevře aplikaci do nahrávání) a `AppShortcutsProvider`. Sdílí se s Control z bodu 3. ~50–100 řádků.

### Vlastní Kotlin

- Nic. Stačí statická zkratka „Mluvit s Bárou“ v `shortcuts.xml` (config plugin).

### Rozsah: **malý** (1–2 dny navíc k bodu 3)

### Nejde

- Česká hlasová fráze pro Siri nebo Apple Intelligence.
- Spolehlivá česká fráze pro Google Assistant nebo Gemini (neověřeno, nepočítat s ní).
- „Hlasová zkratka“ v pilotu tedy znamená **fyzické tlačítko** (Action button, postranní tlačítko Samsungu) a ikonu nebo zkratku, které otevřou nahrávání. Do návrhu UI (A10) je potřeba propsat, že řemeslník Báru nevolá hlasem, ale tlačítkem.

---

## 6. Biometrie v aplikaci a kontakty

### 6a. Biometrie

**Ověřená fakta:**
- **`expo-local-authentication` 58** je jen UI ověření, **není vázané na kryptografii**. Volby: `biometricsSecurityLevel` (`weak`/`strong` = Android Class 2/3), `disableDeviceFallback`, `requireConfirmation`. Bez `NSFaceIDUsageDescription` (plugin `faceIDPermission`) iOS spadne na kód. [docs.expo.dev/versions/latest/sdk/local-authentication]
- **`expo-secure-store` `requireAuthentication`** odpovídá iOS `biometryCurrentSet` a Android `setUserAuthenticationRequired(true)`. Po změně biometrie se hodnota zneplatní. Ukládá tajemství, **podepisovat neumí**. [docs.expo.dev/versions/latest/sdk/securestore], [developer.apple.com/documentation/security/secaccesscontrolcreateflags/biometrycurrentset]
- Na Androidu nese `CryptoObject` objekt `Signature` a klíče s ověřením při každém použití jsou určené pro „high-value transactions“. Na API ≤ 29 nejde kombinace `BIOMETRIC_STRONG | DEVICE_CREDENTIAL`. [developer.android.com/identity/sign-in/biometric-auth (12. 10. 2026)]
- Knihovny pro podpis:
  - `react-native-biometrics` (SelfLender) je opuštěná (2022).
  - **`@sbaiahmed1/react-native-biometrics`** 0.17.0 (22. 10. 2026, aktivní, Expo plugin): klíče EC256 v Secure Enclave, `biometryCurrentSet`. U Androidu neuvádí vazbu na `CryptoObject` ani attestaci, **před použitím projít audit**.

**Doporučení:** při registraci zařízení vygenerovat klíč P-256 (Secure Enclave / StrongBox-TEE) s ověřením při každém použití a veřejný klíč poslat na server, ideálně s App Attest a Android Key Attestation (to jsem v tomto kole neověřoval). Při schválení peněz: server pošle nonce + hash akce, aplikace po LAContext / BiometricPrompt podepíše a server ověří. **Vlastní malý Expo modul** (~150 řádků Swift + ~150 řádků Kotlin) je pro peníze bezpečnější než nezaudovaná knihovna. Sdílí se s 2b.

**Rozsah: malý** (4–6 dnů včetně serverové verifikace, společně s 2b).

### 6b. Kontakty pro rozlišení soukromých hovorů

**Ověřená fakta:**
- **`expo-contacts` 58** umí **omezený přístup z iOS 18**: `accessPrivileges: 'all' | 'limited' | 'none'`, `presentAccessPicker()` a komponentu `ContactAccessButton`. Má i stránkování (`Contact.getAll({limit, offset})`) a `addContactsChangeListener` (na Androidu se zpožděním 5–7 s, může přijít dvakrát). Android potřebuje `READ_CONTACTS`. [docs.expo.dev/versions/latest/sdk/contacts]
- **Důsledek omezeného přístupu:** čísla, která uživatel nesdílel, vypadají jako „není v kontaktech“, takže by je Bára brala jako zákazníky. Potřebujeme stav „nevím, jestli je to soukromé“ a ruční označení „soukromé“ (navazuje na B4).
- **App Store 5.1.2(iv):** „Do not use information from Contacts … to build a contact database for your own use or for sale“. Dál platí 5.1.1(iii) (kde to jde, použít výběr místo plného přístupu), 5.1.2(i) (nepřenášet bez svolení) a 5.1.2(v) (kontakty neoslovovat). Nahrání čísel uživatele pro funkci pro tohoto uživatele s jasným souhlasem je obhajitelné, data ale musí být oddělená per uživatel a nikdy se nesmí párovat napříč uživateli. [developer.apple.com/app-store/review/guidelines]
- **Google Play:** kontakty jsou osobní a citlivá data a **před systémovou výzvou musí být výrazné vysvětlení v aplikaci** (zásady ochrany soukromí nestačí). Dál souhlas, žádný prodej a pravdivý Data safety formulář. [support.google.com/googleplay/android-developer/answer/10144311] `READ_CONTACTS` podle mého poznatku není na seznamu oprávnění s deklaračním formulářem (na rozdíl od SMS a Call Logu), v tomto kole neověřeno.
- **„Server se zeptá aplikace během zvonění“ nefunguje spolehlivě**: tiché pushe nemají zaručené doručení. **Synchronizovat předem:** čísla normalizovat na E.164, hashovat HMAC s klíčem per uživatel a posílat rozdíly při otevření aplikace nebo změně kontaktů. Hash telefonního čísla jde hrubou silou zvrátit, takže podle GDPR jde o pseudonymizovaná osobní data, ne anonymní *(sekundární)*.
- Call Directory extension ani `CallScreeningService` nejsou potřeba: působí jen na hovory, které zvoní na telefonu, a naše hovory jdou přesměrované do backendu.

**Swift ani Kotlin:** nic. **Rozsah: malý až střední** (3–4 dny, hlavně vysvětlující obrazovky, UX omezeného přístupu, delta sync a endpoint).

---

## Souhrn nativního kódu pro pilot (1. 4. 2027)

| Nativní kus | Swift | Kotlin | Nástroj | Pilot |
|---|---|---|---|---|
| Handler akcí notifikací (odeslání na pozadí, token z App Group) | ~200–400 ř. | ~300–500 ř. (builder, receiver, WorkManager) | lokální Expo modul | **ano** |
| Podpis biometrickým klíčem + potvrzovací list / průhledná aktivita | ~150–250 ř. | ~200–350 ř. | lokální Expo modul | **ano** |
| Live Activity „další zastávka“ | 0 (expo-widgets) až ~100 ř. | trvalá notifikace ~150–300 ř. (nebo Voltra) | expo-widgets / Voltra | **ano** |
| Control + App Shortcut „Mluvit s Bárou“ (otevře nahrávání) | ~100–150 ř. | 0 (shortcuts.xml) | `@bacons/apple-targets` | **ano** |
| Widgety (plocha, zamčená obrazovka iOS) | 0 (JSX) | 0 (JSX, SDK 58) | expo-widgets | **ano** |
| Share | 0 | 0 | expo-share-intent | **ano** |
| Kontakty | 0 | 0 | expo-contacts | **ano** |
| Nahrávání bez otevření aplikace | ~500–800 ř. | ~300–500 ř. | apple-targets + modul | **po pilotu** (Android první) |
| Vlastní share extension s uploadem | ~300–500 ř. | Direct Share ~100 ř. | apple-targets | po pilotu |
| Android Live Updates (čip, ProgressStyle) | – | ~200 ř. | modul / Voltra | po pilotu |
| Notification Service / Content Extension | ~100–300 ř. | – | apple-targets | po pilotu, dle potřeby |

- **Pilot celkem:** ~600–1 150 řádků Swiftu a ~650–1 150 řádků Kotlinu (odhad), v 5–7 modulech nebo targetech. Plus backend: APNs Live Activity odesílač, FCM data zprávy, ověření podpisu, sync kontaktů.
- **Čas:** notifikace 13–21 dnů, Live Activity + Android notifikace 9–14, widgety a zkratky v1 6–9, share 2–3, biometrie (nad 2b) 2–3, kontakty 3–4. **Zhruba 35–55 člověkodnů**, tedy 7–11 týdnů jednoho člověka s agenty. Je to podstatná část rozpočtu do pilotu, ale netýká se volby RN. Stejné extensions by se psaly i v čistě nativní aplikaci, a to ve dvou jazycích dvakrát i pro hlavní UI.
- **Nejvíc práce a nejistoty** jsou notifikace s penězi (2b) a nahrávání na pozadí (3 v2). První je jádro produktu („většina rozhodnutí na zamčené obrazovce“), proto patří do pilotu. Druhé jde za pilot odložit bez ztráty smyslu: deep link do nahrávání stojí uživatele jedno odemčení.

## Závěr: drží „React Native od prvního dne“?

**Ano, drží (jistota ~80 %).** Důvody:

1. **Nic z požadovaného nevyžaduje, aby hlavní aplikace byla nativní.** Live Activity, widgety, Controls, App Intents, share a notification extensions jsou na iOS **samostatné targety** ve Swiftu nebo SwiftUI bez ohledu na framework hlavní aplikace. `@bacons/apple-targets` je drží v CNG a `expo-widgets` (stabilní, SDK 56+) dokonce většinu UI widgetů a Live Activity napíše v JSX. Na Androidu je všechno Kotlin modul za Expo Modules API.
2. **Jediná skutečná daň za RN** je, že na JS se nedá spolehnout na pozadí: handler akce v notifikaci (`expo-notifications` na iOS hned volá `completionHandler`), nahrávání z intentu a upload z extension. Tyto kusy se píšou nativně a jsou malé a dobře ohraničené.
3. **Tvrdé limity jsou platformní, ne RN:** Siri česky, Face ID aplikace bez UI aplikace, neaktivní tlačítka widgetů na zamčeném iPhonu a 8hodinový limit Live Activity by stejně narazily na čistě nativní aplikaci.

**Co přepsat v návrhu UI:**
- **C6:** Face ID u peněz = ťuknutí v notifikaci → **krátký potvrzovací list s částkou a Face ID** (ne „bez otevření aplikace“). Akce bez peněz zůstávají bez otevření.
- **A10:** „hlasová zkratka systému“ = **tlačítko** (Action button / postranní tlačítko / widget / ovládací prvek), ne hlasová fráze. Česká Siri není.
- **A10 / 5.2:** mikrofon na zamčené obrazovce v pilotu **otevře aplikaci rovnou do nahrávání** (po Face ID). Nahrávání bez odemčení až po pilotu.
- **Android „trvalá informace o další zastávce“:** obyčejná trvalá notifikace, kterou jde zavřít. Live Updates jen pro „na cestě“ nebo „na zakázce“ (Google odmítá nadcházející události v kalendáři).

**Odložit za pilot:** nahrávání bez otevření aplikace (iOS i Android), vlastní share extension, Android Direct Share, Android Live Updates a Notification Content Extension. Žádná plocha není tak nativní, že by kvůli ní mělo smysl měnit rozhodnutí o RN. Nejblíž je nahrávání z Action buttonu na zamčeném iPhonu, a to je problém platformy.

**Spike na skutečných zařízeních (doporučeno v týdnu 1–2 fáze 1, ~3–4 dny):**
1. iOS: akce `.authenticationRequired` s nativním handlerem v ukončené aplikaci, odeslání na API do 30 s.
2. Android: BiometricPrompt v průhledné aktivitě nad zámkem na Pixelu, Samsungu a Xiaomi.
3. Live Activity: start ráno, update přes APNs z Laravelu, restart po 8 h přes push-to-start.
4. Expo SDK 58 + `@bacons/apple-targets` + `expo-widgets` v jednom projektu (žádný konflikt targetů, EAS build).
5. Volitelně: Control + `AudioRecordingIntent` na odemčeném a zamčeném iPhonu (iOS 26/27), aby bylo jasné, jak daleko je v2.

## Rizika a otevřené otázky

1. **expo-notifications a Android `setAuthenticationRequired`**: zjištěno čtením zdrojáku, ne z dokumentace. Při spiku ověřit. Pokud Expo doplní, ubude Kotlinu.
2. **Voltra vs. expo-widgets**: Voltra pokrývá i Android Live Updates, ale je mladší a z inkubátoru. Pro pilot stačí expo-widgets na iOS a jednoduchá Android notifikace, Voltru přehodnotit u Live Updates.
3. **App Review**: share extension, která otevírá aplikaci (obezlička), Time Sensitive capability, nahrávání kontaktů (5.1.2). Připravit texty do review notes.
4. **OEM Android** (Samsung, Xiaomi): biometrie nad zámkem, zavírání trvalých notifikací, agresivní uspávání WorkManageru.
5. **iOS 27**: tento dokument vychází hlavně z dokumentace k iOS 26 a hlášení z 2026. Změny v App Intents a Live Activity v iOS 27 nebyly samostatně procházeny.
6. **Attestace klíče** (App Attest, Android Key Attestation) pro schvalování peněz: v tomto kole neověřeno.

## Zdroje

Přístup ke všem 1. 11. 2026, pokud není uvedeno jinak.

**Expo / RN**
- Expo SDK 58: https://expo.dev/changelog/sdk-58 ; SDK 58 beta: https://expo.dev/changelog/sdk-58-beta
- expo-widgets: https://docs.expo.dev/versions/v58.0.0/sdk/widgets ; blog: https://expo.dev/blog/ios-widgets-and-live-activities-in-expo
- Live Activities end-to-end (1. 10. 2026): https://expo.dev/blog/live-activities-with-expo-end-to-end-client-and-backend
- expo-notifications: https://docs.expo.dev/versions/latest/sdk/notifications ; zdroják `ExpoNotificationBuilder.kt`, `TriggerRecords.swift`, `EmitterModule` (github.com/expo/expo, větev main)
- expo-app-intents: https://docs.expo.dev/versions/latest/sdk/app-intents
- expo-sharing: https://docs.expo.dev/versions/latest/sdk/sharing
- expo-local-authentication: https://docs.expo.dev/versions/latest/sdk/local-authentication ; expo-secure-store: https://docs.expo.dev/versions/latest/sdk/securestore
- expo-contacts: https://docs.expo.dev/versions/latest/sdk/contacts
- @bacons/apple-targets: https://github.com/EvanBacon/expo-apple-targets
- Voltra: https://github.com/callstackincubator/voltra
- expo-share-intent: https://github.com/achorein/expo-share-intent ; expo-share-extension: https://github.com/MaxAst/expo-share-extension
- Notifee (archivováno): https://github.com/invertase/notifee ; react-native-notify-kit: https://github.com/marcocrupi/react-native-notify-kit
- @sbaiahmed1/react-native-biometrics: https://github.com/sbaiahmed1/react-native-biometrics
- react-native-android-widget: https://github.com/sAleksovski/react-native-android-widget
- software-mansion-labs/expo-live-activity (archivováno): https://github.com/software-mansion-labs/expo-live-activity

**Apple**
- ActivityKit: https://developer.apple.com/documentation/activitykit ; https://developer.apple.com/documentation/activitykit/displaying-live-data-with-live-activities ; https://developer.apple.com/documentation/activitykit/starting-and-updating-live-activities-with-activitykit-push-notifications
- Plánovaný start (iOS 26): https://developer.apple.com/documentation/activitykit/activity/request(attributes:content:pushtype:style:alertconfiguration:start:)
- Notifikace: https://developer.apple.com/documentation/usernotifications/unnotificationactionoptions/authenticationrequired ; https://developer.apple.com/documentation/usernotifications/handling-notifications-and-notification-related-actions ; https://developer.apple.com/documentation/usernotifications/untextinputnotificationaction ; https://developer.apple.com/documentation/usernotifications/unnotificationserviceextension ; https://developer.apple.com/documentation/usernotifications/unnotificationinterruptionlevel/timesensitive ; https://developer.apple.com/documentation/usernotifications/implementing-communication-notifications ; https://developer.apple.com/documentation/usernotifications/pushing-background-updates-to-your-app
- LocalAuthentication: https://developer.apple.com/documentation/localauthentication/laerror-swift.struct/code/notinteractive ; https://developer.apple.com/documentation/security/secaccesscontrolcreateflags/biometrycurrentset
- WidgetKit: https://developer.apple.com/documentation/widgetkit/adding-interactivity-to-widgets-and-live-activities ; https://developer.apple.com/documentation/widgetkit/keeping-a-widget-up-to-date ; https://developer.apple.com/documentation/swiftui/controlwidget ; WWDC24 10157: https://developer.apple.com/videos/play/wwdc2024/10157/
- App Intents: https://developer.apple.com/documentation/appintents/audiorecordingintent ; https://developer.apple.com/documentation/appintents/liveactivityintent ; https://developer.apple.com/documentation/appintents/appintent/supportedmodes ; https://developer.apple.com/documentation/appintents/app-shortcuts
- Fóra (sekundární): https://developer.apple.com/forums/thread/836958 ; https://developer.apple.com/forums/thread/815725
- App Extensions: https://developer.apple.com/library/archive/documentation/General/Conceptual/ExtensibilityPG/ ; https://developer.apple.com/documentation/foundation/nsextensioncontext/open(_:completionhandler:)
- Jazyky Siri, Apple Intelligence, diktace: https://www.apple.com/ios/feature-availability/
- Action button (iOS 26): https://support.apple.com/en-bh/guide/iphone/aside/iph44c8b4227/26/ios/26
- App Store Review Guidelines (4.4, 5.1.1, 5.1.2): https://developer.apple.com/app-store/review/guidelines/

**Android / Google**
- Live Updates: https://developer.android.com/develop/ui/views/notifications/live-update ; ProgressStyle: https://developer.android.com/about/versions/16/features/progress-centric-notifications ; MetricStyle: https://developer.android.com/develop/ui/views/notifications/metric-style
- Android 14 změny (ongoing, tile): https://developer.android.com/about/versions/14/behavior-changes-all ; https://developer.android.com/about/versions/14/behavior-changes-14
- FGS: https://developer.android.com/develop/background-work/services/fgs/restrictions-bg-start ; https://developer.android.com/develop/background-work/services/fgs/service-types
- Notifikace: https://developer.android.com/reference/android/app/Notification.Action.Builder ; https://developer.android.com/develop/ui/views/notifications/build-notification
- Biometrie: https://developer.android.com/reference/androidx/biometric/BiometricPrompt ; https://developer.android.com/identity/sign-in/biometric-auth
- Glance: https://developer.android.com/jetpack/androidx/releases/glance ; Quick Settings: https://developer.android.com/develop/ui/views/quicksettings-tiles
- Widgety na zamčené obrazovce (6. 3. 2025): https://android-developers.googleblog.com/2025/03/widgets-on-lock-screen-faq.html ; Android 16 QPR2 (sekundární): https://www.androidauthority.com/android-16-qpr2-beta-3-features-3607353
- Assistant / AppFunctions: https://developer.android.com/develop/devices/assistant/overview ; https://developer.android.com/ai/appfunctions
- Sdílení: https://developer.android.com/training/sharing/receive ; https://developer.android.com/training/sharing/direct-share-targets
- FCM priorita: https://firebase.google.com/docs/cloud-messaging/android-message-priority
- Google Play User Data: https://support.google.com/googleplay/android-developer/answer/10144311
- Samsung postranní tlačítko: https://www.samsung.com/ph/support/mobile-devices/how-to-customize-the-side-button-with-new-features-on-your-galaxy-phone-and-tablet/

**Backend**
- laravel-notification-channels/apn: https://github.com/laravel-notification-channels/apn ; edamov/pushok: https://github.com/edamov/pushok
