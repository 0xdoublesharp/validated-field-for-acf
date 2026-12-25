<?php
/** Current ACF integration. Field definitions retain their legacy names/settings. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Delegate native ACF behavior while retaining the wrapper's stored field identity. */
#[AllowDynamicProperties] // ACF 6.0 does not declare the description and supports properties.
class acf_field_validated_field extends acf_field {
	public function initialize() {
		$this->name = 'validated_field';
		$this->label = __( 'Validated Field', 'validated-field-for-acf' );
		$this->category = 'basic';
		$this->description = __( 'A native ACF input with additional validation rules.', 'validated-field-for-acf' );
		$this->supports['escaping_html'] = true;
		$this->defaults = array(
			'sub_field' => array( 'type' => 'text' ), 'read_only' => false,
			'mask' => '', 'mask_autoclear' => true, 'mask_placeholder' => '_',
			'function' => 'none', 'pattern' => '', 'message' => __( 'Validation failed.', 'validated-field-for-acf' ),
			'unique' => 'non-unique', 'unique_allow_non_admin' => false,
			'unique_statuses' => apply_filters( 'acf_vf/unique_statuses', array( 'publish', 'future' ) ), 'drafts' => true,
		);
		add_action( 'wp_ajax_acf_vf_sub_settings', array( $this, 'ajax_sub_settings' ) );
		add_action( 'admin_init', array( $this, 'register_options' ) );
		add_action( 'admin_menu', array( $this, 'settings_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'settings_assets' ) );
		add_filter( 'acf/form-post/skip_save', array( $this, 'set_save_context' ), 10, 2 );
		add_filter( 'acf/pre_submit_form', array( $this, 'set_frontend_context' ) );
		$this->detect_frontend_context();
		add_action( 'init', array( $this, 'detect_frontend_context' ), 20 );
		add_action( 'acf/save_post', array( 'ACF_VF_Validation', 'begin_save' ), 1 );
		add_action( 'acf/save_post', array( 'ACF_VF_Validation', 'end_save' ), 999 );
		add_action( 'acf/validate_save_post', array( 'ACF_VF_Validation', 'begin_pass' ), 0, 0 );
		add_action( 'acf/validate_save_post', array( 'ACF_VF_Validation', 'end_pass' ), PHP_INT_MAX, 0 );
		add_filter( 'acf/pre_update_value', array( $this, 'guard_write' ), PHP_INT_MAX, 4 );
		add_filter( 'rest_dispatch_request', array( 'ACF_VF_Validation', 'begin_request' ), 9, 2 );
		add_filter( 'rest_dispatch_request', array( 'ACF_VF_Validation', 'end_request_validation' ), 11 );
		add_filter( 'rest_request_after_callbacks', array( 'ACF_VF_Validation', 'end_request' ), 10, 3 );
		if ( file_exists( __DIR__ . '/class-acf-vf-rest.php' ) ) {
			require_once __DIR__ . '/class-acf-vf-rest.php';
			new ACF_VF_REST();
		}
	}
	public function set_save_context( $skip, $post_id ) {
		acf_set_form_data( 'vf_post_id', $post_id );
		acf_set_form_data( 'vf_screen', 'post' );
		return $skip;
	}
	public function set_frontend_context( $form ) {
		acf_set_form_data( 'vf_screen', 'acf_form' );
		return $form;
	}
	public function detect_frontend_context() {
		// Inspect without consuming the nonce: acf_form_head() verifies it and its signed form later.
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) { return; }
		if ( is_string( $_POST['_acf_nonce'] ?? null ) && isset( $_POST['_acf_form'] ) && function_exists( 'wp_verify_nonce' ) && wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_acf_nonce'] ) ), 'acf_form' ) ) {
			acf_set_form_data( 'vf_screen', 'acf_form' );
		}
	}

	/**
	 * Build the native definition while retaining the wrapper's key and meta name.
	 *
	 * Use this for ACF callbacks; prepare_field() adds HTML-only input names later.
	 *
	 * @param array $field Validated Field definition, with native settings in sub_field.
	 * @return array Native ACF field definition.
	 */
	public function native_field( $field ) {
		$sub = isset( $field['sub_field'] ) && is_array( $field['sub_field'] ) ? $field['sub_field'] : array();
		$type = ! empty( $sub['type'] ) ? $sub['type'] : 'text';
		if ( $type === $this->name || ! acf_get_field_type( $type ) ) { $type = 'text'; }
		$sub['type'] = $type;
		foreach ( array( 'ID', 'key', 'name', '_name', 'label', 'instructions', 'required', 'parent', 'prefix', 'id', 'value', 'wrapper', 'conditional_logic', '_prepare' ) as $key ) {
			if ( array_key_exists( $key, $field ) ) { $sub[$key] = $field[$key]; }
		}
		$native = acf_get_valid_field( $sub );
		// ACF validation derives _name from name, which is already an HTML name during rendering.
		foreach ( array( '_name', '_prepare' ) as $key ) {
			if ( array_key_exists( $key, $field ) ) { $native[$key] = $field[$key]; }
		}
		return $native;
	}

	public function load_field( $field ) {
		$field['pattern'] = str_replace( array( '%%squot%%', '%%dquot%%' ), array( "'", '"' ), $field['pattern'] ?? '' );
		$native = $this->native_field( $field );
		$native = apply_filters( 'acf/load_field/type=' . $native['type'], $native );
		if ( ! $native ) { return false; }
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the exact action; the native endpoint verifies its nonce and permissions.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? wp_unslash( $_REQUEST['action'] ) : '';
		$type = $native['type'];
		if ( wp_doing_ajax() && in_array( $action, array( 'acf/fields/' . $type . '/query', 'acf/fields/' . $type . '/add_term' ), true ) ) {
			return $native;
		}
		foreach ( array( 'ID', 'key', 'name', '_name', 'label', 'instructions', 'required', 'parent', 'prefix', 'id', 'value', 'wrapper', 'conditional_logic', '_prepare', '_valid' ) as $key ) { unset( $native[$key] ); }
		$field['sub_field'] = $native;
		return $field;
	}

	public function update_field( $field ) {
		$stored = ACF_VF_Validation::stored_field( $field );
		if ( isset( $field['sub_field'] ) && is_array( $field['sub_field'] ) ) {
			$native = $this->native_field( $field );
			$field['sub_field'] = apply_filters( 'acf/update_field/type=' . $native['type'], $native );
			foreach ( array( 'ID', 'key', 'name', '_name', 'id', 'prefix', 'value', 'parent', '_prepare', '_valid' ) as $key ) { unset( $field['sub_field'][$key] ); }
		}
		// Approval covers the settings ACF stores and later loads, so sign them after the native type normalizes them.
		return ACF_VF_Validation::approve_php( $field, $stored );
	}

	public function prepare_field( $field ) {
		global $pagenow;
		$is_new = $pagenow === 'post-new.php';
		if ( ! apply_filters( 'acf_vf/render_field', true, $field, $is_new ) ) { return false; }
		$native = $this->native_field( $field );
		$native['data'] = array_merge( $native['data'] ?? array(), array(
			'vf' => 1, 'vf-mask' => $field['mask'] ?? '',
			'vf-placeholder' => $field['mask_placeholder'] ?? '_',
			'vf-autoclear' => ACF_VF_Validation::is_true( $field['mask_autoclear'] ?? true ) ? 1 : 0,
			'vf-readonly' => ACF_VF_Validation::is_true( $field['read_only'] ?? false ) ? 1 : 0,
		) );
		if ( $native['data']['vf-readonly'] ) {
			$native['readonly'] = 1;
			$native['instructions'] = trim( ( $field['instructions'] ?? '' ) . ' ' . __( 'Read only', 'validated-field-for-acf' ) );
		}
		return apply_filters( 'acf/prepare_field/type=' . $native['type'], $native );
	}

	public function render_field( $field ) {
		$native = $this->native_field( $field );
		do_action( 'acf/render_field/type=' . $native['type'], $native );
	}
	public function load_value( $value, $post_id, $field ) {
		$native = $this->native_field( $field );
		if ( null === $value && isset( $native['default_value'] ) ) { $value = $native['default_value']; }
		return apply_filters( 'acf/load_value/type=' . $native['type'], $value, $post_id, $native );
	}
	/**
	 * Decide each outermost ACF write before it changes anything, holding the uniqueness lock until it is stored.
	 *
	 * Submitted fields are decided one at a time in update_value(). A value written by code is stored whole or
	 * not at all: when a unique value in it is refused, update_field() returns false, every stored value is kept
	 * and acf_vf/write_rejected fires.
	 */
	public function guard_write( $check, $value, $post_id, $field ) {
		if ( null !== $check || ! is_array( $field ) || ! $this->contains_wrapped( $field ) || ACF_VF_Validation::in_write( $post_id, $field ) ) { return $check; }
		$entries = null; $changed = array();
		if ( ! ACF_VF_Validation::is_form_write( $value, $post_id, $field ) ) {
			$entries = ACF_VF_Validation::write_entries( $value, $post_id, $field );
			$changed = array_filter( $entries, static function ( $entry ) use ( $post_id ) { return ACF_VF_Validation::changes_unique( $entry, $post_id ); } );
			if ( ! $changed ) { return $check; }
		}
		ACF_VF_Validation::begin_write( $post_id, $field, $entries );
		try {
			foreach ( $changed as $input => $entry ) {
				$valid = __( 'Another unique value is being saved. Try again.', 'validated-field-for-acf' );
				if ( ACF_VF_Validation::begin_unique_write( $post_id, $entry['field'] ) ) {
					// Read only protects the input, not values computed by code.
					$valid = ACF_VF_Validation::validate( true, $entry['value'], array( 'read_only' => false ) + $this->validation_field( $entry['field'] ), $input, $post_id );
				}
				if ( true !== $valid ) {
					ACF_VF_Validation::reject_write( $valid, $value, $post_id, $field );
					return false;
				}
			}
			$updated = acf_update_value( $value, $post_id, $field );
			return null === $updated ? false : $updated;
		} finally { ACF_VF_Validation::end_write(); }
	}
	private function contains_wrapped( $field ) {
		if ( ( $field['type'] ?? '' ) === $this->name ) { return true; }
		foreach ( array_merge( array( $field ), (array) ( $field['layouts'] ?? array() ) ) as $container ) {
			foreach ( (array) ( $container['sub_fields'] ?? array() ) as $child ) { if ( $this->contains_wrapped( $child ) ) { return true; } }
		}
		return false;
	}
	public function update_value( $value, $post_id, $field ) {
		$native = $this->native_field( $field );
		// Native paginated repeaters also write untouched rows, which have no submitted entry.
		$entry = ACF_VF_Validation::in_form_write( $post_id, $field ) ? ACF_VF_Validation::resolve_save_entry( $field, $value, $post_id ) : null;
		if ( $entry ) {
			// Storage removes slashes, so a kept value is returned the way ACF receives submitted ones.
			$kept = wp_slash( $entry['previous_value'] );
			$submitted = wp_unslash( $value );
			$rules = $this->validation_field( $field );
			if ( ! ACF_VF_Validation::changes_unique( array( 'field' => $field, 'name' => $field['name'], 'value' => $submitted ), $post_id ) ) { $rules['unique'] = 'non-unique'; }
			if ( ! ACF_VF_Validation::begin_unique_write( $post_id, $rules ) ) { ACF_VF_Validation::mark_unique_busy(); return $kept; }
			$valid = apply_filters( 'acf/validate_value/type=' . $native['type'], true, $value, $native, $entry['input'] );
			$valid = ACF_VF_Validation::validate( $valid, $submitted, $rules, $entry['input'], $post_id );
			// A read-only input may display its value differently, so the stored form is kept.
			if ( true !== $valid || ( null !== $kept && ACF_VF_Validation::is_true( $field['read_only'] ?? false ) ) ) { return $kept; }
		}
		return apply_filters( 'acf/update_value/type=' . $native['type'], $value, $post_id, $native );
	}
	public function delete_value( $post_id, $key, $field ) {
		$native = $this->native_field( $field );
		do_action( 'acf/delete_value/type=' . $native['type'], $post_id, $key, $native );
	}
	public function format_value( $value, $post_id, $field, $escape_html = false ) {
		$native = $this->native_field( $field );
		$value = apply_filters( 'acf/format_value/type=' . $native['type'], $value, $post_id, $native, $escape_html );
		if ( $escape_html && ! acf_field_type_supports( $native['type'], 'escaping_html' ) ) {
			$value = is_array( $value ) ? map_deep( $value, 'acf_esc_html' ) : acf_esc_html( $value );
		}
		return $value;
	}
	public function validate_value( $valid, $value, $field, $input ) {
		if ( true !== $valid ) { return $valid; }
		$native = $this->native_field( $field );
		$valid = apply_filters( 'acf/validate_value/type=' . $native['type'], $valid, $value, $native, $input );
		$valid = ACF_VF_Validation::validate( $valid, $value, $this->validation_field( $field ), $input );
		if ( acf_get_form_data( 'vf_rest_validation' ) ) { ACF_VF_Validation::remember_request(); }
		return $valid;
	}
	private function validation_field( $field ) {
		if ( acf_get_form_data( 'vf_rest_validation' ) ) { return $field; }
		$screen = acf_get_form_data( 'vf_screen' );
		if ( ! $screen && wp_doing_ajax() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Native ACF AJAX checks its nonce; only the exact frontend marker is read here.
			$screen = is_string( $_POST['_acf_screen'] ?? null ) && wp_unslash( $_POST['_acf_screen'] ) === 'acf_form' ? 'acf_form' : '';
		}
		if ( 'acf_form' === $screen && ! ACF_VF_Validation::is_true( get_option( 'acf_vf_frontend', true ) ) ) {
			$field['function'] = 'none';
			$field['unique'] = 'non-unique';
		}
		return $field;
	}
	public function validate_rest_value( $valid, $value, $field ) {
		$native = $this->native_field( $field );
		return apply_filters( 'acf/validate_rest_value/type=' . $native['type'], $valid, $value, $native );
	}
	public function get_rest_schema( array $field ) {
		$native = $this->native_field( $field );
		return acf_get_field_type( $native['type'] )->get_rest_schema( $native );
	}
	public function format_value_for_rest( $value, $post_id, array $field ) {
		$native = $this->native_field( $field );
		return acf_get_field_type( $native['type'] )->format_value_for_rest( $value, $post_id, $native );
	}
	public function get_rest_links( $value, $post_id, array $field ) {
		$native = $this->native_field( $field );
		return acf_get_field_type( $native['type'] )->get_rest_links( $value, $post_id, $native );
	}

	public function render_field_settings( $field ) {
		$choices = acf_get_grouped_field_types();
		foreach ( $choices as $group => &$types ) {
			foreach ( array( 'validated_field', 'tab', 'message', 'accordion', 'clone', 'group', 'repeater', 'flexible_content' ) as $type ) { unset( $types[$type] ); }
		}
		unset( $types );
		acf_render_field_setting( $field, array( 'label' => __( 'Input type', 'validated-field-for-acf' ), 'type' => 'select', 'name' => 'sub_field_type', 'value' => $field['sub_field']['type'] ?? 'text', 'choices' => $choices, 'wrapper' => array( 'class' => 'vf-type-setting' ) ) );
		echo '<div class="vf-native-settings">';
		$this->render_native_settings( $field );
		echo '</div>';
	}
	public function render_native_settings( $field ) {
		$native = $this->native_field( $field );
		$native['prefix'] = $field['prefix'] . '[sub_field]';
		acf_hidden_input( array( 'name' => $native['prefix'] . '[type]', 'value' => $native['type'] ) );
		foreach ( array( 'render_field_settings', 'render_field_general_settings', 'render_field_validation_settings', 'render_field_presentation_settings', 'render_field_advanced_settings' ) as $method ) {
			$instance = acf_get_field_type( $native['type'] );
			if ( is_callable( array( $instance, $method ) ) ) { $instance->$method( $native ); }
		}
	}
	public function render_field_validation_settings( $field ) {
		acf_render_field_setting( $field, array( 'label' => __( 'Validator', 'validated-field-for-acf' ), 'name' => 'function', 'type' => 'select', 'choices' => array( 'none' => __( 'None', 'validated-field-for-acf' ), 'regex' => __( 'Regular expression', 'validated-field-for-acf' ), 'php' => __( 'PHP', 'validated-field-for-acf' ) ), 'wrapper' => array( 'class' => 'vf-validator-setting' ) ) );
		acf_render_field_setting( $field, array( 'label' => __( 'Validation rule', 'validated-field-for-acf' ), 'name' => 'pattern', 'type' => 'textarea', 'rows' => 6, 'instructions' => __( 'Enter a regex without delimiters. For example, ^[0-9]{5}$ accepts five digits and ^[A-Z]{2}$ accepts two uppercase letters. PHP is trusted administrator code. Available variables are $value, $prev_value, $inputs, $post_id, $post_type, $this_key, $name, and $message. Return false or an error message to reject.', 'validated-field-for-acf' ), 'wrapper' => array( 'class' => 'vf-rule-setting' ) ) );
		acf_render_field_setting( $field, array( 'label' => __( 'Error message', 'validated-field-for-acf' ), 'name' => 'message', 'type' => 'text' ) );
		acf_render_field_setting( $field, array( 'label' => __( 'Unique value', 'validated-field-for-acf' ), 'name' => 'unique', 'type' => 'select', 'choices' => array( 'non-unique' => __( 'Not unique', 'validated-field-for-acf' ), 'global' => __( 'All fields and posts', 'validated-field-for-acf' ), 'post_type' => __( 'All fields of this post type', 'validated-field-for-acf' ), 'post_key' => __( 'This field across this post type', 'validated-field-for-acf' ), 'this_post' => __( 'All fields in this record', 'validated-field-for-acf' ), 'this_post_key' => __( 'This field in this record', 'validated-field-for-acf' ) ) ) );
		acf_render_field_setting( $field, array( 'label' => __( 'Allow cross-record uniqueness for non-admins', 'validated-field-for-acf' ), 'name' => 'unique_allow_non_admin', 'type' => 'true_false', 'ui' => 1, 'instructions' => __( 'Allow Editors, Authors, and front-end form submissions to check uniqueness across records. This can reveal whether a value already exists.', 'validated-field-for-acf' ) ) );
		acf_render_field_setting( $field, array( 'label' => __( 'Unique post statuses', 'validated-field-for-acf' ), 'name' => 'unique_statuses', 'type' => 'checkbox', 'choices' => get_post_statuses() ) );
		acf_render_field_setting( $field, array( 'label' => __( 'Validate drafts', 'validated-field-for-acf' ), 'name' => 'drafts', 'type' => 'true_false', 'ui' => 1, 'instructions' => __( 'Global draft validation, when enabled, takes precedence.', 'validated-field-for-acf' ) ) );
	}
	public function render_field_presentation_settings( $field ) {
		acf_render_field_setting( $field, array( 'label' => __( 'Read only', 'validated-field-for-acf' ), 'name' => 'read_only', 'type' => 'true_false', 'ui' => 1 ) );
		acf_render_field_setting( $field, array( 'label' => __( 'Input mask', 'validated-field-for-acf' ), 'name' => 'mask', 'type' => 'text', 'instructions' => __( '9: digit, a: letter, *: letter or digit. For text, email, URL and telephone inputs.', 'validated-field-for-acf' ) ) );
		acf_render_field_setting( $field, array( 'label' => __( 'Mask placeholder', 'validated-field-for-acf' ), 'name' => 'mask_placeholder', 'type' => 'text' ) );
		acf_render_field_setting( $field, array( 'label' => __( 'Clear incomplete mask', 'validated-field-for-acf' ), 'name' => 'mask_autoclear', 'type' => 'true_false', 'ui' => 1 ) );
	}
	public function ajax_sub_settings() {
		check_ajax_referer( 'acf-vf-settings', 'nonce' );
		if ( ! current_user_can( acf_get_setting( 'capability' ) ) ) { wp_send_json_error( null, 403 ); }
		$type = sanitize_key( wp_unslash( $_POST['type'] ?? '' ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The complete ACF input name is checked against the pattern below.
		$prefix = wp_unslash( $_POST['prefix'] ?? '' );
		$key = sanitize_key( wp_unslash( $_POST['key'] ?? '' ) );
		if ( ! is_string( $prefix ) || ! preg_match( '/^acf_fields\[[a-zA-Z0-9_-]+\]$/D', $prefix ) || ! acf_get_field_type( $type ) || in_array( $type, array( 'validated_field', 'group', 'repeater', 'flexible_content', 'clone', 'tab', 'message', 'accordion' ), true ) ) { wp_send_json_error( null, 400 ); }
		$field = acf_get_field( $key );
		if ( ! $field || $field['type'] !== 'validated_field' ) { $field = acf_get_valid_field( array( 'type' => 'validated_field', 'key' => $key, 'name' => '', 'sub_field' => array( 'type' => $type ) ) ); }
		if ( ( $field['sub_field']['type'] ?? '' ) !== $type ) { $field['sub_field'] = array( 'type' => $type ); }
		$field['prefix'] = $prefix;
		ob_start(); $this->render_native_settings( $field ); $html = ob_get_clean();
		wp_send_json_success( array( 'html' => $html ) );
	}

	public function input_admin_enqueue_scripts() {
		wp_enqueue_script( 'acf-vf-mask', plugins_url( 'js/jquery.maskedinput.js', ACF_VF_PLUGIN_FILE ), array( 'jquery' ), ACF_VF_VERSION, true );
		wp_enqueue_script( 'acf-vf-input', plugins_url( 'js/input.js', ACF_VF_PLUGIN_FILE ), array( 'acf-input', 'acf-vf-mask' ), ACF_VF_VERSION, true );
		if ( ! is_admin() && ! ACF_VF_Validation::is_true( get_option( 'acf_vf_frontend_css', true ) ) ) { wp_dequeue_style( 'colors' ); }
	}
	public function field_group_admin_enqueue_scripts() {
		$this->settings_assets( 'acf-field-group' );
		$editor = wp_enqueue_code_editor( array( 'type' => 'text/x-php' ) );
		wp_enqueue_script( 'acf-vf-admin', plugins_url( 'js/admin.js', ACF_VF_PLUGIN_FILE ), array( 'acf-field-group', 'jquery' ), ACF_VF_VERSION, true );
		wp_localize_script( 'acf-vf-admin', 'acfVfSettings', array( 'nonce' => wp_create_nonce( 'acf-vf-settings' ), 'editor' => $editor ) );
	}
	public function register_options() {
		foreach ( array( 'acf_vf_debug', 'acf_vf_drafts', 'acf_vf_frontend', 'acf_vf_frontend_css' ) as $name ) {
			register_setting( 'acf_vf', $name, array( 'type' => 'boolean', 'sanitize_callback' => array( 'ACF_VF_Validation', 'is_true' ) ) );
		}
	}
	public function settings_menu() { add_options_page( __( 'Validated Field', 'validated-field-for-acf' ), __( 'Validated Field', 'validated-field-for-acf' ), 'manage_options', 'acf-validated-field', array( $this, 'settings_page' ) ); }
	public function settings_assets( $hook ): void {
		if ( ! in_array( $hook, array( 'settings_page_acf-validated-field', 'settings_page_acf-vf-pro-license', 'acf-field-group' ), true ) ) { return; }
		wp_enqueue_style( 'acf-vf-settings', plugins_url( 'includes/app/assets/settings.css', ACF_VF_PLUGIN_FILE ), array(), (string) filemtime( __DIR__ . '/app/assets/settings.css' ) );
	}
	public function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		echo '<div class="wrap vf-settings"><header class="vf-settings-header"><div><p class="vf-settings-eyebrow">' . esc_html__( 'SETUP & UPDATES', 'validated-field-for-acf' ) . '</p><h1>' . esc_html__( 'Validated Field', 'validated-field-for-acf' ) . '</h1><p>' . esc_html__( 'Configure validation and tables for your WordPress content.', 'validated-field-for-acf' ) . '</p></div><span class="vf-edition-badge">' . esc_html( defined( 'ACF_VF_PRO_VERSION' ) ? 'PRO' : 'FREE' ) . '</span></header><div class="vf-settings-grid"><section class="vf-settings-card"><h2>' . esc_html__( 'General settings', 'validated-field-for-acf' ) . '</h2><p class="vf-settings-muted">' . esc_html__( 'Set the defaults for draft validation and front-end ACF forms.', 'validated-field-for-acf' ) . '</p><form action="options.php" method="post">';
		settings_fields( 'acf_vf' );
		foreach ( array( 'acf_vf_drafts' => __( 'Validate drafts globally', 'validated-field-for-acf' ), 'acf_vf_frontend' => __( 'Validate acf_form() submissions', 'validated-field-for-acf' ), 'acf_vf_frontend_css' => __( 'Load ACF form admin colors', 'validated-field-for-acf' ), 'acf_vf_debug' => __( 'Debug mode (legacy setting)', 'validated-field-for-acf' ) ) as $name => $label ) {
			echo '<p><label><input type="hidden" name="' . esc_attr( $name ) . '" value="0"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( ACF_VF_Validation::is_true( get_option( $name, $name !== 'acf_vf_debug' ) ), true, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		submit_button(); echo '</form></section>';
		$this->render_pro_promotion();
		$this->render_settings_sections();
		echo '</div></div>';
	}
	public function render_settings_sections(): void { do_action( 'acf_vf/settings_sections' ); }
	private function render_pro_promotion(): void {
		if ( defined( 'ACF_VF_PRO_VERSION' ) ) { return; }
		$url = esc_url_raw( (string) ACF_VF_PRO_UPGRADE_URL, array( 'http', 'https' ) );
		if ( $url === '' ) { return; }
		echo '<section class="card acf-vf-pro-card" aria-labelledby="acf-vf-pro-title"><p class="vf-settings-eyebrow">VALIDATED FIELD PRO</p><h2 id="acf-vf-pro-title">' . esc_html__( 'Calculations, approvals, and advanced tables', 'validated-field-for-acf' ) . '</h2>';
		echo '<p>' . esc_html__( 'Install Pro alongside Free to add calculations, automation, and advanced editing.', 'validated-field-for-acf' ) . '</p><dl>';
		foreach ( array(
			__( 'Formulas and rollups', 'validated-field-for-acf' ) => __( 'Use formulas and rollups to calculate totals and summarize related records.', 'validated-field-for-acf' ),
			__( 'Approvals and automation', 'validated-field-for-acf' ) => __( 'Approve status changes and send emails or signed webhooks when records change.', 'validated-field-for-acf' ),
			__( 'Advanced table tools', 'validated-field-for-acf' ) => __( 'Save views, edit records in bulk, and run imports and background exports.', 'validated-field-for-acf' ),
		) as $feature => $description ) {
			echo '<div class="vf-pro-feature"><dt><strong>' . esc_html( $feature ) . '</strong></dt><dd>' . esc_html( $description ) . '</dd></div>';
		}
		echo '</dl><p><a class="button button-primary" href="' . esc_url( $url, array( 'http', 'https' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Get Validated Field Pro', 'validated-field-for-acf' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'validated-field-for-acf' ) . '</span></a></p><h3>' . esc_html__( 'How to upgrade', 'validated-field-for-acf' ) . '</h3><ol>';
		foreach ( array( __( 'Get your Pro license and download the Pro ZIP.', 'validated-field-for-acf' ), __( 'Upload the Pro ZIP from Plugins → Add New → Upload Plugin and activate it alongside Free.', 'validated-field-for-acf' ), __( 'Return here, enter your license key, and consent to license and update checks.', 'validated-field-for-acf' ) ) as $step ) { echo '<li>' . esc_html( $step ) . '</li>'; }
		echo '</ol><p>' . esc_html__( 'Your installed Pro features keep working when update access ends.', 'validated-field-for-acf' ) . '</p></section>';
	}
}
