<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uniqueness scans require fresh metadata and connection-scoped advisory locks.

/** Extra validation for native ACF fields wrapped by Validated Field. */
class ACF_VF_Validation {
	/** Metadata rows one validation or write may read while looking for a duplicate. */
	const UNIQUE_ROW_LIMIT = 50000;
	const UNIQUE_SCOPES = array( 'global', 'post_type', 'post_key', 'this_post', 'this_post_key' );

	private static $unique_locks = array();
	private static $unique_shutdown = false;
	private static $unique_busy = false;
	private static $unique_work = 0;
	/** Stored matches shared by the fields of one pass; null outside a pass, where every check reads again. */
	private static $unique_scans = null;
	private static $passes = array();
	/** Outermost ACF writes in progress, innermost last. */
	private static $writes = array();
	/** REST submissions whose fields ACF writes one at a time after they validated together. */
	private static $requests = array();

	public static function is_unique( $field ) {
		return in_array( $field['unique'] ?? '', self::UNIQUE_SCOPES, true );
	}

	/**
	 * Serialize uniqueness decisions for one kind of record. The enclosing write releases the lock it
	 * took; a caller that takes it first keeps it until release_unique_locks_except().
	 */
	public static function begin_unique_write( $post_id, $field ) {
		if ( !self::is_unique( $field ) ) { return true; }
		global $wpdb;
		$kind = self::target( $post_id )['type'];
		$domain = class_exists( '\\ACF_VF\\App\\Storage' ) ? \ACF_VF\App\Storage::lock_domain() : $wpdb->prefix;
		$name = 'vf_unique_' . substr( hash( 'sha256', $domain . ':' . $kind ), 0, 48 );
		if ( isset( self::$unique_locks[$name] ) ) { return true; }
		if ( (int)$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,1)', $name ) ) !== 1 ) { return false; }
		self::$unique_locks[$name] = true;
		if ( !self::$unique_shutdown ) {
			self::$unique_shutdown = true;
			// An exit inside a save skips the write's own release.
			register_shutdown_function( array( __CLASS__, 'release_unique_locks' ) );
		}
		return true;
	}

	/** Names of currently held uniqueness locks, for scoped release by an enclosing writer. */
	public static function unique_lock_names() { return array_keys( self::$unique_locks ); }

	/** Release locks acquired after an enclosing writer's snapshot, keeping any it already held. */
	public static function release_unique_locks_except( array $keep ) {
		global $wpdb;
		foreach ( array_diff( self::unique_lock_names(), $keep ) as $name ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			unset( self::$unique_locks[$name] );
		}
	}

	public static function release_unique_locks() { self::release_unique_locks_except( array() ); }

	/** A refused unique write is recorded so an application writer can fail instead of keeping a stale value. */
	public static function mark_unique_busy() { self::$unique_busy = true; }
	public static function take_unique_busy() { $busy = self::$unique_busy; self::$unique_busy = false; return $busy; }

	/** Share stored uniqueness reads between the fields of one validation or write, within one row limit. */
	public static function begin_pass() {
		self::$passes[] = array( self::$unique_scans, self::$unique_work );
		self::$unique_scans = array();
		self::$unique_work = 0;
	}

	public static function end_pass() {
		if ( self::$passes ) { list( self::$unique_scans, self::$unique_work ) = array_pop( self::$passes ); }
	}

	/**
	 * Track one outermost ACF write until end_write(), which releases the lock taken for it.
	 *
	 * @param int|string $post_id ACF object ID.
	 * @param array      $field   Field being written.
	 * @param array|null $entries Leaves from write_entries(), or null while ACF saves a submitted field.
	 */
	public static function begin_write( $post_id, $field, $entries = null ) {
		self::$writes[] = array( 'post_id' => (string) $post_id, 'field' => $field, 'entries' => $entries, 'rows' => null === $entries ? array() : self::$submitted_rows, 'locks' => self::unique_lock_names() );
		self::begin_pass();
	}

	public static function end_write() {
		self::end_pass();
		self::release_unique_locks_except( array_pop( self::$writes )['locks'] );
	}

	/** Whether this is the write in progress, or ACF storing one of its sub fields. */
	public static function in_write( $post_id, $field ) {
		$write = end( self::$writes );
		if ( !$write || $write['post_id'] !== (string) $post_id ) { return false; }
		// A sub field that write_entries() could not resolve is still checked, as a write of its own.
		if ( null !== $write['entries'] && $field['type'] === 'validated_field' && !in_array( $field['name'], array_column( $write['entries'], 'name' ), true ) ) { return false; }
		$name = $write['field']['name'];
		return $field['name'] === $name || ( ( $field['_name'] ?? $field['name'] ) !== $field['name'] && strpos( $field['name'], $name . '_' ) === 0 );
	}

	public static function in_form_write( $post_id, $field ) {
		return self::in_write( $post_id, $field ) && null === end( self::$writes )['entries'];
	}

	/** ACF passes submitted fields through untouched; any other value was supplied by code. */
	public static function is_form_write( $value, $post_id, $field ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Only compares ACF's own save value with the request it authorized.
		return self::saving( $post_id ) && isset( $_POST['acf'][$field['key']] ) && $_POST['acf'][$field['key']] === $value;
	}

	private static function saving( $post_id ) {
		return self::$save_post_id !== null && (string) self::$save_post_id === (string) $post_id;
	}

	/** Report a write that kept every stored value because a unique field in it was refused. */
	public static function reject_write( $message, $value, $post_id, $field ) {
		self::mark_unique_busy();
		foreach ( self::$requests as $index => $request ) {
			if ( $request['post_id'] === (string) $post_id && isset( $request['keys'][$field['key']] ) ) { self::$requests[$index]['rejected'] = true; }
		}
		/**
		 * Fires when update_field() or a similar call returns false because a unique value was refused.
		 *
		 * @param string     $message Why the value was refused.
		 * @param mixed      $value   Value that was not stored.
		 * @param int|string $post_id ACF object ID.
		 * @param array      $field   Field that was being written.
		 */
		do_action( 'acf_vf/write_rejected', $message, $value, $post_id, $field );
	}

	public static function begin_request( $result, $request ) {
		self::$requests[] = array( 'request' => $request, 'post_id' => null, 'keys' => array(), 'entries' => array(), 'rows' => array(), 'rejected' => false );
		self::begin_pass();
		return $result;
	}

	/** Keep the validated submission: ACF stores its fields separately, so later ones still hold old values. */
	public static function remember_request() {
		if ( !self::$requests ) { return; }
		$post_id = self::context();
		$entries = self::submitted_entries( null, $post_id );
		self::$requests[count( self::$requests ) - 1] = array_replace( end( self::$requests ), array( 'post_id' => (string) $post_id, 'keys' => self::$submission['raw'], 'entries' => $entries, 'rows' => self::$submitted_rows ) );
	}

	public static function end_request_validation( $result ) {
		self::end_pass();
		return $result;
	}

	/** Fail a REST request whose unique value was taken between its validation and its write. */
	public static function end_request( $response, $handler, $request ) {
		if ( !self::$requests || end( self::$requests )['request'] !== $request ) { return $response; }
		$rejected = array_pop( self::$requests )['rejected'];
		return $rejected && !is_wp_error( $response ) ? new WP_Error( 'acf_vf_write_rejected', __( 'A unique value changed while this request was being saved. Reload the record and try again.', 'validated-field-for-acf' ), array( 'status' => 409 ) ) : $response;
	}

	/**
	 * Approval is bound to code and field identity using a site-only key. Only a code administrator
	 * can create one; anyone else may only retain the approval already stored on this field, so a
	 * copied or previously revoked signature cannot be replayed.
	 *
	 * @param array      $field    Proposed field settings.
	 * @param array|null $previous Stored settings of the same field, when it already exists.
	 */
	public static function approve_php( $field, $previous = null ) {
		if ( ( $field['function'] ?? '' ) !== 'php' ) { unset( $field['_vf_php_signature'] ); return $field; }
		if ( current_user_can( 'edit_plugins' ) || current_user_can( 'install_plugins' ) ) {
			$signature = self::php_signature( $field );
			if ( $signature === null ) { unset( $field['_vf_php_signature'] ); }
			else { $field['_vf_php_signature'] = $signature; }
			return $field;
		}
		$stored = is_array( $previous ) && ( $previous['function'] ?? '' ) === 'php' ? ( $previous['_vf_php_signature'] ?? null ) : null;
		if ( !is_string( $stored ) || !is_string( $field['_vf_php_signature'] ?? null ) || !hash_equals( $stored, $field['_vf_php_signature'] ) ) { unset( $field['_vf_php_signature'] ); }
		return $field;
	}

	/** Stored settings of an ACF database field, read without ACF's request caches. */
	public static function stored_field( $field ) {
		$id = (int)( $field['ID'] ?? 0 );
		if ( $id < 1 || get_post_type( $id ) !== 'acf-field' ) { return null; }
		$stored = maybe_unserialize( get_post_field( 'post_content', $id, 'raw' ) );
		return is_array( $stored ) ? $stored : null;
	}

	private static function php_signature( $field ) {
		$code = str_replace( array( '%%squot%%', '%%dquot%%' ), array( "'", '"' ), $field['pattern'] ?? '' );
		$native = $field['sub_field'] ?? array();
		$rules = array(
			'type' => $native['type'] ?? 'text',
			'multiple' => self::is_true( $native['multiple'] ?? false ),
			'required' => self::is_true( $field['required'] ?? false ),
			'read_only' => self::is_true( $field['read_only'] ?? false ),
			'choices' => $native['choices'] ?? array(),
		);
		foreach ( array( 'min', 'max', 'minlength', 'maxlength', 'taxonomy' ) as $key ) {
			$value = $native[$key] ?? null;
			// Arrays have always been signed as this literal; changing it would revoke existing approvals.
			$rules[$key] = $value === null || $value === false || $value === '' ? null : ( is_array( $value ) ? 'Array' : (string)$value );
		}
		$binding = array( $field['key'] ?? '', $field['_name'] ?? ( $field['name'] ?? '' ), $code, $rules );
		$encoded = json_encode( $binding );
		return $encoded === false ? null : hash_hmac( 'sha256', $encoded, self::approval_key() );
	}

	/**
	 * Sites sharing salts still need this site's random approval key, and options access alone
	 * still needs the configuration salt. Deleting the option revokes every approval.
	 */
	private static function approval_key() {
		$site = get_option( 'acf_vf_php_approval_key' );
		if ( !is_string( $site ) || !preg_match( '/^[a-f0-9]{64}$/D', $site ) ) {
			$site = bin2hex( random_bytes( 32 ) );
			if ( !add_option( 'acf_vf_php_approval_key', $site, '', false ) ) { $site = (string) get_option( 'acf_vf_php_approval_key' ); }
		}
		return hash_hmac( 'sha256', 'acf-vf-php-approval:' . get_current_blog_id() . ':' . $site, wp_salt( 'auth' ) );
	}

	public static function php_approved( $field ) {
		if ( empty( $field['key'] ) ) { return false; }
		// Validators registered in theme or plugin code are approved by that code; only code can add this filter.
		if ( function_exists( 'apply_filters' ) && apply_filters( 'acf_vf/trusted_php_validator', false, $field ) === true ) { return true; }
		if ( !is_string( $field['_vf_php_signature'] ?? null ) ) { return false; }
		$expected = self::php_signature( $field );
		return is_string( $expected ) && hash_equals( $expected, $field['_vf_php_signature'] );
	}

	private static function bounded_value( $value ) {
		$pending = array( array( $value, 0 ) ); $nodes = 0; $bytes = 0;
		while ( $pending ) {
			list( $item, $depth ) = array_pop( $pending );
			if ( ++$nodes > 1000 || $depth > 16 ) { return false; }
			if ( is_array( $item ) ) { foreach ( $item as $child ) { $pending[] = array( $child, $depth + 1 ); } }
			elseif ( is_scalar( $item ) ) { $bytes += strlen( (string)$item ); if ( $bytes > 65536 ) { return false; } }
			elseif ( $item !== null ) { return false; }
		}
		return true;
	}

	private static $submitted_rows = array();

	private static $deleted_rows = array();

	private static $save_post_id = null;
	private static $save_values = array();
	private static $save_entries = array();
	private static $capturing_save = false;
	private static $save_stack = array();
	private static $save_screen = false;
	/** Last flattened submission, with everything its result depends on. */
	private static $submission = null;
	private static $row_counts = array();
	private static $indexed_entries = null;
	private static $entry_atoms = array();

	public static function is_true( $value ) {
		return in_array( $value, array( true, 1, '1', 'true', 'yes', 'on' ), true );
	}

	public static function context() {
		$authoritative = acf_get_form_data( 'vf_post_id' );
		if ( $authoritative !== null && $authoritative !== false ) {
			return $authoritative;
		}
		foreach ( array( '_acf_post_id', 'post_ID', 'post_id' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- ACF's request context is used only when there is no authoritative save target.
			if ( isset( $_POST[$key] ) && is_scalar( $_POST[$key] ) && $_POST[$key] !== '' ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ACF validates the object ID, which may be a string such as user_12.
				$id = wp_unslash( $_POST[$key] );
				return (string) $id === '0' ? 0 : acf_get_valid_post_id( $id );
			}
		}
		$id = acf_get_form_data( 'post_id' );
		return $id === 0 || $id === '0' ? 0 : acf_get_valid_post_id( $id ?: 0 );
	}

	private static function previous( $id, $name ) {
		$saving = self::saving( $id );
		if ( $saving && array_key_exists( $name, self::$save_values ) ) {
			return self::$save_values[$name];
		}
		$value = acf_get_metadata( $id, $name );
		if ( $saving && self::$capturing_save ) {
			self::$save_values[$name] = $value;
		}
		return $value;
	}

	/**
	 * Capture previous values before ACF mutates repeater rows during a save.
	 * Pair with end_save(); nested saves restore their enclosing snapshot.
	 *
	 * @param int|string $post_id ACF object ID, including user/term/option IDs.
	 */
	public static function begin_save( $post_id ) {
		if ( self::$save_post_id !== null ) {
			self::$save_stack[] = array( 'post_id' => self::$save_post_id, 'values' => self::$save_values, 'entries' => self::$save_entries, 'rows' => self::$submitted_rows, 'deleted' => self::$deleted_rows, 'screen' => self::$save_screen );
		}
		self::$save_values = array();
		self::$save_entries = array();
		self::$save_screen = acf_get_form_data( 'vf_screen' );
		self::$save_post_id = $post_id;
		acf_set_form_data( 'vf_post_id', $post_id );
		self::$capturing_save = true;
		try {
			foreach ( self::submitted_entries( null, $post_id ) as $entry ) {
				self::$save_entries += array( $entry['save_name'] . "\0" . $entry['field']['key'] => $entry );
				self::previous( $post_id, $entry['previous_name'] );
				self::previous( $post_id, $entry['name'] );
				self::previous( $post_id, $entry['save_name'] );
			}
			foreach ( array_keys( self::posted_fields() ) as $key ) {
				$field = acf_get_field( $key );
				if ( $field ) {
					self::previous( $post_id, $field['name'] );
				}
			}
		} finally {
			self::$capturing_save = false;
		}
	}

	/** Release one save's snapshot so the next save reads fresh metadata. */
	public static function end_save( $post_id = null ) {
		if ( self::$save_stack ) {
			$state = array_pop( self::$save_stack );
			self::$save_post_id = $state['post_id'];
			self::$save_values = $state['values'];
			self::$save_entries = $state['entries'];
			self::$submitted_rows = $state['rows'];
			self::$deleted_rows = $state['deleted'];
			self::$save_screen = $state['screen'];
			self::$capturing_save = false;
			acf_set_form_data( 'vf_post_id', self::$save_post_id );
			acf_set_form_data( 'vf_screen', self::$save_screen );
			return;
		}
		self::$save_post_id = null;
		self::$save_screen = false;
		self::$save_values = array();
		self::$save_entries = array();
		self::$capturing_save = false;
		acf_set_form_data( 'vf_post_id', false );
		acf_set_form_data( 'vf_screen', false );
	}

	/** Flatten the submitted field tree using registered ACF definitions, never field-name guesses. */
	public static function submitted_entries( $submitted = null, $post_id = null ) {
		if ( null !== $submitted ) {
			$entries = array();
			self::$submitted_rows = array();
			self::$deleted_rows = array();
			self::walk( (array)$submitted, '', 'acf', array(), $entries, $post_id, '', '' );
			return $entries;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- ACF authorizes the request; leaves are unslashed below and validated as submitted.
		$raw = isset( $_POST['acf'] ) ? (array) $_POST['acf'] : array();
		$known = self::$submission;
		// Each field validates against the whole submission, so walk it again only when its sources change.
		if ( !$known || self::$capturing_save || $known['raw'] !== $raw || $known['post_id'] !== (string) $post_id || $known['fields'] !== self::field_count() || !self::same_row_counts( $known['counts'], $post_id ) ) {
			$entries = array();
			self::$submitted_rows = array();
			self::$deleted_rows = array();
			self::$row_counts = array();
			self::walk( $raw, '', 'acf', array(), $entries, $post_id, '', '' );
			foreach ( $entries as $path => $entry ) {
				$entries[$path]['raw'] = $entry['value'];
				$entries[$path]['value'] = wp_unslash( $entry['value'] );
			}
			$known = array( 'raw' => $raw, 'post_id' => (string) $post_id, 'fields' => self::field_count(), 'counts' => self::$row_counts, 'entries' => $entries, 'rows' => self::$submitted_rows, 'deleted' => self::$deleted_rows );
			self::$submission = $known;
			if ( null === self::$unique_scans ) { self::$unique_work = 0; }
		}
		self::$submitted_rows = $known['rows'];
		self::$deleted_rows = $known['deleted'];
		return $known['entries'];
	}

	/** Loaded and registered definitions; either changes when a field is added, removed or edited. */
	private static function field_count() {
		return array( acf_get_store( 'fields' )->count(), acf_get_local_store( 'fields' )->count() );
	}

	private static function same_row_counts( $counts, $post_id ) {
		foreach ( $counts as $name => $count ) {
			if ( (int) self::previous( $post_id, $name ) !== $count ) { return false; }
		}
		return true;
	}

	/**
	 * Leaves of a value written outside a submitted form, addressed like submitted fields.
	 * ACF accepts sub field names as well as keys here, and removes slashes when it stores the value.
	 */
	public static function write_entries( $value, $post_id, $field ) {
		$local = $field['_name'] ?? $field['name'];
		$prefix = substr( $field['name'], 0, -strlen( $local ) );
		$parts = self::container_parts( $field );
		if ( !preg_match( self::name_shape( array_merge( $parts, array( $local ) ) ), $field['name'] ) ) { $parts = $prefix === '' ? array() : array( substr( $prefix, 0, -1 ) ); }
		$entries = array();
		self::$submitted_rows = array();
		self::$deleted_rows = array();
		self::walk( array( $field['key'] => self::keyed( wp_unslash( $value ), $field ) ), $prefix, '', $parts, $entries, $post_id, $prefix, $prefix, $field );
		return $entries;
	}

	/** Whether storing this leaf puts a new value in a field that must be unique. */
	public static function changes_unique( $entry, $post_id ) {
		return ( $entry['field']['type'] ?? '' ) === 'validated_field' && self::is_unique( $entry['field'] )
			&& self::comparable( $entry['value'] ) !== self::comparable( acf_get_metadata( $post_id, $entry['name'] ) );
	}

	/** Names of the containers around a sub field, with 0 standing for a row number. */
	private static function container_parts( $field ) {
		$parts = array();
		$parent = $field['parent'] ?? 0;
		for ( $depth = 0; $depth < 16 && ( is_numeric( $parent ) ? (int)$parent > 0 : acf_is_field_key( $parent ) ); $depth++ ) {
			$container = acf_get_field( $parent );
			if ( !$container || !in_array( $container['type'], array( 'group', 'repeater', 'flexible_content' ), true ) ) { break; }
			$parts = array_merge( array( $container['_name'] ?? $container['name'] ), $container['type'] === 'group' ? array() : array( 0 ), $parts );
			$parent = $container['parent'] ?? 0;
		}
		return $parts;
	}

	private static function name_shape( $parts ) {
		return '~^' . implode( '_', array_map( static function ( $part ) { return $part === 0 ? '[0-9]+' : preg_quote( $part, '~' ); }, $parts ) ) . '$~D';
	}

	private static function keyed( $value, $field ) {
		if ( !is_array( $value ) ) { return $value; }
		if ( $field['type'] === 'group' ) { return self::keyed_row( $value, $field['sub_fields'] ?? array() ); }
		if ( !in_array( $field['type'], array( 'repeater', 'flexible_content' ), true ) ) { return $value; }
		unset( $value['acfcloneindex'] );
		$layouts = array_column( $field['layouts'] ?? array(), 'sub_fields', 'name' );
		return array_map( static function ( $row ) use ( $field, $layouts ) {
			return is_array( $row ) ? self::keyed_row( $row, $field['type'] === 'repeater' ? $field['sub_fields'] ?? array() : $layouts[$row['acf_fc_layout'] ?? ''] ?? array() ) : $row;
		}, array_values( $value ) );
	}

	private static function keyed_row( $row, $fields ) {
		$out = array();
		foreach ( (array) $fields as $child ) {
			foreach ( array( $child['key'], $child['_name'] ?? $child['name'] ) as $selector ) {
				if ( array_key_exists( $selector, $row ) ) { $out[$child['key']] = self::keyed( $row[$selector], $child ); break; }
			}
		}
		return $out;
	}

	private static function posted_fields(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ACF's save or the REST bridge authorizes the request. Validation must see the original field values.
		return isset( $_POST['acf'] ) ? (array) wp_unslash( $_POST['acf'] ) : array();
	}

	private static function walk( $values, $prefix, $input, $parts, &$entries, $post_id, $previous_prefix, $save_prefix, $known = null ) {
		foreach ( $values as $key => $value ) {
			$field = $known ?: acf_get_field( $key );
			if ( !$field ) {
				continue;
			}
			$local = isset( $field['_name'] ) ? $field['_name'] : $field['name'];
			$name = $prefix . $local;
			$previous_name = $previous_prefix . $local;
			$save_name = $save_prefix . $local;
			$path = $input . '[' . $key . ']';
			$shape = array_merge( $parts, array( $local ) );
			$type = $field['type'];
			if ( $type === 'group' && is_array( $value ) ) {
				self::walk( $value, $name . '_', $path, $shape, $entries, $post_id, $previous_name . '_', $save_name . '_' );
				continue;
			}
			if ( in_array( $type, array( 'repeater', 'flexible_content' ), true ) && is_array( $value ) ) {
				$row_index = 0;
				$row_count = 0;
				foreach ( $value as $row_key => $row_value ) {
					if ( is_array( $row_value ) && $row_key !== 'acfcloneindex' ) {
						$row_count++;
					}
				}
				// Pagination sends original row IDs and only the visible/changed rows.
				$paged = false;
				if ( $type === 'repeater' && !empty( $field['pagination'] ) ) {
					foreach ( $value as $row_key => $row_value ) {
						if ( preg_match( '/^row-[0-9]+$/D', (string) $row_key ) || ( is_array( $row_value ) && ( isset( $row_value['acf_changed'] ) || isset( $row_value['acf_reordered'] ) || isset( $row_value['acf_deleted'] ) ) ) ) {
							$paged = true;
							break;
						}
					}
				}
				if ( !$paged ) {
					self::$submitted_rows['~^' . preg_quote( $name, '~' ) . '_([0-9]+)_~'] = $row_count;
				}
				$old_count = (int) self::previous( $post_id, $previous_name );
				if ( $paged ) {
					self::$row_counts[$previous_name] = $old_count;
				}
				$new_index = $paged ? $old_count : 0;
				$save_rows = $paged ? self::paginated_save_rows( $value, $old_count ) : array();
				foreach ( $value as $row => $children ) {
					if ( !is_array( $children ) || $row === 'acfcloneindex' ) {
						continue;
					}
					$original = preg_match( '/^row-([0-9]+)$/D', (string) $row, $row_match );
					$storage_index = $paged ? ( $original ? (int) $row_match[1] : $new_index++ ) : $row_index;
					if ( $paged && isset( $children['acf_deleted'] ) ) {
						if ( $original ) {
							self::$deleted_rows[] = '~^' . preg_quote( $name . '_' . $storage_index . '_', '~' ) . '~';
						}
						continue;
					}
					$previous_index = $original ? (int) $row_match[1] : $storage_index;
					$save_index = $paged && isset( $save_rows[(string) $row] ) ? $save_rows[(string) $row] : $storage_index;
					self::walk( $children, $name . '_' . $storage_index . '_', $path . '[' . $row . ']', array_merge( $shape, array( 0 ) ), $entries, $post_id, $previous_name . '_' . $previous_index . '_', $save_name . '_' . $save_index . '_' );
					$row_index++;
				}
				continue;
			}
			$entries[$path] = array( 'input' => $path, 'field' => $field, 'name' => $name, 'previous_name' => $previous_name, 'save_name' => $save_name, 'value' => $value, 'parts' => $shape, 'shape' => self::name_shape( $shape ) );
		}
	}

	/** Reproduce ACF's paginated row ordering without writing metadata. */
	private static function paginated_save_rows( $submitted, $old_count ) {
		$rows = array();
		for ( $index = 0; $index < $old_count; $index++ ) {
			$rows[$index] = 'row-' . $index;
		}
		$moved = array();
		$inserted = array();
		$appended = array();
		foreach ( $submitted as $key => $row ) {
			if ( !is_array( $row ) || $key === 'acfcloneindex' ) {
				continue;
			}
			$is_original = preg_match( '/^row-([0-9]+)$/D', (string) $key, $matches );
			if ( $is_original ) {
				$original = (int) $matches[1];
				if ( isset( $row['acf_deleted'] ) ) {
					$rows[$original] = null;
				} elseif ( isset( $row['acf_reordered'] ) ) {
					$moved[(int) $row['acf_reordered']][] = (string) $key;
					unset( $rows[$original] );
				}
			} elseif ( isset( $row['acf_reordered'] ) && (int) $row['acf_reordered'] <= $old_count ) {
				$inserted[(int) $row['acf_reordered']][] = (string) $key;
			} else {
				$appended[] = (string) $key;
			}
		}
		ksort( $moved );
		foreach ( $moved as $target => $values ) {
			array_splice( $rows, $target, 0, $values );
		}
		krsort( $inserted );
		foreach ( $inserted as $target => $values ) {
			array_splice( $rows, $target, 0, $values );
		}
		$rows = array_merge( $rows, $appended );
		$mapping = array();
		$index = 0;
		foreach ( $rows as $key ) {
			if ( $key !== null ) {
				$mapping[$key] = $index++;
			}
		}
		return $mapping;
	}

	/** Find the submitted source for a concrete native save destination. */
	public static function resolve_save_entry( $field, $value, $post_id ) {
		if ( self::saving( $post_id ) ) {
			$entry = self::$save_entries[$field['name'] . "\0" . $field['key']] ?? null;
		} else {
			$entry = null;
			foreach ( self::submitted_entries( null, $post_id ) as $candidate ) {
				if ( $candidate['save_name'] === $field['name'] && $candidate['field']['key'] === $field['key'] ) { $entry = $candidate; break; }
			}
		}
		if ( $entry ) { $entry['previous_value'] = self::previous( $post_id, $entry['previous_name'] ); }
		return $entry;
	}

	private static function atoms( $value ) {
		$out = array();
		$value = array( $value );
		array_walk_recursive( $value, static function ( $item ) use ( &$out ) {
			if ( is_scalar( $item ) && (string)$item !== '' ) { $out[] = (string)$item; }
		} );
		return $out;
	}

	/** Submitted values, each with the input paths that contain it. */
	private static function entry_atoms( $entries ) {
		if ( self::$indexed_entries !== $entries ) {
			self::$indexed_entries = $entries;
			self::$entry_atoms = array();
			foreach ( $entries as $path => $entry ) {
				foreach ( self::atoms( $entry['value'] ) as $atom ) { self::$entry_atoms[$atom][] = $path; }
			}
		}
		return self::$entry_atoms;
	}

	private static function comparable( $value ) {
		if ( is_array( $value ) ) {
			ksort( $value );
			return array_map( array( __CLASS__, 'comparable' ), $value );
		}
		return $value === null || $value === false ? '' : ( is_scalar( $value ) ? (string)$value : $value );
	}

	/** One representation of a native value, whether ACF stored it or its input submitted it. */
	private static function native_value( $value, $native ) {
		$type = $native['type'] ?? 'text';
		if ( $type === 'true_false' ) { return $value ? '1' : '0'; }
		if ( $type === 'link' ) {
			$link = is_array( $value ) ? $value : array( 'url' => $value );
			// ACF stores a link without a URL as empty.
			return empty( $link['url'] ) ? '' : self::comparable( $link + array( 'title' => '', 'target' => '' ) );
		}
		if ( $type === 'google_map' ) {
			$map = is_string( $value ) ? json_decode( $value, true ) : $value;
			return $map && is_array( $map ) ? self::comparable( $map ) : ( $map ? $value : '' );
		}
		$dates = array( 'date_picker' => 'Ymd', 'date_time_picker' => 'Y-m-d H:i:s', 'time_picker' => 'H:i:s' );
		if ( isset( $dates[$type] ) && is_scalar( $value ) && (string)$value !== '' ) {
			// ACF renders these in the stored format, reading other numbers as timestamps.
			$time = is_numeric( $value ) && strlen( (string)$value ) !== 8 ? (int)$value : strtotime( (string)$value );
			return $time === false ? (string)$value : gmdate( $dates[$type], $time );
		}
		if ( in_array( $type, array( 'select', 'checkbox', 'radio', 'button_group', 'relationship', 'post_object', 'page_link', 'user', 'taxonomy', 'image', 'file', 'gallery' ), true ) ) {
			$list = self::atoms( $value );
			// These inputs submit in the order they are displayed, not the order they were stored.
			if ( in_array( $type, array( 'checkbox', 'taxonomy' ), true ) || ( $type === 'select' && empty( $native['ui'] ) ) ) { sort( $list, SORT_STRING ); }
			return $list;
		}
		if ( $value === array() ) { return ''; }
		$value = self::comparable( $value );
		// Browsers submit every line break as CRLF.
		return is_string( $value ) ? str_replace( array( "\r\n", "\r" ), "\n", $value ) : $value;
	}

	/** Whether a read-only input still holds what ACF displayed for the stored value. */
	private static function retains( $value, $previous, $native ) {
		if ( null === $previous && isset( $native['default_value'] ) ) { $previous = $native['default_value']; }
		$submitted = self::native_value( $value, $native );
		$expected = self::native_value( $previous, $native );
		if ( $submitted === $expected ) { return true; }
		if ( !in_array( $native['type'] ?? '', array( 'select', 'radio', 'button_group' ), true ) || !empty( $native['allow_null'] ) || !empty( $native['multiple'] ) || !empty( $native['other_choice'] ) || ( !empty( $native['ui'] ) && !empty( $native['ajax'] ) ) ) { return false; }
		// A required choice without a usable stored value displays its first option.
		$choices = array();
		foreach ( (array)( $native['choices'] ?? array() ) as $key => $choice ) { $choices += is_array( $choice ) ? $choice : array( $key => $choice ); }
		return $choices && !isset( $choices[(string)( $expected[0] ?? '' )] ) && $submitted === array( (string) key( $choices ) );
	}

	/** Keep existing PCRE escapes intact and only escape a chosen delimiter when necessary. */
	private static function regex_pattern( $pattern ) {
		foreach ( array( '~', '#', '%', '!', '/', '@', ';' ) as $delimiter ) {
			if ( strpos( $pattern, $delimiter ) === false ) {
				return $delimiter . $pattern . $delimiter;
			}
		}
		$escaped = '';
		$backslashes = 0;
		for ( $index = 0; $index < strlen( $pattern ); $index++ ) {
			$character = $pattern[$index];
			if ( $character === '~' && $backslashes % 2 === 0 ) {
				$escaped .= '\\';
			}
			$escaped .= $character;
			$backslashes = $character === '\\' ? $backslashes + 1 : 0;
		}
		return '~' . $escaped . '~';
	}

	/**
	 * Apply wrapper rules without replacing an earlier ACF validation failure.
	 *
	 * @param bool|string $valid Existing ACF validation result.
	 * @param mixed $value Submitted native value.
	 * @param array $field Wrapper definition, including validation settings.
	 * @param string $input HTML input path used to resolve the original repeater row.
	 * @param int|string|null $post_id ACF object ID; null uses the current form context.
	 * @return bool|string Original result, true, or a validation error message.
	 */
	public static function validate( $valid, $value, $field, $input, $post_id = null ) {
		if ( true !== $valid ) {
			return $valid;
		}
		$post_id = null === $post_id ? self::context() : ( $post_id === 0 ? 0 : acf_get_valid_post_id( $post_id ) );
		$write = end( self::$writes );
		if ( $write && null !== $write['entries'] && $write['post_id'] === (string) $post_id ) {
			$entries = $write['entries'];
			self::$submitted_rows = $write['rows'];
			self::$deleted_rows = array();
		} else {
			$entries = self::submitted_entries( null, $post_id );
		}
		$entry = $entries[$input] ?? null;
		// ACF validates the request as WordPress slashed it, but stores and displays it without slashes.
		if ( $entry && isset( $entry['raw'] ) && $entry['raw'] === $value ) { $value = $entry['value']; }
		$name = $entry ? $entry['name'] : $field['name'];
		$shape = $entry ? $entry['shape'] : self::name_shape( array( $name ) );
		$previous = self::previous( $post_id, $entry ? $entry['previous_name'] : $name );
		if ( self::is_true( $field['read_only'] ?? false ) && !self::retains( $value, $previous, $field['sub_field'] ?? array() ) ) {
			return __( 'This field is read only.', 'validated-field-for-acf' );
		}
		$status = self::record_status( $post_id );
		if ( in_array( $status, array( 'draft', 'auto-draft', 'pending' ), true ) && !self::is_true( get_option( 'acf_vf_drafts', true ) ) && !self::is_true( $field['drafts'] ?? true ) ) {
			return true;
		}
		if ( $value === '' || $value === null || $value === false || $value === array() ) {
			return true;
		}
		$function = $field['function'] ?? 'none';
		if ( in_array( $function, array( 'none', '' ), true ) && !self::is_unique( $field ) ) {
			return true;
		}
		if ( !self::bounded_value( $value ) ) { return __( 'The value exceeds the validation processing limit.', 'validated-field-for-acf' ); }
		$message = !empty( $field['message'] ) ? $field['message'] : __( 'The value is not valid.', 'validated-field-for-acf' );
		$pattern = str_replace( array( '%%squot%%', '%%dquot%%' ), array( "'", '"' ), isset( $field['pattern'] ) ? $field['pattern'] : '' );
		if ( $function !== 'none' && $function !== '' ) {
			if ( $pattern === '' ) {
				return __( 'This field\'s validation is not properly configured.', 'validated-field-for-acf' );
			}
			if ( $function === 'regex' ) {
				$subject = is_array( $value ) ? implode( ',', self::atoms( $value ) ) : (string)$value;
				if ( strlen( $pattern ) > 4096 || strlen( $subject ) > 65536 ) { return __( 'The value exceeds the validation processing limit.', 'validated-field-for-acf' ); }
				$backtrack = ini_get( 'pcre.backtrack_limit' ); $recursion = ini_get( 'pcre.recursion_limit' );
				try {
					// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Bound both PCRE limits for this validation only.
					if ( ini_set( 'pcre.backtrack_limit', (string)min( (int)$backtrack, 100000 ) ) === false || ini_set( 'pcre.recursion_limit', (string)min( (int)$recursion, 1000 ) ) === false ) { return __( 'Regex validation could not be bounded.', 'validated-field-for-acf' ); }
					$matched = @preg_match( self::regex_pattern( $pattern ), $subject );
				} finally {
					// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Restore both original PCRE limits.
					ini_set( 'pcre.backtrack_limit', $backtrack ); ini_set( 'pcre.recursion_limit', $recursion );
				}
				if ( 1 !== $matched ) {
					return $message;
				}
			} elseif ( $function === 'php' ) {
				if ( !self::php_approved( $field ) ) { return __( 'PHP validation requires approval by a code administrator.', 'validated-field-for-acf' ); }
				$inputs = array();
				// Keep the legacy top-level aggregate entries alongside resolved leaves.
				$submitted = self::posted_fields();
				foreach ( $submitted as $key => $submitted_value ) {
					$input_field = acf_get_field( $key );
					if ( !$input_field ) {
						continue;
					}
					$input_name = $input_field['name'];
					$prev = self::previous( $post_id, $input_name );
					$inputs[$input_name] = array( 'field' => $input_field, 'value' => $submitted_value, 'prev_value' => $prev, 'prev_val' => $prev );
				}
				foreach ( $entries as $item ) {
					$prev = self::previous( $post_id, $item['previous_name'] );
					$inputs[$item['name']] = array( 'field' => $item['field'], 'value' => $item['value'], 'prev_value' => $prev, 'prev_val' => $prev );
				}
				try {
					$run = static function ( $code, $value, $prev_value, $inputs, $post_id, $post_type, $this_key, $name, &$message ) {
						// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Runs only site-signed code approved by a code administrator or code explicitly trusted by a local PHP filter.
						return eval( $code . "\n;return true;" );
					};
					$result = $run( $pattern, $value, $previous, $inputs, $post_id, self::record_type( $post_id ), $name, $name, $message );
					if ( is_string( $result ) ) {
						return $result !== '' ? $result : $message;
					}
					if ( !$result ) {
						return $message;
					}
				} catch ( Throwable $error ) {
					return __( 'PHP validation could not be completed.', 'validated-field-for-acf' );
				}
			}
		}
		if ( !self::is_unique( $field ) ) {
			return true;
		}
		$scope = $field['unique'];
		if ( in_array( $scope, array( 'global', 'post_type', 'post_key' ), true )
			&& !current_user_can( 'manage_options' )
			&& !current_user_can( 'edit_plugins' )
			&& !current_user_can( 'install_plugins' )
			&& !self::is_true( $field['unique_allow_non_admin'] ?? false )
			&& !self::unattended_write()
			&& !apply_filters( 'acf_vf/allow_cross_record_unique', false, $field, $post_id ) ) {
			return __( 'Cross-record uniqueness is unavailable for this operation.', 'validated-field-for-acf' );
		}
		$duplicate = __( 'This value must be unique.', 'validated-field-for-acf' );
		$key_scope = in_array( $scope, array( 'post_key', 'this_post_key' ), true );
		$atoms = self::atoms( $value );
		if ( count( $atoms ) !== count( array_unique( $atoms ) ) ) {
			return $duplicate;
		}
		$submitted = self::entry_atoms( $entries );
		foreach ( $atoms as $atom ) {
			foreach ( $submitted[$atom] ?? array() as $path ) {
				if ( $path !== $input && ( !$key_scope || $entries[$path]['shape'] === $shape ) ) { return $duplicate; }
			}
		}
		$stored = self::stored_duplicate( $atoms, $post_id, $name, $entry ? $entry['parts'] : array( $name ), $scope, $field, $entries );
		if ( $stored === null ) { return __( 'Uniqueness validation exceeds the processing limit. Narrow the scope.', 'validated-field-for-acf' ); }
		return $stored ? $duplicate : true;
	}

	/** Scheduled tasks and WP-CLI commands without a user only write values their own code supplied. */
	private static function unattended_write() {
		return self::$writes && !get_current_user_id() && ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) );
	}

	/** ACF decodes the placeholder for a post its form has yet to create as an option name. */
	private static function target( $post_id ) {
		return $post_id === 'new_post' ? array( 'type' => 'post', 'id' => 0 ) : acf_decode_post_id( $post_id );
	}

	/** Settings of the post a front-end form will create, read from the form ACF registered or encrypted. */
	private static function new_post() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ACF verifies the form's nonce; only its registered ID or encrypted settings are accepted here.
		$submitted = isset( $_POST['_acf_form'] ) && is_string( $_POST['_acf_form'] ) ? wp_unslash( $_POST['_acf_form'] ) : '';
		if ( $submitted === '' ) { return array(); }
		$form = acf()->form_front->get_form( $submitted ) ?: json_decode( (string) ( acf_decrypt( $submitted, 'form_primary' ) ?: acf_decrypt( $submitted ) ), true );
		if ( !is_array( $form ) || ( $form['post_id'] ?? '' ) !== 'new_post' ) { return array(); }
		return array_replace( array( 'post_type' => 'post', 'post_status' => 'draft' ), array_filter( (array) ( $form['new_post'] ?? array() ), 'is_string' ) );
	}

	private static function record_type( $post_id ) {
		if ( $post_id === 'new_post' ) { return self::new_post()['post_type'] ?? null; }
		// WordPress reads an empty ID as the global post.
		return ( $post_id ? get_post_type( $post_id ) : false ) ?: acf_get_form_data( 'post_type' );
	}

	/** Status that decides whether draft settings apply. A request may ask for more validation, never less. */
	private static function record_status( $post_id ) {
		if ( $post_id === 'new_post' ) { return self::new_post()['post_status'] ?? 'publish'; }
		$stored = $post_id ? get_post_status( $post_id ) : false;
		if ( self::saving( $post_id ) ) { return $stored; }
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- ACF validates the request; these fields only state the intended status.
		$posted = isset( $_POST['post_status'] ) && is_scalar( $_POST['post_status'] ) ? sanitize_key( wp_unslash( $_POST['post_status'] ) ) : '';
		if ( isset( $_POST['publish'] ) ) { $posted = 'publish'; }
		// The block editor omits the status, and ACF only validates there when the post is about to be published.
		elseif ( $posted === '' && isset( $_POST['_acf_screen'] ) && $_POST['_acf_screen'] === 'post' && current_user_can( 'publish_post', $post_id ) ) { $posted = 'publish'; }
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$server_id = acf_get_form_data( 'vf_post_id' );
		if ( $stored && $server_id !== false && $server_id !== null && (string) $server_id === (string) $post_id && !acf_get_form_data( 'vf_rest_validation' ) ) {
			return in_array( $stored, array( 'draft', 'auto-draft', 'pending' ), true ) && $posted !== '' ? $posted : $stored;
		}
		return $posted ?: $stored;
	}

	/**
	 * Other language versions of a post, which may share its identifiers. A new translation is linked only
	 * after ACF saves it, so versions named in Polylang's own form count when Polylang would link them.
	 */
	private static function translations( $id ) {
		if ( (int)$id < 1 || !function_exists( 'pll_get_post_translations' ) ) { return array(); }
		$linked = (array) pll_get_post_translations( (int)$id );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Polylang's nonce is verified before its fields are used.
		if ( isset( $_POST['post_tr_lang'], $_POST['post_ID'], $_POST['_pll_nonce'] ) && is_array( $_POST['post_tr_lang'] ) && is_string( $_POST['_pll_nonce'] ) && is_scalar( $_POST['post_ID'] ) && (int) $_POST['post_ID'] === (int)$id
			&& wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_pll_nonce'] ) ), 'pll_language' ) ) {
			foreach ( array_map( 'absint', array_filter( $_POST['post_tr_lang'], 'is_scalar' ) ) as $language => $other ) {
				if ( $other && !isset( $linked[$language] ) && pll_get_post_language( $other ) === $language && $language !== pll_get_post_language( (int)$id ) && current_user_can( 'edit_post', $other ) ) { $linked[$language] = $other; }
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return array_filter( array_unique( array_map( 'absint', $linked ) ), static function ( $other ) use ( $id ) {
			return $other && $other !== (int)$id && get_post_type( $other ) === get_post_type( $id );
		} );
	}

	/** Post scopes use post statuses; user scopes stay in usermeta and options stay in their named namespace. */
	private static function stored_duplicate( $atoms, $post_id, $name, $parts, $scope, $field, $entries ) {
		global $wpdb;
		$decoded = self::target( $post_id );
		$kind = $decoded['type'];
		$id = $decoded['id'];
		$key_scope = in_array( $scope, array( 'post_key', 'this_post_key' ), true );
		$this_only = in_array( $scope, array( 'this_post', 'this_post_key' ), true );
		$args = array();
		$where = array();
		if ( $kind === 'post' ) {
			$table = $wpdb->postmeta;
			$pk = 'meta_id';
			$owner = 'post_id';
			$key = 'meta_key';
			$val = 'meta_value';
			if ( !$this_only ) {
				$statuses = array_values( array_filter( (array)( $field['unique_statuses'] ?? array( 'publish', 'future' ) ), 'is_string' ) );
				if ( !$statuses ) {
					return false;
				}
				$record = 'p.post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
				$args = $statuses;
				if ( in_array( $scope, array( 'post_type', 'post_key' ), true ) ) {
					$post_type = self::record_type( $post_id );
					// While a new record's type is unknown, every type is searched rather than none.
					if ( is_string( $post_type ) && $post_type !== '' ) {
						$record .= ' AND p.post_type=%s';
						$args[] = $post_type;
					}
				}
				// Not a join: MySQL would read the posts first and sort every value again for each page.
				$where[] = "(SELECT 1 FROM {$wpdb->posts} p WHERE p.ID=m.post_id AND $record)=1";
				$siblings = self::translations( $id );
				if ( $siblings ) {
					$where[] = 'm.post_id NOT IN (' . implode( ',', array_fill( 0, count( $siblings ), '%d' ) ) . ')';
					$args = array_merge( $args, array_values( $siblings ) );
				}
			}
		} elseif ( $kind === 'user' ) {
			$table = $wpdb->usermeta;
			$pk = 'umeta_id';
			$owner = 'user_id';
			$key = 'meta_key';
			$val = 'meta_value';
		} elseif ( $kind === 'option' ) {
			$table = $wpdb->options;
			$pk = 'option_id';
			$owner = null;
			$key = 'option_name';
			$val = 'option_value';
		} elseif ( $kind === 'term' ) {
			$table = $wpdb->termmeta;
			$pk = 'meta_id';
			$owner = 'term_id';
			$key = 'meta_key';
			$val = 'meta_value';
			if ( in_array( $scope, array( 'post_type', 'post_key' ), true ) ) {
				$taxonomy = self::record_taxonomy( (int)$id );
				if ( $taxonomy !== null ) {
					$where[] = "(SELECT 1 FROM {$wpdb->term_taxonomy} tt WHERE tt.term_id=m.term_id AND tt.taxonomy=%s)=1";
					$args[] = $taxonomy;
				}
			}
		} elseif ( $kind === 'comment' ) {
			$table = $wpdb->commentmeta;
			$pk = 'meta_id';
			$owner = 'comment_id';
			$key = 'meta_key';
			$val = 'meta_value';
		} else {
			// An unsupported storage identity cannot be proven unique.
			return null;
		}
		if ( $this_only && $owner ) {
			$where[] = "m.$owner=%s";
			$args[] = $id;
		}
		$prefix = $kind === 'option' ? $id . '_' : '';
		if ( $key_scope ) {
			$pattern = implode( '_', array_map( static function ( $part ) use ( $wpdb ) { return $part === 0 ? '%' : $wpdb->esc_like( $part ); }, $parts ) );
			$exact = !in_array( 0, $parts, true );
			$where[] = "m.$key " . ( $exact ? '=' : 'LIKE' ) . ' %s';
			$args[] = $exact ? $prefix . $name : $wpdb->esc_like( $prefix ) . $pattern;
		} elseif ( $prefix !== '' ) {
			$where[] = "m.$key LIKE %s";
			$args[] = $wpdb->esc_like( $prefix ) . '%';
		} else {
			// ACF's field references and other private metadata are never field values.
			$where[] = "m.$key NOT LIKE %s";
			$args[] = $wpdb->esc_like( '_' ) . '%';
		}
		$sql = "SELECT m.$pk AS cursor_id," . ( $owner ? "m.$owner" : "0" ) . " AS owner_id,m.$key AS meta_name,m.$val AS meta_stored FROM $table m WHERE " . implode( ' AND ', $where ) . " AND m.$pk>%d ORDER BY m.$pk LIMIT 250";
		$matches = self::stored_matches( $sql, $args, $atoms, $entries, $owner ? (string)$id : null, $prefix );
		if ( $matches === null ) { return null; }
		$shape = self::name_shape( $parts );
		$replaced = null;
		foreach ( $atoms as $atom ) {
			foreach ( $matches[$atom] ?? array() as list( $meta, $own ) ) {
				if ( $key_scope && !preg_match( $shape, $meta ) ) { continue; }
				if ( $own ) {
					$replaced = $replaced ?? self::replaced_values( $post_id, $name, $entries );
					if ( isset( $replaced['names'][$meta] ) || self::is_removed( $meta, $replaced['rows'] ) ) { continue; }
				}
				return true;
			}
		}
		return false;
	}

	/** Own values this submission overwrites, including fields a REST request has yet to write. */
	private static function replaced_values( $post_id, $name, $entries ) {
		$rows = self::$submitted_rows;
		$request = end( self::$requests );
		if ( $request && $request['post_id'] === (string) $post_id ) {
			$entries = array_merge( $entries, array_values( $request['entries'] ) );
			$rows += $request['rows'];
		}
		return array( 'names' => array( $name => true ) + array_column( $entries, 'input', 'name' ), 'rows' => $rows );
	}

	private static function is_removed( $meta, $rows ) {
		foreach ( $rows as $pattern => $count ) {
			if ( preg_match( $pattern, $meta, $matches ) && (int)$matches[1] >= $count ) { return true; }
		}
		foreach ( self::$deleted_rows as $pattern ) {
			if ( preg_match( $pattern, $meta ) ) { return true; }
		}
		return false;
	}

	/** Taxonomy of a term, or of the one an Add Term form or REST request is about to create. */
	private static function record_taxonomy( $id ) {
		$term = $id > 0 ? get_term( $id ) : null;
		if ( $term instanceof WP_Term ) { return $term->taxonomy; }
		$taxonomy = acf_get_form_data( 'taxonomy' );
		if ( !$taxonomy ) {
			$source = acf_get_form_data( 'vf_rest_validation' ) ? 'post_type' : 'taxonomy';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress authorizes the term request; an unregistered name is refused.
			$taxonomy = isset( $_POST[$source] ) && is_string( $_POST[$source] ) ? sanitize_key( wp_unslash( $_POST[$source] ) ) : '';
		}
		return is_string( $taxonomy ) && taxonomy_exists( $taxonomy ) ? $taxonomy : null;
	}

	/**
	 * Find stored fields that share a value with the submission, as value => list of (field name, own record).
	 *
	 * Reads bounded metadata pages rather than searching serialized values with leading-wildcard SQL
	 * predicates. Null means the scan was incomplete, which is never treated as unique.
	 */
	private static function stored_matches( $sql, $args, $atoms, $entries, $id, $prefix ) {
		global $wpdb;
		$wanted = array_fill_keys( $atoms, true );
		$key = null;
		if ( self::$unique_scans !== null ) {
			$key = md5( serialize( array( $sql, $args, $id ) ) );
			$known = self::$unique_scans[$key] ?? null;
			if ( $known && !array_diff_key( $wanted, $known['wanted'] ) ) { return $known['matches']; }
			// One read answers every field of this pass that uses the same scope.
			$wanted += self::entry_atoms( $entries );
		} else {
			self::$unique_work = 0;
		}
		$matches = array();
		$last = 0;
		do {
			if ( self::$unique_work >= self::UNIQUE_ROW_LIMIT ) { return null; }
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Table and column names are fixed per metadata type; values and the cursor are prepared.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $last ) ) ) );
			if ( $wpdb->last_error ) { return null; }
			self::$unique_work += count( $rows );
			foreach ( $rows as $row ) {
				$last = (int)$row->cursor_id;
				$meta = substr( $row->meta_name, strlen( $prefix ) );
				if ( $meta === '' || $meta[0] === '_' ) { continue; }
				foreach ( array_unique( self::atoms( maybe_unserialize( $row->meta_stored ) ) ) as $atom ) {
					if ( isset( $wanted[$atom] ) ) { $matches[$atom][] = array( $meta, $id === null || (string)$row->owner_id === $id ); }
				}
			}
		} while ( count( $rows ) === 250 );
		if ( $key !== null ) { self::$unique_scans[$key] = array( 'wanted' => $wanted, 'matches' => $matches ); }
		return $matches;
	}
}
