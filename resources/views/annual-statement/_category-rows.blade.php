{{--
    Zeilen des Kategorienbaums im Jahresabschluss (rekursiv): je Knoten die eigene Summe
    und die Summe einschließlich aller Unterkategorien. $nodes = Knoten einer Ebene,
    $depth = Einrücktiefe.
--}}
@foreach ($nodes as $node)
    <tr @class(['font-medium' => $depth === 0, 'text-gray-600' => $depth > 0])>
        <td class="py-1" style="padding-left: {{ 0.5 + $depth * 1.25 }}rem">
            {{ $node['name'] }}
            @if ($node['synthetic'])
                <span class="text-xs text-gray-400">({{ __('alle abrechnungsrelevanten Kategorien') }})</span>
            @endif
        </td>
        <td class="py-1 text-right whitespace-nowrap">{{ $node['synthetic'] ? '' : euro($node['own']).' €' }}</td>
        <td class="py-1 text-right whitespace-nowrap">{{ euro($node['total']) }} €</td>
    </tr>
    @include('annual-statement._category-rows', ['nodes' => $node['children'], 'depth' => $depth + 1])
@endforeach
