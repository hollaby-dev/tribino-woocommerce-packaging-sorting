<?php
/**
 * Rows of packaging parts in the admin forms (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

/**
 * One row per part: level (templates only), name, material of the closed list, "separable by
 * hand", the French Info-tri line copied from the packaging, and a remove button. Spare rows are
 * rendered empty; a small script hides them behind "Add a part" (without script they stay visible
 * and an empty row is ignored at save).
 */
final class PartsForm {

	/**
	 * Parts typed in the request (empty rows dropped).
	 *
	 * @param array $rows    Posted rows (`role`, `name`, `material`, `separable`, `infotri`).
	 * @param bool  $levels  With a level (templates) or always e-commerce (shipping).
	 * @param int   $max     Rows read at most.
	 * @return array Parts (`role`, `name`, `material`, `separable`, `infoTri`).
	 */
	public static function fromPost( array $rows, bool $levels, int $max ): array {
		$out = array();
		foreach ( array_slice( array_values( $rows ), 0, $max + 5 ) as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$name     = self::text( $r['name'] ?? '', 120 );
			$material = sanitize_key( (string) ( $r['material'] ?? '' ) );
			$infotri  = Templates::line( self::text( $r['infotri'] ?? '', 400 ) );
			if ( '' === $name && '' === $material && '' === $infotri ) {
				continue;
			}
			$role  = (string) ( $r['role'] ?? 'primary' );
			$out[] = array(
				'role'      => $levels && in_array( $role, Templates::ROLES, true ) ? $role : ( $levels ? 'primary' : 'ecommerce' ),
				'name'      => $name,
				'material'  => $material,
				'separable' => ! empty( $r['separable'] ),
				'infoTri'   => $infotri,
			);
		}
		return $out;
	}

	/**
	 * A scalar of the request as one line of text.
	 *
	 * @param mixed $v   Value.
	 * @param int   $max Characters kept.
	 * @return string Text.
	 */
	public static function text( $v, int $max ): string {
		$s = is_scalar( $v ) ? trim( sanitize_text_field( (string) $v ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max, 'UTF-8' ) : substr( $s, 0, $max );
	}

	/**
	 * The rows of a form.
	 *
	 * @param string        $id     Id base.
	 * @param string        $name   Name base of the fields (`<name>[<n>][field]`).
	 * @param array         $parts  Parts shown.
	 * @param int           $max    Rows in total (spares included).
	 * @param bool          $levels Show the level.
	 * @param PackagingData $data   Materials.
	 * @param string        $lang   Language of the admin.
	 */
	public static function render( string $id, string $name, array $parts, int $max, bool $levels, PackagingData $data, string $lang ): void {
		$roles = array(
			'primary'   => __( 'Sales packaging (around the product)', 'tribino' ),
			'secondary' => __( 'Grouped packaging (multipack, outer box)', 'tribino' ),
			'ecommerce' => __( 'E-commerce packaging (shipping box or bag)', 'tribino' ),
		);
		echo '<ol class="cfb-pk-parts" id="' . esc_attr( $id ) . '">';
		$count = max( count( $parts ) + 1, 1 );
		for ( $n = 0; $n < $max; $n++ ) {
			$p   = $parts[ $n ] ?? array(
				'role'      => $levels ? 'primary' : 'ecommerce',
				'name'      => '',
				'material'  => '',
				'separable' => true,
				'infoTri'   => '',
			);
			$rid = $id . '-' . $n;
			$fn  = $name . '[' . $n . ']';
			/* translators: %d: number of the part. */
			$heading = sprintf( __( 'Part %d', 'tribino' ), $n + 1 );
			echo '<li class="cfb-pk-part' . ( $n >= $count ? ' cfb-pk-part--spare' : '' ) . '" id="' . esc_attr( $rid ) . '"><fieldset class="cfb-pk-part__box" id="' . esc_attr( $rid . '-box' ) . '"><legend id="' . esc_attr( $rid . '-legend' ) . '">' . esc_html( $heading ) . '</legend>';
			if ( $levels ) {
				echo '<p class="cfb-pk-field" id="' . esc_attr( $rid . '-role-row' ) . '"><label for="' . esc_attr( $rid . '-role' ) . '" id="' . esc_attr( $rid . '-role-label' ) . '">' . esc_html__( 'Packaging level', 'tribino' ) . '</label><select name="' . esc_attr( $fn . '[role]' ) . '" id="' . esc_attr( $rid . '-role' ) . '">';
				foreach ( $roles as $value => $label ) {
					echo '<option value="' . esc_attr( $value ) . '" id="' . esc_attr( $rid . '-role-' . $value ) . '"' . selected( $p['role'], $value, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select></p>';
			}
			echo '<p class="cfb-pk-field" id="' . esc_attr( $rid . '-name-row' ) . '"><label for="' . esc_attr( $rid . '-name' ) . '" id="' . esc_attr( $rid . '-name-label' ) . '">' . esc_html__( 'Part name', 'tribino' ) . '</label><input type="text" maxlength="120" name="' . esc_attr( $fn . '[name]' ) . '" id="' . esc_attr( $rid . '-name' ) . '" value="' . esc_attr( $p['name'] ) . '" placeholder="' . esc_attr( $levels ? __( 'Cap', 'tribino' ) : __( 'Box', 'tribino' ) ) . '"></p>';
			echo '<p class="cfb-pk-field" id="' . esc_attr( $rid . '-material-row' ) . '"><label for="' . esc_attr( $rid . '-material' ) . '" id="' . esc_attr( $rid . '-material-label' ) . '">' . esc_html__( 'Material', 'tribino' ) . '</label><select name="' . esc_attr( $fn . '[material]' ) . '" id="' . esc_attr( $rid . '-material' ) . '">';
			echo '<option value="" id="' . esc_attr( $rid . '-material-choose' ) . '">' . esc_html__( 'Choose a material', 'tribino' ) . '</option>';
			foreach ( array_merge( $data->materials(), array( $data->requested() ) ) as $code ) {
				echo '<option value="' . esc_attr( $code ) . '" id="' . esc_attr( $rid . '-material-' . $code ) . '"' . selected( $p['material'], $code, false ) . '>' . esc_html( $data->materialLabel( $code, $lang ) ) . '</option>';
			}
			echo '</select></p>';
			echo '<p class="cfb-pk-field cfb-pk-field--check" id="' . esc_attr( $rid . '-separable-row' ) . '"><label id="' . esc_attr( $rid . '-separable-label' ) . '"><input type="checkbox" value="1" name="' . esc_attr( $fn . '[separable]' ) . '" id="' . esc_attr( $rid . '-separable' ) . '"' . checked( ! empty( $p['separable'] ), true, false ) . '> ' . esc_html__( 'Customers can separate it by hand', 'tribino' ) . '</label></p>';
			echo '<p class="cfb-pk-field" id="' . esc_attr( $rid . '-infotri-row' ) . '"><label for="' . esc_attr( $rid . '-infotri' ) . '" id="' . esc_attr( $rid . '-infotri-label' ) . '">' . esc_html__( 'Info-tri line (France), as printed on the packaging', 'tribino' ) . '</label><input type="text" maxlength="200" lang="fr" name="' . esc_attr( $fn . '[infotri]' ) . '" id="' . esc_attr( $rid . '-infotri' ) . '" value="' . esc_attr( (string) ( $p['infoTri'] ?? '' ) ) . '" placeholder="' . esc_attr__( 'Flacon : bac de tri', 'tribino' ) . '" aria-describedby="' . esc_attr( $id . '-infotri-help' ) . '"></p>';
			/* translators: %d: number of the part. */
			echo '<p class="cfb-pk-field" id="' . esc_attr( $rid . '-remove-row' ) . '"><button type="button" class="button-link cfb-pk-remove" id="' . esc_attr( $rid . '-remove' ) . '" aria-label="' . esc_attr( sprintf( __( 'Remove part %d', 'tribino' ), $n + 1 ) ) . '">' . esc_html__( 'Remove', 'tribino' ) . '</button></p>';
			echo '</fieldset></li>';
		}
		echo '</ol>';
		echo '<p class="description" id="' . esc_attr( $id . '-infotri-help' ) . '">' . esc_html__( 'Info-tri: copy the line of each part from the Info-tri printed on the packaging, for example "Flacon : bac de tri". Leave it empty for a part without one. Tribino never writes it for you; customers in France see these lines on the product page.', 'tribino' ) . '</p>';
		echo '<p id="' . esc_attr( $id . '-add-row' ) . '"><button type="button" class="button cfb-pk-add" id="' . esc_attr( $id . '-add' ) . '" data-list="' . esc_attr( $id ) . '">' . esc_html__( 'Add a part', 'tribino' ) . '</button></p>';
	}

	/**
	 * Script of the rows: spare rows hidden until "Add a part"; "Remove" clears a row and hides it.
	 *
	 * @return string JavaScript.
	 */
	public static function script(): string {
		return '(function(){document.querySelectorAll(".cfb-pk-part--spare").forEach(function(li){li.hidden=true;});'
			. 'document.querySelectorAll(".cfb-pk-add").forEach(function(b){b.addEventListener("click",function(){var li=document.querySelector("#"+b.dataset.list+" > li[hidden]");if(li){li.hidden=false;var f=li.querySelector("input[type=text]");if(f){f.focus();}}if(!document.querySelector("#"+b.dataset.list+" > li[hidden]")){b.disabled=true;}});});'
			. 'document.querySelectorAll(".cfb-pk-remove").forEach(function(b){b.addEventListener("click",function(){var li=b.closest("li");li.querySelectorAll("input[type=text]").forEach(function(i){i.value="";});li.querySelectorAll("select").forEach(function(s){s.selectedIndex=s.querySelector("option[value=\'\']")?0:s.selectedIndex;});li.hidden=true;var add=li.parentNode.parentNode.querySelector(".cfb-pk-add");if(add){add.disabled=false;}});});})();';
	}
}
