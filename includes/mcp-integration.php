<?php
/**
 * Picot MCP integration for AIO Content Optimizer.
 *
 * @package Picot_Aio_Optimizer
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Registers the picot_aio_optimizer MCP tool via Picot MCP.
 */
class PicotAioOptimizer_Mcp_Integration
{

    const FEATURE = 'aio_optimizer';
    const ABILITY = 'picot-aio-ai-content-optimizer/optimize';
    const TOOL    = 'picot_aio_optimizer';

    /**
     * Hook into Picot MCP when available.
     *
     * @return void
     */
    public static function init()
    {
        add_action('plugins_loaded', array(__CLASS__, 'boot'), 20);
    }

    /**
     * Register filters after Picot MCP has loaded.
     *
     * @return void
     */
    public static function boot()
    {
        if (!class_exists('Picot_Mcp_Abilities')) {
            return;
        }

        add_filter('picot_mcp_ability_names', array(__CLASS__, 'filter_ability_names'));
        add_filter('picot_mcp_tool_name_map', array(__CLASS__, 'filter_tool_name_map'));
        add_filter('picot_mcp_tool_feature_map', array(__CLASS__, 'filter_tool_feature_map'));
        add_action('wp_abilities_api_categories_init', array(__CLASS__, 'register_category'));
        add_action('wp_abilities_api_init', array(__CLASS__, 'register_ability'));
    }

    /**
     * @param string[] $names Ability names.
     * @return string[]
     */
    public static function filter_ability_names($names)
    {
        if (!is_array($names)) {
            $names = array();
        }
        if (self::is_feature_enabled()) {
            $names[] = self::ABILITY;
        }
        return $names;
    }

    /**
     * @param array<string, string> $map Ability => tool.
     * @return array<string, string>
     */
    public static function filter_tool_name_map($map)
    {
        if (!is_array($map)) {
            $map = array();
        }
        $map[self::ABILITY] = self::TOOL;
        return $map;
    }

    /**
     * @param array<string, string> $map Tool => feature.
     * @return array<string, string>
     */
    public static function filter_tool_feature_map($map)
    {
        if (!is_array($map)) {
            $map = array();
        }
        $map[self::TOOL] = self::FEATURE;
        return $map;
    }

    /**
     * @return bool
     */
    private static function is_feature_enabled()
    {
        return class_exists('Picot_Mcp_Settings')
            && Picot_Mcp_Settings::instance()->is_feature_enabled(self::FEATURE);
    }

    /**
     * @return void
     */
    public static function register_category()
    {
        if (!function_exists('wp_register_ability_category')) {
            return;
        }
        wp_register_ability_category(
            'picot-aio-ai-content-optimizer',
            array(
                'label'       => __('Picot AIO AI Content Optimizer', 'picot-aio-ai-content-optimizer'),
                'description' => __('AI content analysis and rewrite.', 'picot-aio-ai-content-optimizer'),
            )
        );
    }

    /**
     * @return void
     */
    public static function register_ability()
    {
        if (!function_exists('wp_register_ability') || !self::is_feature_enabled()) {
            return;
        }

        wp_register_ability(
            self::ABILITY,
            array(
                'label'               => __('Content optimize', 'picot-aio-ai-content-optimizer'),
                'description'         => __('Analyze or rewrite post/page content with Picot AIO AI Content Optimizer. Optionally apply rewrite results to the post.', 'picot-aio-ai-content-optimizer'),
                'category'            => 'picot-aio-ai-content-optimizer',
                'input_schema'        => Picot_Mcp_Abilities::action_input_schema(
                    array('analyze', 'rewrite'),
                    array(
                        'post_id' => array(
                            'type'        => 'integer',
                            'description' => __('Post or page ID. Content/title are loaded from it when not provided.', 'picot-aio-ai-content-optimizer'),
                        ),
                        'title' => array(
                            'type'        => 'string',
                            'description' => __('Title for rewrite (optional when post_id is set).', 'picot-aio-ai-content-optimizer'),
                        ),
                        'content' => array(
                            'type'        => 'string',
                            'description' => __('HTML content to analyze or rewrite (optional when post_id is set).', 'picot-aio-ai-content-optimizer'),
                        ),
                        'instructions' => array(
                            'type'        => 'string',
                            'description' => __('Extra rewrite instructions.', 'picot-aio-ai-content-optimizer'),
                        ),
                        'apply' => array(
                            'type'        => 'boolean',
                            'description' => __('When true on rewrite, update the post with the rewritten title/content (requires post_id).', 'picot-aio-ai-content-optimizer'),
                        ),
                    )
                ),
                'output_schema'       => Picot_Mcp_Abilities::output_schema(),
                'execute_callback'    => array(__CLASS__, 'execute'),
                'permission_callback' => array(__CLASS__, 'permission'),
                'meta'                => array(
                    'annotations' => array(
                        'readonly' => false,
                    ),
                ),
            )
        );
    }

    /**
     * @param array $input Input.
     * @return bool|WP_Error
     */
    public static function permission($input)
    {
        $action = isset($input['action']) ? sanitize_key($input['action']) : '';
        $check  = Picot_Mcp_Permissions::assert(self::FEATURE, $action, is_array($input) ? $input : array());
        if (is_wp_error($check)) {
            return $check;
        }

        $post_id = isset($input['post_id']) ? absint($input['post_id']) : 0;
        if ($post_id > 0) {
            $need = ('rewrite' === $action && !empty($input['apply'])) ? 'edit' : 'read';
            return Picot_Mcp_Permissions::assert_post_cap($need, $post_id);
        }

        return true;
    }

    /**
     * @param array $input Input.
     * @return array
     */
    public static function execute($input)
    {
        $action = sanitize_key($input['action'] ?? '');
        if (!in_array($action, array('analyze', 'rewrite'), true)) {
            return Picot_Mcp_Abilities::respond(
                self::FEATURE,
                $action,
                Picot_Mcp_Errors::make('invalid_parameter', __('Unsupported action.', 'picot-aio-ai-content-optimizer'))
            );
        }

        $resolved = self::resolve_content($input);
        if (is_wp_error($resolved)) {
            return Picot_Mcp_Abilities::respond(self::FEATURE, $action, $resolved);
        }

        $request = new WP_REST_Request('POST');
        $request->set_param('post_id', $resolved['post_id']);
        $request->set_param('content', $resolved['content']);
        $request->set_param('title', $resolved['title']);
        $request->set_param('instructions', sanitize_textarea_field((string) ($input['instructions'] ?? '')));

        if ('analyze' === $action) {
            $response = PicotAioOptimizer_REST_Handlers::analyze_content($request);
        } else {
            $response = PicotAioOptimizer_REST_Handlers::rewrite_article($request);
        }

        if (is_wp_error($response)) {
            return Picot_Mcp_Abilities::respond(self::FEATURE, $action, $response);
        }

        $payload = self::unwrap_rest_data($response);
        $data    = (is_array($payload) && isset($payload['data'])) ? $payload['data'] : $payload;
        $result  = array(
            'post_id' => $resolved['post_id'],
            'data'    => $data,
            'applied' => false,
        );

        if ('rewrite' === $action && !empty($input['apply']) && $resolved['post_id'] > 0 && is_array($data)) {
            $saved = self::apply_rewrite($resolved['post_id'], $data);
            if (is_wp_error($saved)) {
                return Picot_Mcp_Abilities::respond(self::FEATURE, $action, $saved);
            }
            $result['applied'] = true;
        }

        return Picot_Mcp_Abilities::respond(self::FEATURE, $action, $result);
    }

    /**
     * @param array $input Input.
     * @return array{post_id:int,title:string,content:string}|WP_Error
     */
    private static function resolve_content(array $input)
    {
        $post_id = absint($input['post_id'] ?? 0);
        $title   = isset($input['title']) ? sanitize_text_field((string) $input['title']) : '';
        $content = isset($input['content']) ? (string) $input['content'] : '';

        if ($post_id > 0) {
            $post = get_post($post_id);
            if (!$post) {
                return Picot_Mcp_Errors::make('resource_not_found', __('Content not found.', 'picot-aio-ai-content-optimizer'));
            }
            if ('' === $title) {
                $title = get_the_title($post);
            }
            if ('' === trim($content)) {
                $content = (string) $post->post_content;
            }
        }

        if ('' === trim($content)) {
            return Picot_Mcp_Errors::make('invalid_parameter', __('Article content is required.', 'picot-aio-ai-content-optimizer'));
        }

        return array(
            'post_id' => $post_id,
            'title'   => $title,
            'content' => $content,
        );
    }

    /**
     * @param int   $post_id Post ID.
     * @param array $data    Rewrite payload.
     * @return true|WP_Error
     */
    private static function apply_rewrite($post_id, array $data)
    {
        $cap = Picot_Mcp_Permissions::assert_post_cap('edit', $post_id);
        if (is_wp_error($cap)) {
            return $cap;
        }

        $postarr = array('ID' => $post_id);
        if (isset($data['title']) && '' !== (string) $data['title']) {
            $postarr['post_title'] = sanitize_text_field((string) $data['title']);
        }
        if (isset($data['content'])) {
            $postarr['post_content'] = (string) $data['content'];
        }

        $updated = wp_update_post(wp_slash($postarr), true);
        return is_wp_error($updated) ? $updated : true;
    }

    /**
     * @param mixed $response REST response.
     * @return mixed
     */
    private static function unwrap_rest_data($response)
    {
        if ($response instanceof WP_REST_Response) {
            return $response->get_data();
        }
        return $response;
    }
}
