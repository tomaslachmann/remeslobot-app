// Společný vzhled tištěných dokumentů podle designu sekce 19 (docs/design/bara): A4, černobílý,
// písma z repa (#1448). Míry jsou v bodech; design má stránku 595 × 842 px, tedy px = pt.
// Části v této složce neznají doklad (žádný QR, VS ani texty dokladu), použije je i nabídka (#1457)
// a předávací protokol (#279).

// Typst 0.15.1 jmenuje proměnné písmo Bricolage podle výchozí instance (`typst fonts --variants`).
// Znak, který první písmo nemá, vezme Typst z dalšího v pořadí. Noto Sans je poslední, jen pro azbuku a další znaky mimo
// obě hlavní písma (rozhodnutí zakladatele 23. 12. 2026); latinka zůstává v hlavních. Tučnost nastaví Typst u všech stejně.
#let display-font = ("Bricolage Grotesque 96pt", "Plus Jakarta Sans", "Noto Sans")
#let body-font = ("Plus Jakarta Sans", "Bricolage Grotesque 96pt", "Noto Sans")

#let ink = rgb("#1a1a1a")
#let muted = rgb("#6a6a6a")
#let quiet = rgb("#8a8a8a")
#let border = rgb("#e5e5e5")
#let hairline = rgb("#eeeeee")

// Mezera mezi sloupci a mezi bloky stránky.
#let gutter = 22pt

// Písmo nadpisů: malé tučné s prostrkáním; text nechá, jak je napsaný.
#let label-text(content) = text(size: 9.5pt, weight: 700, tracking: 0.08em, fill: muted, content)

// Pevný nadpis bloku šablony („DODAVATEL“, „POLOŽKA“) velkými písmeny.
#let caption(content) = label-text(upper(content))

// Řádek „popisek … hodnota“; prázdná hodnota (`none`) řádek vynechá.
#let fact(label, value, strong: false) = if value != none {
  grid(
    columns: (auto, 1fr),
    column-gutter: 10pt,
    text(fill: muted, label),
    align(right, if strong { text(weight: 700, value) } else { value }),
  )
}

// Text od uživatele (název položky, strany, poznámka) se tiskne, jak ho napsal (review #1469):
// - bez kontextových záměn písma: Plus Jakarta Sans jinak udělá z „3x25“ „3×25“;
// - se zadanou šířkou `width` se slovo, které se do ní nevejde (URL, kód výrobku), smí zalomit kdekoli,
//   aby nepřejelo sousední sloupec. Mezera nulové šířky jde jen do takového slova, slovo, které se vejde,
//   zůstane v textu PDF celé (kopírování, hledání). Technická úprava textu, ne práce s jazykem.
// Měří se v `context`, tedy písmem a velikostí, kterými se slovo opravdu vysází.
#let as-written(value, width: none) = if type(value) != str { value } else {
  context text(features: (calt: 0), if width == none { value } else {
    value.split(" ").map(word => if measure(word).width > width { word.clusters().join("\u{200B}") } else { word }).join(" ")
  })
}

// Věta pod částkou (neplátce, § 92e): šedá, tisknutá jak je napsaná, tečka na konci nesmí viset za pravý okraj
// (`overhang`), jinak přečnívá okraj částky. Společné pro doklad i nabídku.
#let notice-text(value) = text(size: 10pt, fill: muted, overhang: false, as-written(value))
