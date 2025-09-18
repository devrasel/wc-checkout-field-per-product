<?php
/*
Plugin Name: WC Enhanced Custom Checkout Fields
Description: Advanced custom checkout fields with field positioning, field management, and built-in field controls.
Version: 2.0
Author: Rasel Ahmed
*/

if ( ! defined( 'ABSPATH' ) ) exit;

class WCCCF_Enhanced {
    public function __construct() {
        add_action('admin_menu', [$this, 'add_settings_page']);
        add_action('admin_init', [$this, 'register_settings']);
        
        // AJAX handlers - must be registered early
        add_action('wp_ajax_wcccf_delete_field', [$this, 'ajax_delete_field']);
        add_action('wp_ajax_wcccf_get_field', [$this, 'ajax_get_field']);
        add_action('wp_ajax_wcccf_save_field', [$this, 'ajax_save_field']);

        add_filter('woocommerce_checkout_fields', [$this, 'add_custom_checkout_fields']);
        add_filter('woocommerce_checkout_fields', [$this, 'modify_default_fields'], 20);
        add_action('woocommerce_checkout_process', [$this, 'validate_custom_checkout_fields']);
        add_action('woocommerce_checkout_update_order_meta', [$this, 'save_custom_checkout_fields']);
        
        // Display hooks
        add_action('woocommerce_admin_order_data_after_billing_address', [$this, 'show_field_in_admin']);
        add_action('woocommerce_order_details_after_order_table', [$this, 'show_field_on_thank_you_page']);
        add_action('woocommerce_view_order', [$this, 'show_field_on_customer_order_page'], 20);
        add_action('woocommerce_email_order_meta', [$this, 'add_fields_to_email'], 20, 3);

        // Enqueue admin scripts
        add_action('admin_enqueue_scripts', [$this, 'admin_scripts']);
    }

    public function admin_scripts($hook) {
        if ($hook !== 'settings_page_wc-custom-checkout-field') return;
        
        wp_enqueue_script('jquery-ui-dialog');
        wp_enqueue_style('wp-jquery-ui-dialog');
        wp_enqueue_script('select2', 'https://cdnjs.cloudflare.com/ajax/libs/select2/4.1.0-rc.0/js/select2.min.js', ['jquery'], '4.1.0', true);
        wp_enqueue_style('select2', 'https://cdnjs.cloudflare.com/ajax/libs/select2/4.1.0-rc.0/css/select2.min.css', [], '4.1.0');
    }

    public function add_settings_page() {
        add_options_page(
            'Enhanced Checkout Field Settings',
            'Checkout Fields',
            'manage_options',
            'wc-custom-checkout-field',
            [$this, 'settings_page_html']
        );
    }

    public function register_settings() {
        register_setting('wcccf_settings_group', 'wcccf_custom_fields');
        register_setting('wcccf_default_fields_group', 'wcccf_disabled_fields');
    }

    public function ajax_delete_field() {
        check_ajax_referer('wcccf_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $field_id = intval($_POST['field_id']);
        $custom_fields = get_option('wcccf_custom_fields', []);
        
        if (isset($custom_fields[$field_id])) {
            unset($custom_fields[$field_id]);
            // Reindex array
            $custom_fields = array_values($custom_fields);
            update_option('wcccf_custom_fields', $custom_fields);
        }
        
        wp_send_json_success();
    }

    public function ajax_get_field() {
        check_ajax_referer('wcccf_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $field_id = intval($_POST['field_id']);
        $custom_fields = get_option('wcccf_custom_fields', []);
        
        if (isset($custom_fields[$field_id])) {
            wp_send_json_success($custom_fields[$field_id]);
        } else {
            wp_send_json_error('Field not found');
        }
    }

    public function ajax_save_field() {
        // Log the action for debugging
        error_log('WCCCF: ajax_save_field called');
        error_log('WCCCF: POST data: ' . print_r($_POST, true));
        
        // Check nonce
        if (!check_ajax_referer('wcccf_nonce', 'nonce', false)) {
            error_log('WCCCF: Nonce verification failed');
            wp_send_json_error('Security check failed. Please refresh the page and try again.');
        }
        
        if (!current_user_can('manage_options')) {
            error_log('WCCCF: User does not have manage_options capability');
            wp_send_json_error('You do not have permission to perform this action.');
        }

        // Validate required fields
        if (empty($_POST['label'])) {
            wp_send_json_error('Field label is required');
        }

        try {
            // Handle required field properly
            $required = 0;
            if (isset($_POST['required'])) {
                $required = intval($_POST['required']);
            }
            error_log('WCCCF: Required field value: ' . $required);

            $field_data = [
                'label' => sanitize_text_field($_POST['label']),
                'type' => sanitize_text_field($_POST['type'] ?? 'text'),
                'options' => sanitize_textarea_field($_POST['options'] ?? ''),
                'products' => array_map('intval', (array)($_POST['products'] ?? [])),
                'location' => sanitize_text_field($_POST['location'] ?? 'billing'),
                'required' => $required
            ];

            error_log('WCCCF: Field data prepared: ' . print_r($field_data, true));

            $custom_fields = get_option('wcccf_custom_fields', []);
            
            // Ensure it's an array
            if (!is_array($custom_fields)) {
                $custom_fields = [];
            }
            
            if (isset($_POST['field_id']) && $_POST['field_id'] !== '') {
                // Edit existing field
                $field_id = intval($_POST['field_id']);
                if (isset($custom_fields[$field_id])) {
                    $custom_fields[$field_id] = $field_data;
                    error_log('WCCCF: Updated field at index ' . $field_id);
                } else {
                    wp_send_json_error('Field not found');
                }
            } else {
                // Add new field
                $custom_fields[] = $field_data;
                error_log('WCCCF: Added new field');
            }
            
            $result = update_option('wcccf_custom_fields', $custom_fields);
            error_log('WCCCF: Update option result: ' . ($result ? 'success' : 'failed'));
            error_log('WCCCF: Final custom_fields: ' . print_r($custom_fields, true));
            
            wp_send_json_success('Field saved successfully');
            
        } catch (Exception $e) {
            error_log('WCCCF: Exception in ajax_save_field: ' . $e->getMessage());
            wp_send_json_error('An error occurred while saving the field: ' . $e->getMessage());
        }
    }

    public function settings_page_html() {
        $custom_fields = get_option('wcccf_custom_fields', []);
        $disabled_fields = get_option('wcccf_disabled_fields', []);
        $all_products = $this->get_all_products_for_select();
        $nonce = wp_create_nonce('wcccf_nonce');
        ?>
        <div class="wrap">
            <h1>Enhanced Checkout Field Settings</h1>
            
            <!-- Custom Fields Management -->
            <div class="card">
                <h2>Custom Fields Management</h2>
                <button type="button" class="button button-primary" id="add-new-field">Add New Field</button>
                
                <table class="wp-list-table widefat fixed striped" style="margin-top: 15px;">
                    <thead>
                        <tr>
                            <th>Field Label</th>
                            <th>Type</th>
                            <th>Location</th>
                            <th>Required</th>
                            <th>Products</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="fields-list">
                        <?php if (!empty($custom_fields)) : ?>
                            <?php foreach ($custom_fields as $index => $field) : ?>
                                <tr data-field-id="<?php echo $index; ?>">
                                    <td><strong><?php echo esc_html($field['label']); ?></strong></td>
                                    <td><?php echo esc_html(ucfirst($field['type'])); ?></td>
                                    <td><?php echo esc_html(ucfirst(str_replace('_', ' ', $field['location'] ?? 'billing'))); ?></td>
                                    <td><?php echo isset($field['required']) && $field['required'] ? 'Yes' : 'No'; ?></td>
                                    <td><?php echo count($field['products'] ?? []) . ' product(s)'; ?></td>
                                    <td>
                                        <button type="button" class="button button-small edit-field" data-field-id="<?php echo $index; ?>">Edit</button>
                                        <button type="button" class="button button-small delete-field" data-field-id="<?php echo $index; ?>">Delete</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else : ?>
                            <tr id="no-fields-row">
                                <td colspan="6"><em>No custom fields created yet.</em></td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Default Fields Control Section -->
            <div class="card" style="margin-top: 20px;">
                <h2>Default WooCommerce Fields Control</h2>
                <form method="post" action="options.php">
                    <?php settings_fields('wcccf_default_fields_group'); ?>
                    <table class="form-table">
                        <?php
                        $default_fields = [
                            'billing_company' => 'Company',
                            'billing_address_2' => 'Address Line 2',
                            'billing_state' => 'State/County',
                            'billing_postcode' => 'Postcode/ZIP',
                            'billing_phone' => 'Phone',
                            'order_comments' => 'Order Notes'
                        ];
                        
                        foreach ($default_fields as $field_key => $field_label) :
                        ?>
                        <tr>
                            <th scope="row"><?php echo esc_html($field_label); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="wcccf_disabled_fields[<?php echo $field_key; ?>]" value="1" <?php checked(isset($disabled_fields[$field_key]) && $disabled_fields[$field_key]); ?>>
                                    Hide this field
                                </label>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </table>
                    <?php submit_button('Save Default Fields Settings'); ?>
                </form>
            </div>
        </div>

        <!-- Field Edit/Add Modal -->
        <div id="field-modal" title="Field Settings" style="display: none;">
            <form id="field-form">
                <input type="hidden" id="field-id" name="field_id">
                <div class="wcccf-modal-content">
                    <div class="wcccf-form-grid">
                        <div class="wcccf-form-row">
                            <label for="field-label">Field Label *</label>
                            <input type="text" id="field-label" name="label" class="regular-text" required>
                        </div>
                        
                        <div class="wcccf-form-row">
                            <label for="field-type">Field Type</label>
                            <select id="field-type" name="type">
                                <option value="text">Text</option>
                                <option value="textarea">Textarea</option>
                                <option value="select">Dropdown</option>
                                <option value="checkbox">Checkbox</option>
                                <option value="email">Email</option>
                                <option value="tel">Phone</option>
                                <option value="number">Number</option>
                            </select>
                        </div>

                        <div class="wcccf-form-row">
                            <label for="field-location">Field Location</label>
                            <select id="field-location" name="location">
                                <option value="billing">Billing Section</option>
                                <option value="shipping">Shipping Section</option>
                                <option value="order">Order Section</option>
                            </select>
                        </div>

                        <div class="wcccf-form-row">
                            <label for="field-required">Required Field</label>
                            <label class="wcccf-checkbox-label">
                                <input type="checkbox" id="field-required" name="required" value="1">
                                Make this field required
                            </label>
                        </div>
                    </div>

                    <div id="options-row" class="wcccf-form-row" style="display: none;">
                        <label for="field-options">Field Options</label>
                        <textarea id="field-options" name="options" rows="5" placeholder="Option 1&#10;Option 2&#10;Option 3"></textarea>
                        <p class="description">One option per line (for Dropdown fields only)</p>
                    </div>

                    <div class="wcccf-form-row">
                        <label for="field-products">Applicable Products</label>
                        <select id="field-products" name="products[]" multiple="multiple" class="wc-product-search" data-placeholder="Select products (leave empty for all orders)">
                            <?php foreach ($all_products as $product_id => $product_name) : ?>
                                <option value="<?php echo esc_attr($product_id); ?>"><?php echo esc_html($product_name); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">Leave empty to show field for all orders, or select specific products</p>
                    </div>
                </div>
            </form>
        </div>

        <script type="text/javascript">
            jQuery(document).ready(function($) {
                var wcccfNonce = '<?php echo $nonce; ?>';

                // Initialize modal with full width
                $('#field-modal').dialog({
                    autoOpen: false,
                    modal: true,
                    width: '90%',
                    maxWidth: 1200,
                    height: 'auto',
                    resizable: true,
                    position: { my: "center", at: "center", of: window },
                    buttons: {
                        'Save Field': {
                            text: 'Save Field',
                            class: 'button-primary',
                            click: function() {
                                saveField();
                            }
                        },
                        'Cancel': {
                            text: 'Cancel',
                            class: 'button',
                            click: function() {
                                $(this).dialog('close');
                            }
                        }
                    },
                    open: function() {
                        // Initialize select2 when modal opens
                        $('#field-products').select2({
                            dropdownParent: $('#field-modal'),
                            width: '100%'
                        });
                    }
                });

                // Show/hide options field based on type
                $('#field-type').change(function() {
                    if ($(this).val() === 'select') {
                        $('#options-row').show();
                    } else {
                        $('#options-row').hide();
                    }
                });

                // Add new field
                $('#add-new-field').click(function() {
                    $('#field-form')[0].reset();
                    $('#field-id').val('');
                    $('#options-row').hide();
                    $('#field-modal').dialog('option', 'title', 'Add New Field').dialog('open');
                });

                // Edit field
                $(document).on('click', '.edit-field', function() {
                    var fieldId = $(this).data('field-id');
                    
                    $.post(ajaxurl, {
                        action: 'wcccf_get_field',
                        field_id: fieldId,
                        nonce: wcccfNonce
                    }, function(response) {
                        if (response.success) {
                            var field = response.data;
                            console.log('Field data received:', field);
                            
                            $('#field-id').val(fieldId);
                            $('#field-label').val(field.label);
                            $('#field-type').val(field.type).trigger('change');
                            $('#field-location').val(field.location || 'billing');
                            
                            // Handle required checkbox properly
                            var isRequired = field.required == 1 || field.required === true || field.required === 'true';
                            $('#field-required').prop('checked', isRequired);
                            console.log('Setting required to:', isRequired, 'from value:', field.required);
                            
                            $('#field-options').val(field.options || '');
                            
                            $('#field-modal').dialog('option', 'title', 'Edit Field').dialog('open');
                            
                            // Set products after modal is open
                            setTimeout(function() {
                                $('#field-products').val(field.products || []).trigger('change');
                            }, 100);
                        } else {
                            alert('Error loading field data: ' + (response.data || 'Unknown error'));
                        }
                    }).fail(function(xhr, status, error) {
                        console.log('Edit field AJAX error:', xhr.responseText);
                        alert('Network error while loading field data.');
                    });
                });

                // Delete field
                $(document).on('click', '.delete-field', function() {
                    var fieldId = $(this).data('field-id');
                    var fieldLabel = $(this).closest('tr').find('td:first strong').text();
                    
                    if (confirm('Are you sure you want to delete the field "' + fieldLabel + '"? This action cannot be undone.')) {
                        $.post(ajaxurl, {
                            action: 'wcccf_delete_field',
                            field_id: fieldId,
                            nonce: wcccfNonce
                        }, function(response) {
                            if (response.success) {
                                location.reload();
                            } else {
                                alert('Error deleting field. Please try again.');
                            }
                        });
                    }
                });

                function saveField() {
                    // Debug: Log that function is called
                    console.log('saveField() called');
                    
                    // Validate required fields
                    var label = $('#field-label').val().trim();
                    if (!label) {
                        alert('Please enter a field label.');
                        $('#field-label').focus();
                        return;
                    }

                    // Get checkbox state properly
                    var isRequired = $('#field-required').is(':checked');
                    console.log('Required checkbox state:', isRequired);

                    // Collect form data
                    var formData = {
                        action: 'wcccf_save_field',
                        nonce: wcccfNonce,
                        field_id: $('#field-id').val(),
                        label: label,
                        type: $('#field-type').val(),
                        location: $('#field-location').val(),
                        required: isRequired ? 1 : 0,
                        options: $('#field-options').val(),
                        products: $('#field-products').val() || []
                    };
                    
                    // Debug: Log form data
                    console.log('Form data:', formData);
                    console.log('AJAX URL:', ajaxurl);
                    
                    $.post(ajaxurl, formData, function(response) {
                        console.log('AJAX Response:', response);
                        if (response.success) {
                            $('#field-modal').dialog('close');
                            location.reload();
                        } else {
                            alert('Error saving field: ' + (response.data || 'Unknown error'));
                        }
                    }).fail(function(xhr, status, error) {
                        console.log('AJAX Error:', xhr, status, error);
                        console.log('Response Text:', xhr.responseText);
                        alert('Network error. Please check your connection and try again.\nError: ' + error);
                    });
                }
            });
        </script>

        <style>
            .card {
                background: #fff;
                border: 1px solid #ccd0d4;
                box-shadow: 0 1px 1px rgba(0,0,0,.04);
                padding: 20px;
                width: 100%;
                max-width: 100%;
            }
            .card h2 {
                margin-top: 0;
            }
            
            /* Modal Styles */
            .ui-dialog {
                max-width: 850px;
                font-family: -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif;
            }
            .ui-dialog-titlebar-close {
                display: none !important;
            }
            
            .wcccf-modal-content {
                padding: 0;
            }
            
            .wcccf-form-grid {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 20px;
                margin-bottom: 20px;
            }
            
            .wcccf-form-row {
                display: flex;
                flex-direction: column;
                gap: 5px;
            }
            
            .wcccf-form-row label {
                font-weight: 600;
                color: #1d2327;
            }
            
            .wcccf-form-row input,
            .wcccf-form-row select,
            .wcccf-form-row textarea {
                width: 100%;
                padding: 8px 12px;
                border: 1px solid #ddd;
                border-radius: 4px;
                font-size: 14px;
            }
            
            .wcccf-form-row textarea {
                resize: vertical;
                min-height: 100px;
            }
            
            .wcccf-checkbox-label {
                display: flex !important;
                align-items: center;
                gap: 8px;
                font-weight: normal !important;
                cursor: pointer;
            }
            
            .wcccf-checkbox-label input[type="checkbox"] {
                width: auto !important;
                margin: 0 !important;
            }
            
            .description {
                font-style: italic;
                color: #666;
                font-size: 12px;
                margin: 5px 0 0 0;
            }
            
            /* Select2 in modal */
            .select2-container {
                width: 100% !important;
            }
            
            .select2-dropdown {
                z-index: 9999 !important;
            }
            
            /* Full width for single column items */
            #options-row,
            .wcccf-form-row:has(#field-products) {
                grid-column: 1 / -1;
            }
            
            /* Button styles */
            .ui-dialog-buttonset .button-primary {
                background: #2271b1;
                border-color: #2271b1;
                color: #fff;
            }
            
            .ui-dialog-buttonset .button {
                margin-left: 10px;
            }
            
            @media (max-width: 768px) {
                .wcccf-form-grid {
                    grid-template-columns: 1fr;
                }
                
                .ui-dialog {
                    width: 95% !important;
                    margin: 10px auto !important;
                }
            }
        </style>
        <?php
    }

    public function add_custom_checkout_fields($fields) {
        $custom_fields = get_option('wcccf_custom_fields', []);
        
        // Ensure we have an array
        if (!is_array($custom_fields)) {
            return $fields;
        }
        
        foreach ($custom_fields as $index => $field) {
            // Ensure field is an array
            if (!is_array($field) || empty($field['label'])) {
                continue;
            }
            
            if ($this->is_field_applicable($field)) {
                $field_name = 'wcccf_field_' . $index;
                $label = esc_html($field['label']);
                $field_type = esc_attr($field['type'] ?? 'text');
                $location = $field['location'] ?? 'billing';
                $required = isset($field['required']) && $field['required'];
                
                $args = [
                    'type'     => $field_type,
                    'class'    => ['form-row-wide'],
                    'required' => $required,
                    'label'    => $label,
                    'priority' => 25 + $index,
                ];

                if ($field_type === 'select') {
                    $options = [];
                    if (!empty($field['options'])) {
                        $option_lines = array_filter(array_map('trim', explode("\n", $field['options'])));
                        if (!empty($option_lines)) {
                            $options = array('' => 'Select an option');
                            foreach ($option_lines as $option) {
                                $options[$option] = $option;
                            }
                        }
                    }
                    $args['options'] = $options;
                }
                
                // Determine field location
                $section = 'billing'; // default
                if ($location === 'shipping') {
                    $section = 'shipping';
                } elseif ($location === 'order') {
                    $section = 'order';
                }
                
                if (!isset($fields[$section])) {
                    $fields[$section] = [];
                }
                
                $fields[$section][$field_name] = $args;
            }
        }
        return $fields;
    }

    public function modify_default_fields($fields) {
        $disabled_fields = get_option('wcccf_disabled_fields', []);
        
        // Ensure we have an array
        if (!is_array($disabled_fields)) {
            return $fields;
        }
        
        foreach ($disabled_fields as $field_key => $disabled) {
            if ($disabled) {
                if ($field_key === 'order_comments' && isset($fields['order']['order_comments'])) {
                    unset($fields['order']['order_comments']);
                } else {
                    // Handle billing fields
                    if (isset($fields['billing'][$field_key])) {
                        unset($fields['billing'][$field_key]);
                    }
                    if (isset($fields['shipping'][str_replace('billing_', 'shipping_', $field_key)])) {
                        unset($fields['shipping'][str_replace('billing_', 'shipping_', $field_key)]);
                    }
                }
            }
        }
        
        return $fields;
    }

    private function is_field_applicable($field) {
        // Ensure field is an array
        if (!is_array($field)) {
            return false;
        }
        
        // If no products specified, show for all orders
        if (!isset($field['products']) || !is_array($field['products']) || empty($field['products'])) {
            return true;
        }

        // Check if cart contains any of the specified products
        if (!WC()->cart) return false;
        
        foreach (WC()->cart->get_cart() as $item) {
            if (in_array($item['product_id'], array_map('intval', $field['products']))) {
                return true;
            }
        }
        return false;
    }

    public function validate_custom_checkout_fields() {
        $custom_fields = get_option('wcccf_custom_fields', []);
        
        // Ensure we have an array
        if (!is_array($custom_fields)) {
            return;
        }
        
        foreach ($custom_fields as $index => $field) {
            // Ensure field is an array
            if (!is_array($field)) {
                continue;
            }
            
            if ($this->is_field_applicable($field) && isset($field['required']) && $field['required']) {
                $field_name = 'wcccf_field_' . $index;
                if (empty($_POST[$field_name])) {
                    wc_add_notice(sprintf(__('Please fill in the "%s" field.', 'woocommerce'), $field['label'] ?? 'Custom field'), 'error');
                }
            }
        }
    }

    public function save_custom_checkout_fields($order_id) {
        $custom_fields = get_option('wcccf_custom_fields', []);
        foreach ($custom_fields as $index => $field) {
            $field_name = 'wcccf_field_' . $index;
            if (isset($_POST[$field_name])) {
                $value = sanitize_text_field($_POST[$field_name]);
                update_post_meta($order_id, '_' . $field_name, $value);
                update_post_meta($order_id, '_' . $field_name . '_label', $field['label']);
            }
        }
    }

    public function show_field_in_admin($order) {
        echo '<div class="wcccf-admin-fields">';
        echo '<h3>' . __('Custom Checkout Fields', 'woocommerce') . '</h3>';
        
        $custom_fields = get_option('wcccf_custom_fields', []);
        $found_fields = false;
        
        foreach ($custom_fields as $index => $field) {
            $field_name = 'wcccf_field_' . $index;
            $value = $order->get_meta('_' . $field_name);
            if (!$value) {
                $value = get_post_meta($order->get_id(), '_' . $field_name, true);
            }
            
            if ($value) {
                $found_fields = true;
                echo '<p><strong>' . esc_html($field['label']) . ':</strong> ' . esc_html($value) . '</p>';
            }
        }
        
        if (!$found_fields) {
            echo '<p><em>' . __('No custom fields data found for this order.', 'woocommerce') . '</em></p>';
        }
        
        echo '</div>';
    }

    public function show_field_on_thank_you_page($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) return;

        $this->display_fields_table($order, __('Additional Information', 'woocommerce'));
    }

    public function show_field_on_customer_order_page($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) return;

        $this->display_fields_table($order, __('Additional Information', 'woocommerce'), true);
    }

    private function display_fields_table($order, $title, $customer_page = false) {
        $custom_fields = get_option('wcccf_custom_fields', []);
        $fields_html = '';
        
        foreach ($custom_fields as $index => $field) {
            $field_name = 'wcccf_field_' . $index;
            $value = $order->get_meta('_' . $field_name);
            if (!$value) {
                $value = get_post_meta($order->get_id(), '_' . $field_name, true);
            }
            
            if ($value) {
                $fields_html .= '<tr><th>' . esc_html($field['label']) . ':</th><td>' . esc_html($value) . '</td></tr>';
            }
        }

        if ($fields_html) {
            if ($customer_page) {
                echo '<section class="woocommerce-customer-details">';
            }
            echo '<h2>' . $title . '</h2>';
            echo '<table class="woocommerce-table shop_table' . ($customer_page ? ' customer_details' : '') . '"><tbody>' . $fields_html . '</tbody></table>';
            if ($customer_page) {
                echo '</section>';
            }
        }
    }

    public function add_fields_to_email($order, $sent_to_admin, $plain_text) {
        $custom_fields = get_option('wcccf_custom_fields', []);
        $fields_data = [];
        
        foreach ($custom_fields as $index => $field) {
            $field_name = 'wcccf_field_' . $index;
            $value = $order->get_meta('_' . $field_name);
            if (!$value) {
                $value = get_post_meta($order->get_id(), '_' . $field_name, true);
            }
            
            if ($value) {
                $fields_data[] = [
                    'label' => $field['label'],
                    'value' => $value
                ];
            }
        }

        if (!empty($fields_data)) {
            if ($plain_text) {
                echo "\n" . __('Additional Information:', 'woocommerce') . "\n";
                foreach ($fields_data as $field_data) {
                    echo esc_html($field_data['label']) . ': ' . esc_html($field_data['value']) . "\n";
                }
            } else {
                echo '<h2>' . __('Additional Information', 'woocommerce') . '</h2>';
                echo '<table cellspacing="0" cellpadding="6" style="width: 100%; border: 1px solid #eee;" border="1" bordercolor="#eee">';
                foreach ($fields_data as $field_data) {
                    echo '<tr>';
                    echo '<th scope="row" style="text-align:left; border: 1px solid #eee; padding: 12px;">' . esc_html($field_data['label']) . '</th>';
                    echo '<td style="text-align:left; border: 1px solid #eee; padding: 12px;">' . esc_html($field_data['value']) . '</td>';
                    echo '</tr>';
                }
                echo '</table>';
            }
        }
    }

    public function get_all_products_for_select() {
        $products = [];
        $args = [
            'status' => 'publish',
            'limit' => -1,
        ];
        $wc_products = wc_get_products($args);

        foreach ($wc_products as $product) {
            $products[$product->get_id()] = $product->get_name();
        }
        return $products;
    }
}

new WCCCF_Enhanced();