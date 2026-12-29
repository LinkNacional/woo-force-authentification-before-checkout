<?php
if ( ! defined( 'ABSPATH' ) ) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are local to the including method, not globals.

if (!isset($form_fields) || !is_array($form_fields)) return;

// Agrupa campos por títulos (type 'title')
$blocks = [];
$current_block = null;
$first_block_id = null;
foreach ($form_fields as $key => $field) {
    if ($field['type'] === 'title') {
        $current_block = !empty($field['block_id']) ? $field['block_id'] : sanitize_title($field['title']);
        if ($first_block_id === null) {
            $first_block_id = $current_block;
        }
        $blocks[$current_block]['title'] = $field['title'];
        continue;
    }
    if ($current_block !== null) {
        $blocks[$current_block]['fields'][$key] = $field;
    }
}

// Indexa todos os campos para busca rápida de pai/filho
$field_index = [];
foreach ($form_fields as $key => $field) {
    $field_index[$key] = $field;
}

// Whether this screen ships the visual text editor (the "Texts" tab). When it
// does, appearance fields can open it in a preview modal.
$wcfa_has_editor = false;
foreach ($form_fields as $wcfa_field) {
    if (($wcfa_field['type'] ?? '') === 'editor') {
        $wcfa_has_editor = true;
        break;
    }
}
?>
<div class="admin-layout-page-wrapper">
    <div class="admin-layout-content">
        <div class="admin-layout-main">
            <div class="admin-layout-header">
                <h2 class="admin-layout-title"><?php echo esc_html($method_title); ?></h2>
            </div>
            <div class="admin-layout-top-menu-outer">
                <button type="button" class="admin-layout-nav-arrow admin-layout-nav-arrow--prev" aria-label="<?php esc_attr_e('Previous', 'woo-force-authentification-before-checkout'); ?>">&#8249;</button>
                <div class="admin-layout-top-menu-clip">
                    <nav class="admin-layout-top-menu">
                        <?php foreach ($blocks as $block_id => $block): ?>
                            <a href="#" id="nav-<?php echo esc_attr($block_id); ?>" class="admin-layout-title-link<?php echo $block_id === $first_block_id ? ' active' : ''; ?>" data-target="block-<?php echo esc_attr($block_id); ?>">
                                <?php echo esc_html($block['title'] ?? ucfirst($block_id)); ?>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                </div>
                <button type="button" class="admin-layout-nav-arrow admin-layout-nav-arrow--next" aria-label="<?php esc_attr_e('Next', 'woo-force-authentification-before-checkout'); ?>">&#8250;</button>
            </div>
            <form id="wcfa-settings-form" method="post" enctype="multipart/form-data">
                <?php wp_nonce_field('woocommerce-options'); ?>
                <?php foreach ($blocks as $block_id => $block): ?>
                    <div class="admin-layout-block<?php echo $block_id === $first_block_id ? ' active' : ''; ?>" id="block-<?php echo esc_attr($block_id); ?>">
                        <?php
                        foreach (($block['fields'] ?? []) as $key => $field):
                            if (!empty($field['join'])) continue;

                            // Visual text editor: full-width, rendered on its own.
                            if (($field['type'] ?? '') === 'editor') {
                                include WC_FORCE_AUTH_DIR . 'Includes/templates/WcForceAuthTextEditor.php';
                                continue;
                            }

                            // Busca filhos deste campo
                            $children = [];
                            foreach (($block['fields'] ?? []) as $child_key => $child_field) {
                                if (!empty($child_field['join']) && $child_field['join'] === $key) {
                                    $children[$child_key] = $child_field;
                                }
                            }
                        ?>
                        <?php
                        // A whole field can be tied to another field's value (the plan
                        // cards only belong to the authenticated SMTP scenario). The
                        // server prints the wrapper already hidden so the wrong
                        // scenario never flashes before the script runs.
                        $wcfa_field_controlled_by = !empty($field['controlled_by']) ? (string) $field['controlled_by'] : '';
                        $wcfa_field_show_when     = !empty($field['show_when']) ? (string) $field['show_when'] : '';
                        $wcfa_field_hidden        = '' !== $wcfa_field_controlled_by && '' !== $wcfa_field_show_when
                            && (string) get_option($wcfa_field_controlled_by, '') !== $wcfa_field_show_when;

                        // The controller may itself be hidden by another choice (the
                        // Cloud blocks hang off the SMTP source, which only exists
                        // under Authenticated SMTP): the dependent block follows it
                        // and stays hidden too, or it would show up under WordPress
                        // default just because the stored source is still "cloud".
                        if (!$wcfa_field_hidden && '' !== $wcfa_field_controlled_by && !empty($field_index[$wcfa_field_controlled_by])) {
                            $wcfa_controller = $field_index[$wcfa_field_controlled_by];
                            if (!empty($wcfa_controller['controlled_by']) && !empty($wcfa_controller['show_when'])) {
                                $wcfa_field_hidden = (string) get_option($wcfa_controller['controlled_by'], '') !== (string) $wcfa_controller['show_when'];
                            }
                        }
                        ?>
                        <div class="admin-layout-field-parent-flex<?php echo !empty($field['hidden']) ? ' lkn-disabled-field' : ''; ?>"<?php
                            if ('' !== $wcfa_field_controlled_by && '' !== $wcfa_field_show_when) {
                                echo ' data-wcfa-controlled-by="' . esc_attr($wcfa_field_controlled_by) . '"';
                                echo ' data-wcfa-show-when="' . esc_attr($wcfa_field_show_when) . '"';
                            }
                            if ($wcfa_field_hidden) {
                                echo ' style="display: none"';
                            }
                        ?>>
                            <div class="admin-layout-field-label-desc">
                                <?php if (!empty($field['title']) && $field['type'] !== 'title'): ?>
                                    <span class="admin-layout-label">
                                        <?php echo esc_html($field['title']); ?>
                                    </span>
                                <?php endif; ?>
                                <?php if (!empty($field['description'])): ?>
                                    <span class="admin-layout-description">
                                        <?php echo wp_kses_post($field['description']); ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <div class="admin-layout-field-component-bg">
                                <?php if (!empty($field['header_actions'])): ?>
                                <div class="wcfa-card-head">
                                    <div class="wcfa-card-head__text">
                                <?php endif; ?>
                                <span class="admin-layout-label">
                                    <?php
                                    if (!empty($field['block_title'])) {
                                        echo esc_html($field['block_title']);
                                    } elseif (!empty($field['title']) && $field['type'] !== 'title') {
                                        echo esc_html($field['title']);
                                    }
                                    ?>
                                </span>
                                <?php
                                $sub = !empty($field['block_sub_title']) ? $field['block_sub_title'] : (!empty($field['description']) ? $field['description'] : '');
                                // One sentence, one place: when the header would repeat the
                                // description already printed in the label column, skip it.
                                if ($sub === (string) ($field['description'] ?? '') && empty($field['block_sub_repeat'])) {
                                    $sub = '';
                                }
                                if ($sub):
                                ?>
                                    <span class="admin-layout-description">
                                        <?php echo wp_kses_post($sub); ?>
                                    </span>
                                <?php endif; ?>
                                <?php if (!empty($field['header_actions'])): ?>
                                    </div>
                                    <div class="wcfa-card-head__actions"><?php echo wp_kses_post($field['header_actions']); ?></div>
                                </div>
                                <?php endif; ?>
                                <hr class="admin-layout-hr">
                                <?php
                                // A markup-only block with nothing inside (the Cloud SMTP
                                // header) would still print the padded wrapper, leaving a
                                // dead gap under the card title.
                                $wcfa_skip_wrapper = 'html' === ($field['type'] ?? '') && '' === trim((string) ($field['html'] ?? ''));
                                if ( ! $wcfa_skip_wrapper ) :
                                ?>
                                <div class="admin-layout-field-input-wrapper">
                                    <?php
                                    // Fields flagged with `preview_link` get a "Visualizar"
                                    // link beside the input (it drops below on narrow screens).
                                    $wcfa_show_preview = ! empty($field['preview_link']) && in_array($field['type'], array('text', 'number', 'color'), true);
                                    // `fill_with`: a button beside the input that fills it with a page URL
                                    // (e.g. the WooCommerce "My account" page), so nobody has to copy it.
                                    $wcfa_fill_url = ! empty($field['fill_with']) && in_array($field['type'], array('text', 'number'), true) && function_exists('wc_get_page_permalink')
                                        ? (string) wc_get_page_permalink($field['fill_with'])
                                        : '';
                                    $wcfa_input_row = $wcfa_show_preview || '' !== $wcfa_fill_url;
                                    if ($wcfa_input_row) {
                                        echo '<div class="admin-layout-input-row">';
                                    }

                                    // Renderiza o campo pai
                                    switch ($field['type']) {
                                        case 'text':
                                        case 'password':
                                        case 'number':
                                            // Secrets marked `no_value` never print the stored
                                            // value back into the page.
                                            $wcfa_field_value = ! empty($field['no_value']) ? '' : get_option($field['id'] ? $field['id'] : $key);
                                            ?>
                                            <input
                                                type="<?php echo esc_attr($field['type']); ?>"
                                                name="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                id="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                value="<?php echo esc_attr($wcfa_field_value); ?>"
                                                class="admin-layout-input"
                                                <?php
                                                if (isset($field['custom_attributes']) && is_array($field['custom_attributes'])) {
                                                    foreach ($field['custom_attributes'] as $attr => $val) {
                                                        echo esc_attr($attr) . '="' . esc_attr($val) . '" ';
                                                    }
                                                }
                                                ?>
                                            />
                                            <?php
                                            break;
                                        case 'color':
                                            $color_val = get_option($field['id'] ? $field['id'] : $key);
                                            if (empty($color_val) || !preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', (string) $color_val)) {
                                                $color_val = !empty($field['default']) ? $field['default'] : '#ffffff';
                                            }
                                            ?>
                                            <input
                                                type="color"
                                                name="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                id="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                value="<?php echo esc_attr($color_val); ?>"
                                                class="admin-layout-input"
                                            />
                                            <?php
                                            break;
                                        case 'url':
                                            $url = !empty($field['default']) ? $field['default'] : 'www.customlink.com';
                                            $label = !empty($field['label']) ? $field['label'] : 'Link URL';
                                            echo '<a href="' . esc_url($url) . '" target="_blank">' . esc_html($label) . '</a>';
                                            break;
                                        case 'button':
                                            $button_class = 'admin-layout-button';
                                            if (empty($field['class'])) {
                                                $button_class .= ' button button-primary';
                                            } else {
                                                $button_class .= ' ' . esc_attr($field['class']);
                                            }
                                            ?>
                                            <button
                                                type="button"
                                                id="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                class="<?php echo esc_attr($button_class); ?>"
                                                <?php
                                                if (isset($field['custom_attributes']) && is_array($field['custom_attributes'])) {
                                                    foreach ($field['custom_attributes'] as $attr => $val) {
                                                        echo esc_attr($attr) . '="' . esc_attr($val) . '" ';
                                                    }
                                                }
                                                ?>
                                            ><?php echo !empty($field['label']) ? esc_html($field['label']) : esc_html($field['title']); ?></button>
                                            <?php
                                            break;
                                        case 'textarea':
                                            ?>
                                            <textarea
                                                name="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                id="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                class="admin-layout-textarea"
                                            ><?php echo esc_textarea(get_option($field['id'] ? $field['id'] : $key)); ?></textarea>
                                            <?php
                                            break;
                                        case 'checkbox':
                                            ?>
                                            <div class="admin-layout-checkbox-wrapper">
                                                <label class="admin-layout-checkbox-label">
                                                    <input
                                                        type="checkbox"
                                                        name="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                        id="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                        class="admin-layout-checkbox"
                                                        <?php checked(get_option($field['id'] ?: $key, $field['default'] ?? '') === 'yes'); ?>
                                                    />
                                                    <?php if (!empty($field['label'])): ?>
                                                        <span class="admin-layout-checkbox-label-text">
                                                            <?php echo wp_kses_post($field['label']); ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </label>
                                            </div>
                                            <?php
                                            break;
                                        case 'radio':
                                            if (!empty($field['options']) && is_array($field['options'])) {
                                                foreach ($field['options'] as $option_value => $option_label) {
                                                    $option_desc = $field['options_input_description'][ $option_value ] ?? '';
                                                    ?>
                                                    <label class="admin-layout-radio-label">
                                                        <input
                                                            type="radio"
                                                            name="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                            value="<?php echo esc_attr($option_value); ?>"
                                                            <?php checked((string) get_option($field['id'] ?: $key, $field['default'] ?? ''), (string) $option_value); ?>
                                                            id="<?php echo esc_attr(($field['id'] ? $field['id'] : $key) . '_' . sanitize_title((string) $option_value)); ?>"
                                                            class="<?php echo !empty($field['class']) ? esc_attr($field['class']) : 'admin-layout-radio'; ?>"
                                                            <?php
                                                            if (isset($field['custom_attributes']) && is_array($field['custom_attributes'])) {
                                                                foreach ($field['custom_attributes'] as $attr => $val) {
                                                                    echo esc_attr($attr) . '="' . esc_attr($val) . '" ';
                                                                }
                                                            }
                                                            ?>
                                                        />
                                                        <span class="admin-layout-radio-label-text">
                                                            <?php echo esc_html($option_label); ?>
                                                        </span>
                                                        <?php if ('' !== $option_desc) : ?>
                                                            <span class="admin-layout-radio-label-desc">
                                                                <?php echo esc_html($option_desc); ?>
                                                            </span>
                                                        <?php endif; ?>
                                                    </label>
                                                    <?php
                                                }
                                            }
                                            break;
                                        case 'choice_cards':
                                            // Two (or more) selectable cards, drawn as radio inputs
                                            // so the existing save path keeps working unchanged.
                                            $wcfa_choice_name = $field['id'] ? $field['id'] : $key;
                                            $wcfa_choice_val  = (string) get_option($wcfa_choice_name, $field['default'] ?? '');
                                            ?>
                                            <div class="wcfa-choice-cards">
                                                <?php foreach ((array) $field['options'] as $option_value => $option): ?>
                                                    <?php
                                                    $option = is_array($option) ? $option : array('label' => (string) $option);
                                                    $is_on  = ((string) $option_value === $wcfa_choice_val);
                                                    $option_id = $wcfa_choice_name . '_' . sanitize_title((string) $option_value);
                                                    ?>
                                                    <label class="wcfa-choice-card<?php echo $is_on ? ' is-selected' : ''; ?>" for="<?php echo esc_attr($option_id); ?>">
                                                        <input
                                                            type="radio"
                                                            name="<?php echo esc_attr($wcfa_choice_name); ?>"
                                                            id="<?php echo esc_attr($option_id); ?>"
                                                            value="<?php echo esc_attr($option_value); ?>"
                                                            class="wcfa-choice-card__input"
                                                            <?php checked($is_on); ?>
                                                        />
                                                        <span class="wcfa-choice-card__mark" aria-hidden="true"></span>
                                                        <span class="wcfa-choice-card__title"><?php echo esc_html($option['label'] ?? ''); ?></span>
                                                        <?php if (!empty($option['badge'])): ?>
                                                            <span class="wcfa-choice-card__badge"><?php echo esc_html($option['badge']); ?></span>
                                                        <?php endif; ?>
                                                        <?php if (!empty($option['desc'])): ?>
                                                            <span class="wcfa-choice-card__desc"><?php echo esc_html($option['desc']); ?></span>
                                                        <?php endif; ?>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                            <?php
                                            break;
                                        case 'html':
                                            // Arbitrary read-only markup declared by the page (e.g. the
                                            // plan cards). Already escaped by the renderer that built it.
                                            echo wp_kses(
                                                $field['html'] ?? '',
                                                array_merge(
                                                    wp_kses_allowed_html( 'post' ),
                                                    array(
                                                        'input' => array(
                                                            'type' => true, 'class' => true, 'id' => true, 'name' => true,
                                                            'value' => true, 'checked' => true, 'disabled' => true,
                                                            'data-wcfa-plan-switch' => true, 'aria-label' => true,
                                                        ),
                                                        'label' => array( 'class' => true, 'for' => true ),
                                                        'a' => array( 'class' => true, 'href' => true, 'target' => true, 'rel' => true, 'data-wcfa-plan-details' => true ),
                                                        'span' => array( 'class' => true, 'data-field' => true, 'data-wcfa-plan-cancel' => true, 'data-wcfa-plan-finish-sep' => true, 'hidden' => true, 'aria-hidden' => true ),
                                                        'button' => array( 'type' => true, 'class' => true, 'hidden' => true, 'data-wcfa-plan-switch' => true, 'data-wcfa-plan-finish-order' => true, 'data-wcfa-plan-cta' => true, 'data-plan-id' => true, 'data-plan-name' => true ),
                                                        'div' => array( 'class' => true, 'hidden' => true, 'data-wcfa-plan-chosen' => true ),
                                                    )
                                                )
                                            );
                                            break;
                                        case 'multicheck':
                                            if (!empty($field['options']) && is_array($field['options'])) {
                                                foreach ($field['options'] as $option_key => $option_label) {
                                                    $option_id      = ($field['id'] ?: $key) . '_' . $option_key;
                                                    $option_default = $field['options_checked'][ $option_key ] ?? $field['default'] ?? '';
                                                    $option_desc    = $field['options_input_description'][ $option_key ] ?? '';
                                                    ?>
                                                    <div class="admin-layout-checkbox-wrapper">
                                                        <label class="admin-layout-checkbox-label">
                                                            <input
                                                                type="checkbox"
                                                                name="<?php echo esc_attr($option_id); ?>"
                                                                id="<?php echo esc_attr($option_id); ?>"
                                                                class="admin-layout-checkbox"
                                                                <?php checked(get_option($option_id, $option_default) === 'yes'); ?>
                                                            />
                                                            <span class="admin-layout-checkbox-label-text">
                                                                <?php echo wp_kses_post($option_label); ?>
                                                            </span>
                                                        </label>
                                                        <?php if (!empty($option_desc)): ?>
                                                            <div class="admin-layout-input-description">
                                                                <?php echo esc_html($option_desc); ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </div>
                                                    <?php
                                                }
                                            }
                                            break;
                                        case 'select':
                                            ?>
                                            <div class="admin-layout-select-row">
                                                <select
                                                    name="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                    id="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                    class="admin-layout-select"
                                                >
                                                    <?php foreach ($field['options'] as $option_key => $option_label): ?>
                                                        <?php $option_disabled = !empty($field['options_disabled']) && in_array((string) $option_key, array_map('strval', $field['options_disabled']), true); ?>
                                                        <option value="<?php echo esc_attr($option_key); ?>" <?php selected((string) get_option($field['id'] ?: $key, $field['default'] ?? ''), (string) $option_key); ?> <?php disabled($option_disabled); ?>>
                                                            <?php echo esc_html($option_label); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <?php
                                            break;
                                        case 'file':
                                            ?>
                                            <input
                                                type="file"
                                                name="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                id="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                                class="admin-layout-file"
                                            />
                                            <?php
                                            // Mostra apenas a mensagem e o nome do último arquivo salvo
                                            $file_path = get_option($field['id'] ? $field['id'] : $key);
                                            if (!empty($file_path)) {
                                                $file_name = basename($file_path);
                                                ?>
                                                <div class="admin-layout-file-current">
                                                    <span>
                                                        <?php esc_html_e('Last file uploaded:', 'woo-force-authentification-before-checkout'); ?>
                                                        <strong><?php echo esc_html($file_name); ?></strong>
                                                    </span>
                                                </div>
                                                <?php
                                            }
                                            break;
                                    }

                                    if ($wcfa_show_preview) {
                                        ?>
                                        <button type="button" class="admin-layout-preview-link wcfa-preview-open">
                                            <span class="dashicons dashicons-visibility" aria-hidden="true"></span>
                                            <span class="admin-layout-preview-link__text"><?php esc_html_e('Visualizar', 'woo-force-authentification-before-checkout'); ?></span>
                                        </button>
                                        <?php
                                    }
                                    if ('' !== $wcfa_fill_url) {
                                        ?>
                                        <button
                                            type="button"
                                            class="admin-layout-preview-link admin-layout-fill-link"
                                            data-wcfa-fill="<?php echo esc_url($wcfa_fill_url); ?>"
                                            data-wcfa-fill-target="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"
                                        >
                                            <span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
                                            <span class="admin-layout-preview-link__text"><?php echo esc_html(! empty($field['fill_with_label']) ? $field['fill_with_label'] : __("Use the 'My account' page", 'woo-force-authentification-before-checkout')); ?></span>
                                        </button>
                                        <?php
                                    }
                                    if ($wcfa_input_row) {
                                        echo '</div>';
                                    }
                                    ?>
                                    <?php if (!empty($field['input_description'])): ?>
                                        <div class="admin-layout-input-description">
                                            <?php echo esc_html($field['input_description']); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($field['input_tab_link'])): ?>
                                        <div class="admin-layout-input-tab-link">
                                            <?php echo wp_kses($field['input_tab_link'], array('a' => array('href' => array(), 'data-goto-tab' => array()))); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($field['input_warning'])): ?>
                                        <?php
                                        // A warning can be tied to one value of this same field
                                        // (the native mailer notice only makes sense for `php`).
                                        // It ships hidden on the server so the wrong scenario never
                                        // flashes it before the script runs.
                                        $wcfa_warning_when = !empty($field['input_warning_when']) ? (string) $field['input_warning_when'] : '';
                                        $wcfa_warning_hidden = '' !== $wcfa_warning_when
                                            && (string) get_option($field['id'] ? $field['id'] : $key, $field['default'] ?? '') !== $wcfa_warning_when;
                                        ?>
                                        <div class="admin-layout-input-warning"<?php
                                            if ('' !== $wcfa_warning_when) {
                                                echo ' data-wcfa-warning-when="' . esc_attr($wcfa_warning_when) . '"';
                                                echo ' data-wcfa-controlled-by="' . esc_attr($field['id'] ? $field['id'] : $key) . '"';
                                            }
                                            if ($wcfa_warning_hidden) {
                                                echo ' hidden';
                                            }
                                        ?>>
                                            <?php echo wp_kses($field['input_warning'], array('strong' => array(), 'a' => array('href' => array(), 'target' => array()), 'br' => array())); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($field['input_warnings']) && is_array($field['input_warnings'])): ?>
                                        <?php foreach ($field['input_warnings'] as $wcfa_warning_value => $wcfa_warning_html): ?>
                                            <?php
                                            $wcfa_warning_hidden = (string) get_option($field['id'] ? $field['id'] : $key, $field['default'] ?? '') !== (string) $wcfa_warning_value;
                                            ?>
                                            <div class="admin-layout-input-warning" data-wcfa-warning-when="<?php echo esc_attr($wcfa_warning_value); ?>" data-wcfa-controlled-by="<?php echo esc_attr($field['id'] ? $field['id'] : $key); ?>"<?php echo $wcfa_warning_hidden ? ' hidden' : ''; ?>>
                                                <?php echo wp_kses($wcfa_warning_html, array('strong' => array(), 'a' => array('href' => array(), 'target' => array()), 'br' => array())); ?>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                                <?php
                                $joined_children = $children;
                                // A parent may ask for its children in a fixed number of
                                // columns (the SMTP credentials pair two per row).
                                $wcfa_child_columns = (int) ($field['children_columns'] ?? 0);
                                if ($wcfa_child_columns > 1) {
                                    echo '<div class="admin-layout-joined-grid" style="--wcfa-cols:' . esc_attr($wcfa_child_columns) . '">';
                                }
                                include WC_FORCE_AUTH_DIR . 'Includes/templates/WcForceAuthSettingsJoined.php';
                                if ($wcfa_child_columns > 1) {
                                    echo '</div>';
                                }
                                ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                <?php if (!empty($wcfa_save_notice)) : ?>
                    <div class="admin-layout-save-notice" role="note">
                        <span class="admin-layout-save-notice-icon dashicons dashicons-email" aria-hidden="true"></span>
                        <div class="admin-layout-save-notice-content">
                            <?php if (!empty($wcfa_save_notice['title'])) : ?>
                                <p class="admin-layout-save-notice-title"><?php echo esc_html($wcfa_save_notice['title']); ?></p>
                            <?php endif; ?>
                            <?php foreach (($wcfa_save_notice['texts'] ?? array()) as $wcfa_notice_text) : ?>
                                <p class="admin-layout-save-notice-text"><?php echo esc_html($wcfa_notice_text); ?></p>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if (!empty($wcfa_has_editor)) : ?>
                    <div class="wcfa-preview-modal" hidden aria-hidden="true">
                        <div class="wcfa-preview-modal__overlay" data-wcfa-preview-close></div>
                        <div class="wcfa-preview-modal__dialog" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e('Preview', 'woo-force-authentification-before-checkout'); ?>">
                            <div class="wcfa-preview-modal__header">
                                <h3 class="wcfa-preview-modal__title"><?php esc_html_e('Preview', 'woo-force-authentification-before-checkout'); ?></h3>
                                <button type="button" class="wcfa-preview-modal__close" data-wcfa-preview-close aria-label="<?php esc_attr_e('Close', 'woo-force-authentification-before-checkout'); ?>">&times;</button>
                            </div>
                            <div class="wcfa-preview-modal__body"></div>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="admin-layout-submit-wrapper">
                    <button type="submit" class="button button-primary">
                        <?php esc_html_e('Save changes', 'woo-force-authentification-before-checkout'); ?>
                    </button>
                </div>
            </form>
        </div>
        <aside class="admin-layout-sidebar-bar">
            <div class="admin-layout-sidebar">
                <?php
                $wcfa_assets_url = WC_FORCE_AUTH_URL . 'Includes/assets/';

                $backgrounds_right = $wcfa_assets_url . 'icons/backgroundCardRight.svg';
                $backgrounds_left  = $wcfa_assets_url . 'icons/backgroundCardLeft.svg';
                $logo              = $wcfa_assets_url . 'images/linkNacionalLogo.webp';
                $whatsapp          = $wcfa_assets_url . 'icons/whatsapp.svg';
                $telegram          = $wcfa_assets_url . 'icons/telegram.svg';
                $versions          = sprintf(
                    /* translators: 1: plugin name and version, 2: WooCommerce version. */
                    __( '%1$s | WooCommerce v%2$s', 'woo-force-authentification-before-checkout' ),
                    'Force Authentification ' . WC_FORCE_AUTH_VERSION,
                    function_exists( 'WC' ) && isset( WC()->version ) ? WC()->version : '—'
                );

                include WC_FORCE_AUTH_DIR . 'Includes/templates/WcForceAuthAdminSettingLinkCard.php';
                ?>

                <div class="block-status-card block-status-card--success">
                    <div class="block-status-card-header">
                        <span class="dashicons dashicons-lock"></span>
                        <h4 class="block-status-card-title"><?php esc_html_e( 'NEW: Email OTP Authentication', 'woo-force-authentification-before-checkout' ); ?></h4>
                    </div>
                    <p class="block-status-card-description">
                        <?php esc_html_e( 'Let customers sign in and register with a one-time password sent to their email — no password required.', 'woo-force-authentification-before-checkout' ); ?>
                    </p>
                </div>

                <div class="block-status-card block-status-card--success">
                    <div class="block-status-card-header">
                        <span class="dashicons dashicons-layout"></span>
                        <h4 class="block-status-card-title"><?php esc_html_e( 'NEW: Modern Settings Interface', 'woo-force-authentification-before-checkout' ); ?></h4>
                    </div>
                    <p class="block-status-card-description">
                        <?php esc_html_e( 'A brand-new, clean and organized settings screen, built for a faster and simpler configuration.', 'woo-force-authentification-before-checkout' ); ?>
                    </p>
                </div>

                <div class="block-promotional-card">
                    <div class="block-promotional-card-bg"></div>
                    <div class="block-promotional-card-content">
                        <h3 class="block-promotional-card-title">
                            <?php esc_html_e( 'Plugin: Invoice Payment Link for WooCommerce', 'woo-force-authentification-before-checkout' ); ?>
                        </h3>
                        <p class="block-promotional-card-description">
                            <?php esc_html_e( 'The Invoice Payment Plugin is the complete solution for your business. With it, you can generate payment links, split purchases across multiple cards, set up recurring charges, apply discounts and fees, and create detailed quotes.', 'woo-force-authentification-before-checkout' ); ?>
                        </p>
                        <div class="block-promotional-card-buttons">
                            <a href="<?php echo esc_url( 'https://br.wordpress.org/plugins/invoice-payment-for-woocommerce/' ); ?>" target="_blank" rel="noopener noreferrer" class="block-promotional-card-btn block-promotional-card-btn-learn">
                                <?php esc_html_e( 'Learn more', 'woo-force-authentification-before-checkout' ); ?>
                            </a>
                            <?php if ( empty( $wcfa_invoice_plugin_installed ) ) : ?>
                                <a href="<?php echo esc_url( $wcfa_install_url ); ?>"
                                target="_blank"
                                class="block-promotional-card-btn block-promotional-card-btn-install">
                                    <?php esc_html_e( 'Install', 'woo-force-authentification-before-checkout' ); ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </aside>
    </div>
</div>
