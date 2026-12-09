<?php

namespace App\Command;

use App\Search\DocGenerator;
use App\Search\InvertedIndex;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: "app:serve",
    description: "Load (or build) the index once, then serve searches from memory with N workers",
)]
final class ServeCommand extends Command
{
    public function __construct(
        private InvertedIndex $index,
        private DocGenerator $generator,
        #[Autowire("%kernel.project_dir%")] private string $projectDir,
    ) {
        // NEW: where to save the index
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption("port", null, InputOption::VALUE_REQUIRED, "Port to listen on", 8002)
            ->addOption("docs", null, InputOption::VALUE_REQUIRED, "How many docs to index", 50000)
            ->addOption("workers", null, InputOption::VALUE_REQUIRED, "Worker processes", 4) // NEW
            ->addOption("rebuild", null, InputOption::VALUE_NONE, "Ignore the saved index and rebuild"); // NEW
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // 1. PERSISTENCE: load the saved index if we have one, otherwise build it and save it
        $docs = (int) $input->getOption("docs");
        $path = "{$this->projectDir}/var/index-{$docs}.bin";
        $start = hrtime(true);

        if (!$input->getOption("rebuild") && is_file($path)) {
            $this->index->load($path);
            $output->writeln(sprintf("Loaded %d docs from disk in %.0f ms", $docs, $this->ms($start)));
        } else {
            foreach ($this->generator->generate($docs) as $id => $text) {
                $this->index->add($id, $text);
            }
            $this->index->save($path);
            $output->writeln(sprintf("Built and saved %d docs in %.0f ms", $docs, $this->ms($start)));
        }
        $this->index->warmUp(); // build the vocabulary once, before forking

        // 2. Open the socket ONCE in the parent; every worker inherits it
        $port = (int) $input->getOption("port");
        $server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
        if (!$server) {
            $output->writeln("<error>Could not listen on $port: $errstr</error>");
            return Command::FAILURE;
        }
        $output->writeln("Listening on http://127.0.0.1:$port (Ctrl+C to stop)");

        $workers = max(1, (int) $input->getOption("workers"));
        if ($workers > 1 && !function_exists("pcntl_fork")) {
            $output->writeln("<comment>pcntl is not available, running 1 worker</comment>");
            $workers = 1;
        }

        if ($workers === 1) {
            $this->serve($server, $output); // never returns
        }

        // 3. CONCURRENCY: fork N copies of this process. Thanks to copy-on-write,
        // they all SHARE the index memory: 4 workers do not use 4x the RAM.
        for ($i = 0; $i < $workers; $i++) {
            $this->spawn($server, $output);
        }

        // 4. The parent becomes a supervisor: if a worker dies, start a new one
        while (true) {
            $pid = pcntl_wait($status);
            if ($pid > 0) {
                $output->writeln("<comment>Worker $pid died, starting a replacement</comment>");
                $this->spawn($server, $output);
            } else {
                usleep(100_000);
            }
        }
    }

    /** NEW: start one worker process */
    private function spawn($server, OutputInterface $output): void
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException("Could not fork a worker");
        }
        if ($pid === 0) {
            // We are the CHILD: serve forever
            $this->serve($server, $output);
        }
        // We are the PARENT: $pid is the child's process id
        $output->writeln("Worker $pid started");
    }

    /** One worker's loop. The OS hands each new connection to exactly one waiting worker. */
    private function serve($server, OutputInterface $output): never
    {
        $pid = getmypid();

        while (true) {
            $conn = @stream_socket_accept($server, -1);
            if (!$conn) {
                continue;
            }

            $requestLine = (string) fgets($conn);
            while (($line = fgets($conn)) !== false && trim($line) !== "") {
                // skip headers
            }

            [$status, $body] = $this->handle($requestLine);
            $json = json_encode($body);

            fwrite(
                $conn,
                "HTTP/1.1 $status\r\n" .
                    "Content-Type: application/json\r\n" .
                    "Access-Control-Allow-Origin: http://localhost:3000\r\n" .
                    "Content-Length: " .
                    strlen($json) .
                    "\r\n" .
                    "Connection: close\r\n" .
                    "\r\n" .
                    $json,
            );
            fclose($conn);

            $output->writeln("[worker $pid] " . trim($requestLine) . " -> $status"); // NEW: which worker answered
        }
    }

    private function handle(string $requestLine): array
    {
        $parts = explode(" ", trim($requestLine));
        $method = $parts[0] ?? "";
        $target = $parts[1] ?? "/";

        if ($method !== "GET" || parse_url($target, PHP_URL_PATH) !== "/api/search") {
            return ["404 Not Found", ["error" => "Not found"]];
        }

        parse_str(parse_url($target, PHP_URL_QUERY) ?? "", $params);
        $query = trim((string) ($params["q"] ?? ""));
        $limit = max(1, min(50, (int) ($params["limit"] ?? 10)));

        // NEW, DEMO ONLY: ?sleep=3000 simulates a slow query, to prove the workers run in parallel
        $sleepMs = min(5000, max(0, (int) ($params["sleep"] ?? 0)));
        if ($sleepMs > 0) {
            usleep($sleepMs * 1000);
        }

        $start = hrtime(true);
        $data = $this->index->search($query, $limit);

        return [
            "200 OK",
            [
                "query" => $query,
                "terms" => $data["terms"],
                "didYouMean" => $data["didYouMean"],
                "total" => $data["total"],
                "results" => $data["results"],
                "searchMs" => round($this->ms($start), 3),
                "buildMs" => 0,
            ],
        ];
    }

    private function ms(int $start): float
    {
        return (hrtime(true) - $start) / 1e6;
    }
}
