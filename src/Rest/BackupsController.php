<?php
/**
 * /zipline/v1/backups: the backups imports keep, for rollback.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Database\Target\Targets;
use Zipline\Jobs\JobStore;
use Zipline\Support\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Routes (administrators only):
 * - GET    /backups            every backup, newest first: its tables, the
 *                              files it kept, and whether it can be rolled back to
 * - DELETE /backups/{backup}   delete a backup's tables, files and record
 *
 * Rolling back is a job: POST /jobs with type "rollback".
 */
final class BackupsController extends \WP_REST_Controller {

	/**
	 * Sets the namespace and route base.
	 */
	public function __construct() {
		$this->namespace = 'zipline/v1';
		$this->rest_base = 'backups';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<backup>zlb_[a-z0-9]{6}_)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Administrators only.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to manage Zipline backups.', 'zipline' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Lists backups.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		return rest_ensure_response( Backups::all( Targets::current() ) );
	}

	/**
	 * Deletes a backup. Only allowed while no job is running, since an
	 * import or rollback in progress may be using it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$backup = (string) $request['backup'];
		$target = Targets::current();
		$known  = array_column( Backups::all( $target ), 'backup' );

		if ( ! in_array( $backup, $known, true ) ) {
			return new \WP_Error( 'zipline_backup_not_found', __( 'There is no such backup.', 'zipline' ), array( 'status' => 404 ) );
		}

		if ( null !== ( new JobStore() )->active() ) {
			return new \WP_Error( 'zipline_job_active', __( 'A job is in progress. Let it finish before deleting backups.', 'zipline' ), array( 'status' => 409 ) );
		}

		try {
			$tables = Backups::delete( $target, $backup );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'zipline_backup_error', $e->getMessage(), array( 'status' => 500 ) );
		}

		return rest_ensure_response(
			array(
				'deleted' => true,
				'backup'  => $backup,
				'tables'  => $tables,
			)
		);
	}
}
