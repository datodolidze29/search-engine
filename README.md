# Search Engine from Scratch

A full-text search engine built from first principles in PHP, with a live search-as-you-type UI in Next.js. No Elasticsearch, no Meilisearch, no database: just an inverted index, BM25 ranking, and a hand-written multi-process HTTP server.

Built to answer one question: **how does Google return results while you're still typing?**

## Features

- **Inverted index**: word → documents, so a lookup reads only the documents that contain the word
- **BM25 ranking**, the same scoring used by Elasticsearch and Lucene, with term saturation and length normalization
- **Search as you type**: the last word is treated as a prefix (`bitc` → `bitcoin`) via binary search over a sorted vocabulary
- **Typo tolerance**: Levenshtein-based "Showing results for…" (`bitcon tokn` → `bitcoin token`)
- **Top-k with a min-heap**: only the best N results are kept, with no full sort
- **Persistent index**: saved to disk with an atomic write (temp file + rename) and loaded on restart instead of rebuilt
- **Multi-process server**: prefork workers share the index through copy-on-write memory, with a supervisor that restarts crashed workers
- **Live UI** with a 200 ms debounce, `AbortController` to drop stale requests, and highlighted matches

## Benchmarks (500,000 documents)

| Optimization                             | Query           | Time                                 |
| ---------------------------------------- | --------------- | ------------------------------------ |
| Brute-force scan (baseline)              | `bitcoin crash` | ~650 ms                              |
| Inverted index + `array_intersect`       | `bitcoin crash` | 122 ms                               |
| Rarest-word-first + `isset` hash lookups | `bitcoin crash` | 29 ms                                |
| + Top-k min-heap instead of full sort    | `bitcoin crash` | 7 ms                                 |
| Selective query (BM25)                   | `bitcoin token` | 6 ms (~100x faster than brute force) |

Moving from a per-request PHP controller to a long-running server cut the browser round trip from **429 ms to 37 ms**, because the index was no longer rebuilt and Symfony no longer booted on every request.

## Architecture

```mermaid
flowchart LR
    UI[Next.js search box] -->|debounced GET /api/search| SOCK[TCP socket :8002]
    SOCK --> W1[Worker 1]
    SOCK --> W2[Worker 2]
    SOCK --> W3[Worker N]
    W1 & W2 & W3 --> I[(Shared in-memory index)]
    DISK[(var/index.bin)] -->|load at startup| I
    SUP[Supervisor] -.restarts.-> W1 & W2 & W3
```

## How a query runs

1. **Tokenize**: lowercase, split on non-letters (Unicode-aware), drop stop words
2. **Expand**: the last word becomes its most common prefix matches, and unknown words are corrected by edit distance
3. **Intersect**: start from the rarest word's list and check the others with O(1) `isset`
4. **Score**: BM25 over matching terms, keeping the best N in a min-heap

## Run locally

Requires PHP 8.2+ (with `pcntl` for multiple workers), Composer and Node 20+.

```bash
git clone https://github.com/datodolidze29/search-engine.git
cd search-engine && composer install

# Search server: loads the saved index (or builds it once), 4 workers
php bin/console app:serve
php bin/console app:serve --workers=8 --docs=500000 --rebuild

# Benchmark against brute force
php -d memory_limit=1G bin/console app:search "bitcoin crash" --docs=500000

# UI (in another terminal)
cd ui && npm install
echo "NEXT_PUBLIC_API_URL=http://127.0.0.1:8002" > .env.local
npm run dev
```

Open http://localhost:3000.

## Tech stack

PHP 8 · Symfony Console · raw TCP sockets · pcntl (process forking) · Next.js · React · TypeScript · Tailwind CSS

## Author

**David Dolidze**, full-stack developer · [GitHub](https://github.com/datodolidze29) · [LinkedIn](https://www.linkedin.com/in/david-dolidze-dev/) · [daviddolidze.com](https://daviddolidze.com)
