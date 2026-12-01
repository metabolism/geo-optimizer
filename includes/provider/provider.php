<?php

if (!defined('ABSPATH')) exit;

interface GEOOPT_Provider {

    public function retrieve(string $post_url, string $summary, int$number_of_results = 2): array;

    public function converse($prompt, array$inferenceConfig = [], string $system_prompt = '', bool$decode = false): string|array;

    public function upsert_document(string $doc_id, string $markdown, array$metadata = []): bool;

    public function delete_document(string $doc_id): bool;

    public function check_connection_handler(): bool;

    public function get_name(): string;
}
