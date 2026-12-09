<?php

namespace App\Search;

final class InvertedIndex
{
    // NEW: the standard BM25 settings used by Elasticsearch and Lucene
    private const K1 = 1.2; // saturation: how quickly extra repeats stop mattering
    private const B = 0.75; // length normalization: 0 = ignore length, 1 = full effect

    /** word => [docId => how many times the word appears in that doc] */
    private array $index = [];

    /** docId => original text */
    private array $docs = [];

    /** NEW: docId => number of words in that doc */
    private array $lengths = [];

    /** NEW: sum of all doc lengths, to get the average cheaply */
    private int $totalLength = 0;

    public function __construct(private Tokenizer $tokenizer) {}

    public function add(int $id, string $text): void
    {
        $this->docs[$id] = $text;
        $words = $this->tokenizer->tokenize($text);

        $this->lengths[$id] = count($words); // NEW
        $this->totalLength += count($words); // NEW

        foreach ($words as $word) {
            $this->index[$word][$id] = ($this->index[$word][$id] ?? 0) + 1;
        }
    }

    /** NEW: BM25's IDF, with +1 inside the log so it never goes negative */
    private function idf(string $word): float
    {
        $n = count($this->docs);
        $df = count($this->index[$word] ?? []);
        return log(1 + ($n - $df + 0.5) / ($df + 0.5));
    }

    /** Returns ['total' => all matches, 'results' => only the best $limit] */
    public function search(string $query, int $limit = 10): array
    {
        $words = array_values(array_unique($this->tokenizer->tokenize($query)));
        if (!$words) {
            return ["total" => 0, "results" => []];
        }

        // Rarest word first = shortest list to walk
        usort($words, fn($a, $b) => count($this->index[$a] ?? []) <=> count($this->index[$b] ?? []));

        // Per-query constants, computed once
        $idf = [];
        foreach ($words as $word) {
            $idf[$word] = $this->idf($word);
        }
        $avgLength = $this->totalLength / max(1, count($this->docs)); // NEW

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

        // 2. BM25 score, keep only the best $limit in a min-heap
        $heap = new \SplMinHeap();
        foreach ($ids as $id) {
            // NEW: how long this doc is compared to an average one (once per doc, not per word)
            $norm = self::K1 * (1 - self::B + (self::B * $this->lengths[$id]) / $avgLength);

            $score = 0.0;
            foreach ($words as $word) {
                $tf = $this->index[$word][$id];
                $score += ($idf[$word] * ($tf * (self::K1 + 1))) / ($tf + $norm); // NEW: BM25
            }

            if ($heap->count() < $limit) {
                $heap->insert([$score, -$id]);
            } elseif ($score > $heap->top()[0]) {
                $heap->extract();
                $heap->insert([$score, -$id]);
            }
        }

        // 3. Empty the heap: weakest first, so reverse it
        $results = [];
        while (!$heap->isEmpty()) {
            [$score, $negId] = $heap->extract();
            $results[] = ["id" => -$negId, "text" => $this->docs[-$negId], "score" => round($score, 3)]; // NEW: 3 decimals
        }

        return ["total" => count($ids), "results" => array_reverse($results)];
    }
}
