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
    // NEW: vocabulary for fake headlines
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
        // NEW: the brute-force scan needs it too
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument("query", InputArgument::REQUIRED)->addOption(
            "docs",
            null,
            InputOption::VALUE_REQUIRED,
            "How many docs to generate",
            100000,
        ); // NEW
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $query = $input->getArgument("query");
        $docs = $this->generateDocs((int) $input->getOption("docs")); // NEW

        // 1. Build the index once (Google does this ahead of time, not per search)   // NEW
        $start = hrtime(true);
        foreach ($docs as $id => $text) {
            $this->index->add($id, $text);
        }
        $buildMs = (hrtime(true) - $start) / 1e6;

        // 2. Search with the index
        $start = hrtime(true);
        $results = $this->index->search($query);
        $indexMs = (hrtime(true) - $start) / 1e6;

        // 3. Brute force: read EVERY doc, like SQL LIKE '%...%' does              // NEW
        $start = hrtime(true);
        $scanCount = $this->bruteForce($docs, $query);
        $scanMs = (hrtime(true) - $start) / 1e6;

        foreach (array_slice($results, 0, 5) as $r) {
            // NEW: top 5 only
            $output->writeln("#{$r["id"]}  ({$r["score"]})  {$r["text"]}");
        }
        $output->writeln("");
        $output->writeln(sprintf("Docs:        %d (index built in %.0f ms)", count($docs), $buildMs));
        $output->writeln(sprintf("Index:       %d results in %.4f ms", count($results), $indexMs));
        $output->writeln(sprintf("Brute force: %d results in %.4f ms", $scanCount, $scanMs));
        $output->writeln(sprintf("Index is %.0fx faster", $scanMs / max($indexMs, 0.0001)));

        return Command::SUCCESS;
    }

    /** NEW: random 6–10 word headlines; same seed = same docs every run */
    private function generateDocs(int $count): array
    {
        mt_srand(42);
        $docs = [];
        for ($id = 1; $id <= $count; $id++) {
            $words = [];
            for ($i = 0, $n = mt_rand(6, 10); $i < $n; $i++) {
                $words[] = self::WORDS[mt_rand(0, count(self::WORDS) - 1)];
            }
            $docs[$id] = ucfirst(implode(" ", $words));
        }
        return $docs;
    }

    /** NEW: no index, so check every single doc for every query word */
    private function bruteForce(array $docs, string $query): int
    {
        $words = $this->tokenizer->tokenize($query);
        if (!$words) {
            return 0;
        }

        $count = 0;
        foreach ($docs as $text) {
            $docWords = $this->tokenizer->tokenize($text);
            if (!array_diff($words, $docWords)) {
                // every query word is in this doc
                $count++;
            }
        }
        return $count;
    }
}
