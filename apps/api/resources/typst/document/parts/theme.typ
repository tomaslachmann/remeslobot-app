// Společný vzhled tištěných dokumentů podle designu sekce 19 (docs/design/bara): A4, černobílý,
// písma z repa (#1448). Míry jsou v bodech; design má stránku 595 × 842 px, tedy px = pt.
// Části v této složce neznají doklad (žádný QR, VS ani texty dokladu), použije je i nabídka (#1457)
// a předávací protokol (#279).

// Typst 0.15.1 jmenuje proměnné písmo Bricolage podle výchozí instance (`typst fonts --variants`).
#let display-font = "Bricolage Grotesque 96pt"
#let body-font = "Plus Jakarta Sans"

#let ink = rgb("#1a1a1a")
#let muted = rgb("#6a6a6a")
#let quiet = rgb("#8a8a8a")
#let border = rgb("#e5e5e5")
#let hairline = rgb("#eeeeee")

// Mezera mezi sloupci a mezi bloky stránky.
#let gutter = 22pt

// Nadpis bloku („DODAVATEL“, „POLOŽKA“): malé tučné písmo s prostrkáním.
#let caption(content) = text(size: 9.5pt, weight: 700, tracking: 0.08em, fill: muted, upper(content))

// Řádek „popisek … hodnota“; prázdná hodnota (`none`) řádek vynechá.
#let fact(label, value, strong: false) = if value != none {
  grid(
    columns: (auto, 1fr),
    column-gutter: 10pt,
    text(fill: muted, label),
    align(right, if strong { text(weight: 700, value) } else { value }),
  )
}

// Nouzové zalomení: slovo delší než 20 znaků (URL, kód výrobku) se smí zalomit kdekoli, aby nepřejelo
// sousední sloupec. Technická úprava textu (mezera nulové šířky mezi grafémy), ne práce s jazykem.
#let breakable(value) = if type(value) == str {
  value.split(" ").map(word => if word.clusters().len() > 20 { word.clusters().join("\u{200B}") } else { word }).join(" ")
} else { value }
