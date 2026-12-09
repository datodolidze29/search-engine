<?php

namespace App\Command;

use App\Search\InvertedIndex;
use App\Search\Tokenizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: "app:search", description: "Search the index")]
class SearchCommand extends Command
{
    // Ordered most common -> rarest (the generator picks from the start far more often)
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

    public function __construct(private InvertedIndex $index, private Tokenizer $tokenizer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument("query", InputArgument::REQUIRED)
            ->addOption("docs", null, InputOption::VALUE_REQUIRED, "How many docs to generate", 100000)
            ->addOption("limit", null, InputOption::VALUE_REQUIRED, "How many top results to show", 10);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $query = $input->getArgument("query");
        $docs = $this->generateDocs((int) $input->getOption("docs"));

        // 1. Build the index once (Google does this ahead of time, not per search)
        $start = hrtime(true);
        foreach ($docs as $id => $text) {
            $this->index->add($id, $text);
        }
        $buildMs = (hrtime(true) - $start) / 1e6;

        // 2. Search with the index
        $start = hrtime(true);
        $data = $this->index->search($query, (int) $input->getOption("limit"));
        $indexMs = (hrtime(true) - $start) / 1e6;

        // 3. Brute force: read EVERY doc, like SQL LIKE '%...%' does
        $start = hrtime(true);
        $scanCount = $this->bruteForce($docs, $query);
        $scanMs = (hrtime(true) - $start) / 1e6;

        foreach ($data["results"] as $r) {
            $output->writeln("#{$r["id"]}  ({$r["score"]})  {$r["text"]}");
        }
        $output->writeln("");
        $output->writeln(sprintf("Docs:        %d (index built in %.0f ms)", count($docs), $buildMs));
        $output->writeln(sprintf("Index:       %d results in %.4f ms", $data["total"], $indexMs));
        $output->writeln(sprintf("Brute force: %d results in %.4f ms", $scanCount, $scanMs));
        $output->writeln(sprintf("Index is %.0fx faster", $scanMs / max($indexMs, 0.0001)));

        return Command::SUCCESS;
    }

    /** Random 6–10 word headlines; same seed = same docs every run */
    private function generateDocs(int $count): array
    {
        mt_srand(42);
        $last = count(self::WORDS) - 1;
        $docs = [];
        for ($id = 1; $id <= $count; $id++) {
            $words = [];
            for ($i = 0, $n = mt_rand(6, 10); $i < $n; $i++) {
                // NEW: a random 0..1 number cubed piles up near 0, so early words win far more often (Zipf-like)
                $r = (mt_rand() / mt_getrandmax()) ** 3;
                $words[] = self::WORDS[min($last, (int) ($r * count(self::WORDS)))];
            }
            $docs[$id] = ucfirst(implode(" ", $words));
        }
        return $docs;
    }

    /** No index: check every single doc for every query word */
    private function bruteForce(array $docs, string $query): int
    {
        $words = $this->tokenizer->tokenize($query);
        if (!$words) {
            return 0;
        }

        $count = 0;
        foreach ($docs as $text) {
            if (!array_diff($words, $this->tokenizer->tokenize($text))) {
                $count++;
            }
        }
        return $count;
    }
}
