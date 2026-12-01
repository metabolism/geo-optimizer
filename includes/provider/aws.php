<?php

if (!defined('ABSPATH')) exit;

use Aws\BedrockAgent\BedrockAgentClient;
use Aws\BedrockAgentRuntime\BedrockAgentRuntimeClient;
use Aws\BedrockRuntime\BedrockRuntimeClient;

class GEOOPT_AWS_Provider implements GEOOPT_Provider {

    private $bedrock_agent_runtime_client;
    private $bedrock_runtime_client;
    private $bedrock_agent_client;

    public function __construct()
    {
        if (!class_exists('Aws\Bedrock\BedrockClient'))
            require GEOOPT_DIR . '/vendor/autoload.php';
    }

    public function retrieve(string $post_url, string $summary, int $number_of_results = 2): array
    {
        $lang = substr(get_locale(), 0, 2) ?: 'fr';

        $related_context = [];
        $agent_runtime = $this->get_bedrock_agent_runtime_client();

        $query_text = mb_substr($summary, 0, 900);

        $retrieve_response = $agent_runtime->retrieve([
            'knowledgeBaseId' => GEOOPT::get_option('kb_id'),
            'retrievalQuery'  => ['text' => $query_text],
            'retrievalConfiguration' => [
                'vectorSearchConfiguration' => [
                    'numberOfResults' => $number_of_results,
                    'filter' => [
                        'andAll' => [
                            ['equals'    => ['key' => 'language', 'value' => $lang]],
                            ['notEquals' => ['key' => 'url', 'value' => $post_url]],
                        ]
                    ]
                ]
            ]
        ]);

        $results = $retrieve_response['retrievalResults'] ?? [];

        foreach ($results as $res) {
            $meta  = $res['metadata'] ?? [];
            $url   = $meta['url'] ?? '';
            $title = $meta['title'] ?? 'Source liée';
            $related_context[] = [
                'title' => $title,
                'url'   => $url,
                'text'  => $res['content']['text'] ?? ''
            ];
        }

        return $related_context;
    }

    /**
     * Pousse ou met à jour un document Markdown dans AWS Bedrock Knowledge Base (Data Source CUSTOM)
     */
    public function upsert_document(string $doc_id, string $markdown, array $metadata = []): bool
    {
        $kb_id = GEOOPT::get_option('kb_id');
        $ds_id = GEOOPT::get_option('ds_id');

        if (empty($kb_id) || empty($ds_id)) {
            throw new \Exception('Knowledge Base ID ou Data Source ID manquant dans les réglages.');
        }

        $attributes = [];
        foreach ($metadata as $key => $val) {
            if ($val === '' || $val === null) continue;
            $attributes[] = [
                'key'   => (string) $key,
                'value' => [
                    'type'        => 'STRING',
                    'stringValue' => mb_substr((string) $val, 0, 1000),
                ],
            ];
        }

        $client = $this->get_bedrock_agent_client();
        $client->ingestKnowledgeBaseDocuments([
            'knowledgeBaseId' => $kb_id,
            'dataSourceId'    => $ds_id,
            'documents'       => [
                [
                    'content' => [
                        'dataSourceType' => 'CUSTOM',
                        'custom'         => [
                            'customDocumentIdentifier' => ['id' => $doc_id],
                            'sourceType'               => 'IN_LINE',
                            'inlineContent'            => [
                                'type'        => 'TEXT',
                                'textContent' => ['data' => $markdown],
                            ],
                        ],
                    ],
                    'metadata' => [
                        'type'             => 'IN_LINE_ATTRIBUTE',
                        'inlineAttributes' => $attributes,
                    ],
                ],
            ],
        ]);

        return true;
    }

    /**
     * Supprime un document de AWS Bedrock Knowledge Base
     */
    public function delete_document(string $doc_id): bool
    {
        $kb_id = GEOOPT::get_option('kb_id');
        $ds_id = GEOOPT::get_option('ds_id');

        if (empty($kb_id) || empty($ds_id)) {
            return false;
        }

        $client = $this->get_bedrock_agent_client();
        $client->deleteKnowledgeBaseDocuments([
            'knowledgeBaseId'     => $kb_id,
            'dataSourceId'        => $ds_id,
            'documentIdentifiers' => [
                [
                    'dataSourceType' => 'CUSTOM',
                    'custom'         => ['id' => $doc_id],
                ],
            ],
        ]);

        return true;
    }

    public function converse($prompt, array $inferenceConfig = [], string $system_prompt = '', bool $decode = false): array|string
    {
        if (empty($inferenceConfig)) {
            $inferenceConfig = ['maxTokens' => 1, 'temperature' => 0.0];
        }

        $runtime = $this->get_bedrock_runtime_client();

        $args = [
            'modelId'         => GEOOPT::get_option('model', 'eu.anthropic.claude-sonnet-4-6'),
            'messages'        => [['role' => 'user', 'content' => [['text' => $prompt]]]],
            'inferenceConfig' => $inferenceConfig
        ];

        if (!empty($system_prompt)) {
            $args['system'] = [['text' => $system_prompt]];
        }

        $output = $runtime->converse($args);

        $token_usage  = $output['usage']['totalTokens'] ?? 0;
        $total_tokens = get_option('geoopt_total_tokens', 0);
        update_option('geoopt_total_tokens', $total_tokens + $token_usage);

        $text = $output['output']['message']['content'][0]['text'] ?? '';

        return $decode ? (json_decode($text, true) ?? []) : $text;
    }

    public function check_connection_handler(): bool
    {
        return (bool) $this->converse('ping');
    }

    public function get_credentials()
    {
        $access_key = GEOOPT_Helper::decrypt_secret(GEOOPT::get_option('aws_access_key_id', ''));
        $secret_key = GEOOPT_Helper::decrypt_secret(GEOOPT::get_option('aws_secret_access_key', ''));
        $region     = GEOOPT::get_option('aws_region', '');

        if (empty($access_key) || empty($secret_key) || empty($region))
            throw new \Exception('Identifiants AWS non renseignés.');

        return [
            'region'      => $region,
            'version'     => 'latest',
            'credentials' => [
                'key'    => $access_key,
                'secret' => $secret_key,
            ]
        ];
    }

    private function get_bedrock_runtime_client()
    {
        if (is_null($this->bedrock_runtime_client)) {
            $this->bedrock_runtime_client = new BedrockRuntimeClient($this->get_credentials());
        }
        return $this->bedrock_runtime_client;
    }

    private function get_bedrock_agent_runtime_client()
    {
        if (is_null($this->bedrock_agent_runtime_client)) {
            $this->bedrock_agent_runtime_client = new BedrockAgentRuntimeClient($this->get_credentials());
        }
        return $this->bedrock_agent_runtime_client;
    }

    private function get_bedrock_agent_client()
    {
        if (is_null($this->bedrock_agent_client)) {
            $this->bedrock_agent_client = new BedrockAgentClient($this->get_credentials());
        }
        return $this->bedrock_agent_client;
    }

    public function get_name(): string
    {
        return 'AWS Bedrock';
    }
}
