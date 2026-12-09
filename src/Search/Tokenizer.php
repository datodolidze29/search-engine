<?php

namespace App\Search;

final class Tokenizer
{
    // NEW: words so common they say nothing about what a doc is about
    private const STOP_WORDS = ["the", "a", "an", "of", "is", "and", "or", "to", "in", "on", "so", "why", "after"];

    /** "Bitcoin hits $50K!" becomes ["bitcoin", "hits", "50k"] */
    public function tokenize(string $text): array
    {
        $text = mb_strtolower($text);
        $words = preg_split("/[^\p{L}\p{N}]+/u", $text, -1, PREG_SPLIT_NO_EMPTY);

        // NEW: drop stop words; array_values re-numbers the keys 0, 1, 2...
        return array_values(array_filter($words, fn(string $w) => !in_array($w, self::STOP_WORDS, true)));
    }
}
