<?php

namespace App\Search;

final class InvertedIndex
{
    /** word => [docId => how many times the word appears in that doc] */
    private array $index = [];

    /** docId => original text */
    private array $docs = [];

    public function __construct(private Tokenizer $tokenizer) {}

    public function add(int $id, string $text): void
    {
        $this->docs[$id] = $text;

        foreach ($this->tokenizer->tokenize($text) as $word) {
            $this->index[$word][$id] = ($this->index[$word][$id] ?? 0) + 1;
        }
    }

    public function search(string $query): array
    {
        // NEW: array_unique so "bitcoin bitcoin" doesn't double-count
        $words = array_values(array_unique($this->tokenizer->tokenize($query)));
        if (!$words) {
            return [];
        }

        // NEW: rarest word first = shortest list to walk
        usort($words, fn($a, $b) => count($this->index[$a] ?? []) <=> count($this->index[$b] ?? []));

        // 1. Walk ONLY the rarest word's docs; check the other words with isset (O(1) hash lookup)   // NEW
        $ids = [];
        foreach ($this->index[$words[0]] ?? [] as $id => $_) {
            foreach ($words as $word) {
                if (!isset($this->index[$word][$id])) {
                    continue 2; // missing a word: skip to the next doc
                }
            }
            $ids[] = $id;
        }

        // 2. Score them: add up how often each query word appears in the doc
        $results = [];
        foreach ($ids as $id) {
            $score = 0;
            foreach ($words as $word) {
                $score += $this->index[$word][$id];
            }
            $results[] = ["id" => $id, "text" => $this->docs[$id], "score" => $score];
        }

        // 3. Highest score first
        usort($results, fn($a, $b) => $b["score"] <=> $a["score"]);

        return $results;
    }
}
