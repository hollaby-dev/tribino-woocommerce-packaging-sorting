<?php
/**
 * Writing of hazard sheets on their products, in batches (T330).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

use Cfb\Emballage\Admin\BulkJob;

/**
 * One job at a time (BulkJob, stored in one option): attach a sheet, update the products of a
 * changed sheet, detach or delete a sheet. The first batch is written in the request, so a
 * sheet of 25 products or fewer is on them when the page comes back; the rest goes to Action
 * Scheduler. Products deleted meanwhile are listed with the job (`failed`).
 */
final class SheetJobs {

	/** Failed items kept with the job (shown to the merchant). */
	const MAX_FAILED = 50;

	/**
	 * Prefix of the plugin.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Jobs of a plugin.
	 *
	 * @param string $prefix Prefix, `[a-z0-9_]`.
	 */
	public function __construct( string $prefix ) {
		$this->prefix = $prefix;
	}

	/**
	 * Hooks the batches and the polling of the progress.
	 */
	public function register(): void {
		add_action( $this->hook(), array( $this, 'runBatch' ) );
		add_action( 'wp_ajax_' . $this->prefix . '_sheet_job', array( $this, 'ajaxStatus' ) );
	}

	/**
	 * Action Scheduler hook of a batch.
	 *
	 * @return string Hook.
	 */
	public function hook(): string {
		return $this->prefix . '_sheet_batch';
	}

	/**
	 * Option that holds the job.
	 *
	 * @return string Option.
	 */
	public function option(): string {
		return $this->prefix . '_sheet_job';
	}

	/**
	 * Current job, or null.
	 *
	 * @return array|null Job.
	 */
	public function job(): ?array {
		$job = get_option( $this->option(), null );
		return is_array( $job ) && isset( $job['id'], $job['items'] ) ? $job : null;
	}

	/**
	 * Whether a job is still writing (running or interrupted).
	 *
	 * @return bool
	 */
	public function busy(): bool {
		$job = $this->job();
		return null !== $job && 'running' === $job['status'];
	}

	/**
	 * Whether an action of the job is pending or running.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	public function queued( array $job ): bool {
		return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $this->hook(), array( $job['id'] ), $this->prefix );
	}

	/**
	 * Starts a job: first batch now, the rest in the background.
	 *
	 * @param array $groups Groups of BulkJob.
	 * @param array $about  Array( 'kind' => attach|update|detach|delete, 'sheet' => name, 'sheetId' => int ).
	 * @return array|null The job, null when another one is still running.
	 */
	public function start( array $groups, array $about ): ?array {
		if ( $this->busy() ) {
			return null;
		}
		$job           = BulkJob::create( wp_generate_uuid4(), $groups, time() );
		$job['about']  = $about;
		$job['failed'] = array();
		update_option( $this->option(), $job, false );
		$this->runBatch( $job['id'] );
		$job = $this->job();
		if ( $job && 'running' === $job['status'] ) {
			$this->enqueue( $job );
		}
		return $job;
	}

	/**
	 * Queues the next batch.
	 *
	 * @param array $job Job.
	 */
	public function enqueue( array $job ): void {
		if ( function_exists( 'as_enqueue_async_action' ) && ! $this->queued( $job ) ) {
			as_enqueue_async_action( $this->hook(), array( $job['id'] ), $this->prefix );
		}
	}

	/**
	 * Writes one batch. An exception leaves the cursor where it was: the job shows
	 * "interrupted" and the merchant resumes it.
	 *
	 * @param string $job_id Job id.
	 */
	public function runBatch( $job_id ): void {
		$job = $this->job();
		if ( ! $job || $job['id'] !== $job_id || 'running' !== $job['status'] ) {
			return;
		}
		$updated = 0;
		$missing = 0;
		foreach ( BulkJob::batch( $job ) as list( $product_id, $values ) ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				++$missing;
				if ( count( $job['failed'] ) < self::MAX_FAILED ) {
					$job['failed'][] = array( (int) $product_id, 'deleted' );
				}
				continue;
			}
			SheetStore::write( $product, $values );
			$product->save();
			++$updated;
		}
		$current = $this->job();
		if ( ! $current || $current['id'] !== $job_id || 'running' !== $current['status'] ) {
			return;
		}
		$job = BulkJob::advance( $job, $updated, $missing, time() );
		update_option( $this->option(), $job, false );
		if ( 'running' === $job['status'] && did_action( $this->hook() ) ) {
			$this->enqueue( $job );
		}
	}

	/**
	 * Cancels the job: what is written stays written.
	 */
	public function cancel(): void {
		$job = $this->job();
		if ( $job ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $this->hook(), array( $job['id'] ), $this->prefix );
			}
			update_option( $this->option(), BulkJob::cancel( $job, time() ), false );
		}
	}

	/**
	 * Resumes an interrupted job.
	 */
	public function resume(): void {
		$job = $this->job();
		if ( $job && 'running' === $job['status'] ) {
			$this->enqueue( $job );
		}
	}

	/**
	 * The merchant saw the end of the job: its notice goes away.
	 */
	public function seen(): void {
		$job = $this->job();
		if ( $job && 'running' !== $job['status'] && empty( $job['seen'] ) ) {
			$job['seen'] = true;
			update_option( $this->option(), $job, false );
		}
	}

	/**
	 * Progress, with what the job does.
	 *
	 * @return array|null BulkJob::progress() + `about`, `failed`, `seen`.
	 */
	public function progress(): ?array {
		$job = $this->job();
		if ( ! $job ) {
			return null;
		}
		$p           = BulkJob::progress( $job, $this->queued( $job ) );
		$p['about']  = (array) ( $job['about'] ?? array() );
		$p['failed'] = (array) ( $job['failed'] ?? array() );
		$p['seen']   = ! empty( $job['seen'] );
		return $p;
	}

	/**
	 * Progress for the polling of the screen.
	 */
	public function ajaxStatus(): void {
		if ( ! check_ajax_referer( $this->prefix . '_sheet_job', false, false ) ) {
			wp_send_json_error( array( 'message' => __( 'The page expired. Reload it and try again.', 'tribino' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change products.', 'tribino' ) ), 403 );
		}
		$p = $this->progress();
		if ( null === $p ) {
			wp_send_json_error( array( 'message' => __( 'No update in progress.', 'tribino' ) ), 404 );
		}
		wp_send_json_success(
			array(
				'state' => $p['state'],
				'done'  => $p['done'],
				'total' => $p['total'],
				'text'  => self::progressText( $p ),
			)
		);
	}

	/**
	 * Progress sentence.
	 *
	 * @param array $p Progress.
	 * @return string Text.
	 */
	public static function progressText( array $p ): string {
		return sprintf(
			/* translators: 1: products done, 2: products in the update. */
			_n( '%1$s of %2$s product updated', '%1$s of %2$s products updated', $p['total'], 'tribino' ),
			number_format_i18n( $p['done'] ),
			number_format_i18n( $p['total'] )
		);
	}
}
