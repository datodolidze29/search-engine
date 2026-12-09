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

    /** NEW: how rare a word is. In every doc = 0, in 1 of 1000 docs = about 6.9 */
    private function idf(string $word): float
    {
        $df = count($this->index[$word] ?? []); // document frequency: how many docs have it
        return $df === 0 ? 0.0 : log(count($this->docs) / $df);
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

        // NEW: compute each word's IDF ONCE per query, not once per doc
        $idf = [];
        foreach ($words as $word) {
            $idf[$word] = $this->idf($word);
        }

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

        // 2. Score = sum of TF × IDF, keep only the best $limit in a min-heap
        $heap = new \SplMinHeap();
        foreach ($ids as $id) {
            $score = 0.0;
            foreach ($words as $word) {
                $score += $this->index[$word][$id] * $idf[$word]; // NEW: TF × IDF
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
            $results[] = ["id" => -$negId, "text" => $this->docs[-$negId], "score" => round($score, 2)]; // NEW: round for display
        }

        return ["total" => count($ids), "results" => array_reverse($results)];
    }
}
