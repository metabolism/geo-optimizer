<?php

namespace GeoOptimizer\Provider;

use Aws\BedrockAgentRuntime\BedrockAgentRuntimeClient;
use Aws\BedrockAgent\BedrockAgentClient;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\S3\S3Client;
use GeoOptimizer\Helper;
use GeoOptimizer\Plugin;
use GeoOptimizer\Service\TokenTracker;

if (!defined('ABSPATH')) {
    exit;
}

class AwsProvider implements ProviderInterface {

    private $bedrock_agent_runtime_client;
    private $bedrock_runtime_client;
    private $bedrock_agent_client;
    private $s3_client;

    public function __construct()
    {
        if (!class_exists(\Aws\Sdk::class)) {
            $aws_autoload = GEOOPT_DIR . '/lib/aws/vendor/autoload.php';
            if (!is_file($aws_autoload)) {
                throw new \Exception('SDK AWS manquant (exécutez composer install dans lib/aws).');
            }
            require_once $aws_autoload;
        }
    }

    /**
     * Supprime par lots (max 200 objets par appel AJAX, parallélisés par 25 via deleteObject)
     * tous les fichiers présents sous le préfixe pages/ du bucket S3.
     */
    public function purge_all_pages(?string $next_token = null): array
    {
        $bucket = trim((string) Plugin::get_option('s3_bucket'));
        $prefix = $this->get_normalized_prefix();

        if (empty($bucket)) {
            throw new \Exception('Nom du bucket S3 manquant dans les réglages.');
        }

        $s3 = $this->get_s3_client();

        // On liste toujours les 200 premiers objets restants dans pages/
        $list     = $s3->listObjectsV2([
            'Bucket'  => $bucket,
            'Prefix'  => $prefix,
            'MaxKeys' => 200,
        ]);
        $contents = $list['Contents'] ?? [];

        $commands = [];
        foreach ($contents as $obj) {
            $key = $obj['Key'] ?? '';
            if ($key !== '' && $key !== $prefix) {
                $commands[] = $s3->getCommand('DeleteObject', [
                    'Bucket' => $bucket,
                    'Key'    => $key,
                ]);
            }
        }

        if (empty($commands)) {
            return ['deleted' => 0, 'next_token' => null];
        }

        $errors  = [];
        $deleted = 0;

        $pool = new \Aws\CommandPool($s3, $commands, [
            'concurrency' => 25,
            'fulfilled'   => function () use (&$deleted) {
                $deleted++;
            },
            'rejected'    => function ($reason) use (&$errors) {
                $errors[] = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
            },
        ]);
        $pool->promise()->wait();

        if (!empty($errors)) {
            throw new \Exception('Erreur suppression S3 : ' . $errors[0]);
        }

        // Vérifier s'il reste encore d'autres objets dans pages/
        $check_remaining = $s3->listObjectsV2([
            'Bucket'  => $bucket,
            'Prefix'  => $prefix,
            'MaxKeys' => 2,
        ]);

        $remaining_count = 0;
        foreach ($check_remaining['Contents'] ?? [] as $obj) {
            if (($obj['Key'] ?? '') !== $prefix) {
                $remaining_count++;
            }
        }

        return [
            'deleted'    => $deleted,
            'next_token' => $remaining_count > 0 ? 'continue' : null,
        ];
    }

    public function retrieve(string $post_url, string $summary, int $number_of_results = 2): array
    {
        $post_url = Helper::normalize_prod_url($post_url);
        $post_id  = url_to_postid($post_url);
        $lang     = Helper::get_post_language($post_id);

        $related_context = [];
        $agent_runtime   = $this->get_bedrock_agent_runtime_client();
        $query_text      = mb_substr($summary, 0, 900);

        $retrieve_response = $agent_runtime->retrieve([
            'knowledgeBaseId' => Plugin::get_option('kb_id'),
            'retrievalQuery'  => ['text' => $query_text],
            'retrievalConfiguration' => [
                'managedSearchConfiguration' => [
                    'numberOfResults'    => $number_of_results,
                    'rerankingModelType' => 'NONE',
                    'filter'             => [
                        'andAll' => [
                            ['equals'    => ['key' => 'language', 'value' => $lang]],
                            ['notEquals' => ['key' => 'url', 'value' => $post_url]],
                        ]
                    ]
                ]
            ]
        ]);

        foreach ($retrieve_response['retrievalResults'] ?? [] as $res) {
            $meta          = $res['metadata'] ?? [];
            $s3_uri        = $res['location']['s3Location']['uri'] ?? '';
            $found_post_id = 0;

            // Extraction de <idWP> depuis s3://bucket/pages/<idWP>-<libelle>.txt
            if ($s3_uri && preg_match('#/(\d+)-[^/]+\.txt$#', $s3_uri, $m)) {
                $found_post_id = (int) $m[1];
            } elseif (!empty($meta['url'])) {
                $found_post_id = (int) url_to_postid($meta['url']);
            }

            $related_context[] = [
                'post_id' => $found_post_id,
                'title'   => $meta['title'] ?? 'Source liée',
                'url'     => $meta['url'] ?? '',
                'text'    => $res['content']['text'] ?? ''
            ];
        }

        return $related_context;
    }

    /**
     * Dépose pages/<idWP>-<libelle>.txt et .txt.metadata.json sur S3
     * après avoir nettoyé tout ancien fichier pages/<idWP>-* si le titre a changé.
     */
    public function upsert_page(int $post_id, string $label, string $content, array $metadata): string
    {
        $bucket = trim((string) Plugin::get_option('s3_bucket'));
        $prefix = $this->get_normalized_prefix();

        if (empty($bucket)) {
            throw new \Exception('Nom du bucket S3 manquant dans les réglages.');
        }

        $s3          = $this->get_s3_client();
        $txt_key     = "{$prefix}{$post_id}-{$label}.txt";
        $meta_key    = "{$txt_key}.metadata.json";
        $post_prefix = "{$prefix}{$post_id}-";

        $existing = $s3->listObjectsV2([
            'Bucket' => $bucket,
            'Prefix' => $post_prefix,
        ]);

        foreach ($existing['Contents'] ?? [] as $obj) {
            if (!in_array($obj['Key'], [$txt_key, $meta_key], true)) {
                $s3->deleteObject([
                    'Bucket' => $bucket,
                    'Key'    => $obj['Key'],
                ]);
            }
        }

        $s3->putObject([
            'Bucket'      => $bucket,
            'Key'         => $txt_key,
            'Body'        => $content,
            'ContentType' => 'text/plain; charset=utf-8',
        ]);

        $meta_payload = json_encode([
            'metadataAttributes' => [
                'language' => (string) ($metadata['language'] ?? 'fr'),
                'url'      => (string) ($metadata['url'] ?? ''),
                'title'    => (string) ($metadata['title'] ?? ''),
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $s3->putObject([
            'Bucket'      => $bucket,
            'Key'         => $meta_key,
            'Body'        => $meta_payload,
            'ContentType' => 'application/json; charset=utf-8',
        ]);

        return $txt_key;
    }

    /**
     * Supprime tous les fichiers pages/<idWP>-* sur S3 (.txt et .metadata.json)
     */
    public function delete_page(int $post_id): int
    {
        $bucket = trim((string) Plugin::get_option('s3_bucket'));
        $prefix = $this->get_normalized_prefix();

        if (empty($bucket)) {
            return 0;
        }

        $s3       = $this->get_s3_client();
        $existing = $s3->listObjectsV2([
            'Bucket' => $bucket,
            'Prefix' => "{$prefix}{$post_id}-",
        ]);

        $deleted = 0;
        foreach ($existing['Contents'] ?? [] as $obj) {
            $s3->deleteObject([
                'Bucket' => $bucket,
                'Key'    => $obj['Key'],
            ]);
            $deleted++;
        }

        return $deleted;
    }

    /**
     * Lance un StartIngestionJob uniquement si aucun job n'est déjà STARTING ou IN_PROGRESS
     */
    public function trigger_sync(): array
    {
        $kb_id = trim((string) Plugin::get_option('kb_id'));
        $ds_id = trim((string) Plugin::get_option('ds_id'));

        if (empty($kb_id) || empty($ds_id)) {
            throw new \Exception('Knowledge Base ID ou Data Source ID manquant.');
        }

        $latest = $this->get_sync_status();
        if ($latest && in_array($latest['status'], ['STARTING', 'IN_PROGRESS'], true)) {
            return [
                'started' => false,
                'reason'  => 'already_running',
                'job'     => $latest,
            ];
        }

        $client = $this->get_bedrock_agent_client();
        $res    = $client->startIngestionJob([
            'knowledgeBaseId' => $kb_id,
            'dataSourceId'    => $ds_id,
            'description'     => 'WordPress GEO Optimizer sync',
        ]);

        return [
            'started' => true,
            'job'     => $this->format_ingestion_job($res['ingestionJob'] ?? []),
        ];
    }

    /**
     * Récupère le dernier job d'ingestion avec ses statistiques détaillées
     */
    public function get_sync_status(): ?array
    {
        $kb_id = trim((string) Plugin::get_option('kb_id'));
        $ds_id = trim((string) Plugin::get_option('ds_id'));

        if (empty($kb_id) || empty($ds_id)) {
            return null;
        }

        $client = $this->get_bedrock_agent_client();
        $list   = $client->listIngestionJobs([
            'knowledgeBaseId' => $kb_id,
            'dataSourceId'    => $ds_id,
            'maxResults'      => 1,
            'sortBy'          => [
                'attribute' => 'STARTED_AT',
                'order'     => 'DESCENDING',
            ],
        ]);

        $summary = $list['ingestionJobSummaries'][0] ?? null;
        if (!$summary) {
            return null;
        }

        $detail = $client->getIngestionJob([
            'knowledgeBaseId' => $kb_id,
            'dataSourceId'    => $ds_id,
            'ingestionJobId'  => $summary['ingestionJobId'],
        ]);

        return $this->format_ingestion_job($detail['ingestionJob'] ?? $summary);
    }

    /**
     * Compte le nombre total de documents actuellement indexés dans la KB
     */
    public function count_indexed_documents(): ?int
    {
        $kb_id = trim((string) Plugin::get_option('kb_id'));
        $ds_id = trim((string) Plugin::get_option('ds_id'));

        if (empty($kb_id) || empty($ds_id)) {
            return null;
        }

        $client     = $this->get_bedrock_agent_client();
        $count      = 0;
        $next_token = null;

        do {
            $args = [
                'knowledgeBaseId' => $kb_id,
                'dataSourceId'    => $ds_id,
                'maxResults'      => 100,
            ];
            if ($next_token) {
                $args['nextToken'] = $next_token;
            }

            $res        = $client->listKnowledgeBaseDocuments($args);
            $count     += count($res['documentDetails'] ?? []);
            $next_token = $res['nextToken'] ?? null;
        } while ($next_token);

        return $count;
    }

    private function format_ingestion_job(array $job): array
    {
        $stats = $job['statistics'] ?? [];
        return [
            'id'               => $job['ingestionJobId'] ?? '',
            'status'           => $job['status'] ?? 'UNKNOWN',
            'started_at'       => isset($job['startedAt']) ? (string) $job['startedAt'] : '',
            'updated_at'       => isset($job['updatedAt']) ? (string) $job['updatedAt'] : '',
            'scanned'          => (int) ($stats['numberOfDocumentsScanned'] ?? 0),
            'indexed_new'      => (int) ($stats['numberOfNewDocumentsIndexed'] ?? 0),
            'indexed_modified' => (int) ($stats['numberOfModifiedDocumentsIndexed'] ?? 0),
            'deleted'          => (int) ($stats['numberOfDocumentsDeleted'] ?? 0),
            'failed'           => (int) ($stats['numberOfDocumentsFailed'] ?? 0),
            'failure_reasons'  => $job['failureReasons'] ?? [],
        ];
    }

    private function get_normalized_prefix(): string
    {
        $prefix = trim((string) Plugin::get_option('s3_prefix', 'pages/'), '/');
        return $prefix !== '' ? $prefix . '/' : 'pages/';
    }

    public function converse($prompt, array $inferenceConfig = [], string $system_prompt = '', bool $decode = false): array|string
    {
        if (empty($inferenceConfig)) {
            $inferenceConfig = ['maxTokens' => 1, 'temperature' => 0.0];
        }

        $runtime = $this->get_bedrock_runtime_client();
        $modelId = Plugin::get_option('model', 'eu.anthropic.claude-sonnet-4-6');

        $args = [
            'modelId'         => $modelId,
            'messages'        => [['role' => 'user', 'content' => [['text' => $prompt]]]],
            'inferenceConfig' => $inferenceConfig
        ];

        if (!empty($system_prompt)) {
            $args['system'] = [['text' => $system_prompt]];
        }

        $output = $runtime->converse($args);

        $input_tokens  = (int) ($output['usage']['inputTokens'] ?? 0);
        $output_tokens = (int) ($output['usage']['outputTokens'] ?? 0);
        $total_tokens  = (int) ($output['usage']['totalTokens'] ?? ($input_tokens + $output_tokens));

        TokenTracker::record($input_tokens, $output_tokens, $total_tokens, $modelId);

        $text = $output['output']['message']['content'][0]['text'] ?? '';

        if ($decode) {
            $clean_json = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text));
            return json_decode($clean_json, true) ?? [];
        }

        return $text;
    }

    public function check_connection_handler(): bool
    {
        return (bool) $this->converse('ping');
    }

    public function get_credentials(): array
    {
        $access_key = Helper::decrypt_secret(Plugin::get_option('aws_access_key_id', ''));
        $secret_key = Helper::decrypt_secret(Plugin::get_option('aws_secret_access_key', ''));
        $region     = Plugin::get_option('aws_region', 'eu-west-1');

        if (empty($access_key) || empty($secret_key) || empty($region)) {
            throw new \Exception('Identifiants AWS non renseignés.');
        }

        return [
            'region'      => $region,
            'version'     => 'latest',
            'http'        => ['timeout' => 60, 'connect_timeout' => 10],
            'retries'     => ['mode' => 'adaptive', 'max_attempts' => 4],
            'credentials' => [
                'key'    => $access_key,
                'secret' => $secret_key,
            ]
        ];
    }

    private function get_bedrock_runtime_client(): BedrockRuntimeClient
    {
        if (is_null($this->bedrock_runtime_client)) {
            $this->bedrock_runtime_client = new BedrockRuntimeClient($this->get_credentials());
        }
        return $this->bedrock_runtime_client;
    }

    private function get_bedrock_agent_runtime_client(): BedrockAgentRuntimeClient
    {
        if (is_null($this->bedrock_agent_runtime_client)) {
            $this->bedrock_agent_runtime_client = new BedrockAgentRuntimeClient($this->get_credentials());
        }
        return $this->bedrock_agent_runtime_client;
    }

    private function get_bedrock_agent_client(): BedrockAgentClient
    {
        if (is_null($this->bedrock_agent_client)) {
            $this->bedrock_agent_client = new BedrockAgentClient($this->get_credentials());
        }
        return $this->bedrock_agent_client;
    }

    private function get_s3_client(): S3Client
    {
        if (is_null($this->s3_client)) {
            $this->s3_client = new S3Client($this->get_credentials());
        }
        return $this->s3_client;
    }

    public function get_name(): string
    {
        return 'AWS Bedrock';
    }
}
