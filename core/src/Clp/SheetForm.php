<?php
/**
 * Form of a hazard sheet: values proposed from an SDS, validated one by one (T330).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

/**
 * Pure. State of the form, kept on the sheet between two submissions:
 * `name`, `mode` (`sds`: values read from an SDS; `manual`), `codes` (rows proposed from the
 * SDS: `family`, `value`, `proposed`, `excerpt` (line of the SDS), `ok` (ticked "Correct")),
 * `extra` (codes typed by the merchant, by family), `fields` (`signal`, `pictograms`, `ufi`,
 * `version`, `date`: `value`, `proposed`, `excerpt`, `ok`), `noPictogram`, `fillIns`
 * (code => text), `linkSds`, `supplier` (`own`: this sheet has its own supplier, overriding that
 * of the settings, A3-clp.md 4; `name`, `address`, `phone`: CLP Article 17(1)(a)),
 * `identifiers` (substances named on the label, CLP Article 18(3)(b), one per line as typed;
 * absent from states saved before T374).
 *
 * Nothing is saved without validation (A3-clp.md 3, step 4): a value proposed from the SDS
 * and left unchanged needs its "Correct" box; a corrected value is validated by the correction;
 * an emptied one is left out. Signal word and pictograms are never deduced: proposed when the
 * SDS writes them, else chosen by the merchant ("No signal word" and "No pictogram" are choices).
 */
final class SheetForm {

	const FAMILIES = array( 'h', 'euh', 'p' );

	const SIGNALS = array( 'danger', 'attention', 'none' );

	const PICTOGRAMS = array( 'GHS01', 'GHS02', 'GHS03', 'GHS04', 'GHS05', 'GHS06', 'GHS07', 'GHS08', 'GHS09' );

	/** Longest sheet name, version and date, fill-in, list of codes typed in one field. */
	const MAX_NAME  = 120;
	const MAX_SHORT = 40;
	const MAX_FILL  = 200;
	const MAX_CODES = 2000;

	/** Longest supplier name, address or telephone (as in Settings). */
	const MAX_SUPPLIER = 300;

	/**
	 * Substances named on the label (CLP Article 18(3)(b), T374, as the Shopify app T309): at most
	 * MAX_IDENTIFIERS names of MAX_IDENTIFIER characters, without < or >. The text typed is kept
	 * up to MAX_IDENTIFIERS_TEXT characters so that a name too long is refused, never cut.
	 */
	const MAX_IDENTIFIERS      = 20;
	const MAX_IDENTIFIER       = 200;
	const MAX_IDENTIFIERS_TEXT = 8000;

	/** Telephone of a supplier: digits, spaces and + ( ) . / - (same check as the Shopify app). */
	const PHONE = '/^\+?[0-9 ().\/-]{6,25}$/';

	/**
	 * Empty form (manual entry).
	 *
	 * @param string $name Name of the sheet.
	 * @return array State.
	 */
	public static function blank( string $name = '' ): array {
		$fields = array();
		foreach ( array( 'signal', 'pictograms', 'ufi', 'version', 'date' ) as $key ) {
			$fields[ $key ] = array(
				'value'    => 'pictograms' === $key ? array() : '',
				'proposed' => null,
				'excerpt'  => null,
				'ok'       => false,
			);
		}
		return array(
			'mode'        => 'manual',
			'name'        => self::cut( $name, self::MAX_NAME ),
			'codes'       => array(),
			'extra'       => array(
				'h'   => '',
				'euh' => '',
				'p'   => '',
			),
			'fields'      => $fields,
			'noPictogram' => false,
			'fillIns'     => array(),
			'linkSds'     => true,
			'supplier'    => self::noSupplier(),
			'identifiers' => '',
		);
	}

	/**
	 * Substances named on the label: one per line, spaces collapsed, empty lines and repeats left
	 * out (a chemical name can hold commas: "2,6-dimethyloct-7-en-2-ol").
	 *
	 * @param array $state State.
	 * @return string[] Names, in the order typed.
	 */
	public static function identifiers( array $state ): array {
		$out = array();
		foreach ( explode( "\n", str_replace( "\r", '', (string) ( $state['identifiers'] ?? '' ) ) ) as $line ) {
			$name = trim( (string) preg_replace( '/\s+/u', ' ', $line ) );
			if ( '' !== $name && ! in_array( $name, $out, true ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Problem of the substance names, or null: too many, one too long, < or >.
	 *
	 * @param string[] $names Names.
	 * @return array|null Issue.
	 */
	public static function identifiersProblem( array $names ): ?array {
		if ( count( $names ) > self::MAX_IDENTIFIERS ) {
			return self::issue( 'identifiers_too_many', 'error' );
		}
		foreach ( $names as $name ) {
			$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $name, 'UTF-8' ) : strlen( $name );
			$code = $len > self::MAX_IDENTIFIER ? 'identifier_too_long' : ( 1 === preg_match( '/[<>]/', $name ) ? 'identifier_chars' : '' );
			if ( '' !== $code ) {
				$issue           = self::issue( $code, 'error' );
				$issue['params'] = array( 'name' => $len > 40 ? self::cut( $name, 40 ) . '...' : $name );
				return $issue;
			}
		}
		return null;
	}

	/**
	 * No supplier of its own: the sheet uses that of the settings.
	 *
	 * @return array Supplier.
	 */
	public static function noSupplier(): array {
		return array(
			'own'     => false,
			'name'    => '',
			'address' => '',
			'phone'   => '',
		);
	}

	/**
	 * Supplier of a sheet as one line ("Name, address, phone"), '' when the sheet uses that of
	 * the settings (states saved before T335 have none).
	 *
	 * @param array $state State.
	 * @return string Line.
	 */
	public static function supplierLine( array $state ): string {
		$sup = (array) ( $state['supplier'] ?? array() );
		if ( empty( $sup['own'] ) ) {
			return '';
		}
		return Settings::supplierLine( array( 'supplier' => $sup ) );
	}

	/**
	 * Name proposed from the file name: "en-04_Candle-Vanilla.pdf" -> "en 04 Candle Vanilla".
	 *
	 * @param string $file File name.
	 * @return string Name.
	 */
	public static function nameFromFile( string $file ): string {
		$base = (string) preg_replace( '/\.pdf$/i', '', basename( $file ) );
		$base = trim( (string) preg_replace( '/[\s_\-.]+/u', ' ', $base ) );
		return self::cut( $base, self::MAX_NAME );
	}

	/**
	 * Form of a read SDS (result of SdsReader); manual when nothing was read.
	 *
	 * @param array  $read Result of SdsReader::read().
	 * @param string $name Name of the sheet.
	 * @return array State.
	 */
	public static function fromRead( array $read, string $name ): array {
		$state  = self::blank( $name );
		$values = $read['values'] ?? null;
		if ( 'ok' !== ( $read['status'] ?? '' ) || ! is_array( $values ) ) {
			return $state;
		}
		$state['mode'] = 'sds';
		foreach ( self::FAMILIES as $fam ) {
			foreach ( (array) ( $values[ $fam ] ?? array() ) as $hit ) {
				$state['codes'][] = array(
					'family'   => $fam,
					'value'    => (string) $hit['code'],
					'proposed' => (string) $hit['code'],
					'excerpt'  => (string) $hit['excerpt'],
					'ok'       => false,
				);
			}
		}
		if ( is_array( $values['signal'] ?? null ) && null !== $values['signal']['value'] ) {
			$state['fields']['signal'] = self::proposal( (string) $values['signal']['value'], (string) $values['signal']['excerpt'] );
		}
		if ( ! empty( $values['pictograms'] ) ) {
			$codes                         = array_values( array_unique( array_column( $values['pictograms'], 'code' ) ) );
			$excerpts                      = array_values( array_unique( array_column( $values['pictograms'], 'excerpt' ) ) );
			$state['fields']['pictograms'] = self::proposal( $codes, implode( ' | ', $excerpts ) );
		}
		foreach ( array( 'ufi', 'version', 'date' ) as $key ) {
			if ( is_array( $values[ $key ] ?? null ) ) {
				$state['fields'][ $key ] = self::proposal( self::cut( (string) $values[ $key ]['value'], self::MAX_SHORT ), (string) $values[ $key ]['excerpt'] );
			}
		}
		return $state;
	}

	/**
	 * Form after a submission: the values typed, the boxes ticked; rows, proposals and
	 * excerpts stay those of the previous state (never taken from the request).
	 *
	 * @param array $post     Submitted values, unslashed and sanitised (`name`, `code` => i =>
	 *                        array( `value`, `ok` ), `extra` => family => text, `f` => key =>
	 *                        array( `value`, `ok` ), `pictograms` => codes, `no_pictogram`,
	 *                        `fill` => code => text, `link_sds`).
	 * @param array $previous Previous state.
	 * @return array State.
	 */
	public static function fromPost( array $post, array $previous ): array {
		$state         = $previous;
		$state['name'] = self::cut( self::text( $post['name'] ?? '' ), self::MAX_NAME );
		foreach ( $state['codes'] as $i => $row ) {
			$sent                          = (array) ( $post['code'][ $i ] ?? array() );
			$state['codes'][ $i ]['value'] = self::cut( self::text( $sent['value'] ?? '' ), self::MAX_SHORT );
			$state['codes'][ $i ]['ok']    = ! empty( $sent['ok'] );
		}
		foreach ( self::FAMILIES as $fam ) {
			$state['extra'][ $fam ] = self::cut( trim( is_scalar( $post['extra'][ $fam ] ?? '' ) ? (string) ( $post['extra'][ $fam ] ?? '' ) : '' ), self::MAX_CODES );
		}
		$f                                  = (array) ( $post['f'] ?? array() );
		$signal                             = self::text( $f['signal']['value'] ?? '' );
		$state['fields']['signal']['value'] = in_array( $signal, self::SIGNALS, true ) ? $signal : '';
		foreach ( array( 'ufi', 'version', 'date' ) as $key ) {
			$state['fields'][ $key ]['value'] = self::cut( self::text( $f[ $key ]['value'] ?? '' ), self::MAX_SHORT );
		}
		foreach ( array( 'signal', 'pictograms', 'ufi', 'version', 'date' ) as $key ) {
			$state['fields'][ $key ]['ok'] = ! empty( $f[ $key ]['ok'] );
		}
		$pictograms = array();
		foreach ( (array) ( $post['pictograms'] ?? array() ) as $code ) {
			if ( is_string( $code ) && in_array( $code, self::PICTOGRAMS, true ) && ! in_array( $code, $pictograms, true ) ) {
				$pictograms[] = $code;
			}
		}
		$state['fields']['pictograms']['value'] = $pictograms;
		$state['noPictogram']                   = array() === $pictograms && ! empty( $post['no_pictogram'] );
		$state['fillIns']                       = array();
		foreach ( (array) ( $post['fill'] ?? array() ) as $code => $text ) {
			$text = self::cut( self::text( $text ), self::MAX_FILL );
			if ( '' !== $text ) {
				$state['fillIns'][ ClpData::normalizeCode( (string) $code ) ] = $text;
			}
		}
		$state['linkSds']     = ! empty( $post['link_sds'] );
		$sup                  = (array) ( $post['supplier'] ?? array() );
		$own                  = ! empty( $sup['own'] );
		$state['supplier']    = array(
			'own'     => $own,
			'name'    => self::cut( self::text( $sup['name'] ?? '' ), self::MAX_SUPPLIER ),
			'address' => self::cut( self::lines( $sup['address'] ?? '' ), self::MAX_SUPPLIER ),
			'phone'   => self::cut( self::text( $sup['phone'] ?? '' ), self::MAX_SUPPLIER ),
		);
		$state['identifiers'] = self::cut( self::lines( $post['identifiers'] ?? '' ), self::MAX_IDENTIFIERS_TEXT );
		return $state;
	}

	/**
	 * Codes typed in one field: separated by spaces, commas, semicolons or new lines; "H 302",
	 * "EUH 208" and "P302 + P352" kept together. Suffix letters keep their case (H360Fd).
	 *
	 * @param string $raw Text.
	 * @return string[] Codes, in the order typed.
	 */
	public static function parseCodes( string $raw ): array {
		$s   = (string) preg_replace( '/\b(EUH|H|P)\s+(?=\d)/i', '$1', $raw );
		$s   = (string) preg_replace( '/\s*\+\s*/u', '+', $s );
		$out = array();
		foreach ( (array) preg_split( '/[\s,;]+/u', $s ) as $part ) {
			$part = trim( (string) $part, " \t.:" );
			if ( '' !== $part ) {
				$out[] = ClpData::normalizeCode( $part );
			}
		}
		return $out;
	}

	/**
	 * Codes of the form, by family (rows then typed codes).
	 *
	 * @param array $state State.
	 * @return array Family => codes.
	 */
	public static function codes( array $state ): array {
		$out = array(
			'h'   => array(),
			'euh' => array(),
			'p'   => array(),
		);
		foreach ( $state['codes'] as $row ) {
			foreach ( self::parseCodes( (string) $row['value'] ) as $code ) {
				$out[ $row['family'] ][] = $code;
			}
		}
		foreach ( self::FAMILIES as $fam ) {
			foreach ( self::parseCodes( (string) $state['extra'][ $fam ] ) as $code ) {
				$out[ $fam ][] = $code;
			}
		}
		return $out;
	}

	/**
	 * Codes of the form whose official text has a part to fill in ("Contains <name of
	 * sensitising substance>."), with that part.
	 *
	 * @param array   $state State.
	 * @param ClpData $data  Tables.
	 * @return array Code => placeholder.
	 */
	public static function fillInCodes( array $state, ClpData $data ): array {
		$out = array();
		foreach ( self::codes( $state ) as $codes ) {
			foreach ( $codes as $code ) {
				$t = $data->text( $code, 'en' );
				if ( null !== $t && 1 === preg_match( SheetValidator::FILL_IN, (string) $t['text'], $m ) ) {
					$out[ $code ] = $m[0];
				}
			}
		}
		return $out;
	}

	/**
	 * Input of SheetValidator.
	 *
	 * @param array $state State.
	 * @return array Input.
	 */
	public static function input( array $state ): array {
		$codes  = self::codes( $state );
		$signal = (string) $state['fields']['signal']['value'];
		return array(
			'pictograms'  => array_values( (array) $state['fields']['pictograms']['value'] ),
			'signalWords' => in_array( $signal, array( 'danger', 'attention' ), true ) ? array( $signal ) : array(),
			'h'           => $codes['h'],
			'euh'         => $codes['euh'],
			'p'           => $codes['p'],
			'fillIns'     => (array) $state['fillIns'],
			'ufi'         => (string) $state['fields']['ufi']['value'],
		);
	}

	/**
	 * Checks the form: validation of each proposed value, choices of the merchant, then the
	 * checks of SheetValidator. Each issue is placed next to its field.
	 *
	 * @param array          $state     State.
	 * @param SheetValidator $validator Validator.
	 * @param string[]       $langs     Languages of the block (no official text: warning).
	 * @return array Array( 'ok' => bool (can be saved), 'result' => SheetValidator result,
	 *               'issues' => array( 'name', 'general' => issues, 'codes' => row => issues,
	 *               'extra' => family => issues, 'fields' => key => issues, 'fill' => code => issues,
	 *               'supplier' => name|address|phone => issues, 'identifiers' => issues ),
	 *               'count' => blocking issues ).
	 */
	public static function check( array $state, SheetValidator $validator, array $langs = array() ): array {
		$issues = array(
			'name'        => array(),
			'general'     => array(),
			'codes'       => array(),
			'extra'       => array(),
			'fields'      => array(),
			'fill'        => array(),
			'supplier'    => array(),
			'identifiers' => array(),
		);
		$count  = 0;
		if ( '' === trim( (string) $state['name'] ) ) {
			$issues['name'][] = self::issue( 'name_required', 'error' );
			++$count;
		}
		foreach ( $state['codes'] as $i => $row ) {
			if ( self::needsConfirmation( $row['value'], $row['proposed'], $row['ok'] ) ) {
				$issues['codes'][ $i ][] = self::issue( 'confirm_value', 'error' );
				++$count;
			}
		}
		foreach ( $state['fields'] as $key => $f ) {
			if ( null !== $f['proposed'] && self::needsConfirmation( $f['value'], $f['proposed'], $f['ok'] ) ) {
				$issues['fields'][ $key ][] = self::issue( 'confirm_value', 'error' );
				++$count;
			}
		}
		if ( '' === $state['fields']['signal']['value'] ) {
			$issues['fields']['signal'][] = self::issue( 'signal_required', 'error' );
			++$count;
		}
		if ( array() === $state['fields']['pictograms']['value'] && ! $state['noPictogram'] ) {
			$issues['fields']['pictograms'][] = self::issue( 'pictograms_required', 'error' );
			++$count;
		}
		$sup = (array) ( $state['supplier'] ?? array() );
		if ( ! empty( $sup['own'] ) ) {
			foreach ( array( 'name', 'address', 'phone' ) as $key ) {
				if ( '' === trim( (string) ( $sup[ $key ] ?? '' ) ) ) {
					$issues['supplier'][ $key ][] = self::issue( 'supplier_incomplete', 'error' );
					++$count;
				}
			}
			$phone = trim( (string) ( $sup['phone'] ?? '' ) );
			if ( '' !== $phone && 1 !== preg_match( self::PHONE, $phone ) ) {
				$issues['supplier']['phone'][] = self::issue( 'supplier_phone', 'error' );
				++$count;
			}
		}
		$named = self::identifiersProblem( self::identifiers( $state ) );
		if ( null !== $named ) {
			$issues['identifiers'][] = $named;
			++$count;
		}
		$result = $validator->validate( self::input( $state ), $langs );
		foreach ( array(
			'error'   => 'errors',
			'warning' => 'warnings',
			'note'    => 'notes',
		) as $level => $list ) {
			foreach ( $result[ $list ] as $issue ) {
				$issue['level'] = $level;
				if ( 'error' === $level ) {
					++$count;
				}
				self::place( $issues, $issue, $state );
			}
		}
		return array(
			'ok'     => 0 === $count,
			'result' => $result,
			'issues' => $issues,
			'count'  => $count,
		);
	}

	/**
	 * Whether a proposed value still needs its "Correct" box: unchanged, not empty, not ticked.
	 *
	 * @param mixed $value    Value.
	 * @param mixed $proposed Proposed value.
	 * @param bool  $ok       Box ticked.
	 * @return bool
	 */
	public static function needsConfirmation( $value, $proposed, bool $ok ): bool {
		if ( $ok || null === $proposed ) {
			return false;
		}
		if ( is_array( $value ) ) {
			$a = array_values( $value );
			$b = array_values( (array) $proposed );
			sort( $a );
			sort( $b );
			return array() !== $a && $a === $b;
		}
		$v = trim( (string) $value );
		return '' !== $v && ClpData::normalizeCode( $v ) === ClpData::normalizeCode( trim( (string) $proposed ) );
	}

	/**
	 * Places an issue of SheetValidator next to the field it is about.
	 *
	 * @param array $issues Issues by place (changed).
	 * @param array $issue  Issue.
	 * @param array $state  State.
	 */
	private static function place( array &$issues, array $issue, array $state ): void {
		$code = (string) ( $issue['params']['code'] ?? '' );
		switch ( $issue['code'] ) {
			case 'signal_word_unknown':
			case 'signal_word_conflict':
				$issues['fields']['signal'][] = $issue;
				return;
			case 'pictogram_unknown':
			case 'pictogram_without_statement':
			case 'pictogram_precedence':
				$issues['fields']['pictograms'][] = $issue;
				return;
			case 'ufi_format':
			case 'ufi_check':
				$issues['fields']['ufi'][] = $issue;
				return;
			case 'no_hazard_statement':
				$issues['extra']['h'][] = $issue;
				return;
			case 'too_many_precautionary':
				$issues['extra']['p'][] = $issue;
				return;
			case 'fill_in_missing':
				$issues['fill'][ $code ][] = $issue;
				return;
		}
		if ( '' !== $code ) {
			foreach ( $state['codes'] as $i => $row ) {
				if ( in_array( $code, self::parseCodes( (string) $row['value'] ), true ) ) {
					$issues['codes'][ $i ][] = $issue;
					return;
				}
			}
			foreach ( self::FAMILIES as $fam ) {
				if ( in_array( $code, self::parseCodes( (string) $state['extra'][ $fam ] ), true ) ) {
					$issues['extra'][ $fam ][] = $issue;
					return;
				}
			}
		}
		$issues['general'][] = $issue;
	}

	/**
	 * Proposed field.
	 *
	 * @param string|array $value   Value.
	 * @param string       $excerpt Line of the SDS.
	 * @return array Field.
	 */
	private static function proposal( $value, string $excerpt ): array {
		return array(
			'value'    => $value,
			'proposed' => $value,
			'excerpt'  => $excerpt,
			'ok'       => false,
		);
	}

	/**
	 * Issue of the form, with its translation key.
	 *
	 * @param string $code  Code.
	 * @param string $level `error`, `warning` or `note`.
	 * @return array Issue.
	 */
	private static function issue( string $code, string $level ): array {
		return array(
			'code'   => $code,
			'key'    => 'clp.form.' . $code,
			'params' => array(),
			'level'  => $level,
		);
	}

	/**
	 * One line of text.
	 *
	 * @param mixed $raw Value.
	 * @return string Text.
	 */
	private static function text( $raw ): string {
		return is_scalar( $raw ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $raw ) ) : '';
	}

	/**
	 * Text of several lines (an address): spaces collapsed, new lines kept, empty lines removed.
	 *
	 * @param mixed $raw Raw value.
	 * @return string Text.
	 */
	private static function lines( $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$out = array();
		foreach ( explode( "\n", str_replace( "\r", '', (string) $raw ) ) as $line ) {
			$line = trim( (string) preg_replace( '/[ \t]+/u', ' ', $line ) );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return implode( "\n", $out );
	}

	/**
	 * Text cut to a length (characters).
	 *
	 * @param string $s   Text.
	 * @param int    $max Length.
	 * @return string Text.
	 */
	private static function cut( string $s, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max, 'UTF-8' ) : substr( $s, 0, $max );
	}
}
