"use client";

import { useEffect, useState } from "react";

type Result = { id: number; text: string; score: number };
type SearchResponse = {
    total: number;
    terms: string[];
    results: Result[];
    searchMs: number;
    buildMs: number;
};

const API = process.env.NEXT_PUBLIC_API_URL ?? "http://127.0.0.1:8001";

// Wraps every searched word in <mark>. Uses the SAME word boundaries as the PHP tokenizer.
function Highlight({ text, terms }: { text: string; terms: string[] }) {
    if (terms.length === 0) return <>{text}</>;

    const escaped = terms.map((t) => t.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")); // regex-safe
    const re = new RegExp(`(?<![\\p{L}\\p{N}])(${escaped.join("|")})(?![\\p{L}\\p{N}])`, "giu");
    const parts = text.split(re); // capture group: odd indexes are the matches

    return (
        <>
            {parts.map((part, i) =>
                i % 2 === 1 ? (
                    <mark key={i} className="rounded bg-amber-400/20 px-0.5 text-amber-300">
                        {part}
                    </mark>
                ) : (
                    <span key={i}>{part}</span>
                ),
            )}
        </>
    );
}

export default function Home() {
    const [query, setQuery] = useState("");
    const [data, setData] = useState<SearchResponse | null>(null);
    const [roundTripMs, setRoundTripMs] = useState(0);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const q = query.trim();
        if (!q) return;

        const controller = new AbortController();

        // DEBOUNCE: wait 200 ms after the last keystroke; typing "bitcoin" = 1 request, not 7
        const timer = setTimeout(async () => {
            setLoading(true);
            const t0 = performance.now();
            try {
                const res = await fetch(`${API}/api/search?q=${encodeURIComponent(q)}&limit=10`, {
                    signal: controller.signal,
                });
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                setData(await res.json());
                setRoundTripMs(performance.now() - t0);
                setError(null);
            } catch (e) {
                if (e instanceof DOMException && e.name === "AbortError") return; // we cancelled it on purpose
                setError(e instanceof Error ? e.message : "Search failed");
            } finally {
                if (!controller.signal.aborted) setLoading(false);
            }
        }, 200);

        // On the next keystroke: cancel the timer AND any request still in flight,
        // so a slow old response can never overwrite a newer one
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [query]);

    const hasQuery = query.trim() !== "";
    const visible = hasQuery ? data : null; // derived instead of setData(null), so no setState in the effect body

    return (
        <main className="min-h-screen bg-[#0b0e11] px-4 py-16 text-zinc-200">
            <div className="mx-auto max-w-2xl">
                <h1 className="mb-6 text-2xl font-semibold text-white">
                    Search <span className="text-zinc-500">50,000 headlines</span>
                </h1>

                <input
                    autoFocus
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder="Try: bitcoin token"
                    className="w-full rounded-lg border border-white/10 bg-[#12161c] px-4 py-3 text-lg outline-none placeholder:text-zinc-600 focus:border-amber-400/50"
                />

                <div className="mt-3 h-5 text-xs text-zinc-500 tabular-nums">
                    {error && <span className="text-rose-400">{error}</span>}
                    {!error && hasQuery && loading && "Searching..."}
                    {!error && !loading && visible && (
                        <>
                            {visible.total.toLocaleString()} results · search {visible.searchMs} ms · index build{" "}
                            {visible.buildMs} ms · round trip {roundTripMs.toFixed(0)} ms
                        </>
                    )}
                </div>

                <ul className="mt-4 space-y-2">
                    {visible?.results.map((r) => (
                        <li
                            key={r.id}
                            className="flex items-center justify-between gap-4 rounded-lg border border-white/5 bg-[#12161c] px-4 py-3"
                        >
                            <span>
                                <Highlight text={r.text} terms={visible.terms} />
                            </span>
                            <span className="shrink-0 text-xs text-zinc-500 tabular-nums">
                                #{r.id} · {r.score}
                            </span>
                        </li>
                    ))}
                </ul>

                {visible && visible.total === 0 && <p className="mt-4 text-zinc-500">No results.</p>}
            </div>
        </main>
    );
}
