<?php

declare(strict_types=1);

/**
 * Stockage et stubs WordPress en mémoire pour les tests CLI.
 */
final class WpTestStore
{
    public static array $options = [];
    public static array $postMeta = [];
    public static array $posts = [];
    public static array $filters = [];
    public static array $postTypes = [];
    public static array $pllTranslations = [];
    public static int $currentPostId = 0;
    public static bool $isMultisite = false;
    public static int $blogId = 1;
    public static string $locale = 'fr_FR';
    public static string $homeUrl = 'https://example.com';
    public static string $blogName = 'Site Test';

    public static function reset(): void
    {
        self::$options         = ['page_on_front' => 1, 'geoopt_settings' => []];
        self::$postMeta        = [];
        self::$posts           = [];
        self::$filters         = [];
        self::$pllTranslations = [];
        self::$currentPostId   = 0;
        self::$isMultisite     = false;
        self::$blogId          = 1;
        self::$locale          = 'fr_FR';
        self::$homeUrl         = 'https://example.com';
        self::$blogName        = 'Site Test';
        self::$postTypes       = [
            'post'          => (object) ['name' => 'post', 'public' => true, 'viewable' => true],
            'page'          => (object) ['name' => 'page', 'public' => true, 'viewable' => true],
            'nav_menu_item' => (object) ['name' => 'nav_menu_item', 'public' => false, 'viewable' => false],
        ];

        $ref = new ReflectionClass(\GeoOptimizer\Plugin::class);
        foreach (['options' => self::$options['geoopt_settings'], 'provider' => null] as $propName => $val) {
            $prop = $ref->getProperty($propName);
            $prop->setAccessible(true);
            $prop->setValue(null, $val);
        }
    }

    public static function setSettings(array $settings): void
    {
        self::$options['geoopt_settings'] = $settings;
        $ref  = new ReflectionClass(\GeoOptimizer\Plugin::class);
        $prop = $ref->getProperty('options');
        $prop->setAccessible(true);
        $prop->setValue(null, $settings);
    }

    public static function addPost(array $data): WP_Post
    {
        $post = new WP_Post($data);
        self::$posts[$post->ID] = $post;
        return $post;
    }
}

class WP_Post
{
    public int $ID = 0;
    public string $post_title = '';
    public string $post_content = '';
    public string $post_excerpt = '';
    public string $post_type = 'page';
    public string $post_status = 'publish';
    public string $post_password = '';
    public string $post_name = '';
    public string $permalink = '';

    public function __construct(array $data = [])
    {
        foreach ($data as $k => $v) {
            $this->$k = $v;
        }
    }
}

class WpTestDbStub
{
    public string $posts = 'wp_posts';

    public function prepare(string $query, mixed ...$args): string
    {
        return (string) ($args[0] ?? '');
    }

    public function get_var(string $postId): string
    {
        $post = WpTestStore::$posts[(int) $postId] ?? null;
        return $post ? $post->post_content : '';
    }
}

$wpdb = new WpTestDbStub();

function is_admin(): bool { return false; }
function is_ssl(): bool { return true; }
function plugin_dir_path(string $file): string { return dirname($file) . '/'; }
function plugin_dir_url(string $file): string { return WpTestStore::$homeUrl . '/wp-content/plugins/geo-optimizer/'; }

function get_option(string $key, mixed $default = false): mixed
{
    return WpTestStore::$options[$key] ?? $default;
}

function update_option(string $key, mixed $value, bool $autoload = true): bool
{
    WpTestStore::$options[$key] = $value;
    return true;
}

function get_post_meta(int $post_id, string $key = '', bool $single = false): mixed
{
    if ($key === '') {
        return WpTestStore::$postMeta[$post_id] ?? [];
    }
    return WpTestStore::$postMeta[$post_id][$key] ?? ($single ? '' : []);
}

function update_post_meta(int $post_id, string $key, mixed $value): bool
{
    WpTestStore::$postMeta[$post_id][$key] = $value;
    return true;
}

function maybe_unserialize(mixed $data): mixed
{
    return is_string($data) ? (@unserialize($data) ?: $data) : $data;
}

function get_post(mixed $post = null): ?WP_Post
{
    if ($post instanceof WP_Post) {
        return $post;
    }
    $id = is_numeric($post) ? (int) $post : WpTestStore::$currentPostId;
    return WpTestStore::$posts[$id] ?? null;
}

function get_the_ID(): int { return WpTestStore::$currentPostId; }

function get_the_title(mixed $post = 0): string
{
    $p = get_post($post);
    return $p ? $p->post_title : '';
}

function get_permalink(mixed $post = 0): string
{
    $p = get_post($post);
    if (!$p) {
        return '';
    }
    if ($p->permalink !== '') {
        return $p->permalink;
    }
    return WpTestStore::$homeUrl . '/' . ($p->post_name ?: 'post-' . $p->ID) . '/';
}

function get_post_type(mixed $post = 0): string
{
    $p = get_post($post);
    return $p ? $p->post_type : '';
}

function get_post_time(string $format = 'c', bool $gmt = false, mixed $post = null): string
{
    return '2026-01-10T10:00:00+00:00';
}

function get_post_modified_time(string $format = 'c', bool $gmt = false, mixed $post = null): string
{
    return '2026-02-15T12:00:00+00:00';
}

function get_bloginfo(string $show = ''): string
{
    return $show === 'name' ? WpTestStore::$blogName : '';
}

function home_url(string $path = ''): string
{
    $base = rtrim(WpTestStore::$homeUrl, '/');
    return $path === '' ? $base : $base . '/' . ltrim($path, '/');
}

function untrailingslashit(string $value): string { return rtrim($value, '/\\'); }

function add_query_arg(string $key, string $value, string $url): string
{
    $sep = str_contains($url, '?') ? '&' : '?';
    return $url . $sep . rawurlencode($key) . '=' . rawurlencode($value);
}

function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }

function get_post_types(array $args = [], string $output = 'names'): array
{
    $out = [];
    foreach (WpTestStore::$postTypes as $name => $obj) {
        if (isset($args['public']) && (bool) $obj->public !== (bool) $args['public']) {
            continue;
        }
        $out[$name] = $output === 'objects' ? $obj : $name;
    }
    return $out;
}

function get_post_type_object(string $post_type): ?object { return WpTestStore::$postTypes[$post_type] ?? null; }

function is_post_type_viewable(string|object $post_type): bool
{
    $obj = is_object($post_type) ? $post_type : get_post_type_object($post_type);
    return (bool) ($obj->viewable ?? false);
}

function wp_strip_all_tags(string $text): string { return trim(strip_tags($text)); }
function wp_kses_post(string $data): string { return strip_tags($data, '<p><br><strong><em><ul><ol><li><a>'); }
function sanitize_text_field(string $str): string { return trim(strip_tags($str)); }
function sanitize_textarea_field(string $str): string { return trim(strip_tags($str)); }
function esc_url_raw(string $url): string { return filter_var($url, FILTER_SANITIZE_URL) ?: ''; }
function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }

function wp_json_encode(mixed $data, int $flags = 0): string|false
{
    return json_encode($data, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function remove_accents(string $str): string
{
    return strtr($str, [
        'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
        'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'Ç' => 'C', 'ç' => 'c', 'Ñ' => 'N', 'ñ' => 'n', 'Ÿ' => 'Y', 'ÿ' => 'y',
    ]);
}

function get_locale(): string { return WpTestStore::$locale; }
function is_multisite(): bool { return WpTestStore::$isMultisite; }
function get_current_blog_id(): int { return WpTestStore::$blogId; }
function current_time(string $type): string { return $type === 'c' ? '2026-03-01T09:00:00+00:00' : '2026-03-01 09:00:00'; }

function add_filter(string $tag, callable $callback, int $priority = 10, int $accepted_args = 1): void
{
    WpTestStore::$filters[$tag][$priority][] = $callback;
}

function add_action(string $tag, callable $callback, int $priority = 10, int $accepted_args = 1): void
{
    add_filter($tag, $callback, $priority, $accepted_args);
}

function has_filter(string $tag): bool { return !empty(WpTestStore::$filters[$tag]); }

function apply_filters(string $tag, mixed $value, mixed ...$args): mixed
{
    if (empty(WpTestStore::$filters[$tag])) {
        return $value;
    }
    ksort(WpTestStore::$filters[$tag]);
    foreach (WpTestStore::$filters[$tag] as $callbacks) {
        foreach ($callbacks as $cb) {
            $value = $cb($value, ...$args);
        }
    }
    return $value;
}

function setup_postdata(mixed $post): bool { return true; }
function wp_reset_postdata(): void {}

function parse_blocks(string $content): array
{
    if (trim($content) === '') {
        return [];
    }
    $decoded = json_decode($content, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    return [['blockName' => 'core/html', 'attrs' => [], 'innerHTML' => $content]];
}

function render_block(array $block): string { return (string) ($block['innerHTML'] ?? ''); }
function serialize_blocks(array $blocks): string { return (string) wp_json_encode($blocks); }
function pll_get_post_translations(int $post_id): array { return WpTestStore::$pllTranslations[$post_id] ?? []; }
function wp_slash(string $value): string { return $value; }
function clean_post_cache(int $post_id): void {}

function wp_update_post(array $postarr): int
{
    $id = (int) ($postarr['ID'] ?? 0);
    if ($id > 0 && isset(WpTestStore::$posts[$id], $postarr['post_content'])) {
        WpTestStore::$posts[$id]->post_content = $postarr['post_content'];
    }
    return $id;
}
