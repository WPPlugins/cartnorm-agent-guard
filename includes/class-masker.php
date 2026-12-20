<?php
/**
 * Masks personal data in what an AI receives: by field name (billing and shipping data, e-mail, phone,
 * names, addresses, IP, browser) and by pattern in any text (e-mail addresses, international phone
 * numbers, IBANs, card numbers, IP addresses). Values become reversible placeholders (see Tokens).
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Masker.
 */
final class Masker {

	/**
	 * Fields that always hold personal data, wherever they appear: key => kind.
	 */
	const ALWAYS = array(
		'email'               => 'email',
		'user_email'          => 'email',
		'billing_email'       => 'email',
		'customer_email'      => 'email',
		'author_email'        => 'email',
		'comment_author_email' => 'email',
		'phone'               => 'phone',
		'billing_phone'       => 'phone',
		'shipping_phone'      => 'phone',
		'telephone'           => 'phone',
		'mobile'              => 'phone',
		'customer_ip_address' => 'ip',
		'ip_address'          => 'ip',
		'comment_author_ip'   => 'ip',
		'remote_addr'         => 'ip',
		'customer_user_agent' => 'text',
		'user_agent'          => 'text',
		'billing_first_name'  => 'name',
		'billing_last_name'   => 'name',
		'shipping_first_name' => 'name',
		'shipping_last_name'  => 'name',
		'billing_company'     => 'company',
		'shipping_company'    => 'company',
		'billing_address_1'   => 'address',
		'billing_address_2'   => 'address',
		'shipping_address_1'  => 'address',
		'shipping_address_2'  => 'address',
		'billing_postcode'    => 'postcode',
		'shipping_postcode'   => 'postcode',
		'user_login'          => 'name',
		'display_name'        => 'name',
		'user_nicename'       => 'name',
		'nickname'            => 'name',
		'comment_author'      => 'name',
		'author_name'         => 'name',
		'customer_name'       => 'name',
		'first_name'          => 'name',
		'last_name'           => 'name',
		'full_name'           => 'name',
		'given_name'          => 'name',
		'family_name'         => 'name',
		'surname'             => 'name',
		'email_address'       => 'email',
		'phone_number'        => 'phone',
		'mobile_phone'        => 'phone',
		'user_url'            => 'url',
		'user_pass'           => 'text',
		'user_activation_key' => 'text',
		'billing_name'        => 'name',
		'shipping_name'       => 'name',
		'vat_number'          => 'text',
		'billing_vat'         => 'text',
		'tax_id'              => 'text',
	);

	/**
	 * Fields with personal data when they sit inside a person/address object (billing, shipping, customer …).
	 */
	const IN_PERSON = array(
		'first_name' => 'name',
		'last_name'  => 'name',
		'name'       => 'name',
		'full_name'  => 'name',
		'company'    => 'company',
		'address_1'  => 'address',
		'address_2'  => 'address',
		'address'    => 'address',
		'street'     => 'address',
		'postcode'   => 'postcode',
		'zip'        => 'postcode',
		'phone'      => 'phone',
		'email'      => 'email',
		'line1'          => 'address',
		'line2'          => 'address',
		'street_address' => 'address',
		'address_line_1' => 'address',
		'address_line_2' => 'address',
		'house_number'   => 'address',
		'postal_code'    => 'postcode',
		'zip_code'       => 'postcode',
		'username'       => 'name',
		'nickname'       => 'name',
		'description'    => 'text',
		'url'            => 'url',
		'website'        => 'url',
		'avatar_url'     => 'url',
	);

	/**
	 * Keys that show an object is about a person (its own fields are then treated as personal data).
	 */
	const PERSON_SIGNALS = array( 'user_email', 'user_login', 'username', 'email', 'first_name', 'last_name' );

	/**
	 * Fields kept in "standard" mode inside person objects (useful for reports); masked in "strict".
	 */
	const SOFT = array(
		'city'    => 'address',
		'state'   => 'address',
		'country' => 'address',
	);

	/**
	 * Keys that open a person/address object.
	 */
	const PERSON_KEYS = array( 'billing', 'shipping', 'customer', 'customers', 'billing_address', 'shipping_address', 'billing_details', 'shipping_details', 'address', 'addresses', 'contact', 'contacts', 'author', 'authors', 'user', 'users', 'recipient', 'recipients', 'buyer', 'buyers', 'customer_details', 'member', 'members', 'subscriber', 'subscribers', 'people', 'persons', 'person', 'owner', 'sender', 'guest', 'guests', 'profile', 'account', 'payer', 'shipping_contact', 'billing_contact' );

	/**
	 * Free-text fields that may contain personal data written by customers (masked completely in strict mode).
	 */
	const FREE_TEXT = array( 'customer_note', 'customer_message', 'note', 'comment_content' );

	/**
	 * Masked values in the last call.
	 *
	 * @var int
	 */
	public static $count = 0;

	/**
	 * Mode.
	 *
	 * @return string strict | standard | off
	 */
	public static function mode() {
		$m = (string) Settings::get( 'mask' );
		return in_array( $m, array( 'strict', 'standard', 'off' ), true ) ? $m : 'standard';
	}

	/**
	 * Mask a result.
	 *
	 * @param mixed $data Data.
	 * @return mixed
	 */
	public static function mask( $data ) {
		if ( 'off' === self::mode() ) {
			return $data;
		}
		/**
		 * Mask personal data in this value? Return false to send it unmasked (e.g. for a trusted local model).
		 *
		 * @param bool  $mask Mask.
		 * @param mixed $data Data.
		 */
		if ( ! apply_filters( 'cartnorm_ag_should_mask', true, $data ) ) {
			return $data;
		}
		return self::walk( $data, '', false );
	}

	/**
	 * Recursive walk.
	 *
	 * @param mixed  $data      Value.
	 * @param string $key       Key of this value ('' at the top).
	 * @param bool   $in_person Inside a person/address object.
	 * @return mixed
	 */
	private static function walk( $data, $key, $in_person ) {
		$k = self::norm_key( $key );
		if ( is_object( $data ) && ! $data instanceof \stdClass ) {
			if ( $data instanceof \WP_Error || 0 === strpos( get_class( $data ), 'WP\\MCP\\' ) ) {
				return $data;
			}
			// Any other object (WP_User, JsonSerializable …) is sent as JSON: mask what JSON would contain.
			$data = json_decode( (string) wp_json_encode( $data ), true );
		}
		if ( ( is_array( $data ) || $data instanceof \stdClass ) && in_array( $k, self::FREE_TEXT, true ) && 'strict' === self::mode() ) {
			// Strict mode: a customer note is masked as a whole, also when it holds structured data.
			++self::$count;
			return Tokens::for_value( 'text', (string) wp_json_encode( $data ) );
		}
		if ( is_array( $data ) || $data instanceof \stdClass ) {
			$person = $in_person || in_array( $k, self::PERSON_KEYS, true );
			$vars   = is_array( $data ) ? $data : get_object_vars( $data );
			// An object with e-mail, login or name fields is a person: its own address and contact fields
			// are personal data (1 = by signal; generic fields like "name" only under a person key).
			$here = $person;
			if ( ! $here ) {
				foreach ( array_keys( $vars ) as $ck ) {
					if ( is_string( $ck ) && in_array( self::norm_key( $ck ), self::PERSON_SIGNALS, true ) ) {
						$here = 1;
						break;
					}
				}
			}
			foreach ( $vars as $ck => $cv ) {
				$child_key = is_int( $ck ) ? $key : (string) $ck;
				$nested    = is_array( $cv ) || is_object( $cv );
				$v         = self::walk( $cv, $child_key, $nested ? $person : $here );
				if ( is_array( $data ) ) {
					$data[ $ck ] = $v;
				} else {
					$data->$ck = $v;
				}
			}
			return $data;
		}
		if ( ! is_string( $data ) && ! is_numeric( $data ) ) {
			return $data;
		}
		$value = (string) $data;
		if ( '' === trim( $value ) ) {
			return $data;
		}
		$strict = 'strict' === self::mode();
		$kind   = self::kind_for_key( $k, $in_person, $strict );
		if ( null !== $kind ) {
			++self::$count;
			return Tokens::for_value( $kind, $value );
		}
		if ( is_string( $data ) ) {
			// Strict mode: free text written by customers is masked as a whole, whatever its format (JSON too).
			if ( $strict && in_array( $k, self::FREE_TEXT, true ) ) {
				++self::$count;
				return Tokens::for_value( 'text', $value );
			}
			// JSON inside a string.
			$t = ltrim( $value );
			if ( '' !== $t && ( '{' === $t[0] || '[' === $t[0] ) ) {
				$decoded = json_decode( $value, true );
				if ( is_array( $decoded ) ) {
					$before = self::$count;
					$masked = self::walk( $decoded, $key, $in_person );
					if ( self::$count > $before ) {
						return (string) wp_json_encode( $masked, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
					}
					return $data; // Nothing personal inside: leave the JSON exactly as it was.
				}
			}
			return self::mask_text( $value, $strict );
		}
		return $data;
	}

	/**
	 * Field name in snake_case lower case (firstName, First-Name → first_name).
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function norm_key( $key ) {
		$key = preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', (string) $key );
		return strtolower( str_replace( array( '-', ' ' ), '_', (string) $key ) );
	}

	/**
	 * Kind of personal data a field holds (or null).
	 *
	 * @param string $k         Key (lower case).
	 * @param bool   $in_person Inside a person object.
	 * @param bool   $strict    Strict mode.
	 * @return string|null
	 */
	public static function kind_for_key( $k, $in_person, $strict ) {
		if ( isset( self::ALWAYS[ $k ] ) ) {
			return self::ALWAYS[ $k ];
		}
		if ( $in_person && isset( self::IN_PERSON[ $k ] ) && ! ( 1 === $in_person && in_array( $k, array( 'name', 'description', 'url', 'website', 'avatar_url', 'company', 'address' ), true ) ) ) {
			return self::IN_PERSON[ $k ];
		}
		if ( $strict && $in_person && isset( self::SOFT[ $k ] ) ) {
			return self::SOFT[ $k ];
		}
		if ( $strict && preg_match( '/^(billing|shipping|customer)_(city|state|country)$/', $k ) ) {
			return 'address';
		}
		/**
		 * Kind of personal data for a field name (return a kind such as "name" to mask it, null to keep).
		 *
		 * @param string|null $kind      Kind.
		 * @param string      $k         Field name.
		 * @param bool        $in_person Inside a person object.
		 */
		return apply_filters( 'cartnorm_ag_field_kind', null, $k, $in_person );
	}

	/**
	 * Mask patterns inside free text.
	 *
	 * @param string $s      Text.
	 * @param bool   $strict Strict mode.
	 * @return string
	 */
	public static function mask_text( $s, $strict = false ) {
		// E-mail addresses.
		$s = preg_replace_callback(
			'/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/',
			function ( $m ) {
				++self::$count;
				return Tokens::for_value( 'email', $m[0] );
			},
			$s
		);
		// IBAN (checked with mod 97).
		$s = preg_replace_callback(
			'/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){2,7}(?:[ ]?[A-Z0-9]{1,4})?\b/',
			function ( $m ) {
				if ( ! self::valid_iban( $m[0] ) ) {
					return $m[0];
				}
				++self::$count;
				return Tokens::for_value( 'iban', $m[0] );
			},
			$s
		);
		// Card numbers (13–19 digits, Luhn).
		$s = preg_replace_callback(
			'/\b(?:\d[ \-]?){12,18}\d\b/',
			function ( $m ) {
				$digits = preg_replace( '/\D/', '', $m[0] );
				if ( strlen( $digits ) < 13 || strlen( $digits ) > 19 || ! self::luhn( $digits ) ) {
					return $m[0];
				}
				++self::$count;
				return Tokens::for_value( 'card', $m[0] );
			},
			$s
		);
		// Phone numbers: international format (+…) always; in strict mode also long national numbers.
		$phone = $strict ? '/(?<![\w\/.])(?:\+|00)?\d[\d \-().\/]{6,18}\d(?![\w\/])/' : '/(?<![\w])(?:\+|00)\d[\d \-().]{6,18}\d(?!\w)/';
		$s     = preg_replace_callback(
			$phone,
			function ( $m ) use ( $strict ) {
				$digits = preg_replace( '/\D/', '', $m[0] );
				if ( strlen( $digits ) < 8 || strlen( $digits ) > 15 ) {
					return $m[0];
				}
				if ( $strict && preg_match( '/^\d{4}-\d{2}-\d{2}/', $m[0] ) ) {
					return $m[0]; // A date, not a phone number.
				}
				++self::$count;
				return Tokens::for_value( 'phone', $m[0] );
			},
			$s
		);
		// IPv4.
		$s = preg_replace_callback(
			'/(?<![\/\d.])(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?![\d.]*\d)/',
			function ( $m ) {
				// Not personal: the host part of a URL (excluded by the pattern) and loopback addresses.
				if ( 0 === strpos( $m[0], '127.' ) || '0.0.0.0' === $m[0] ) {
					return $m[0];
				}
				++self::$count;
				return Tokens::for_value( 'ip', $m[0] );
			},
			$s
		);
		// IPv6 (validated, so times like 10:30:00 stay).
		$s = preg_replace_callback(
			'/(?<![\w:])(?:[A-Fa-f0-9]{0,4}:){2,7}[A-Fa-f0-9]{0,4}(?![\w:])/',
			function ( $m ) {
				if ( false === filter_var( $m[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) || '::' === $m[0] || '::1' === $m[0] ) {
					return $m[0];
				}
				++self::$count;
				return Tokens::for_value( 'ip', $m[0] );
			},
			$s
		);
		return $s;
	}

	/**
	 * IBAN check digits.
	 *
	 * @param string $iban IBAN.
	 * @return bool
	 */
	public static function valid_iban( $iban ) {
		$iban = strtoupper( preg_replace( '/\s+/', '', $iban ) );
		if ( strlen( $iban ) < 15 || strlen( $iban ) > 34 ) {
			return false;
		}
		$moved  = substr( $iban, 4 ) . substr( $iban, 0, 4 );
		$digits = '';
		foreach ( str_split( $moved ) as $ch ) {
			$digits .= ctype_alpha( $ch ) ? (string) ( ord( $ch ) - 55 ) : $ch;
		}
		$rem = 0;
		foreach ( str_split( $digits, 7 ) as $part ) {
			$rem = (int) ( $rem . $part ) % 97;
		}
		return 1 === $rem;
	}

	/**
	 * Luhn check.
	 *
	 * @param string $digits Digits.
	 * @return bool
	 */
	public static function luhn( $digits ) {
		$sum = 0;
		$alt = false;
		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$n = (int) $digits[ $i ];
			if ( $alt ) {
				$n *= 2;
				if ( $n > 9 ) {
					$n -= 9;
				}
			}
			$sum += $n;
			$alt  = ! $alt;
		}
		return 0 === $sum % 10;
	}
}
