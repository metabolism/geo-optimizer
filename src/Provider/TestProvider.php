<?php

namespace GeoOptimizer\Provider;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Provider simulé en mémoire pour les tests CLI et simulations hors-ligne via `geoopt_provider_instance`.
 */
class TestProvider implements ProviderInterface
{
    public array|string $summaryResponse = 'Résumé dense simulé pour RAG.';
    public array $mainResponse = [];
    public array $retrieveResults = [];
    public bool $connectionOk = true;

    public function purge_all_pages(?string $next_token = null): array
    {
        return ['deleted' => 0, 'next_token' => null];
    }

    public function retrieve(string $post_url, string $summary, int $number_of_results = 2): array
    {
        return array_slice($this->retrieveResults, 0, $number_of_results);
    }

    public function converse($prompt, array $inferenceConfig = [], string $system_prompt = '', bool $decode = false): string|array
    {
        if ($decode) {
            return $this->mainResponse;
        }

        return is_string($this->summaryResponse)
            ? $this->summaryResponse
            : (string) json_encode($this->summaryResponse);
    }

    public function upsert_page(int $post_id, string $label, string $content, array $metadata): string
    {
        return "pages/{$post_id}-{$label}.txt";
    }

    public function delete_page(int $post_id): int
    {
        return 0;
    }

    public function trigger_sync(): array
    {
        return ['started' => false];
    }

    public function get_sync_status(): ?array
    {
        return null;
    }

    public function count_indexed_documents(): ?int
    {
        return 0;
    }

    public function check_connection_handler(): bool
    {
        return $this->connectionOk;
    }

    public function get_name(): string
    {
        return 'TestProvider';
    }
}
