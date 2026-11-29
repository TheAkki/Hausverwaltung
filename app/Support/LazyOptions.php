<?php

namespace App\Support;

/**
 * Listen für nachgeladene Auswahllisten (resources/js/lazy-select.js): Eine Liste steht
 * einmal als JSON auf der Seite, jede Auswahl rendert nur ihre gewählte Option und
 * einen versteckten Platzhalter mit der längsten Bezeichnung (für die Breite).
 */
final class LazyOptions
{
    /**
     * @template T
     *
     * @param  iterable<T>  $items
     * @param  callable(T): (int|string)  $value
     * @param  callable(T): string  $label
     * @return list<array{value: int|string, label: string}>
     */
    public static function list(iterable $items, callable $value, callable $label): array
    {
        $list = [];

        foreach ($items as $item) {
            $list[] = ['value' => $value($item), 'label' => (string) $label($item)];
        }

        return $list;
    }

    /**
     * Die längste Bezeichnung der Liste (nach Zeichen), '' bei leerer Liste.
     *
     * @param  list<array{value: int|string, label: string}>  $list
     */
    public static function longestLabel(array $list): string
    {
        $longest = '';

        foreach ($list as $item) {
            if (mb_strlen($item['label']) > mb_strlen($longest)) {
                $longest = $item['label'];
            }
        }

        return $longest;
    }
}
