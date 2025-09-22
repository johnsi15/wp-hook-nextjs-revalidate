<?php
/**
 * Plugin Name: WP Next.js Revalidate
 * Plugin URI: https://github.com/johnsi15/wp-nextjs-revalidate
 * Description: WordPress plugin to trigger Next.js revalidation via webhooks with custom tags and content types
 * Version: 1.1.0
 * Author: John Serrano
 * License: MIT
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('WP_NEXTJS_REVALIDATE_VERSION', '1.1.0');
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
        // Avoid infinite loops and revisions
        if (wp_is_post_revision($post_id)) {
            return;
        }
        
        $post = get_post($post_id);
        
        if (!$post) {
            return;
        }
        
        // Check if post type is allowed
        if (!empty($content_types) && !in_array($post->post_type, $content_types)) {
            return;
        }
        
        // Only process published posts unless specified otherwise
        $allowed_statuses = isset($webhook['post_statuses']) ? $webhook['post_statuses'] : array('publish');
        if (!in_array($post->post_status, $allowed_statuses)) {
            return;
        }
        
        $this->send_webhook($webhook);
    }
    
    private function handle_term_hook($term_id, $taxonomy, $webhook) {
        $term = get_term($term_id);
        
        if (!$term || is_wp_error($term)) {
            return;
        }
        
        // Check if taxonomy is specified in webhook settings
        $allowed_taxonomies = isset($webhook['taxonomies']) ? $webhook['taxonomies'] : array('category');
        
        if (!in_array($term->taxonomy, $allowed_taxonomies)) {
            return;
        }
        
        $this->send_webhook($webhook);
    }
    
    private function get_global_secret() {
        if (defined('HEADLESS_SECRET')) {
            return HEADLESS_SECRET;
        }

        $settings = get_option($this->option_name, array());
        return isset($settings['global_secret']) ? $settings['global_secret'] : '';
    }
    
    private function send_webhook($webhook) {
        $url = isset($webhook['url']) ? $webhook['url'] : '';
        $tags = isset($webhook['tags']) ? $webhook['tags'] : array();
        $paths = isset($webhook['paths']) ? $webhook['paths'] : array();
        
        // Use global secret if webhook doesn't have its own
        $secret = isset($webhook['secret']) && !empty($webhook['secret']) 
                 ? $webhook['secret'] 
                 : $this->get_global_secret();
        
        if (empty($url)) {
            return;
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
        
        $response = wp_remote_request($url, array(
            'method' => 'PUT',
            'headers' => $headers,
            'body' => json_encode($body),
            'timeout' => 15,
        ));
        
        // Log response for debugging
        if (is_wp_error($response)) {
            error_log('WP Next.js Revalidate Error: ' . $response->get_error_message());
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
                'body' => $body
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
            'tags' => array_map('sanitize_text_field', explode(',', $_POST['tags'])),
            'paths' => array_map('sanitize_text_field', explode(',', $_POST['paths'])),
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
        
        // Get all post types
        $post_types = get_post_types(array('public' => true), 'objects');
        
        // Get all taxonomies
        $taxonomies = get_taxonomies(array('public' => true), 'objects');
        ?>
        <div class="wrap">
            <h1>Next.js Revalidate Settings</h1>
            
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
                                       placeholder="Enter your global secret key" />
                                <p class="description">
                                    This secret key will be used for all webhooks unless a specific secret is provided for individual webhooks.
                                </p>
                            </td>
                        </tr>
                    </table>
                    
                    <p class="submit">
                        <input type="submit" class="button-primary" value="Save Global Settings" />
                    </p>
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
                            <td><input type="url" id="webhook_url" name="url" class="regular-text" placeholder="https://your-site.com/api/revalidate" required /></td>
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
                            <th>Content Types</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($webhooks)): ?>
                            <tr>
                                <td colspan="7">No webhooks configured yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($webhooks as $webhook): ?>
                                <tr>
                                    <td><?php echo esc_html($webhook['name']); ?></td>
                                    <td><?php echo esc_html($webhook['url']); ?></td>
                                    <td>
                                        <?php 
                                        if (!empty($webhook['secret'])) {
                                            echo 'Individual';
                                        } else {
                                            echo 'Global';
                                        }
                                        ?>
                                    </td>
                                    <td><?php echo esc_html(implode(', ', $webhook['tags'])); ?></td>
                                    <td><?php echo esc_html(implode(', ', $webhook['content_types'])); ?></td>
                                    <td><?php echo $webhook['active'] ? 'Active' : 'Inactive'; ?></td>
                                    <td>
                                        <button class="button delete-webhook" data-webhook-id="<?php echo esc_attr($webhook['id']); ?>">Delete</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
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
                            alert('Webhook test successful! Response: ' + response.data.body);
                        } else {
                            alert('Webhook test failed: ' + response.data.message);
                        }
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
    // Clean up if needed
});
?>