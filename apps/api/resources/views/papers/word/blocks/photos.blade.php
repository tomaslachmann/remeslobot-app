{{-- Fotky (`PhotosBlock`) po dvou vedle sebe; fotka, kterou vložit nejde, má poznámku se stejným číslem jako v PDF. --}}
@foreach (array_chunk(array_filter($slots['file_ids'], fn (string $id): bool => $images[$id]['file'] !== null), 2) as $pair)
    <p>@foreach ($pair as $id)<img src="{{ $images[$id]['file'] }}" alt="" width="48%"> @endforeach</p>
@endforeach
@foreach ($slots['file_ids'] as $id)
    @if ($images[$id]['file'] === null)
        <p>Fotku č. {{ array_search($id, array_keys($images), true) + 1 }} se nepodařilo vložit do Wordu.</p>
    @endif
@endforeach
