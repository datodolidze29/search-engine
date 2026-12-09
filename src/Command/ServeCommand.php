<?php

namespace App\Command;

use App\Search\DocGenerator;
use App\Search\InvertedIndex;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: "app:serve", description: "Build the index once, then serve searches from memory forever")]
final class ServeCommand extends Command
{
    public function __construct(private InvertedIndex $index, private DocGenerator $generator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption("port", null, InputOption::VALUE_REQUIRED, "Port to listen on", 8002)->addOption(
            "docs",
            null,
            InputOption::VALUE_REQUIRED,
            "How many docs to index",
            50000,
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $docs = (int) $input->getOption("docs");
        $start = hrtime(true);
        foreach ($this->generator->generate($docs) as $id => $text) {
            $this->index->add($id, $text);
        }
        $output->writeln(sprintf("Indexed %d docs in %.0f ms", $docs, (hrtime(true) - $start) / 1e6));

        $port = (int) $input->getOption("port");
        $server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
        if (!$server) {
            $output->writeln("<error>Could not listen on $port: $errstr</error>");
            return Command::FAILURE;
        }
        $output->writeln("Listening on http://127.0.0.1:$port (Ctrl+C to stop)");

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

            $output->writeln(trim($requestLine) . " -> $status");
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

        $start = hrtime(true);
        $data = $this->index->search($query, $limit);
        $searchMs = (hrtime(true) - $start) / 1e6;

        return [
            "200 OK",
            [
                "query" => $query,
                "terms" => $data["terms"],
                "didYouMean" => $data["didYouMean"], // NEW
                "total" => $data["total"],
                "results" => $data["results"],
                "searchMs" => round($searchMs, 3),
                "buildMs" => 0,
            ],
        ];
    }
}
