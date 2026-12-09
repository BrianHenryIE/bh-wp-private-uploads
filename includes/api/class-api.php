<?php
/**
 * Provides functions for moving files to the private uploads folder for the plugin.
 * Creates the directory and checks it is private via a http call.
 *
 * @package brianhenryie/bh-wp-private-uploads
 */

namespace BrianHenryIE\WP_Private_Uploads\API;

use BrianHenryIE\WP_Private_Uploads\Admin\Admin_Notices;
use BrianHenryIE\WP_Private_Uploads\API_Interface;
use BrianHenryIE\WP_Private_Uploads\BH_WP_Private_Uploads_Hooks;
use BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Interface;
use BrianHenryIE\WP_Private_Uploads\WP_Includes\Cron;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use WP_HTTP_Requests_Response;
use WP_Post;

/**
 * @uses \BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Interface::get_uploads_subdirectory_name()
 * @uses \BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Interface::get_post_type_name()
 */
class API implements API_Interface {
	use LoggerAwareTrait;

	/**
	 * API constructor.
	 *
	 * @param Private_Uploads_Settings_Interface $settings The configuration.
	 * @param LoggerInterface                    $logger A PSR logger (optional).
	 */
	public function __construct(
		protected Private_Uploads_Settings_Interface $settings,
		?LoggerInterface $logger = null
	) {
		$this->setLogger( $logger ?? new NullLogger() );
	}

	/**
	 * Downloads a file and saves it in uploads/private/...
	 *
	 * @param string             $file_url Remote URL to download file from.
	 * @param ?string            $filename Destination filename.
	 * @param ?DateTimeInterface $datetime Destination uploads subdir date.
	 *
	 * @return File_Upload_Result On success, returns file attributes.
	 *                            On failure, returns error message.
	 * @throws Private_Uploads_Exception When the `bh_wp_private_uploads_can_upload` filter returns false|WordPress download_url() failure.
	 */
	public function download_remote_file_to_private_uploads( string $file_url, ?string $filename = null, ?DateTimeInterface $datetime = null ): File_Upload_Result {

		$tmp_file = download_url( $file_url );

		if ( is_wp_error( $tmp_file ) ) {
			throw new Private_Uploads_Exception(
				message: "Failed `download_url( {$file_url} )` in " . __NAMESPACE__ . ' Private Uploads API: ' . $tmp_file->get_error_message(),
				wp_error: $tmp_file,
			);
		}

		$filename = sanitize_file_name( basename( $filename ?: $file_url ) );

		$result = $this->move_file_to_private_uploads( $tmp_file, $filename, $datetime );

		if ( is_readable( $tmp_file ) ) {
			wp_delete_file( $tmp_file );
		}

		return $result;
	}

	/**
	 * Use internal WordPress functions to move a file into private uploads.
	 * i.e. creates the folders and checks for unique filenames.
	 *
	 * @see wp_handle_upload()
	 *
	 * @param string             $tmp_file The full filepath of the existing file to move.
	 * @param string             $filename The preferred name of the destination file (will be appended with -1, -2 etc. as needed).
	 * @param ?DateTimeInterface $datetime A DateTime for which folder the file should be put in, i.e. 2022/22 etc.
	 * @param ?int               $filesize The size in bytes. Calculated automatically.
	 *
	 * @return File_Upload_Result On success, returns file attributes.
	 *
	 * @throws Private_Uploads_Exception When the `bh_wp_private_uploads_can_upload` filter returns false|file exists failure.
	 */
	public function move_file_to_private_uploads( string $tmp_file, string $filename, ?DateTimeInterface $datetime = null, ?int $filesize = null ): File_Upload_Result {

		/**
		 * Filter whether this file may be moved into private uploads.
		 *
		 * Authorization is the responsibility of the calling code / request handler
		 * (REST permission_callback, admin-ajax capability checks, CLI). This filter
		 * exists for consumer plugins that want an additional guard.
		 *
		 * @hooked "bh_wp_private_uploads_can_upload"
		 *
		 * @param bool   $can_upload     Default true.
		 * @param string $plugin_slug    The plugin slug of this private uploads instance.
		 * @param string $post_type_name The post type name of this private uploads instance.
		 * @param string $tmp_file       Source filepath.
		 * @param string $filename       Destination filename.
		 */
		if ( ! apply_filters(
			'bh_wp_private_uploads_can_upload',
			true,
			$this->settings->get_plugin_slug(),
			$this->settings->get_post_type_name(),
			$tmp_file,
			$filename
		) ) {
			throw new Private_Uploads_Exception( 'Upload rejected by bh_wp_private_uploads_can_upload filter.' );
		}

		if ( ! is_readable( $tmp_file ) ) {
			throw new Private_Uploads_Exception( "Failed to read file( {$tmp_file} )" );
		}

		// Ensure the private directory and its guard file exist even when `init`-time creation was skipped
		// (e.g. a frontend request). A `file_exists()` is negligible next to the upload itself.
		$this->create_directory();

		$file = array(
			'name'     => sanitize_file_name( basename( $filename ) ),
			'tmp_name' => $tmp_file,
			'error'    => UPLOAD_ERR_OK,
		);

		// Look at the extension.
		$mime     = wp_check_filetype( $tmp_file );
		$mimetype = $mime['type'];
		if ( ! $mimetype && function_exists( 'mime_content_type' ) ) {
			// Use `ext-fileinfo` to look inside the file.
			$mimetype = mime_content_type( $tmp_file );
		}
		if ( is_string( $mimetype ) ) {
			$file['type'] = $mimetype;
		}

		$filesize = $filesize ?? filesize( $tmp_file );
		if ( is_int( $filesize ) ) {
			$file['size'] = $filesize;
		}

		add_filter( 'upload_dir', array( $this, 'set_private_uploads_path' ), 10, 1 );

		/**
		 * This function isn't designed to use the `action` POST parameter. We set it to our own action name and
		 * restore the existing one after. We don't use this value anywhere else.
		 *
		 * @see _wp_handle_upload
		 *
		 * phpcs:disable WordPress.Security.NonceVerification.Missing
		 * phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		 * phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		 */
		$post_action_was_set = isset( $_POST['action'] );
		$post_action_before  = $post_action_was_set ? $_POST['action'] : null;

		$action          = 'wp_handle_private_upload';
		$_POST['action'] = $action;

		// The filter must always be removed and `$_POST['action']` restored, even when `wp_handle_upload()`
		// fails; otherwise the `upload_dir` filter stays attached for the rest of the request, silently
		// redirecting all subsequent uploads into the private directory.
		try {
			/**
			 * Because a custom error handler can be used, the array returned could potentially be any shape.
			 *
			 * @var array{error:string}|array{file?:string,url?:string,type?:string} $file
			 */
			$file = wp_handle_upload( $file, array( 'action' => $action ) );

			if ( isset( $file['error'] ) ) {
				throw new Private_Uploads_Exception( $file['error'] );
			}

			if ( ! isset( $file['file'], $file['url'], $file['type'] ) ) {
				$missing = array_diff( array( 'file', 'url', 'type' ), array_keys( $file ) );
				throw new Private_Uploads_Exception( 'Missing keys from wp_handle_upload() result: ' . implode( ', ', $missing ) );
			}
		} finally {
			remove_filter( 'upload_dir', array( $this, 'set_private_uploads_path' ) );

			if ( $post_action_was_set ) {
				$_POST['action'] = $post_action_before;
			} else {
				unset( $_POST['action'] );
			}
		}

		return new File_Upload_Result(
			file: $file['file'],
			url: $file['url'],
			type: $file['type'],
		);
	}

	/**
	 * Downloads a file, saves it in private uploads, and creates a post of the configured custom
	 * post type to record it, assigning an owner (post_author).
	 *
	 * @param string             $file_url Remote URL to download file from.
	 * @param ?string            $filename Destination filename.
	 * @param ?int               $post_author_id User id to assign as owner. Default: none (`post_author` = `0`).
	 * @param ?int               $post_parent_id Post id to attach the file's post to, e.g. a WooCommerce order id.
	 * @param ?DateTimeInterface $datetime Destination uploads subdir date. Does not affect the post's date.
	 *
	 * @throws Private_Uploads_Exception When the `bh_wp_private_uploads_can_upload` filter returns false|WordPress download_url() failure|post creation failure.
	 */
	public function download_remote_file_to_private_uploads_and_create_post(
		string $file_url,
		?string $filename = null,
		?int $post_author_id = null,
		?int $post_parent_id = null,
		?DateTimeInterface $datetime = null
	): File_Upload_With_Post_Result {

		$result = $this->download_remote_file_to_private_uploads( $file_url, $filename, $datetime );

		$post_id = $this->create_post_for_file( $result, $post_author_id, $post_parent_id );

		return new File_Upload_With_Post_Result(
			file: $result->file,
			url: $result->url,
			type: $result->type,
			post_id: $post_id,
		);
	}

	/**
	 * Moves a local file to private uploads and creates a post of the configured custom post type
	 * to record it, assigning an owner (post_author).
	 *
	 * @param string             $tmp_file The full filepath of the existing file to move.
	 * @param string             $filename The preferred name of the destination file (will be appended with -1, -2 etc. as needed).
	 * @param ?int               $post_author_id User id to assign as owner. Default: none (`post_author` = `0`).
	 * @param ?int               $post_parent_id Post id to attach the file's post to, e.g. a WooCommerce order id.
	 * @param ?DateTimeInterface $datetime A DateTime for which folder the file should be put in, i.e. 2022/22 etc. Does not affect the post's date.
	 * @param ?int               $filesize The size in bytes. Calculated automatically.
	 *
	 * @throws Private_Uploads_Exception When the `bh_wp_private_uploads_can_upload` filter returns false|file exists failure|post creation failure.
	 */
	public function move_file_to_private_uploads_and_create_post(
		string $tmp_file,
		string $filename,
		?int $post_author_id = null,
		?int $post_parent_id = null,
		?DateTimeInterface $datetime = null,
		?int $filesize = null
	): File_Upload_With_Post_Result {

		$result = $this->move_file_to_private_uploads( $tmp_file, $filename, $datetime, $filesize );

		$post_id = $this->create_post_for_file( $result, $post_author_id, $post_parent_id );

		return new File_Upload_With_Post_Result(
			file: $result->file,
			url: $result->url,
			type: $result->type,
			post_id: $post_id,
		);
	}

	/**
	 * Create a post of the configured custom post type recording a file already in private uploads.
	 *
	 * Follows the same steps as {@see media_handle_upload()} after {@see wp_handle_upload()}, with the
	 * post type swapped from `attachment` to the configured custom post type, as is done for web UI
	 * uploads in {@see \BrianHenryIE\WP_Private_Uploads\WP_Includes\Media::set_post_type_on_insert_attachment()}.
	 *
	 * @param File_Upload_Result $upload The already-moved file's path, URL and MIME type.
	 * @param ?int               $post_author_id User id to assign as owner. Default: none (`post_author` = `0`).
	 * @param ?int               $post_parent_id Post id to attach the file's post to.
	 *
	 * @return int The new post's id.
	 * @throws Private_Uploads_Exception When wp_insert_attachment() fails.
	 */
	protected function create_post_for_file( File_Upload_Result $upload, ?int $post_author_id = null, ?int $post_parent_id = null ): int {

		$args = array(
			'post_mime_type' => $upload->type,
			'guid'           => $upload->url,
			'post_title'     => sanitize_text_field( wp_basename( $upload->file, '.' . pathinfo( $upload->file, PATHINFO_EXTENSION ) ) ),
			'post_content'   => '',
			'post_excerpt'   => '',
			'post_author'    => $post_author_id ?? 0,
			'post_status'    => 'inherit', // What core forces for `attachment`, which our filtered post type would otherwise rely on.
		);

		if ( ! is_null( $post_parent_id ) ) {
			$args['post_parent'] = $post_parent_id;
		}

		// `wp_insert_attachment()` hardcodes the post type to `attachment`, so filter it to our custom post type.
		// The guid match scopes the swap to this exact insert, in case hooks inside `wp_insert_post()` insert further attachments.
		$post_type     = $this->settings->get_post_type_name();
		$set_post_type =
			/**
			 * @param array<string,mixed> $data An array of slashed, sanitized, and processed attachment post data.
			 * @param array<string,mixed> $postarr An array of slashed and sanitized attachment post data, but not processed.
			 * @return array<string,mixed>
			 */
			function ( array $data, array $postarr ) use ( $post_type, $upload ): array {
				if ( ( $postarr['guid'] ?? '' ) === $upload->url ) {
					$data['post_type'] = $post_type;
				}
				return $data;
			};
		add_filter( 'wp_insert_attachment_data', $set_post_type, 10, 2 );
		try {
			$post_id = wp_insert_attachment( $args, $upload->file, $post_parent_id ?? 0, true );
		} finally {
			remove_filter( 'wp_insert_attachment_data', $set_post_type );
		}

		if ( is_wp_error( $post_id ) ) {
			throw new Private_Uploads_Exception(
				message: 'Failed to create post for private upload: ' . $post_id->get_error_message(),
				wp_error: $post_id,
			);
		}

		// Core pattern, see WP_REST_Attachments_Controller::create_item().
		require_once constant( 'ABSPATH' ) . 'wp-admin/includes/media.php';
		require_once constant( 'ABSPATH' ) . 'wp-admin/includes/image.php';

		wp_update_attachment_metadata( $post_id, wp_generate_attachment_metadata( $post_id, $upload->file ) );

		return $post_id;
	}

	/**
	 * Find the posts of the instance's post type that record a file in the private uploads directory.
	 *
	 * `_wp_attached_file` is saved relative to whatever `wp_upload_dir()` returned at the time:
	 * - `yyyy/mm/doc.pdf` – REST and media library uploads, saved while the `upload_dir` filter is active;
	 * - `{private-subdirectory}/yyyy/mm/doc.pdf` – {@see self::create_post_for_file()}, which runs after the
	 *   filter is removed.
	 *
	 * @param string $relative_file_path The file's path relative to the private uploads directory, e.g. `2026/10/doc.pdf`.
	 *
	 * @return WP_Post[] Oldest first.
	 */
	public function get_posts_for_file( string $relative_file_path ): array {

		$relative_file_path = trim( wp_normalize_path( $relative_file_path ), '/' );

		if ( '' === $relative_file_path ) {
			return array();
		}

		$uploads_subdirectory_name = trim( $this->settings->get_uploads_subdirectory_name(), '/' );

		/**
		 * `get_posts()` sets `suppress_filters`, so other plugins' `posts_*` SQL filters do not change which
		 * posts are found.
		 *
		 * @var WP_Post[] $posts
		 */
		$posts = get_posts(
			array(
				'post_type'      => $this->settings->get_post_type_name(),
				'post_status'    => 'inherit',
				'posts_per_page' => 100,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- `_wp_attached_file` is the only record of which file a post is for; `meta_key` is indexed.
				'meta_query'     => array(
					array(
						'key'     => '_wp_attached_file',
						'value'   => array(
							$relative_file_path,
							"{$uploads_subdirectory_name}/{$relative_file_path}",
						),
						'compare' => 'IN',
					),
				),
			)
		);

		return array_values( $posts );
	}

	/**
	 * Filters the uploads directory data to add the uploads/{private-dir} subdirectory path.
	 *
	 * @see wp_upload_dir()
	 *
	 * @hooked upload_dir
	 *
	 * @param array{path:string,url:string,subdir:string,basedir:string,baseurl:string,error:string|false} $upload_dir_data The array from `wp_upload_dir()`.
	 * @return array{path:string,url:string,subdir:string,basedir:string,baseurl:string,error:string|false}
	 */
	public function set_private_uploads_path( array $upload_dir_data ): array {

		// Use private uploads dir.
		$private_directory_name = $this->settings->get_uploads_subdirectory_name();

		$upload_dir_data['basedir'] = "{$upload_dir_data['basedir']}/{$private_directory_name}";
		$upload_dir_data['baseurl'] = "{$upload_dir_data['baseurl']}/{$private_directory_name}";

		$upload_dir_data['path'] = $upload_dir_data['basedir'] . $upload_dir_data['subdir'];
		$upload_dir_data['url']  = $upload_dir_data['baseurl'] . $upload_dir_data['subdir'];

		return $upload_dir_data;
	}

	/**
	 * The absolute filesystem path to the private uploads directory.
	 *
	 * Derived from `wp_upload_dir()` rather than `WP_CONTENT_DIR` so it is correct on multisite
	 * (per-site `sites/{blog_id}` directories) and relocated-uploads (`UPLOADS` constant) installs, and
	 * matches where {@see \BrianHenryIE\WP_Private_Uploads\Frontend\Serve_Private_File::send_private_file()}
	 * reads files from.
	 *
	 * `wp_upload_dir( null, false )` avoids the directory-creation side effect where only the path is needed.
	 */
	protected function get_private_uploads_directory_path(): string {
		$upload_dir = wp_upload_dir( null, false );
		$subdir     = trim( $this->settings->get_uploads_subdirectory_name(), '/' );
		return rtrim( $upload_dir['basedir'], '/' ) . '/' . $subdir;
	}

	/**
	 * The URL of the private uploads directory. Companion to {@see self::get_private_uploads_directory_path()}.
	 */
	protected function get_private_uploads_directory_url(): string {
		$upload_dir = wp_upload_dir( null, false );
		$subdir     = trim( $this->settings->get_uploads_subdirectory_name(), '/' );
		return rtrim( $upload_dir['baseurl'], '/' ) . '/' . $subdir;
	}

	/**
	 * Ensure the private uploads directory exists, best-effort, and write its `index.php` guard file.
	 *
	 * Never throws: this is hooked on `init`, where a failure (e.g. a filesystem-permission error under
	 * WP-CLI) must not fatal the site. The directory is recreated lazily on the next upload. A failure to
	 * create the directory is logged as an error and returned as a `created: false` result carrying the
	 * message; a failure to write the guard file is logged as a warning (the directory is still usable).
	 *
	 * The `init` early-return keeps the filesystem calls off frontend page loads, which is why no
	 * option-based throttle is needed: the remaining callers are admin, cron, WP-CLI and uploads, where a
	 * `file_exists()` is not worth caching.
	 *
	 * TODO: does this maybe happen automatically when the first file is moved?
	 *
	 * @hooked init
	 *
	 * @return Create_Directory_Result
	 */
	public function create_directory(): Create_Directory_Result {
		$dir = $this->get_private_uploads_directory_path();

		// Frontend page loads don't need the directory; avoid the filesystem check on every request.
		if ( doing_action( 'init' ) && ! is_admin() && ! wp_doing_cron() ) {
			return new Create_Directory_Result(
				dir: $dir,
				created: false,
				message: 'Possibly a frontend request',
			);
		}

		try {

			$created = false;

			if ( ! file_exists( $dir ) ) {

				if ( false === wp_mkdir_p( $dir ) ) {
					$message = 'Failed to create directory: ' . $dir;

					$this->logger->error( $message, array( 'dir' => $dir ) );

					return new Create_Directory_Result(
						dir: $dir,
						created: false,
						message: $message,
					);
				}

				$created = true;
			}

			// Also when the directory already exists: it may predate the guard file, or have lost it.
			if ( ! $this->write_guard_file( $dir ) ) {
				// Not fatal – the directory itself is fine, and the file only prevents directory listing –
				// but nothing else will report it: the public-URL check deliberately skips `index.php`.
				$this->logger->warning(
					'Failed to write the private uploads index.php guard file: ' . $dir . '/index.php',
					array( 'dir' => $dir )
				);
			}

			return new Create_Directory_Result(
				dir: $dir,
				created: $created,
				message: $created ? 'Created' : 'Already exists',
			);

		} catch ( \Throwable $throwable ) {
			$this->logger->debug(
				'Private uploads directory could not be created: ' . $throwable->getMessage(),
				array( 'exception' => $throwable )
			);

			return new Create_Directory_Result(
				dir: $dir,
				created: false,
				message: $throwable->getMessage(),
			);
		}
	}

	/**
	 * Write the `index.php` guard file into the directory if it is not already present, so a server with
	 * autoindex enabled cannot list the directory's contents.
	 *
	 * Deliberately no deny-all `.htaccess`. Files here are served by PHP, but the request only reaches PHP
	 * because the rewrite rule in the *site-root* `.htaccess` intercepts the direct uploads URL. Apache
	 * evaluates `Require all denied` in its auth phase, which runs before the fixup phase where
	 * per-directory `mod_rewrite` rules execute – so a deny-all here would 403 the request before the
	 * rewrite could hand it to `Serve_Private_File`, breaking access for authorised users. It would add
	 * nothing on nginx, which ignores `.htaccess` entirely, and it would make
	 * {@see self::check_and_update_is_url_private()} probe a file that servers 403 unconditionally.
	 *
	 * @see \BrianHenryIE\WP_Private_Uploads\WP_Includes\WP_Rewrite::register_rewrite_rule()
	 *
	 * @param string $dir The private uploads directory path.
	 * @return bool True when the guard file is present (already existed or was written successfully).
	 */
	protected function write_guard_file( string $dir ): bool {

		if ( ! is_dir( $dir ) ) {
			return false;
		}

		$index = $dir . '/index.php';

		if ( file_exists( $index ) ) {
			return true;
		}

		/**
		 * WordPress writes the uploads directory with these same functions – `wp_mkdir_p()` is `@mkdir()`,
		 * `_wp_handle_upload()` is `@move_uploaded_file()`, `wp_upload_bits()` is `fopen()`/`fwrite()` –
		 * and there is no `WP_Filesystem` code path for uploads anywhere in core. A host where this write
		 * fails is therefore one whose media library is already broken ("Is its parent directory writable
		 * by the server?"), not a host to support differently.
		 *
		 * `WP_Filesystem` is the updater's privilege shim (its FTP/SSH transports log back into the same
		 * server as the user who owns the files, to replace `wp-admin`/plugins/themes); `wp-content/uploads`
		 * is never one of its targets. It is also not loaded on the `init`, cron and WP-CLI requests that
		 * reach this method, and initialising it there would fail without FTP credentials where a plain
		 * `file_put_contents()` succeeds.
		 *
		 * Checking `is_writable()` up-front means an unwritable directory returns false rather than
		 * emitting a PHP warning.
		 */
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- See above.
		if ( ! is_writable( $dir ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- See above.
		return false !== file_put_contents( $index, "<?php\n// Silence is golden.\n" );
	}

	/**
	 * NB: "Transient key names are limited to 191 characters".
	 *
	 * @see https://developer.wordpress.org/reference/functions/set_transient/
	 */
	protected function get_is_private_transient_name(): string {
		return sprintf(
			'bh_wp_private_uploads_%s_is_private',
			$this->settings->get_post_type_name()
		);
	}

	/**
	 *
	 * @used-by Admin_Notices::admin_notices()
	 */
	public function get_last_checked_is_url_private(): ?Is_Private_Result {

		$transient_name = $this->get_is_private_transient_name();

		$transient_value = get_transient( $transient_name );

		$is_private_result = $this->decode_is_private_result( $transient_value );

		if ( $is_private_result instanceof Is_Private_Result ) {
			return $is_private_result;
		}

		if ( false !== $transient_value ) {
			// E.g. the object stored by an earlier version of the library, or after `Is_Private_Result` changes.
			delete_transient( $transient_name );
			$this->logger->debug(
				'Deleted the {transient_name} transient: its value was not a valid is-private check result.',
				array( 'transient_name' => $transient_name )
			);
		}

		$this->schedule_single_check_is_url_private();

		return null;
	}

	/**
	 * The result as a JSON string, for saving in a transient.
	 *
	 * Saving the object itself would have WordPress `serialize()` it, and so `unserialize()` a class from the
	 * database on every read. JSON can only ever decode to arrays and scalars.
	 *
	 * @see self::decode_is_private_result()
	 *
	 * @param Is_Private_Result $is_private_result The result to save.
	 * @return ?string JSON object with the result's properties as its keys; `last_checked` as an ISO 8601 string in UTC.
	 */
	protected function encode_is_private_result( Is_Private_Result $is_private_result ): ?string {

		$properties = (array) $is_private_result;

		$properties['last_checked'] = DateTimeImmutable::createFromInterface( $is_private_result->last_checked )
			->setTimezone( new DateTimeZone( 'UTC' ) )
			->format( DateTimeInterface::ATOM );

		$json = wp_json_encode( $properties );

		return false === $json ? null : $json;
	}

	/**
	 * Rebuild the result from the JSON string saved in the transient.
	 *
	 * The decoded properties are passed to the constructor by name, so they are checked first: exactly the
	 * constructor's parameters, with the correct types. Anything else is not a result.
	 *
	 * @see self::encode_is_private_result()
	 *
	 * TODO: Log why decoding failed (not a string, invalid JSON, wrong properties or types, unparseable date).
	 *
	 * @param mixed $transient_value The value from `get_transient()`.
	 * @return ?Is_Private_Result Null when the value is not a result saved by `encode_is_private_result()`.
	 */
	protected function decode_is_private_result( mixed $transient_value ): ?Is_Private_Result {

		if ( ! is_string( $transient_value ) ) {
			return null;
		}

		$properties = json_decode( $transient_value, true );

		if (
			! is_array( $properties )
			|| 4 !== count( $properties )
			|| ! isset( $properties['url'], $properties['is_private'], $properties['http_response_code'], $properties['last_checked'] )
			|| ! is_string( $properties['url'] )
			|| ! is_bool( $properties['is_private'] )
			|| ! is_int( $properties['http_response_code'] )
			|| ! is_string( $properties['last_checked'] )
		) {
			return null;
		}

		$last_checked = DateTimeImmutable::createFromFormat( DateTimeInterface::ATOM, $properties['last_checked'] );

		if ( false === $last_checked ) {
			return null;
		}

		$constructor_arguments = array(
			'url'                => $properties['url'],
			'is_private'         => $properties['is_private'],
			'http_response_code' => $properties['http_response_code'],
			'last_checked'       => $last_checked,
		);

		return new Is_Private_Result( ...$constructor_arguments );
	}

	/**
	 * The private uploads directory's filesystem path and URL, the number of posts of the instance's
	 * post type, and the most recent is-the-URL-private check result.
	 *
	 * @used-by CLI::status()
	 */
	public function get_status(): Status_Result {

		// Trashed and auto-draft posts no longer represent a recorded private upload.
		$post_counts = (array) wp_count_posts( $this->settings->get_post_type_name() );
		unset( $post_counts['trash'], $post_counts['auto-draft'] );

		return new Status_Result(
			path: $this->get_private_uploads_directory_path(),
			url: $this->get_private_uploads_directory_url(),
			post_count: (int) array_sum( $post_counts ),
			last_checked_is_private: $this->get_last_checked_is_url_private(),
		);
	}

	/**
	 * Run the check in the background because the desired 403 response can be misinterpreted by admins as an error message.
	 *
	 * `{plugin_slug}_private_uploads_check_url_{post_type}`.
	 *
	 * @see BH_WP_Private_Uploads_Hooks::define_cron_job_hooks()
	 * @see Cron::check_is_url_public()
	 */
	protected function schedule_single_check_is_url_private(): void {
		$cron_hook = ( new Cron( $this, $this->settings, $this->logger ) )->get_check_url_cron_hook_name();
		if ( ! wp_get_scheduled_event( $cron_hook ) ) {
			wp_schedule_single_event(
				time(),
				$cron_hook
			);
		}
	}

	/**
	 * Find a real uploaded file for {@see self::check_and_update_is_url_private()} to request. The check is
	 * only meaningful against a file the webserver would actually serve to a visitor.
	 *
	 * Descends into the `yyyy/mm` subdirectories rather than probing a directory URL, which returns 403 on
	 * any server with autoindex disabled regardless of whether the files inside are readable.
	 *
	 * Skips:
	 * - dotfiles – Apache ships `<FilesMatch "^\.ht">` at server level and most nginx configs deny
	 *   dotfiles, so a `.htaccess` returns 403 however exposed the directory is;
	 * - the `index.php` guard file – hosts commonly deny PHP execution inside `uploads`, which would
	 *   likewise report 403 while every uploaded document remains downloadable.
	 *
	 * Probing either would be a permanent false negative, silently disabling the admin notice.
	 *
	 * @param string $dir Absolute path of the directory to search.
	 * @param int    $max_depth How many levels to descend. Uploads are `yyyy/mm/file`, so two is enough;
	 *                          the limit stops a deep (or symlinked) tree turning an hourly check into a
	 *                          full filesystem walk.
	 * @return ?string Path relative to `$dir`, or null when it contains no uploaded files.
	 */
	protected function find_file_to_probe( string $dir, int $max_depth = 2 ): ?string {

		$entries = array_filter(
			scandir( $dir ) ?: array(),
			fn( string $entry ): bool => ! str_starts_with( $entry, '.' ) && 'index.php' !== $entry
		);

		sort( $entries );

		foreach ( $entries as $entry ) {
			$path = "{$dir}/{$entry}";

			if ( is_file( $path ) && is_readable( $path ) ) {
				return $entry;
			}

			if ( $max_depth > 0 && is_dir( $path ) ) {
				$found = $this->find_file_to_probe( $path, $max_depth - 1 );
				if ( null !== $found ) {
					return "{$entry}/{$found}";
				}
			}
		}

		return null;
	}

	/**
	 * Check is the URL public, store the result in a transient. Return null if undetermined.
	 *
	 * Runs a `wp_remote_get()` on the directory that should be private to verify the webserver is properly configured.
	 *
	 * It should be a pretty fast HTTP request since its target is itself.
	 *
	 * Pings the local private upload dir's url and returns an object indicating is it private and the HTTP response code.
	 *
	 * Changing this to always run on cron so users never misinterpret 403 as an error. It was appearing in Query
	 * Monitor and highlighted red, but 403 is the desired HTTP response code.
	 *
	 * @used-by Cron::check_is_url_public()
	 */
	public function check_and_update_is_url_private(): ?Is_Private_Result {

		$dir = $this->get_private_uploads_directory_path();

		// If the folder does not exist, it does not exist to be private or public, so return null.
		if ( ! is_dir( $dir ) ) {
			delete_transient( $this->get_is_private_transient_name() );
			return null;
		}

		$file_to_probe = $this->find_file_to_probe( $dir );

		// With no uploaded files there is nothing to protect, so nothing to check.
		if ( null === $file_to_probe ) {
			delete_transient( $this->get_is_private_transient_name() );
			return null;
		}

		$is_url_private_result = null;

		foreach ( $this->get_urls_to_probe( $file_to_probe ) as $url ) {

			$probe_result = $this->probe_is_url_private( $url );

			// The request itself failed. For the directory's own URL that leaves nothing to report.
			if ( null === $probe_result ) {
				if ( null === $is_url_private_result ) {
					return null;
				}
				continue;
			}

			$is_url_private_result ??= $probe_result;

			// One readable URL is enough to make the directory public; report that one.
			if ( ! $probe_result->is_private ) {
				$is_url_private_result = $probe_result;
				break;
			}
		}

		if ( null === $is_url_private_result ) {
			return null;
		}

		$url        = $is_url_private_result->url;
		$is_private = $is_url_private_result->is_private;

		$is_url_private_result_json = $this->encode_is_private_result( $is_url_private_result );

		if ( null === $is_url_private_result_json ) {
			$this->logger->error(
				'Failed to encode the is-private check result for {url} as JSON; it was not saved.',
				array( 'url' => $url )
			);
			return $is_url_private_result;
		}

		// Expiration slightly longer than cron schedule – i.e. the transient should always be present.
		set_transient(
			$this->get_is_private_transient_name(),
			$is_url_private_result_json,
			constant( 'HOUR_IN_SECONDS' ) + 60
		);

		$this->logger->debug(
			'Saved the is-private check result for {url}: {is_private}, HTTP {http_response_code}.',
			array(
				'url'                => $url,
				'is_private'         => $is_private ? 'private' : 'public',
				'http_response_code' => $is_url_private_result->http_response_code,
			)
		);

		return $is_url_private_result;
	}

	/**
	 * The URLs to request to learn is the directory private: the file's own URL, and the same URL with the
	 * directory's name in another case.
	 *
	 * On a case-insensitive filesystem (macOS, Windows) the webserver finds the file under either spelling, so
	 * a rule which only matches the directory's name as it is written leaves the other spelling public.
	 *
	 * @param string $file_to_probe A file in the directory, relative to it.
	 *
	 * @return string[]
	 */
	protected function get_urls_to_probe( string $file_to_probe ): array {

		$directory_url = $this->get_private_uploads_directory_url();
		$subdirectory  = trim( $this->settings->get_uploads_subdirectory_name(), '/' );

		$urls = array( $directory_url . '/' . $file_to_probe );

		$other_case = strtoupper( $subdirectory ) === $subdirectory ? strtolower( $subdirectory ) : strtoupper( $subdirectory );

		if ( '' !== $subdirectory && $other_case !== $subdirectory && str_ends_with( $directory_url, $subdirectory ) ) {
			$urls[] = substr( $directory_url, 0, -strlen( $subdirectory ) ) . $other_case . '/' . $file_to_probe;
		}

		return $urls;
	}

	/**
	 * Request a URL in the directory. Null when the request itself failed.
	 *
	 * @param string $url The URL of a file which should not be readable.
	 */
	protected function probe_is_url_private( string $url ): ?Is_Private_Result {

		/**
		 * Had tried zero redirections but hadn't worked well.
		 * TODO: try using {@see wp_remote_head()} to make a lighter request.
		 */
		$request_response = wp_remote_get(
			$url,
			array(
				'timeout' => 2,
			)
		);

		if ( is_wp_error( $request_response ) ) {
			// This error seems to happen occasionally (intermittently).
			$this->logger->info(
				sprintf(
					'Checking private uploads folder %s failed with error %s',
					$this->settings->get_uploads_subdirectory_name(),
					$request_response->get_error_message()
				),
				array( 'error' => $request_response )
			);

			return null;
		}

		// A webserver rule that sends unauthenticated requests to the WordPress login page is private too:
		// the redirect is followed, so the final response is the login page's 200.
		$is_private = $this->is_login_page_url( $this->get_final_url( $request_response ) ?? $url )
			|| in_array(
				wp_remote_retrieve_response_code( $request_response ),
				// I think 404 is valid when the directory does exist.
				array( 301, 302, 401, 403, 404 ),
				true
			);

		return new Is_Private_Result(
			$url,
			$is_private,
			(int) wp_remote_retrieve_response_code( $request_response ),
			new DateTimeImmutable()
		);
	}

	/**
	 * The URL the request ended at after any redirects, or null when the response does not carry one
	 * (e.g. a `pre_http_request` short-circuit).
	 *
	 * @param array<string, mixed> $request_response The `wp_remote_get()` response.
	 */
	protected function get_final_url( array $request_response ): ?string {
		$http_response = $request_response['http_response'] ?? null;

		if ( ! ( $http_response instanceof WP_HTTP_Requests_Response ) ) {
			return null;
		}

		$final_url = $http_response->get_response_object()->url;

		return '' !== $final_url ? $final_url : null;
	}

	/**
	 * Is the URL the site's login page (ignoring query args, e.g. `redirect_to`)?
	 *
	 * @param string $url The URL to test.
	 */
	protected function is_login_page_url( string $url ): bool {
		$url_path   = wp_parse_url( $url, PHP_URL_PATH );
		$login_path = wp_parse_url( wp_login_url(), PHP_URL_PATH );

		return is_string( $url_path ) && is_string( $login_path ) && '' !== $login_path
			&& untrailingslashit( $url_path ) === untrailingslashit( $login_path );
	}
}
