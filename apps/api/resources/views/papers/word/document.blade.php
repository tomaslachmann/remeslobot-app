{{-- Dokument firmy pro Word (#2287), vstup pandocu. Data jsou táž jako pro PDF (`Papers/Pdf/PaperPdf`), `$text` píše text
     s konci řádků. Druh bloku je šablona `blocks/<druh>.blade.php`; tady se podle druhu nic nevětví. --}}
<!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
</head>
<body>
    <p>datum: {{ $date }}</p>
    <table>
        <tbody>
            <tr>
                @foreach (['Zhotovitel' => $company, 'Zákazník' => $customer] as $label => $party)
                    <td>{{ $label }}<br><strong>{{ $text($party['name']) }}</strong>
                        @foreach (array_filter([
                            $party['street'], $party['city'], $party['country'],
                            $party['ico'] === null ? null : "IČO {$party['ico']}", $party['dic'] === null ? null : "DIČ {$party['dic']}",
                        ]) as $line)
                            <br>{{ $text($line) }}
                        @endforeach
                    </td>
                @endforeach
            </tr>
        </tbody>
    </table>
    @foreach ($blocks as $block)
        @include('papers.word.blocks.'.$block['type'], ['slots' => $block['slots']])
    @endforeach
</body>
</html>
