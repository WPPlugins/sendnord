<?php
/**
 * Forms built with other form plugins → Sendnord: Contact Form 7, WPForms,
 * Elementor Pro forms, Gravity Forms and Ninja Forms.
 *
 * For each form the site owner chooses a Sendnord form to sign people up
 * through (its list, double opt-in and consent text apply), which fields hold
 * the email, name and so on, and where consent comes from:
 *
 *   - a checkbox in the form with one choice (or the form plugin's own consent
 *     field), chosen by the owner: only submissions with it ticked are sent
 *   - the whole form: the owner confirms that the form is a signup form that
 *     says people will get email; recorded with who confirmed it and when
 *
 * Nothing else is ever sent: a contact form without consent stays a contact
 * form. Submissions go in the background with the visitor's IP address,
 * browser and page as proof of consent.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Bridges {
	const OPTION    = 'sendnord_bridges';
	const ELEMENTOR = 'sendnord_elementor_forms';
	const TARGETS   = array( 'name', 'first_name', 'last_name', 'phone', 'company', 'job_title', 'city', 'country' );
	const MAX_SEEN  = 100;

	/** Field types that can hold consent. A list of several choices can't: ticking one of them isn't a yes to email. */
	const CONSENT_TYPES = array( 'consent', 'checkbox' );

	public static function init() {
		if ( ! Sendnord_Settings::connected() ) {
			return;
		}
		add_action( 'wpcf7_mail_sent', array( __CLASS__, 'on_cf7' ) );
		add_action( 'wpforms_process_complete', array( __CLASS__, 'on_wpforms' ), 10, 4 );
		add_action( 'elementor_pro/forms/new_record', array( __CLASS__, 'on_elementor' ), 10, 2 );
		add_action( 'gform_after_submission', array( __CLASS__, 'on_gravity' ), 10, 2 );
		add_action( 'ninja_forms_after_submission', array( __CLASS__, 'on_ninja' ) );
	}

	// ── settings ─────────────────────────────────────────────────────────────

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function save( $key, $bridge ) {
		$all = self::all();
		if ( null === $bridge ) {
			unset( $all[ $key ] );
		} else {
			$all[ $key ] = $bridge;
		}
		update_option( self::OPTION, $all, false );
	}

	public static function any_active() {
		foreach ( self::all() as $bridge ) {
			if ( is_array( $bridge ) && ! empty( $bridge['form'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** The fields of a form that can hold consent. */
	public static function consent_fields( array $fields ) {
		return array_filter(
			$fields,
			static function ( $f ) {
				return in_array( $f[1], self::CONSENT_TYPES, true );
			}
		);
	}

	/** Whether the consent checkbox a form was set up with is still there (forms get edited). */
	public static function consent_ok( array $bridge, array $fields ) {
		if ( 'form' === $bridge['consent'] ) {
			return ! empty( $bridge['attested_at'] );
		}
		return ! empty( $bridge['consent_field'] ) && isset( self::consent_fields( $fields )[ $bridge['consent_field'] ] );
	}

	public static function valid_key( $key ) {
		return (bool) preg_match( '/^(cf7|wpforms|elementor|gravity|ninja):[A-Za-z0-9_-]{1,64}$/', (string) $key );
	}

	/**
	 * A bridge from the settings screen's input. Consent from the whole form
	 * needs the confirmation box, recorded with the admin and the time.
	 *
	 * @return array|null null when sending is off
	 */
	public static function from_input( array $input, array $fields, $previous = null ) {
		$form = isset( $input['form'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $input['form'] ) : '';
		if ( '' === $form ) {
			return null;
		}
		$pick = static function ( $name, $from = null ) use ( $input, $fields ) {
			$from  = null === $from ? $fields : $from;
			$value = isset( $input[ $name ] ) ? (string) $input[ $name ] : '';
			return isset( $from[ $value ] ) ? $value : '';
		};
		$bridge = array(
			'form'          => $form,
			'email'         => $pick( 'email' ),
			'consent'       => isset( $input['consent'] ) && 'form' === $input['consent'] ? 'form' : 'field',
			'consent_field' => $pick( 'consent_field', self::consent_fields( $fields ) ),
			'map'           => array(),
		);
		foreach ( self::TARGETS as $target ) {
			$source = $pick( 'map_' . $target );
			if ( '' !== $source ) {
				$bridge['map'][ $target ] = $source;
			}
		}
		if ( 'form' === $bridge['consent'] ) {
			if ( empty( $input['attest'] ) ) {
				return array( 'error' => 'attest' );
			}
			$same = is_array( $previous ) && 'form' === ( isset( $previous['consent'] ) ? $previous['consent'] : '' ) && ! empty( $previous['attested_at'] );
			$bridge['attested_by'] = $same ? (int) $previous['attested_by'] : get_current_user_id();
			$bridge['attested_at'] = $same ? (int) $previous['attested_at'] : time();
		} elseif ( '' === $bridge['consent_field'] ) {
			return array( 'error' => 'consent_field' );
		}
		return $bridge;
	}

	// ── the forms on this site ───────────────────────────────────────────────

	/** Installed form plugins: slug => name. */
	public static function plugins() {
		$out = array();
		if ( class_exists( 'WPCF7_ContactForm' ) ) {
			$out['cf7'] = 'Contact Form 7';
		}
		if ( function_exists( 'wpforms' ) ) {
			$out['wpforms'] = 'WPForms';
		}
		if ( class_exists( '\ElementorPro\Plugin' ) ) {
			$out['elementor'] = 'Elementor';
		}
		if ( class_exists( 'GFAPI' ) ) {
			$out['gravity'] = 'Gravity Forms';
		}
		if ( function_exists( 'Ninja_Forms' ) ) {
			$out['ninja'] = 'Ninja Forms';
		}
		return $out;
	}

	/**
	 * Every form of the installed plugins: key => [plugin, title, fields].
	 * fields: field key => [label, type] with type one of email, consent (a
	 * consent field), checkbox (one choice), choices (a checkbox list), name,
	 * first_name, last_name, phone, text.
	 */
	public static function forms() {
		$out     = array();
		$plugins = self::plugins();
		try {
			if ( isset( $plugins['cf7'] ) ) {
				foreach ( WPCF7_ContactForm::find( array( 'posts_per_page' => 200 ) ) as $form ) {
					$out[ 'cf7:' . $form->id() ] = array( 'cf7', $form->title(), self::fields_cf7( $form ) );
				}
			}
			if ( isset( $plugins['wpforms'] ) ) {
				$forms = wpforms()->form->get( '', array( 'posts_per_page' => 200 ) );
				foreach ( is_array( $forms ) ? $forms : array() as $post ) {
					$out[ 'wpforms:' . $post->ID ] = array( 'wpforms', $post->post_title, self::fields_wpforms( json_decode( (string) $post->post_content, true ) ) );
				}
			}
			if ( isset( $plugins['gravity'] ) ) {
				foreach ( GFAPI::get_forms() as $form ) {
					$out[ 'gravity:' . $form['id'] ] = array( 'gravity', $form['title'], self::fields_gravity( $form ) );
				}
			}
			if ( isset( $plugins['ninja'] ) ) {
				foreach ( Ninja_Forms()->form()->get_forms() as $form ) {
					$out[ 'ninja:' . $form->get_id() ] = array( 'ninja', (string) $form->get_setting( 'title' ), self::fields_ninja( $form->get_id() ) );
				}
			}
		} catch ( \Throwable $e ) {
			Sendnord_Settings::record_error( 'form plugins', __( 'Could not list the forms of a form plugin.', 'sendnord' ) );
		}
		if ( isset( $plugins['elementor'] ) ) {
			// Elementor forms live inside pages: each appears after its first submission.
			$seen = get_option( self::ELEMENTOR, array() );
			foreach ( is_array( $seen ) ? $seen : array() as $id => $form ) {
				$out[ 'elementor:' . $id ] = array( 'elementor', $form['title'], $form['fields'] );
			}
		}
		return $out;
	}

	/** A checkbox field by its choices (a list, or how many): only a single one can hold consent. */
	private static function type_checkbox( $choices ) {
		return 1 === ( is_array( $choices ) ? count( $choices ) : (int) $choices ) ? 'checkbox' : 'choices';
	}

	private static function fields_cf7( $form ) {
		$map    = array(
			'email'      => 'email',
			'acceptance' => 'consent',
			'tel'        => 'phone',
		);
		$fields = array();
		foreach ( $form->scan_form_tags() as $tag ) {
			$name = (string) $tag->name;
			if ( '' === $name ) {
				continue;
			}
			$base = (string) $tag->basetype;
			$type = isset( $map[ $base ] ) ? $map[ $base ] : 'text';
			if ( 'acceptance' === $base && $tag->has_option( 'invert' ) ) {
				$type = 'text'; // Ticking an inverted box means no.
			} elseif ( 'checkbox' === $base ) {
				// "data:" adds choices from elsewhere, "free_text" one people write themselves.
				$type = $tag->has_option( 'data' ) || $tag->has_option( 'free_text' ) ? 'choices' : self::type_checkbox( $tag->values );
			}
			$fields[ $name ] = array( $name, $type );
		}
		return $fields;
	}

	/** @param array|null $data a WPForms form's settings */
	private static function fields_wpforms( $data ) {
		$map    = array(
			'email'         => 'email',
			'gdpr-checkbox' => 'consent',
			'name'          => 'name',
			'phone'         => 'phone',
		);
		$fields = array();
		foreach ( isset( $data['fields'] ) && is_array( $data['fields'] ) ? $data['fields'] : array() as $f ) {
			if ( ! isset( $f['id'] ) ) {
				continue;
			}
			$base = isset( $f['type'] ) ? (string) $f['type'] : '';
			$type = isset( $map[ $base ] ) ? $map[ $base ] : 'text';
			if ( 'checkbox' === $base ) {
				// Dynamic choices are the site's posts or terms.
				$type = ! empty( $f['dynamic_choices'] ) ? 'choices' : self::type_checkbox( isset( $f['choices'] ) ? $f['choices'] : 0 );
			}
			$fields[ (string) $f['id'] ] = array( isset( $f['label'] ) ? (string) $f['label'] : (string) $f['id'], $type );
		}
		return $fields;
	}

	private static function fields_ninja( $form_id ) {
		$map    = array(
			'email'     => 'email',
			'checkbox'  => 'checkbox', // Always a single box; lists are listcheckbox.
			'firstname' => 'first_name',
			'lastname'  => 'last_name',
			'phone'     => 'phone',
		);
		$fields = array();
		foreach ( Ninja_Forms()->form( $form_id )->get_fields() as $field ) {
			$key = (string) $field->get_setting( 'key' );
			if ( '' === $key ) {
				continue;
			}
			$base           = (string) $field->get_setting( 'type' );
			$type           = isset( $map[ $base ] ) ? $map[ $base ] : 'text';
			$fields[ $key ] = array( (string) $field->get_setting( 'label' ), 'listcheckbox' === $base ? self::type_checkbox( $field->get_setting( 'options' ) ) : $type );
		}
		return $fields;
	}

	/** The fields of a submitted Elementor form; the number of choices is in the form's settings. */
	private static function fields_elementor( $record ) {
		$map     = array(
			'email'      => 'email',
			'acceptance' => 'consent',
			'tel'        => 'phone',
		);
		$choices = array();
		foreach ( (array) $record->get_form_settings( 'form_fields' ) as $f ) {
			if ( is_array( $f ) && isset( $f['custom_id'], $f['field_options'] ) ) {
				$choices[ (string) $f['custom_id'] ] = count( array_filter( array_map( 'trim', explode( "\n", (string) $f['field_options'] ) ), 'strlen' ) );
			}
		}
		$fields = array();
		foreach ( (array) $record->get( 'fields' ) as $key => $field ) {
			$key  = (string) $key;
			$base = isset( $field['type'] ) ? (string) $field['type'] : '';
			$type = isset( $map[ $base ] ) ? $map[ $base ] : 'text';
			if ( 'checkbox' === $base ) {
				$type = self::type_checkbox( isset( $choices[ $key ] ) ? $choices[ $key ] : 0 );
			}
			$fields[ $key ] = array( isset( $field['title'] ) && '' !== $field['title'] ? (string) $field['title'] : $key, $type );
		}
		return $fields;
	}

	/** Gravity Forms: the name field splits into first / last inputs. */
	private static function fields_gravity( $form ) {
		$fields = array();
		foreach ( isset( $form['fields'] ) ? $form['fields'] : array() as $field ) {
			$type  = isset( $field->type ) ? (string) $field->type : '';
			$label = isset( $field->label ) ? (string) $field->label : (string) $field->id;
			if ( 'name' === $type ) {
				$fields[ $field->id . '.3' ] = array( $label . ' (first)', 'first_name' );
				$fields[ $field->id . '.6' ] = array( $label . ' (last)', 'last_name' );
				continue;
			}
			$map = array(
				'email'   => 'email',
				'consent' => 'consent',
				'phone'   => 'phone',
			);
			$fields[ (string) $field->id ] = array(
				$label,
				'checkbox' === $type ? self::type_checkbox( isset( $field->choices ) ? $field->choices : 0 ) : ( isset( $map[ $type ] ) ? $map[ $type ] : 'text' ),
			);
		}
		return $fields;
	}

	/**
	 * First field of a type: the default choice on the settings screen. Never
	 * for the consent checkbox: it may be about terms or anything else, so the
	 * site owner always chooses it.
	 */
	public static function guess( array $fields, $target ) {
		$types = array(
			'email'      => array( 'email' ),
			'name'       => array( 'name' ),
			'first_name' => array( 'first_name' ),
			'last_name'  => array( 'last_name' ),
			'phone'      => array( 'phone' ),
		);
		foreach ( isset( $types[ $target ] ) ? $types[ $target ] : array() as $type ) {
			foreach ( $fields as $key => $f ) {
				if ( $type === $f[1] ) {
					return (string) $key;
				}
			}
		}
		$words = array(
			'company'   => '/company|organi[sz]ation|f[oö]retag/i',
			'job_title' => '/job|title|role|befattning|titel/i',
			'city'      => '/city|town|ort|stad/i',
			'country'   => '/country|land/i',
			'name'      => '/^(your[- _]?)?name$|^namn$/i',
		);
		if ( isset( $words[ $target ] ) ) {
			foreach ( $fields as $key => $f ) {
				if ( 'text' === $f[1] && ( preg_match( $words[ $target ], (string) $f[0] ) || preg_match( $words[ $target ], (string) $key ) ) ) {
					return (string) $key;
				}
			}
		}
		return '';
	}

	// ── submissions ──────────────────────────────────────────────────────────

	public static function on_cf7( $contact_form ) {
		if ( ! class_exists( 'WPCF7_Submission' ) ) {
			return;
		}
		$submission = WPCF7_Submission::get_instance();
		if ( ! $submission ) {
			return;
		}
		self::submit( 'cf7:' . $contact_form->id(), (array) $submission->get_posted_data(), self::fields_cf7( $contact_form ) );
	}

	public static function on_wpforms( $fields, $entry, $form_data, $entry_id = 0 ) {
		$values = array();
		foreach ( (array) $fields as $id => $field ) {
			$values[ (string) $id ] = isset( $field['value'] ) ? $field['value'] : '';
		}
		self::submit( 'wpforms:' . ( isset( $form_data['id'] ) ? (int) $form_data['id'] : 0 ), $values, self::fields_wpforms( $form_data ) );
	}

	public static function on_elementor( $record, $handler = null ) {
		$id     = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $record->get_form_settings( 'id' ) );
		if ( '' === $id ) {
			return;
		}
		$fields = self::fields_elementor( $record );
		$values = array();
		foreach ( (array) $record->get( 'fields' ) as $key => $field ) {
			$values[ (string) $key ] = isset( $field['raw_value'] ) ? $field['raw_value'] : ( isset( $field['value'] ) ? $field['value'] : '' );
		}
		self::seen_elementor( $id, (string) $record->get_form_settings( 'form_name' ), $fields );
		self::submit( 'elementor:' . $id, $values, $fields );
	}

	/** Remember an Elementor form (and its current fields) for the settings screen. */
	public static function seen_elementor( $id, $title, array $fields ) {
		$seen = get_option( self::ELEMENTOR, array() );
		$seen = is_array( $seen ) ? $seen : array();
		$new  = array(
			'title'  => '' !== $title ? sanitize_text_field( $title ) : $id,
			'fields' => $fields,
			'at'     => isset( $seen[ $id ]['at'] ) && $seen[ $id ]['fields'] === $fields ? $seen[ $id ]['at'] : time(),
		);
		if ( isset( $seen[ $id ] ) && $seen[ $id ]['title'] === $new['title'] && $seen[ $id ]['fields'] === $fields && $seen[ $id ]['at'] > time() - DAY_IN_SECONDS ) {
			return; // Nothing new: no write on every submission.
		}
		$new['at']   = time();
		$seen[ $id ] = $new;
		if ( count( $seen ) > self::MAX_SEEN ) {
			uasort(
				$seen,
				static function ( $a, $b ) {
					return $b['at'] - $a['at'];
				}
			);
			$seen = array_slice( $seen, 0, self::MAX_SEEN, true );
		}
		update_option( self::ELEMENTOR, $seen, false );
	}

	/** Forget Elementor forms not submitted for 180 days and not set up. */
	public static function prune() {
		$seen = get_option( self::ELEMENTOR, array() );
		if ( ! is_array( $seen ) || ! $seen ) {
			return;
		}
		$keep = array();
		foreach ( $seen as $id => $form ) {
			if ( self::get( 'elementor:' . $id ) || (int) $form['at'] > time() - 180 * DAY_IN_SECONDS ) {
				$keep[ $id ] = $form;
			}
		}
		if ( count( $keep ) !== count( $seen ) ) {
			update_option( self::ELEMENTOR, $keep, false );
		}
	}

	public static function on_gravity( $entry, $form ) {
		if ( isset( $entry['status'] ) && 'spam' === $entry['status'] ) {
			return;
		}
		$values = array();
		foreach ( isset( $form['fields'] ) ? $form['fields'] : array() as $field ) {
			$type = isset( $field->type ) ? (string) $field->type : '';
			if ( 'name' === $type ) {
				$values[ $field->id . '.3' ] = isset( $entry[ $field->id . '.3' ] ) ? $entry[ $field->id . '.3' ] : '';
				$values[ $field->id . '.6' ] = isset( $entry[ $field->id . '.6' ] ) ? $entry[ $field->id . '.6' ] : '';
			} elseif ( 'checkbox' === $type || 'consent' === $type ) {
				// Each choice is its own input (id.1, id.2, ...).
				$ticked = array();
				foreach ( $entry as $k => $v ) {
					if ( 0 === strpos( (string) $k, $field->id . '.' ) && '' !== (string) $v ) {
						$ticked[] = (string) $v;
					}
				}
				$values[ (string) $field->id ] = 'consent' === $type
					? ( isset( $entry[ $field->id . '.1' ] ) ? (string) $entry[ $field->id . '.1' ] : '' )
					: $ticked;
			} else {
				$values[ (string) $field->id ] = isset( $entry[ (string) $field->id ] ) ? $entry[ (string) $field->id ] : '';
			}
		}
		self::submit( 'gravity:' . ( isset( $form['id'] ) ? (int) $form['id'] : 0 ), $values, self::fields_gravity( $form ) );
	}

	public static function on_ninja( $form_data ) {
		$form_id = isset( $form_data['form_id'] ) ? (int) $form_data['form_id'] : 0;
		if ( ! self::get( 'ninja:' . $form_id ) ) {
			return;
		}
		$values = array();
		foreach ( isset( $form_data['fields'] ) ? (array) $form_data['fields'] : array() as $field ) {
			if ( isset( $field['key'] ) ) {
				$values[ (string) $field['key'] ] = isset( $field['value'] ) ? $field['value'] : '';
			}
		}
		self::submit( 'ninja:' . $form_id, $values, self::fields_ninja( $form_id ) );
	}

	/** A ticked checkbox: anything but empty / 0 / false / no / off. Some plugins send its one choice as a list. */
	public static function ticked( $value ) {
		if ( is_array( $value ) ) {
			if ( 1 !== count( $value ) ) {
				return false; // Nothing ticked, or several choices: not a yes to one question.
			}
			$value = reset( $value );
		}
		$text = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
		return '' !== $text && ! in_array( $text, array( '0', 'false', 'no', 'off', 'unchecked' ), true );
	}

	private static function text( $value ) {
		if ( is_array( $value ) ) {
			$value = implode( ' ', array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) );
		}
		return is_scalar( $value ) ? substr( sanitize_text_field( (string) $value ), 0, 255 ) : '';
	}

	/**
	 * What goes to Sendnord for one submission, or null when nothing may.
	 *
	 * @param array $bridge the form's settings
	 * @param array $values field key => submitted value
	 * @param array $fields the form's fields as they are now, see forms()
	 */
	public static function payload( array $bridge, array $values, array $fields ) {
		if ( empty( $bridge['form'] ) || empty( $bridge['email'] ) ) {
			return null;
		}
		$email = isset( $values[ $bridge['email'] ] ) ? sanitize_email( self::text( $values[ $bridge['email'] ] ) ) : '';
		if ( ! is_email( $email ) ) {
			return null;
		}
		if ( ! self::consent_ok( $bridge, $fields ) ) {
			return null; // Never confirmed, or the form no longer has the checkbox.
		}
		if ( 'form' !== $bridge['consent'] && ( ! isset( $values[ $bridge['consent_field'] ] ) || ! self::ticked( $values[ $bridge['consent_field'] ] ) ) ) {
			return null; // Not ticked: never subscribed.
		}
		$sent = array();
		$map  = isset( $bridge['map'] ) && is_array( $bridge['map'] ) ? $bridge['map'] : array();
		foreach ( $map as $target => $source ) {
			if ( in_array( $target, self::TARGETS, true ) && isset( $values[ $source ] ) ) {
				$text = self::text( $values[ $source ] );
				if ( '' !== $text ) {
					$sent[ $target ] = $text;
				}
			}
		}
		if ( empty( $sent['name'] ) && ( ! empty( $sent['first_name'] ) || ! empty( $sent['last_name'] ) ) ) {
			$sent['name'] = trim( ( isset( $sent['first_name'] ) ? $sent['first_name'] : '' ) . ' ' . ( isset( $sent['last_name'] ) ? $sent['last_name'] : '' ) );
		}
		unset( $sent['first_name'], $sent['last_name'] );
		return array(
			'email'   => $email,
			'fields'  => (object) $sent,
			'consent' => true,
		);
	}

	/** Queue the signup with the visitor's evidence (they are on the page right now). */
	public static function submit( $key, array $values, array $fields ) {
		$bridge = self::get( $key );
		if ( ! $bridge ) {
			return false;
		}
		$body = self::payload( $bridge, $values, $fields );
		if ( ! $body ) {
			return false;
		}
		$page = wp_get_referer();
		$body = array_merge( $body, Sendnord_Forms::visitor(), array( 'source_url' => $page ? substr( esc_url_raw( $page ), 0, 2000 ) : null ) );
		Sendnord_Queue::push(
			array(
				'method'  => 'POST',
				'path'    => '/forms/' . rawurlencode( $bridge['form'] ) . '/submissions',
				'body'    => $body,
				'context' => 'form plugin',
			)
		);
		return true;
	}
}
