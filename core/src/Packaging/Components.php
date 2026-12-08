<?php
/**
 * CSV export of the packaging components (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

/**
 * Pure port of `exportRows` (apps/admin/src/routes/emballage/export-data.ts, T212), plus the French
 * Info-tri line of each part: one row per part of each product or variation that carries a copy;
 * a product sold loose gives one row `none` "No packaging (sold loose)"; an unreadable copy is
 * counted, never exported. Material in English for a declarant of any country. The CSV itself is
 * `Export\Csv::toCsv` (BOM for Excel, `;` in German, formulas neutralised).
 */
final class Components {

	/** Code of the loose row. */
	const NONE = 'none';

	/** Columns: key and type (labels from the screen, in the language of the merchant). */
	const COLUMNS = array(
		'product'       => 'string',
		'variation'     => 'string',
		'sku'           => 'string',
		'template'      => 'string',
		'version'       => 'integer',
		'since'         => 'date',
		'part'          => 'string',
		'level'         => 'string',
		'material_code' => 'string',
		'material'      => 'string',
		'separable'     => 'string',
		'missing'       => 'string',
		'info_tri'      => 'string',
	);

	/**
	 * Rows of the file.
	 *
	 * @param array    $items     List of array( 'product', 'variation', 'sku', 'raw' => meta value ).
	 * @param callable $english   Code => English label of the material.
	 * @param string   $none      English label of the loose row.
	 * @param string   $requested Code of "requested".
	 * @return array Array( 'rows', 'described' => items exported, 'unreadable' ).
	 */
	public static function rows( array $items, callable $english, string $none, string $requested ): array {
		$rows       = array();
		$described  = 0;
		$unreadable = 0;
		foreach ( $items as $item ) {
			$copy = Templates::readCopy( $item['raw'] );
			if ( null === $copy ) {
				++$unreadable;
				continue;
			}
			++$described;
			$base = array(
				'product'   => (string) $item['product'],
				'variation' => (string) $item['variation'],
				'sku'       => (string) $item['sku'],
				'template'  => $copy['template']['name'],
				'version'   => $copy['template']['version'] > 0 ? $copy['template']['version'] : '',
				'since'     => $copy['template']['since'],
			);
			if ( ! $copy['packaging'] || array() === $copy['parts'] ) {
				$rows[] = $base + array(
					'part'          => '',
					'level'         => '',
					'material_code' => self::NONE,
					'material'      => $none,
					'separable'     => '',
					'missing'       => '',
					'info_tri'      => '',
				);
				continue;
			}
			foreach ( $copy['parts'] as $p ) {
				$material = (string) ( $p['material'] ?? '' );
				$rows[]   = $base + array(
					'part'          => (string) ( $p['name'] ?? '' ),
					'level'         => (string) ( $p['role'] ?? '' ),
					'material_code' => $material,
					'material'      => (string) $english( $material ),
					'separable'     => ! empty( $p['separable'] ) ? 'yes' : 'no',
					'missing'       => $requested === $material ? 'yes' : 'no',
					'info_tri'      => (string) ( $p['info_tri'] ?? '' ),
				);
			}
		}
		return array(
			'rows'       => $rows,
			'described'  => $described,
			'unreadable' => $unreadable,
		);
	}

	/**
	 * Columns for `Csv::toCsv`, their labels under the language of the locale and English.
	 *
	 * @param array  $labels Key => label.
	 * @param string $locale Locale.
	 * @return array Array( 'columns', 'labels' ).
	 */
	public static function csvColumns( array $labels, string $locale ): array {
		$lang    = strtolower( substr( $locale, 0, 2 ) );
		$columns = array();
		$texts   = array();
		foreach ( self::COLUMNS as $key => $type ) {
			$columns[]              = array(
				'key'   => $key,
				'type'  => $type,
				'label' => 'col.' . $key,
			);
			$text                   = (string) ( $labels[ $key ] ?? $key );
			$texts[ 'col.' . $key ] = array(
				'en'  => $text,
				$lang => $text,
			);
		}
		return array(
			'columns' => $columns,
			'labels'  => $texts,
		);
	}

	/**
	 * Name of the file.
	 *
	 * @param string $today Day.
	 * @return string Name.
	 */
	public static function fileName( string $today ): string {
		return 'tribino-packaging-components-' . $today . '.csv';
	}
}
