<?php

namespace GeoOptimizer\Provider;

if (!defined('ABSPATH')) {
    exit;
}

interface ProviderInterface {

    /**
     * Vide intégralement le stockage/index vectoriel du provider (paginé).
     * Retourne ['deleted' => int, 'next_token' => string|null]
     */
    public function purge_all_pages(?string $next_token = null, string $scope = 'site'): array;

    /**
     * Recherche sémantique dans la Vector DB.
     * Retourne une liste de résultats contenant au minimum 'post_id', 'url', 'title', 'text'.
     */
    public function retrieve(string $post_url, string $summary, int $number_of_results = 2): array;

    /**
     * Génère une réponse LLM à partir d'un prompt.
     */
    public function converse($prompt, array $inferenceConfig = [], string $system_prompt = '', bool $decode = false): string|array;

    /**
     * Publie ou met à jour un contenu dans le stockage/index vectoriel du provider.
     * Retourne un identifiant technique de stockage/document.
     */
    public function upsert_page(int $post_id, string $label, string $content, array $metadata): string;

    /**
     * Supprime un contenu du stockage/index vectoriel du provider.
     */
    public function delete_page(int $post_id): int;

    /**
     * Déclenche une synchronisation/ingestion asynchrone de l'index vectoriel si applicable.
     */
    public function trigger_sync(): array;

    /**
     * Retourne l'état du dernier job de synchronisation/ingestion.
     */
    public function get_sync_status(): ?array;

    /**
     * Retourne le nombre total de documents indexés dans la base vectorielle.
     */
    public function count_indexed_documents(): ?int;

    /**
     * Vérifie la validité de la connexion et des droits API.
     */
    public function check_connection_handler(): bool;

    public function get_name(): string;
}
