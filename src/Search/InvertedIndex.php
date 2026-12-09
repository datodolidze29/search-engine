<?php

namespace App\Search;

final class InvertedIndex
{
    private const K1 = 1.2;
    private const B = 0.75;
    private const MAX_EXPANSIONS = 20;

    /** word => [docId => how many times the word appears in that doc] */
    private array $index = [];

    /** docId => original text */
    private array $docs = [];

    /** docId => number of words in that doc */
    private array $lengths = [];

    private int $totalLength = 0;

    /** Every distinct word, sorted A-Z */
    private ?array $vocab = null;

    public function __construct(private Tokenizer $tokenizer) {}

    public function add(int $id, string $text): void
    {
        $this->docs[$id] = $text;
        $words = $this->tokenizer->tokenize($text);

        $this->lengths[$id] = count($words);
        $this->totalLength += count($words);

        foreach ($words as $word) {
            $this->index[$word][$id] = ($this->index[$word][$id] ?? 0) + 1;
        }

        $this->vocab = null;
    }

    /** NEW: write the whole index to disk */
    public function save(string $path): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        $data = serialize([$this->index, $this->docs, $this->lengths, $this->totalLength]);

        // Write to a temp file, then rename: rename is atomic, so a crash mid-write
        // can never leave a half-written index behind
        $tmp = $path . ".tmp";
        file_put_contents($tmp, $data);
        rename($tmp, $path);
    }

    /** NEW: read an index saved by save() */
    public function load(string $path): void
    {
        // allowed_classes => false: never build objects from file data (classic PHP security hole)
        $data = unserialize((string) file_get_contents($path), ["allowed_classes" => false]);
        if (!is_array($data) || count($data) !== 4) {
            throw new \RuntimeException("Corrupt index file: $path");
        }

        [$this->index, $this->docs, $this->lengths, $this->totalLength] = $data;
        $this->vocab = null;
    }

    /** NEW: build lazy structures BEFORE forking, so every worker shares them instead of building its own */
    public function warmUp(): void
    {
        $this->vocabulary();
    }

    private function idf(string $word): float
    {
        $n = count($this->docs);
        $df = count($this->index[$word] ?? []);
        return log(1 + ($n - $df + 0.5) / ($df + 0.5));
    }

    private function vocabulary(): array
    {
        if ($this->vocab === null) {
            $this->vocab = array_map("strval", array_keys($this->index));
            sort($this->vocab, SORT_STRING);
        }
        return $this->vocab;
    }

    /** "bitc" -> ["bitcoin"]: binary search for the start, then the most common matches */
    private function expandPrefix(string $prefix): array
    {
        $vocab = $this->vocabulary();

        $lo = 0;
        $hi = count($vocab);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if (strcmp($vocab[$mid], $prefix) < 0) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        $matches = [];
        for ($i = $lo; $i < count($vocab) && str_starts_with($vocab[$i], $prefix); $i++) {
            $matches[] = $vocab[$i];
        }

        usort($matches, fn($a, $b) => count($this->index[$b]) <=> count($this->index[$a]));
        return array_slice($matches, 0, self::MAX_EXPANSIONS);
    }

    /** Closest known word by edit distance; ties go to the more common word */
    private function correct(string $word): ?string
    {
        $maxDistance = strlen($word) <= 4 ? 1 : 2;

        $best = null;
        $bestDistance = PHP_INT_MAX;
        $bestDf = 0;

        foreach ($this->vocabulary() as $candidate) {
            if (abs(strlen($candidate) - strlen($word)) > $maxDistance) {
                continue;
            }

            $distance = levenshtein($word, $candidate);
            if ($distance > $maxDistance) {
                continue;
            }

            $df = count($this->index[$candidate]);
            if ($distance < $bestDistance || ($distance === $bestDistance && $df > $bestDf)) {
                $best = $candidate;
                $bestDistance = $distance;
                $bestDf = $df;
            }
        }

        return $best;
    }

    /** Returns total, best $limit results, the words searched, and a corrected query if we fixed typos */
    public function search(string $query, int $limit = 10): array
    {
        $empty = ["total" => 0, "results" => [], "terms" => [], "didYouMean" => null];

        $words = array_values(array_unique($this->tokenizer->tokenize($query)));
        if (!$words) {
            return $empty;
        }

        $corrections = [];
        $last = array_pop($words);

        $groups = [];
        foreach ($words as $word) {
            if (!isset($this->index[$word])) {
                $fixed = $this->correct($word);
                if ($fixed === null) {
                    return $empty;
                }
                $corrections[$word] = $fixed;
                $word = $fixed;
            }
            $groups[] = [$word];
        }

        $expanded = $this->expandPrefix($last);
        if (!$expanded) {
            $fixed = $this->correct($last);
            if ($fixed === null) {
                return $empty;
            }
            $corrections[$last] = $fixed;
            $expanded = [$fixed];
        }
        $groups[] = $expanded;

        $size = fn(array $group) => array_sum(array_map(fn($w) => count($this->index[$w]), $group));
        usort($groups, fn($a, $b) => $size($a) <=> $size($b));

        $terms = array_values(array_unique(array_merge(...$groups)));
        $idf = [];
        foreach ($terms as $term) {
            $idf[$term] = $this->idf($term);
        }
        $avgLength = $this->totalLength / max(1, count($this->docs));

        // 1. Candidates = every doc in the rarest group
        if (count($groups[0]) === 1) {
            $candidates = $this->index[$groups[0][0]]; // copy-on-write: free
        } else {
            $candidates = [];
            foreach ($groups[0] as $word) {
                foreach ($this->index[$word] as $id => $_) {
                    $candidates[$id] = true;
                }
            }
        }

        // 2. Keep candidates that hit every group
        $ids = [];
        foreach ($candidates as $id => $_) {
            foreach ($groups as $group) {
                $hit = false;
                foreach ($group as $word) {
                    if (isset($this->index[$word][$id])) {
                        $hit = true;
                        break;
                    }
                }
                if (!$hit) {
                    continue 2;
                }
            }
            $ids[] = $id;
        }

        // 3. BM25, best $limit in a min-heap
        $heap = new \SplMinHeap();
        foreach ($ids as $id) {
            $norm = self::K1 * (1 - self::B + (self::B * $this->lengths[$id]) / $avgLength);

            $score = 0.0;
            foreach ($terms as $term) {
                $tf = $this->index[$term][$id] ?? 0;
                if ($tf > 0) {
                    $score += ($idf[$term] * ($tf * (self::K1 + 1))) / ($tf + $norm);
                }
            }

            if ($heap->count() < $limit) {
                $heap->insert([$score, -$id]);
            } elseif ($score > $heap->top()[0]) {
                $heap->extract();
                $heap->insert([$score, -$id]);
            }
        }

        $results = [];
        while (!$heap->isEmpty()) {
            [$score, $negId] = $heap->extract();
            $results[] = ["id" => -$negId, "text" => $this->docs[-$negId], "score" => round($score, 3)];
        }

        $didYouMean = $corrections
            ? implode(" ", array_map(fn($w) => $corrections[$w] ?? $w, $this->tokenizer->tokenize($query)))
            : null;

        return [
            "total" => count($ids),
            "results" => array_reverse($results),
            "terms" => $terms,
            "didYouMean" => $didYouMean,
        ];
    }
}
