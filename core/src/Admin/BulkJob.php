<?php
/**
 * State of a bulk attribute assignment, processed in batches by Action Scheduler.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Admin;

/**
 * Pure functions on the job array, stored in one option between batches:
 * `id`, `status` (`running`, `done`, `cancelled`), `tasks` (attribute => value, null to
 * clear), `items` (list of array( product id, task index )), `cursor` (next item),
 * `total`, `updated`, `missing` (products deleted meanwhile), `createdAt`, `finishedAt`.
 *
 * The cursor moves only after a batch is written: a batch cut by a timeout or a fatal error
 * is written again on resume. Writing the same values twice gives the same products.
 */
final class BulkJob {

	/**
	 * Products per Action Scheduler action: well under the 30 s of a shared host.
	 */
	const BATCH_SIZE = 25;

	/**
	 * New job from groups of products. A product in several groups takes the values of the
	 * largest group (fewer answers to check, same rule as the Shopify assistant); groups
	 * without values are skipped.
	 *
	 * @param string $id     Job id.
	 * @param array  $groups List of array( 'values' => attribute => value|null, 'ids' => int[] ).
	 * @param int    $now    Unix time.
	 * @return array Job.
	 */
	public static function create( string $id, array $groups, int $now ): array {
		$order = array_keys( $groups );
		usort(
			$order,
			static function ( $a, $b ) use ( $groups ): int {
				$by_size = count( $groups[ $b ]['ids'] ) <=> count( $groups[ $a ]['ids'] );
				return 0 !== $by_size ? $by_size : $a <=> $b;
			}
		);
		$tasks = array();
		$items = array();
		$seen  = array();
		foreach ( $order as $g ) {
			if ( empty( $groups[ $g ]['values'] ) ) {
				continue;
			}
			$task = count( $tasks );
			$used = false;
			foreach ( $groups[ $g ]['ids'] as $product_id ) {
				$product_id = (int) $product_id;
				if ( $product_id <= 0 || isset( $seen[ $product_id ] ) ) {
					continue;
				}
				$seen[ $product_id ] = true;
				$items[]             = array( $product_id, $task );
				$used                = true;
			}
			if ( $used ) {
				$tasks[] = $groups[ $g ]['values'];
			}
		}
		return array(
			'format'     => 1,
			'id'         => $id,
			'status'     => array() === $items ? 'done' : 'running',
			'tasks'      => $tasks,
			'items'      => $items,
			'cursor'     => 0,
			'total'      => count( $items ),
			'updated'    => 0,
			'missing'    => 0,
			'createdAt'  => $now,
			'finishedAt' => array() === $items ? $now : null,
		);
	}

	/**
	 * Next batch: list of array( product id, values ).
	 *
	 * @param array $job  Job.
	 * @param int   $size Batch size.
	 * @return array Batch.
	 */
	public static function batch( array $job, int $size = self::BATCH_SIZE ): array {
		if ( 'running' !== $job['status'] ) {
			return array();
		}
		$out = array();
		foreach ( array_slice( $job['items'], $job['cursor'], max( 1, $size ) ) as $item ) {
			$out[] = array( $item[0], $job['tasks'][ $item[1] ] );
		}
		return $out;
	}

	/**
	 * Job after a written batch.
	 *
	 * @param array $job     Job.
	 * @param int   $updated Products written.
	 * @param int   $missing Products not found (deleted since the job was created).
	 * @param int   $now     Unix time.
	 * @return array Job.
	 */
	public static function advance( array $job, int $updated, int $missing, int $now ): array {
		$job['cursor']  = min( $job['total'], $job['cursor'] + $updated + $missing );
		$job['updated'] = $job['updated'] + $updated;
		$job['missing'] = $job['missing'] + $missing;
		if ( $job['cursor'] >= $job['total'] ) {
			$job['status']     = 'done';
			$job['finishedAt'] = $now;
		}
		return $job;
	}

	/**
	 * Cancelled job: what is written stays written.
	 *
	 * @param array $job Job.
	 * @param int   $now Unix time.
	 * @return array Job.
	 */
	public static function cancel( array $job, int $now ): array {
		if ( 'running' === $job['status'] ) {
			$job['status']     = 'cancelled';
			$job['finishedAt'] = $now;
		}
		return $job;
	}

	/**
	 * State shown to the merchant: a running job without any pending or running action is
	 * interrupted (batch failed, queue lost) and waits for "Resume".
	 *
	 * @param array $job    Job.
	 * @param bool  $queued Whether an action of the job is pending or running.
	 * @return string `running`, `interrupted`, `done` or `cancelled`.
	 */
	public static function state( array $job, bool $queued ): string {
		if ( 'running' === $job['status'] && ! $queued ) {
			return 'interrupted';
		}
		return (string) $job['status'];
	}

	/**
	 * Progress for the screen.
	 *
	 * @param array $job    Job.
	 * @param bool  $queued See state().
	 * @return array Array( 'state', 'done', 'total', 'percent', 'updated', 'missing' ).
	 */
	public static function progress( array $job, bool $queued ): array {
		$total = (int) $job['total'];
		$done  = (int) $job['cursor'];
		return array(
			'state'   => self::state( $job, $queued ),
			'done'    => $done,
			'total'   => $total,
			'percent' => $total > 0 ? (int) floor( 100 * $done / $total ) : 100,
			'updated' => (int) $job['updated'],
			'missing' => (int) $job['missing'],
		);
	}

	/**
	 * Grouping key of a SKU: the part before the first separator (`-`, `_`, space, `.`, `/`),
	 * upper case, as in the Shopify assistant (T070); empty SKU: empty key.
	 *
	 * @param string $sku SKU.
	 * @return string Prefix.
	 */
	public static function skuPrefix( string $sku ): string {
		$sku = trim( $sku );
		if ( '' === $sku ) {
			return '';
		}
		$parts = preg_split( '#[-_ ./]#', $sku );
		$first = is_array( $parts ) ? (string) $parts[0] : $sku;
		return strtoupper( '' === $first ? $sku : $first );
	}
}
