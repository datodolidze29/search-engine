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

    /** NEW: returns ['total' => all matches, 'results' => only the best $limit] */
    public function search(string $query, int $limit = 10): array
    {
        $words = array_values(array_unique($this->tokenizer->tokenize($query)));
        if (!$words) {
            return ["total" => 0, "results" => []]; // NEW shape
        }

        // Rarest word first = shortest list to walk
        usort($words, fn($a, $b) => count($this->index[$a] ?? []) <=> count($this->index[$b] ?? []));

        // 1. Walk only the rarest word's docs; check the others with isset
        $ids = [];
        foreach ($this->index[$words[0]] ?? [] as $id => $_) {
            foreach ($words as $word) {
                if (!isset($this->index[$word][$id])) {
                    continue 2;
                }
            }
            $ids[] = $id;
        }

        // 2. Score every match, but KEEP only the best $limit in a min-heap        // NEW
        $heap = new \SplMinHeap(); // smallest item always on top = the weakest of our top 10
        foreach ($ids as $id) {
            $score = 0;
            foreach ($words as $word) {
                $score += $this->index[$word][$id];
            }

            if ($heap->count() < $limit) {
                $heap->insert([$score, -$id]); // not full yet: just add it
            } elseif ($score > $heap->top()[0]) {
                $heap->extract(); // kick out the weakest...
                $heap->insert([$score, -$id]); // ...and put the better one in
            }
        }

        // 3. Empty the heap: it comes out weakest first, so reverse it            // NEW
        $results = [];
        while (!$heap->isEmpty()) {
            [$score, $negId] = $heap->extract();
            $results[] = ["id" => -$negId, "text" => $this->docs[-$negId], "score" => $score];
        }

        return ["total" => count($ids), "results" => array_reverse($results)];
    }
}
