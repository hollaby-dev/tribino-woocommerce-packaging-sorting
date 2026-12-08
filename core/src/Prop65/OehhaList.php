<?php
/**
 * OEHHA Proposition 65 list embedded in the plugin (T325, docs/03-woocommerce-2.md 3.32).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Prop65;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed: the screens show their own escaped texts (T403).

use Cfb\Emballage\Rules\BundleError;
use Cfb\Emballage\Rules\BundleLoader;

/**
 * Reads `oehha.list.json` (written by tools/woo-prop65-list.ts from the list of the Shopify app,
 * delisted rows left out): one row per chemical, name as written in the list, CAS numbers,
 * toxicity, latest listing date in force. Gives WarningText the list as the Shopify admin does
 * (`batchList` of packages/prop65): the names of the list, plus each name typed with another
 * case or spacing ("lead" for "Lead") with the date of its entry. A CAS number is never taken as
 * a name: the warning must name the chemical. Pure.
 */
final class OehhaList {

	const FORMAT = 1;

	/**
	 * Rows: array( name, cas[], toxicity[], listed ).
	 *
	 * @var array
	 */
	private $entries;

	/**
	 * Decoded file, without the rows.
	 *
	 * @var array
	 */
	private $head;

	/**
	 * Folded name => index of the first row with it.
	 *
	 * @var array|null
	 */
	private $by_name = null;

	/**
	 * List already checked.
	 *
	 * @param array $data Decoded `oehha.list.json`.
	 */
	public function __construct( array $data ) {
		$this->entries = array_values( (array) ( $data['entries'] ?? array() ) );
		unset( $data['entries'] );
		$this->head = $data;
	}

	/**
	 * Reads and checks `oehha.list.json` (format, rows, SHA-256 of the canonical JSON).
	 *
	 * @param string $file Path.
	 * @return self
	 * @throws BundleError When the file is missing, not JSON, of another format or altered.
	 */
	public static function fromFile( string $file ): self {
		$raw = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file of the plugin.
		if ( false === $raw ) {
			throw new BundleError( 'unreadable', 'OEHHA list not readable: ' . basename( $file ) );
		}
		$objects = json_decode( $raw );
		$data    = json_decode( $raw, true );
		if ( ! $objects instanceof \stdClass || ! is_array( $data ) ) {
			throw new BundleError( 'invalid_json', 'OEHHA list is not a JSON object' );
		}
		if ( self::FORMAT !== ( $data['format'] ?? null ) || ! is_array( $data['entries'] ?? null ) || array() === $data['entries'] || count( $data['entries'] ) !== ( $data['count'] ?? null ) ) {
			throw new BundleError( 'unsupported_format', 'OEHHA list format not supported' );
		}
		foreach ( $data['entries'] as $e ) {
			if ( ! is_array( $e ) || ! is_string( $e[0] ?? null ) || ! is_array( $e[1] ?? null ) || ! is_array( $e[2] ?? null ) || ! is_string( $e[3] ?? null ) ) {
				throw new BundleError( 'unsupported_format', 'OEHHA list row not supported' );
			}
		}
		$hash = $data['hash'] ?? null;
		unset( $objects->hash );
		if ( ! is_string( $hash ) || ! hash_equals( hash( 'sha256', BundleLoader::canonicalJson( $objects ) ), $hash ) ) {
			throw new BundleError( 'hash_mismatch', 'OEHHA list hash does not match its content' );
		}
		return new self( $data );
	}

	/**
	 * Reads the list, or null when it cannot be read: the plugin then works as before the list
	 * (notice `list_not_checked`), never with an error that blocks the product.
	 *
	 * @param string $file Path.
	 * @return self|null List.
	 */
	public static function tryFile( string $file ): ?self {
		try {
			return self::fromFile( $file );
		} catch ( BundleError $e ) {
			return null;
		}
	}

	/**
	 * Version of the list (date of the official file).
	 *
	 * @return string YYYY-MM-DD.
	 */
	public function version(): string {
		return (string) ( $this->head['version'] ?? '' );
	}

	/**
	 * Rows of the list.
	 *
	 * @return array Rows: array( name, cas[], toxicity[], listed ).
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * Name folded for comparison: no case, no accents (when PHP has intl or WordPress is loaded),
	 * spaces reduced (`foldName` of packages/prop65).
	 *
	 * @param string $name Name.
	 * @return string Folded name.
	 */
	public static function fold( string $name ): string {
		if ( class_exists( '\Normalizer' ) ) {
			$nfd = \Normalizer::normalize( $name, \Normalizer::FORM_D );
			if ( is_string( $nfd ) ) {
				$name = (string) preg_replace( '/\p{M}/u', '', $nfd );
			}
		} elseif ( function_exists( 'remove_accents' ) ) {
			$name = remove_accents( $name );
		}
		$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		return trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
	}

	/**
	 * Whether a folded text is a CAS number (digits and hyphens).
	 *
	 * @param string $folded Folded text.
	 * @return bool CAS.
	 */
	private static function isCas( string $folded ): bool {
		return 1 === preg_match( '/^\d[\d-]*$/', $folded );
	}

	/**
	 * Row of the list with this name (any case or spacing), or null: not on the list. A CAS
	 * number gives null: the name must be written.
	 *
	 * @param string $name Name typed.
	 * @return array|null Row.
	 */
	public function find( string $name ): ?array {
		$q = self::fold( $name );
		if ( '' === $q || self::isCas( $q ) ) {
			return null;
		}
		if ( null === $this->by_name ) {
			$this->by_name = array();
			foreach ( $this->entries as $i => $e ) {
				$k = self::fold( (string) $e[0] );
				if ( ! isset( $this->by_name[ $k ] ) ) {
					$this->by_name[ $k ] = $i;
				}
			}
		}
		return isset( $this->by_name[ $q ] ) ? $this->entries[ $this->by_name[ $q ] ] : null;
	}

	/**
	 * List given to WarningText for the names typed (`batchList` of packages/prop65): the names
	 * of the list and their listing date, plus each name typed with another spelling of an entry.
	 *
	 * @param string[] $typed Names typed by the merchant.
	 * @return array `names`, `listedOn`.
	 */
	public function contextFor( array $typed ): array {
		$names     = array();
		$listed_on = array();
		foreach ( $this->entries as $e ) {
			$names[]            = (string) $e[0];
			$listed_on[ $e[0] ] = (string) $e[3];
		}
		foreach ( $typed as $n ) {
			$n = (string) $n;
			$e = $this->find( $n );
			if ( null !== $e && $n !== $e[0] ) {
				$names[]         = $n;
				$listed_on[ $n ] = (string) $e[3];
			}
		}
		return array(
			'names'    => $names,
			'listedOn' => $listed_on,
		);
	}

	/**
	 * Whether a toxicity of the list includes cancer (`isCancer` of packages/prop65).
	 *
	 * @param array $toxicity Toxicity of a row.
	 * @return bool Cancer.
	 */
	public static function isCancer( array $toxicity ): bool {
		return in_array( 'cancer', $toxicity, true );
	}

	/**
	 * Whether a toxicity of the list includes reproductive harm: developmental, female or male
	 * (`isReproductive` of packages/prop65).
	 *
	 * @param array $toxicity Toxicity of a row.
	 * @return bool Reproductive harm.
	 */
	public static function isReproductive( array $toxicity ): bool {
		foreach ( $toxicity as $t ) {
			if ( 'cancer' !== $t ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Chemicals named for an effect the list does not give them (`effectMismatch` of
	 * packages/prop65, T388): information, never a refusal, the merchant may hold it from the
	 * supplier. Each chemical field of the effect chosen is checked against that effect: the
	 * chemicals of cancer or of reproductive harm alone, both effects for "same chemical", the
	 * chemicals of each side for "different chemicals". Names not on the list (or a CAS number),
	 * fields of another effect, an unknown effect and a 25607 category (the text is the one of
	 * the manufacturer) give nothing. Reference: `mismatchFor` of tools/woo-prop65-cases.ts.
	 *
	 * @param array $req Request of WarningText (`effect`, `chemicals`, `cancerChemicals`,
	 *                   `reproductiveChemicals`, `category25607`).
	 * @return string[] Names as typed, without spaces around, each once.
	 */
	public function effectMismatch( array $req ): array {
		if ( '' !== trim( (string) ( $req['category25607'] ?? '' ) ) ) {
			return array();
		}
		$checks = array(
			'cancer'                                => array( 'chemicals' => array( 'cancer' ) ),
			'reproduction'                          => array( 'chemicals' => array( 'reproductive' ) ),
			'cancer_et_reproduction_meme_substance' => array( 'chemicals' => array( 'cancer', 'reproductive' ) ),
			'cancer_et_reproduction_distinctes'     => array(
				'cancerChemicals'       => array( 'cancer' ),
				'reproductiveChemicals' => array( 'reproductive' ),
			),
		);
		$effect = (string) ( $req['effect'] ?? '' );
		$out    = array();
		foreach ( $checks[ $effect ] ?? array() as $field => $effects ) {
			foreach ( isset( $req[ $field ] ) && is_array( $req[ $field ] ) ? $req[ $field ] : array() as $name ) {
				$name = trim( (string) $name );
				$e    = '' === $name ? null : $this->find( $name );
				if ( null === $e || in_array( $name, $out, true ) ) {
					continue;
				}
				foreach ( $effects as $want ) {
					if ( ! ( 'cancer' === $want ? self::isCancer( (array) $e[2] ) : self::isReproductive( (array) $e[2] ) ) ) {
						$out[] = $name;
						break;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Names of the list closest to a text (`searchOehha` of packages/prop65): by CAS when the
	 * text has only digits and hyphens, else exact name, start of the name, start of a word,
	 * then anywhere in the name; shorter names first.
	 *
	 * @param string $query Text typed.
	 * @param int    $limit Most names.
	 * @return string[] Names as written in the list.
	 */
	public function closest( string $query, int $limit = 3 ): array {
		$q = self::fold( $query );
		if ( strlen( $q ) < 2 ) {
			return array();
		}
		$found = array();
		foreach ( $this->entries as $i => $e ) {
			if ( self::isCas( $q ) ) {
				$rank = -1;
				foreach ( $e[1] as $cas ) {
					if ( 0 === strpos( (string) $cas, $q ) ) {
						$rank = 0;
					}
				}
			} else {
				$rank = self::rank( self::fold( (string) $e[0] ), $q );
			}
			if ( $rank >= 0 ) {
				$found[] = array( $rank, strlen( (string) $e[0] ), $i, (string) $e[0] );
			}
		}
		if ( ! self::isCas( $q ) ) {
			sort( $found );
		}
		return array_slice( array_column( $found, 3 ), 0, $limit );
	}

	/**
	 * Rank of a folded name for a folded query, -1 when it does not match.
	 *
	 * @param string $n Folded name.
	 * @param string $q Folded query.
	 * @return int Rank.
	 */
	private static function rank( string $n, string $q ): int {
		if ( $n === $q ) {
			return 0;
		}
		if ( 0 === strpos( $n, $q ) ) {
			return 1;
		}
		foreach ( preg_split( '/[\s(,\[\-]+/u', $n ) as $w ) {
			if ( 0 === strpos( $w, $q ) ) {
				return 2;
			}
		}
		return false !== strpos( $n, $q ) ? 3 : -1;
	}
}
