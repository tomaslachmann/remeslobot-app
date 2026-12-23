// Fotky (`PhotosBlock`) po dvou vedle sebe; fotka, kterou PDF vložit neumí, má místo obrázku poznámku.
// TODO(#2290): stejná mřížka je v `handover/main.typ`, zmizí s ním.
#import "../parts/theme.typ": *

#let render(slots, images) = {
  let photos = slots.file_ids.map(id => images.at(id))
  grid(
    columns: (1fr, 1fr),
    gutter: 10pt,
    ..photos.filter(photo => photo.file != none).map(photo => image("/attachments/" + photo.file, width: 100%, height: 200pt, fit: "contain")),
  )
  for photo in photos.filter(photo => photo.note != none) {
    v(6pt, weak: true)
    text(size: 9.5pt, fill: muted, photo.note)
  }
}
