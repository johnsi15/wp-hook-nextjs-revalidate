<?php
/**
 * Plugin Name: WP Next.js Revalidate
 * Plugin URI: https://github.com/johnsi15/wp-nextjs-revalidate
 * Description: WordPress plugin to trigger Next.js revalidation via webhooks with custom tags and content types
 * Version: 1.2.0
 * Author: John Serrano
 * Author URI: https://johnserrano.co
 * License: MIT
 * Requires at least: 5.0
 * Tested up to: 6.4
 * Requires PHP: 7.4
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('WP_NEXTJS_REVALIDATE_VERSION', '1.2.0');
define('WP_NEXTJS_REVALIDATE_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WP_NEXTJS_REVALIDATE_PLUGIN_PATH', plugin_dir_path(__FILE__));

class WPNextJSRevalidate {
    
    private $option_name = 'wp_nextjs_revalidate_settings';
    
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'settings_init'));
        add_action('wp_ajax_wp_nextjs_test_webhook', array($this, 'test_webhook'));
        add_action('wp_ajax_wp_nextjs_add_webhook', array($this, 'add_webhook'));
        add_action('wp_ajax_wp_nextjs_delete_webhook', array($this, 'delete_webhook'));
        add_action('wp_ajax_wp_nextjs_save_global_settings', array($this, 'save_global_settings'));
        add_action('admin_notices', array($this, 'show_admin_notices'));
        
        // Initialize webhooks
        $this->init_webhooks();
    }
    
    public function add_admin_menu() {
        add_options_page(
            'Next.js Revalidate',
            'Next.js Revalidate', 
            'manage_options',
            'wp_nextjs_revalidate',
            array($this, 'options_page')
        );
    }
    
    public function settings_init() {
        register_setting('wpNextJSRevalidate', $this->option_name);
    }
    
    public function init_webhooks() {
        $settings = get_option($this->option_name, array());
        $webhooks = isset($settings['webhooks']) ? $settings['webhooks'] : array();
        
        foreach ($webhooks as $webhook) {
            if (isset($webhook['active']) && $webhook['active']) {
                $this->register_webhook_hooks($webhook);
            }
        }
    }
    
    private function register_webhook_hooks($webhook) {
        $content_types = isset($webhook['content_types']) ? $webhook['content_types'] : array();
        $hook_events = isset($webhook['hook_events']) ? $webhook['hook_events'] : array();
        
        foreach ($hook_events as $hook_event) {
            switch ($hook_event) {
                case 'save_post':
                case 'delete_post':
                case 'trash_post':
                case 'untrash_post':
                    add_action($hook_event, function($post_id) use ($webhook, $content_types) {
                        $this->handle_post_hook($post_id, $webhook, $content_types);
                    });
                    break;
                    
                case 'transition_post_status':
                    add_action($hook_event, function($new_status, $old_status, $post) use ($webhook, $content_types) {
                        $this->handle_post_transition($new_status, $old_status, $post, $webhook, $content_types);
                    }, 10, 3);
                    break;
                    
                case 'created_term':
                case 'edited_term':
                case 'delete_term':
                    add_action($hook_event, function($term_id, $tt_id = null, $taxonomy = null) use ($webhook) {
                        $this->handle_term_hook($term_id, $taxonomy, $webhook);
                    }, 10, 3);
                    break;
                    
                case 'created_category':
                case 'edited_category':
                case 'delete_category':
                    add_action($hook_event, function($term_id) use ($webhook) {
                        $this->handle_term_hook($term_id, 'category', $webhook);
                    });
                    break;
            }
        }
    }
    
    private function handle_post_hook($post_id, $webhook, $content_types) {
        // Critical validations first
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || (defined('DOING_CRON') && DOING_CRON)) {
            return;
        }
        
        // Avoid infinite loops and revisions
        if (wp_is_post_revision($post_id)) {
            return;
        }
        
        $post = get_post($post_id);
        
        if (!$post) {
            return;
        }
        
        // Avoid inherit posts (attachments, revisions)
        if ($post->post_status === 'inherit') {
            return;
        }
        
        // Check if post type is allowed
        if (!empty($content_types) && !in_array($post->post_type, $content_types)) {
            return;
        }
        
        // Only process allowed post statuses
        $allowed_statuses = isset($webhook['post_statuses']) ? $webhook['post_statuses'] : array('publish');
        if (!in_array($post->post_status, $allowed_statuses)) {
            return;
        }
        
        $this->send_webhook($webhook, $post);
    }
    
    private function handle_post_transition($new_status, $old_status, $post, $webhook, $content_types) {
        // Critical validations first
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || (defined('DOING_CRON') && DOING_CRON)) {
            return;
        }

        // Ignore drafts that remain drafts
        if ('draft' === $new_status && 'draft' === $old_status) {
            return;
        }

        // Ignore inherit posts (attachments, revisions)
        if ('inherit' === $new_status) {
            return;
        }

        // Avoid revisions
        if (wp_is_post_revision($post->ID)) {
            return;
        }

        // Check if post type is allowed
        if (!empty($content_types) && !in_array($post->post_type, $content_types)) {
            return;
        }

        // Check allowed statuses
        $allowed_statuses = isset($webhook['post_statuses']) ? $webhook['post_statuses'] : array('publish');
        if (!in_array($new_status, $allowed_statuses)) {
            return;
        }

        $this->send_webhook($webhook, $post);
    }
    
    private function handle_term_hook($term_id, $taxonomy, $webhook) {
        // Critical validations
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || (defined('DOING_CRON') && DOING_CRON)) {
            return;
        }
        
        $term = get_term($term_id);
        
        if (!$term || is_wp_error($term)) {
            return;
        }
        
        // Check if taxonomy is specified in webhook settings
        $allowed_taxonomies = isset($webhook['taxonomies']) ? $webhook['taxonomies'] : array('category');
        
        if (!in_array($term->taxonomy, $allowed_taxonomies)) {
            return;
        }
        
        $this->send_webhook($webhook, null, $term);
    }
    
    private function get_global_secret() {
        // First try to use HEADLESS_SECRET if defined
        if (defined('HEADLESS_SECRET')) {
            return HEADLESS_SECRET;
        }
        
        // If not, use the secret configured in the plugin
        $settings = get_option($this->option_name, array());
        return isset($settings['global_secret']) ? $settings['global_secret'] : '';
    }
    
    private function get_default_webhook_url() {
        if (defined('HEADLESS_URL')) {
            return rtrim(HEADLESS_URL, '/') . '/api/revalidate';
        }
        return '';
    }
    
    private function send_webhook($webhook, $post = null, $term = null) {
        $url = isset($webhook['url']) ? $webhook['url'] : '';
        $tags = isset($webhook['tags']) ? $webhook['tags'] : array();
        $paths = isset($webhook['paths']) ? $webhook['paths'] : array();
        
        // Use global secret if webhook doesn't have its own
        $secret = isset($webhook['secret']) && !empty($webhook['secret']) 
                 ? $webhook['secret'] 
                 : $this->get_global_secret();
        
        if (empty($url)) {
            $this->log_error('Webhook URL is empty', $webhook);
            return false;
        }
        
        $body = array();
        
        if (!empty($tags)) {
            $body['tags'] = is_array($tags) ? $tags : array($tags);
        }
        
        if (!empty($paths)) {
            $body['paths'] = is_array($paths) ? $paths : array($paths);
        }
        
        $headers = array(
            'Content-Type' => 'application/json',
        );
        
        if (!empty($secret)) {
            $headers['X-Headless-Secret-Key'] = $secret;
        }
        
        // Log the request for debugging
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('WP Next.js Revalidate: Sending webhook to ' . $url . ' with body: ' . json_encode($body));
        }
        
        $response = wp_remote_request($url, array(
            'method' => 'PUT',
            'headers' => $headers,
            'body' => json_encode($body),
            'timeout' => 15,
        ));
        
        // Enhanced error handling and logging
        if (is_wp_error($response)) {
            $error_message = 'WP Next.js Revalidate Error: ' . $response->get_error_message();
            $this->log_error($error_message, $webhook);
            return false;
        }
        
        $response_code = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);
        
        if ($response_code !== 200) {
            $error_message = "WP Next.js Revalidate: HTTP $response_code response from webhook. Body: $response_body";
            $this->log_error($error_message, $webhook);
            return false;
        }
        
        // Success logging
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('WP Next.js Revalidate: Webhook successful. Response: ' . $response_body);
        }
        
        return true;
    }
    
    private function log_error($message, $webhook = null) {
        error_log($message);
        
        // Store error for admin notices if WP_DEBUG is enabled
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $errors = get_transient('wp_nextjs_revalidate_errors');
            if (!$errors) {
                $errors = array();
            }
            
            $errors[] = array(
                'message' => $message,
                'webhook' => $webhook ? $webhook['name'] : 'Unknown',
                'time' => current_time('mysql')
            );
            
            set_transient('wp_nextjs_revalidate_errors', $errors, 300); // 5 minutes
        }
    }
    
    public function show_admin_notices() {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $errors = get_transient('wp_nextjs_revalidate_errors');
            if ($errors) {
                foreach ($errors as $error) {
                    echo '<div class="notice notice-error"><p><strong>Next.js Revalidate:</strong> ' . esc_html($error['message']) . '</p></div>';
                }
                delete_transient('wp_nextjs_revalidate_errors');
            }
        }
    }
    
    public function save_global_settings() {
        check_ajax_referer('wp_nextjs_revalidate_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        $global_secret = sanitize_text_field($_POST['global_secret']);
        
        $settings = get_option($this->option_name, array());
        $settings['global_secret'] = $global_secret;
        
        update_option($this->option_name, $settings);
        
        wp_send_json_success(array('message' => 'Global settings saved successfully'));
    }
    
    public function test_webhook() {
        check_ajax_referer('wp_nextjs_revalidate_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        $url = sanitize_url($_POST['url']);
        $secret = sanitize_text_field($_POST['secret']);
        $tags = array_map('sanitize_text_field', explode(',', $_POST['tags']));
        $paths = array_map('sanitize_text_field', explode(',', $_POST['paths']));
        
        // Use global secret if individual secret is empty
        if (empty($secret)) {
            $secret = $this->get_global_secret();
        }
        
        $body = array();
        
        if (!empty($tags[0])) {
            $body['tags'] = $tags;
        }
        
        if (!empty($paths[0])) {
            $body['paths'] = $paths;
        }
        
        $headers = array(
            'Content-Type' => 'application/json',
        );
        
        if (!empty($secret)) {
            $headers['X-Headless-Secret-Key'] = $secret;
        }
        
        $response = wp_remote_request($url, array(
            'method' => 'PUT',
            'headers' => $headers,
            'body' => json_encode($body),
            'timeout' => 15,
        ));
        
        if (is_wp_error($response)) {
            wp_send_json_error(array(
                'message' => $response->get_error_message()
            ));
        } else {
            $body = wp_remote_retrieve_body($response);
            $code = wp_remote_retrieve_response_code($response);
            
            wp_send_json_success(array(
                'code' => $code,
                'body' => $body,
                'message' => $code === 200 ? 'Webhook test successful!' : 'Webhook returned HTTP ' . $code
            ));
        }
    }
    
    public function add_webhook() {
        check_ajax_referer('wp_nextjs_revalidate_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        $webhook_data = array(
            'id' => uniqid(),
            'name' => sanitize_text_field($_POST['name']),
            'url' => sanitize_url($_POST['url']),
            'secret' => sanitize_text_field($_POST['secret']), // Individual secret (optional)
            'tags' => array_filter(array_map('sanitize_text_field', explode(',', $_POST['tags']))),
            'paths' => array_filter(array_map('sanitize_text_field', explode(',', $_POST['paths']))),
            'content_types' => isset($_POST['content_types']) ? array_map('sanitize_text_field', $_POST['content_types']) : array(),
            'taxonomies' => isset($_POST['taxonomies']) ? array_map('sanitize_text_field', $_POST['taxonomies']) : array(),
            'hook_events' => isset($_POST['hook_events']) ? array_map('sanitize_text_field', $_POST['hook_events']) : array(),
            'post_statuses' => isset($_POST['post_statuses']) ? array_map('sanitize_text_field', $_POST['post_statuses']) : array('publish'),
            'active' => true,
        );
        
        $settings = get_option($this->option_name, array());
        $webhooks = isset($settings['webhooks']) ? $settings['webhooks'] : array();
        $webhooks[] = $webhook_data;
        $settings['webhooks'] = $webhooks;
        
        update_option($this->option_name, $settings);
        
        wp_send_json_success(array('message' => 'Webhook added successfully'));
    }
    
    public function delete_webhook() {
        check_ajax_referer('wp_nextjs_revalidate_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        $webhook_id = sanitize_text_field($_POST['webhook_id']);
        
        $settings = get_option($this->option_name, array());
        $webhooks = isset($settings['webhooks']) ? $settings['webhooks'] : array();
        
        $webhooks = array_filter($webhooks, function($webhook) use ($webhook_id) {
            return $webhook['id'] !== $webhook_id;
        });
        
        $settings['webhooks'] = array_values($webhooks);
        update_option($this->option_name, $settings);
        
        wp_send_json_success(array('message' => 'Webhook deleted successfully'));
    }
    
    public function options_page() {
        $settings = get_option($this->option_name, array());
        $webhooks = isset($settings['webhooks']) ? $settings['webhooks'] : array();
        $global_secret = isset($settings['global_secret']) ? $settings['global_secret'] : '';
        $default_url = $this->get_default_webhook_url();
        
        // Get all post types
        $post_types = get_post_types(array('public' => true), 'objects');
        
        // Get all taxonomies
        $taxonomies = get_taxonomies(array('public' => true), 'objects');
        ?>
        <div class="wrap">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
            
            <?php if (defined('HEADLESS_SECRET') || defined('HEADLESS_URL')): ?>
            <div class="notice notice-info">
                <p><strong>Headless Configuration Detected:</strong>
                <?php if (defined('HEADLESS_SECRET')): ?>
                    ✅ HEADLESS_SECRET found
                <?php endif; ?>
                <?php if (defined('HEADLESS_URL')): ?>
                    ✅ HEADLESS_URL found (<?php echo esc_html(HEADLESS_URL); ?>)
                <?php endif; ?>
                </p>
            </div>
            <?php endif; ?>
            
            <!-- Global Settings Section -->
            <div id="global-settings" style="background: #fff; padding: 20px; margin: 20px 0; border: 1px solid #ccd0d4;">
                <h2>Global Settings</h2>
                <form id="global-settings-form">
                    <?php wp_nonce_field('wp_nextjs_revalidate_nonce', 'global_nonce'); ?>
                    
                    <table class="form-table">
                        <tr>
                            <th><label for="global_secret">Global Secret Key</label></th>
                            <td>
                                <input type="text" id="global_secret" name="global_secret" class="regular-text" 
                                       value="<?php echo esc_attr($global_secret); ?>" 
                                       placeholder="<?php echo defined('HEADLESS_SECRET') ? 'Using HEADLESS_SECRET from wp-config.php' : 'Enter your global secret key'; ?>" 
                                       <?php echo defined('HEADLESS_SECRET') ? 'readonly' : ''; ?> />
                                <p class="description">
                                    <?php if (defined('HEADLESS_SECRET')): ?>
                                        <strong>Using HEADLESS_SECRET from wp-config.php</strong> - This field is read-only.
                                    <?php else: ?>
                                        This secret key will be used for all webhooks unless a specific secret is provided for individual webhooks.
                                    <?php endif; ?>
                                </p>
                            </td>
                        </tr>
                    </table>
                    
                    <?php if (!defined('HEADLESS_SECRET')): ?>
                    <p class="submit">
                        <input type="submit" class="button-primary" value="Save Global Settings" />
                    </p>
                    <?php endif; ?>
                </form>
            </div>
            
            <!-- Add Webhook Section -->
            <div id="webhook-form" style="background: #fff; padding: 20px; margin: 20px 0; border: 1px solid #ccd0d4;">
                <h2>Add New Webhook</h2>
                <form id="add-webhook-form">
                    <?php wp_nonce_field('wp_nextjs_revalidate_nonce', 'nonce'); ?>
                    
                    <table class="form-table">
                        <tr>
                            <th><label for="webhook_name">Webhook Name</label></th>
                            <td><input type="text" id="webhook_name" name="name" class="regular-text" required /></td>
                        </tr>
                        <tr>
                            <th><label for="webhook_url">Webhook URL</label></th>
                            <td>
                                <input type="url" id="webhook_url" name="url" class="regular-text" 
                                       placeholder="https://your-site.com/api/revalidate" 
                                       value="<?php echo esc_attr($default_url); ?>" required />
                                <?php if ($default_url): ?>
                                <p class="description">Auto-filled from HEADLESS_URL</p>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="webhook_secret">Secret Key (Optional)</label></th>
                            <td>
                                <input type="text" id="webhook_secret" name="secret" class="regular-text" />
                                <p class="description">
                                    Leave empty to use the global secret key. Provide a value to override the global secret for this webhook.
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="webhook_tags">Tags (comma-separated)</label></th>
                            <td>
                                <input type="text" id="webhook_tags" name="tags" class="regular-text" placeholder="posts,categories" />
                                <p class="description">Tags to revalidate in Next.js cache</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="webhook_paths">Paths (comma-separated)</label></th>
                            <td>
                                <input type="text" id="webhook_paths" name="paths" class="regular-text" placeholder="/,/posts,/categories" />
                                <p class="description">Paths to revalidate in Next.js cache</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label>Content Types</label></th>
                            <td>
                                <?php foreach ($post_types as $post_type): ?>
                                    <label>
                                        <input type="checkbox" name="content_types[]" value="<?php echo esc_attr($post_type->name); ?>">
                                        <?php echo esc_html($post_type->label); ?>
                                    </label><br>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                        <tr>
                            <th><label>Taxonomies</label></th>
                            <td>
                                <?php foreach ($taxonomies as $taxonomy): ?>
                                    <label>
                                        <input type="checkbox" name="taxonomies[]" value="<?php echo esc_attr($taxonomy->name); ?>">
                                        <?php echo esc_html($taxonomy->label); ?>
                                    </label><br>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                        <tr>
                            <th><label>Hook Events</label></th>
                            <td>
                                <label><input type="checkbox" name="hook_events[]" value="transition_post_status"> Transition Post Status (Recommended)</label><br>
                                <label><input type="checkbox" name="hook_events[]" value="save_post"> Save Post</label><br>
                                <label><input type="checkbox" name="hook_events[]" value="delete_post"> Delete Post</label><br>
                                <label><input type="checkbox" name="hook_events[]" value="trash_post"> Trash Post</label><br>
                                <label><input type="checkbox" name="hook_events[]" value="untrash_post"> Untrash Post</label><br>
                                <label><input type="checkbox" name="hook_events[]" value="created_term"> Created Term</label><br>
                                <label><input type="checkbox" name="hook_events[]" value="edited_term"> Edited Term</label><br>
                                <label><input type="checkbox" name="hook_events[]" value="delete_term"> Delete Term</label><br>
                            </td>
                        </tr>
                        <tr>
                            <th><label>Post Statuses</label></th>
                            <td>
                                <label><input type="checkbox" name="post_statuses[]" value="publish" checked> Published</label><br>
                                <label><input type="checkbox" name="post_statuses[]" value="draft"> Draft</label><br>
                                <label><input type="checkbox" name="post_statuses[]" value="private"> Private</label><br>
                            </td>
                        </tr>
                    </table>
                    
                    <p class="submit">
                        <input type="submit" class="button-primary" value="Add Webhook" />
                        <button type="button" id="test-webhook" class="button">Test Webhook</button>
                    </p>
                </form>
            </div>
            
            <div id="webhooks-list">
                <h2>Configured Webhooks</h2>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>URL</th>
                            <th>Secret</th>
                            <th>Tags</th>
                            <th>Paths</th>
                            <th>Content Types</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($webhooks)): ?>
                            <tr>
                                <td colspan="8">No webhooks configured yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($webhooks as $webhook): ?>
                                <tr>
                                    <td><?php echo esc_html($webhook['name']); ?></td>
                                    <td><?php echo esc_html($webhook['url']); ?></td>
                                    <td>
                                        <?php 
                                        if (!empty($webhook['secret'])) {
                                            echo '<span style="color: orange;">Individual</span>';
                                        } elseif (defined('HEADLESS_SECRET')) {
                                            echo '<span style="color: green;">HEADLESS_SECRET</span>';
                                        } else {
                                            echo '<span style="color: blue;">Global</span>';
                                        }
                                        ?>
                                    </td>
                                    <td><?php echo esc_html(implode(', ', $webhook['tags'])); ?></td>
                                    <td><?php echo esc_html(implode(', ', $webhook['paths'])); ?></td>
                                    <td><?php echo esc_html(implode(', ', $webhook['content_types'])); ?></td>
                                    <td><?php echo $webhook['active'] ? '<span style="color: green;">Active</span>' : '<span style="color: red;">Inactive</span>'; ?></td>
                                    <td>
                                        <button class="button delete-webhook" data-webhook-id="<?php echo esc_attr($webhook['id']); ?>">Delete</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            
            <?php if (defined('WP_DEBUG') && WP_DEBUG): ?>
            <div style="background: #fff; padding: 20px; margin: 20px 0; border: 1px solid #ccd0d4;">
                <h3>Debug Information</h3>
                <p><strong>WP_DEBUG is enabled</strong> - Check your debug.log for webhook requests and responses.</p>
                <p><strong>Plugin Version:</strong> <?php echo WP_NEXTJS_REVALIDATE_VERSION; ?></p>
                <p><strong>WordPress Version:</strong> <?php echo get_bloginfo('version'); ?></p>
                <p><strong>PHP Version:</strong> <?php echo PHP_VERSION; ?></p>
            </div>
            <?php endif; ?>
        </div>
        
        <script>
        jQuery(document).ready(function($) {
            // Save global settings
            $('#global-settings-form').on('submit', function(e) {
                e.preventDefault();
                
                var globalSecret = $('#global_secret').val();
                var nonce = $('#global_nonce').val();
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'wp_nextjs_save_global_settings',
                        global_secret: globalSecret,
                        nonce: nonce
                    },
                    success: function(response) {
                        if (response.success) {
                            alert('Global settings saved successfully!');
                        } else {
                            alert('Error: ' + response.data.message);
                        }
                    }
                });
            });
            
            // Add webhook
            $('#add-webhook-form').on('submit', function(e) {
                e.preventDefault();
                
                var formData = new FormData(this);
                formData.append('action', 'wp_nextjs_add_webhook');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    success: function(response) {
                        if (response.success) {
                            alert('Webhook added successfully!');
                            location.reload();
                        } else {
                            alert('Error: ' + response.data.message);
                        }
                    }
                });
            });
            
            // Test webhook
            $('#test-webhook').on('click', function(e) {
                e.preventDefault();
                
                var url = $('#webhook_url').val();
                var secret = $('#webhook_secret').val();
                var tags = $('#webhook_tags').val();
                var paths = $('#webhook_paths').val();
                var nonce = $('input[name="nonce"]').val();
                
                if (!url) {
                    alert('Please enter a webhook URL');
                    return;
                }
                
                $(this).prop('disabled', true).text('Testing...');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'wp_nextjs_test_webhook',
                        url: url,
                        secret: secret,
                        tags: tags,
                        paths: paths,
                        nonce: nonce
                    },
                    success: function(response) {
                        if (response.success) {
                            alert('✅ ' + response.data.message + '\n\nResponse Code: ' + response.data.code + '\nResponse Body: ' + response.data.body);
                        } else {
                            alert('❌ Webhook test failed: ' + response.data.message);
                        }
                    },
                    complete: function() {
                        $('#test-webhook').prop('disabled', false).text('Test Webhook');
                    }
                });
            });
            
            // Delete webhook
            $('.delete-webhook').on('click', function(e) {
                e.preventDefault();
                
                if (!confirm('Are you sure you want to delete this webhook?')) {
                    return;
                }
                
                var webhookId = $(this).data('webhook-id');
                var nonce = $('input[name="nonce"]').val();
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'wp_nextjs_delete_webhook',
                        webhook_id: webhookId,
                        nonce: nonce
                    },
                    success: function(response) {
                        if (response.success) {
                            alert('Webhook deleted successfully!');
                            location.reload();
                        } else {
                            alert('Error: ' + response.data.message);
                        }
                    }
                });
            });
        });
        </script>
        <?php
    }
}

// Initialize the plugin
new WPNextJSRevalidate();

// Activation hook
register_activation_hook(__FILE__, function() {
    // Create default settings if they don't exist
    if (!get_option('wp_nextjs_revalidate_settings')) {
        add_option('wp_nextjs_revalidate_settings', array('webhooks' => array(), 'global_secret' => ''));
    }
});

// Deactivation hook
register_deactivation_hook(__FILE__, function() {
    // Clean up transients
    delete_transient('wp_nextjs_revalidate_errors');
});
?>