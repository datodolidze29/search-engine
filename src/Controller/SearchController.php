<?php

namespace App\Controller;

use App\Search\DocGenerator;
use App\Search\InvertedIndex;
use App\Search\Tokenizer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class SearchController extends AbstractController
{
    private const DOCS = 50000;

    public function __construct(
        private InvertedIndex $index,
        private Tokenizer $tokenizer,
        private DocGenerator $generator,
    ) {}

    #[Route("/api/search", methods: ["GET"])]
    public function search(Request $request): JsonResponse
    {
        $query = trim((string) $request->query->get("q", ""));
        $limit = max(1, min(50, $request->query->getInt("limit", 10))); // clamp: never trust input

        // PHP forgets everything after each request, so we rebuild the index every time.
        // This is the bottleneck, and Stage 3 fixes it.
        $start = hrtime(true);
        foreach ($this->generator->generate(self::DOCS) as $id => $text) {
            $this->index->add($id, $text);
        }
        $buildMs = (hrtime(true) - $start) / 1e6;

        $start = hrtime(true);
        $data = $this->index->search($query, $limit);
        $searchMs = (hrtime(true) - $start) / 1e6;

        return $this->json(
            [
                "query" => $query,
                "terms" => $this->tokenizer->tokenize($query), // the frontend highlights exactly what we searched
                "total" => $data["total"],
                "results" => $data["results"],
                "searchMs" => round($searchMs, 3),
                "buildMs" => round($buildMs, 1),
            ],
            headers: ["Access-Control-Allow-Origin" => "http://localhost:3000"],
        ); // CORS: let Next.js call us
    }
}
