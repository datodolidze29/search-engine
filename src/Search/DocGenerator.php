<?php

namespace App\Search;

final class DocGenerator
{
    // Ordered most common -> rarest
    private const WORDS = [
        "bitcoin",
        "ethereum",
        "solana",
        "dogecoin",
        "price",
        "crash",
        "rally",
        "whale",
        "exchange",
        "etf",
        "approval",
        "hack",
        "upgrade",
        "network",
        "fees",
        "miners",
        "halving",
        "record",
        "high",
        "low",
        "traders",
        "liquidation",
        "funding",
        "market",
        "sell",
        "buy",
        "pump",
        "dump",
        "news",
        "regulation",
        "sec",
        "stablecoin",
        "wallet",
        "bridge",
        "defi",
        "nft",
        "airdrop",
        "token",
    ];

    /** Zipf-like random headlines; same seed = same docs every time */
    public function generate(int $count): array
    {
        mt_srand(42);
        $last = count(self::WORDS) - 1;
        $docs = [];
        for ($id = 1; $id <= $count; $id++) {
            $words = [];
            for ($i = 0, $n = mt_rand(6, 10); $i < $n; $i++) {
                $r = (mt_rand() / mt_getrandmax()) ** 3;
                $words[] = self::WORDS[min($last, (int) ($r * count(self::WORDS)))];
            }
            $docs[$id] = ucfirst(implode(" ", $words));
        }
        return $docs;
    }
}
