<?php

namespace BrianHenryIE\WP_Private_Uploads\API;

use BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Interface;
use BrianHenryIE\WP_Private_Uploads\WP_Includes\Post_Type;
use BrianHenryIE\WP_Private_Uploads\WPUnit_Testcase;

/**
 * @coversDefaultClass \BrianHenryIE\WP_Private_Uploads\API\API
 */
class API_WPUnit_Test extends WPUnit_Testcase {

	/**
	 * When there is no private uploads directory we don't really care if it's "public", since there's nothing to protect.
	 *
	 * @covers ::check_and_update_is_url_private
	 */
	public function test_url_is_public_folder_missing(): void {

		$test_uploads_directory_name = uniqid( __FUNCTION__ );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_uploads_subdirectory_name' => $test_uploads_directory_name,
			)
		);

		$dir = sprintf(
			'%s/uploads/%s/',
			constant( 'WP_CONTENT_DIR' ),
			$test_uploads_directory_name
		);

		assert( ! is_dir( $dir ) );

		$logger = $this->logger;

		$api = new API( $settings, $logger );

		$result = $api->check_and_update_is_url_private();

		$this->assertNull( $result );
	}


	/**
	 * When the directory is empty we don't really care if it's "public", since there's nothing to protect.
	 *
	 * @covers ::check_and_update_is_url_private
	 */
	public function test_url_is_public_file_missing(): void {

		$test_uploads_directory_name = uniqid( __FUNCTION__ );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_uploads_subdirectory_name' => $test_uploads_directory_name,
			)
		);

		$dir = sprintf(
			'%s/uploads/%s/',
			constant( 'WP_CONTENT_DIR' ),
			$test_uploads_directory_name
		);

		@mkdir( $dir, 0777, true );

		assert( is_dir( $dir ) );
		assert( 2 === count( scandir( $dir ) ) );

		$logger = $this->logger;

		$api = new API( $settings, $logger );

		$result = $api->check_and_update_is_url_private();

		$this->assertNull( $result );
	}

	/**
	 * If an error is returned when checking the URL, log the error.
	 *
	 * @covers ::check_and_update_is_url_private
	 */
	public function test_check_url_wp_error(): void {

		$test_uploads_directory_name = uniqid( __FUNCTION__ );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_uploads_subdirectory_name' => $test_uploads_directory_name,
				'get_plugin_slug'               => 'test_check_url_wp_error',
			)
		);

		$dir = sprintf(
			'%s/uploads/%s/',
			constant( 'WP_CONTENT_DIR' ),
			$test_uploads_directory_name
		);

		@mkdir( $dir, 0777, true );

		// A real uploaded file: the check deliberately skips the `index.php` guard file and dotfiles.
		file_put_contents( "{$dir}sample.pdf", '%PDF-1.4', 0777 );

		assert( is_dir( WP_CONTENT_DIR . '/uploads/' . $test_uploads_directory_name ) );
		assert( file_exists( "{$dir}sample.pdf" ) );

		$logger = $this->logger;
		$api    = new API( $settings, $logger );

		add_filter(
			'pre_http_request',
			fn() => new \WP_Error( '1', 'test_check_url_wp_error' )
		);

		$api->check_and_update_is_url_private();

		$this->assertTrue( $logger->hasInfoRecords() );

		unlink( $dir . 'sample.pdf' );
		rmdir( $dir );
	}

	/**
	 * @covers ::check_and_update_is_url_private
	 */
	public function test_is_url_protected_false(): void {

		$test_uploads_directory_name = uniqid( __FUNCTION__ );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_uploads_subdirectory_name' => $test_uploads_directory_name,
				'get_plugin_slug'               => 'test_check_url_wp_error',
			)
		);

		$dir = sprintf(
			'%s/uploads/%s/',
			constant( 'WP_CONTENT_DIR' ),
			$test_uploads_directory_name
		);

		@mkdir( $dir, 0777, true );

		// A real uploaded file: the check deliberately skips the `index.php` guard file and dotfiles.
		file_put_contents( "{$dir}sample.pdf", '%PDF-1.4', 0777 );

		assert( is_dir( WP_CONTENT_DIR . '/uploads/' . $test_uploads_directory_name ) );
		assert( file_exists( "{$dir}sample.pdf" ) );

		$logger = $this->logger;
		$api    = new API( $settings, $logger );

		add_filter(
			'pre_http_request',
			fn() => array(
				'body'     => '',
				'response' => array(
					'code' => 200,
				),
			)
		);

		$result = $api->check_and_update_is_url_private();

		$this->assertNotNull( $result );
		$this->assertFalse( $result->is_private );
	}

	/**
	 *
	 * @covers ::check_and_update_is_url_private
	 */
	public function test_is_url_protected_true(): void {

		$test_uploads_directory_name = uniqid( __FUNCTION__ );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_uploads_subdirectory_name' => $test_uploads_directory_name,
				'get_plugin_slug'               => 'test_check_url_wp_error',
			)
		);

		$dir = sprintf(
			'%s/uploads/%s/',
			constant( 'WP_CONTENT_DIR' ),
			$test_uploads_directory_name
		);

		@mkdir( $dir, 0777, true );

		// A real uploaded file: the check deliberately skips the `index.php` guard file and dotfiles.
		file_put_contents( "{$dir}sample.pdf", '%PDF-1.4', 0777 );

		assert( is_dir( WP_CONTENT_DIR . '/uploads/' . $test_uploads_directory_name ) );
		assert( file_exists( "{$dir}sample.pdf" ) );

		$logger = $this->logger;
		$api    = new API( $settings, $logger );

		add_filter(
			'pre_http_request',
			fn() => array(
				'body'     => '',
				'response' => array(
					'code' => 403,
				),
			)
		);

		$result = $api->check_and_update_is_url_private();

		$this->assertTrue( $result?->is_private );
	}

	/**
	 * A webserver that redirects unauthenticated requests to wp-login.php is protecting the directory:
	 * the redirect is followed, so the probe ends on the login page with a 200 that must not be
	 * reported as "publicly accessible".
	 *
	 * @covers ::check_and_update_is_url_private
	 */
	public function test_is_url_protected_when_redirected_to_login(): void {

		$test_uploads_directory_name = uniqid( __FUNCTION__ );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_uploads_subdirectory_name' => $test_uploads_directory_name,
				'get_plugin_slug'               => 'test_check_url_login_redirect',
			)
		);

		$dir = sprintf(
			'%s/uploads/%s/',
			constant( 'WP_CONTENT_DIR' ),
			$test_uploads_directory_name
		);

		@mkdir( $dir, 0777, true );
		file_put_contents( "{$dir}sample.pdf", '%PDF-1.4', 0777 );

		$api = new API( $settings, $this->logger );

		add_filter(
			'pre_http_request',
			function ( $response, array $args, string $url ) {
				$requests_response              = new \WpOrg\Requests\Response();
				$requests_response->status_code = 200;
				$requests_response->success     = true;
				$requests_response->url         = wp_login_url( $url );
				$requests_response->history[]   = ( function () use ( $url ) {
					$redirect              = new \WpOrg\Requests\Response();
					$redirect->status_code = 302;
					$redirect->url         = $url;
					return $redirect;
				} )();

				return array(
					'body'          => '<html>Log In</html>',
					'headers'       => array(),
					'response'      => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'       => array(),
					'filename'      => null,
					'http_response' => new \WP_HTTP_Requests_Response( $requests_response ),
				);
			},
			10,
			3
		);

		$result = $api->check_and_update_is_url_private();

		$this->assertNotNull( $result );
		$this->assertTrue( $result->is_private );
		$this->assertSame( 200, $result->http_response_code );
	}

	/**
	 * Create an API instance whose settings use a unique uploads subdirectory, and register its post type.
	 *
	 * @param string $test_uploads_directory_name Unique (per-test) private uploads subdirectory name.
	 */
	protected function get_api_with_post_type( string $test_uploads_directory_name ): API {

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_plugin_slug'               => 'bh-wp-private-uploads-test',
				'get_post_type_name'            => 'api_test_private',
				'get_post_type_label'           => 'API Test Uploads',
				'get_rest_base'                 => null,
				'get_uploads_subdirectory_name' => $test_uploads_directory_name,
			)
		);

		( new Post_Type( $settings ) )->register_post_type();

		return new API( $settings, $this->logger );
	}

	/**
	 * The source file is consumed (`rename()`) by `wp_handle_upload()`, so copy the fixture to a temp path.
	 *
	 * @param string $fixture_filename Filename in `tests/_data/` to copy.
	 */
	protected function copy_fixture_to_tmp_file( string $fixture_filename ): string {

		/** @var string $project_root_dir */
		global $project_root_dir;

		$tmp_file = tempnam( sys_get_temp_dir(), 'private-uploads-test-' );
		assert( false !== $tmp_file );

		copy( "{$project_root_dir}/tests/_data/{$fixture_filename}", $tmp_file );

		return $tmp_file;
	}

	/**
	 * @covers ::move_file_to_private_uploads_and_create_post
	 * @covers ::create_post_for_file
	 */
	public function test_move_file_and_create_post_happy_path(): void {

		$test_uploads_directory_name = uniqid( 'movecreatehappy' );

		$api = $this->get_api_with_post_type( $test_uploads_directory_name );

		wp_set_current_user( 1 );

		$author_user_id = wp_create_user( uniqid( 'customer' ), wp_generate_password(), uniqid( 'customer' ) . '@example.org' );
		assert( is_int( $author_user_id ) );

		$parent_post_id = wp_insert_post( array( 'post_content' => 'attach the pdf to this post' ) );

		$tmp_file = $this->copy_fixture_to_tmp_file( 'sample.pdf' );

		$result = $api->move_file_to_private_uploads_and_create_post(
			tmp_file: $tmp_file,
			filename: 'sample.pdf',
			post_author_id: $author_user_id,
			post_parent_id: $parent_post_id,
		);

		$yyyymm = ( new \DateTimeImmutable() )->format( 'Y/m' );

		$expected_file_path = sprintf(
			'%s/uploads/%s/%s/sample.pdf',
			constant( 'WP_CONTENT_DIR' ),
			$test_uploads_directory_name,
			$yyyymm
		);

		$this->assertSame( $expected_file_path, $result->file );
		$this->assertFileExists( $result->file );

		$post = get_post( $result->post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );

		$this->assertSame( 'api_test_private', $post->post_type );
		$this->assertEquals( $author_user_id, $post->post_author );
		$this->assertSame( $parent_post_id, $post->post_parent );
		$this->assertSame( $result->url, $post->guid );
		$this->assertStringContainsString( "/uploads/{$test_uploads_directory_name}/", $post->guid );
		$this->assertSame( 'application/pdf', $post->post_mime_type );
		$this->assertSame( 'sample', $post->post_title );

		$this->assertSame(
			"{$test_uploads_directory_name}/{$yyyymm}/sample.pdf",
			get_post_meta( $result->post_id, '_wp_attached_file', true )
		);
	}

	/**
	 * When no author is specified, the post should have no owner, i.e. `post_author` = `0`,
	 * even when there is a logged-in user.
	 *
	 * @covers ::move_file_to_private_uploads_and_create_post
	 * @covers ::create_post_for_file
	 */
	public function test_create_post_no_author_defaults_to_zero(): void {

		$test_uploads_directory_name = uniqid( 'movecreatenoauthor' );

		$api = $this->get_api_with_post_type( $test_uploads_directory_name );

		wp_set_current_user( 1 );

		$tmp_file = $this->copy_fixture_to_tmp_file( 'sample.pdf' );

		$result = $api->move_file_to_private_uploads_and_create_post(
			tmp_file: $tmp_file,
			filename: 'sample.pdf',
		);

		$post = get_post( $result->post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );

		$this->assertEquals( 0, $post->post_author );
		$this->assertSame( 0, $post->post_parent );
	}

	/**
	 * The created post should be returned by the query the media library grid uses,
	 * i.e. appear alongside posts created via the web UI upload flow.
	 *
	 * @see \BrianHenryIE\WP_Private_Uploads\WP_Includes\Media::set_query_post_type_to_cpt()
	 *
	 * @covers ::move_file_to_private_uploads_and_create_post
	 */
	public function test_created_post_appears_in_media_library_query(): void {

		$test_uploads_directory_name = uniqid( 'movecreatequery' );

		$api = $this->get_api_with_post_type( $test_uploads_directory_name );

		wp_set_current_user( 1 );

		$tmp_file = $this->copy_fixture_to_tmp_file( 'sample.pdf' );

		$result = $api->move_file_to_private_uploads_and_create_post(
			tmp_file: $tmp_file,
			filename: 'sample.pdf',
		);

		$query = new \WP_Query(
			array(
				'post_type'   => 'api_test_private',
				'post_status' => 'inherit',
			)
		);

		$this->assertIsArray( $query->posts );

		$queried_post_ids = wp_list_pluck( $query->posts, 'ID' );

		$this->assertContains( $result->post_id, $queried_post_ids );
	}

	/**
	 * @covers ::download_remote_file_to_private_uploads_and_create_post
	 * @covers ::create_post_for_file
	 */
	public function test_download_remote_and_create_post(): void {

		$test_uploads_directory_name = uniqid( 'downloadcreate' );

		$api = $this->get_api_with_post_type( $test_uploads_directory_name );

		wp_set_current_user( 1 );

		$author_user_id = wp_create_user( uniqid( 'customer' ), wp_generate_password(), uniqid( 'customer' ) . '@example.org' );
		assert( is_int( $author_user_id ) );

		/** @var string $project_root_dir */
		global $project_root_dir;
		$fixture_path = "{$project_root_dir}/tests/_data/sample.pdf";

		// `download_url()` streams the response body to a temp file, so the mocked response must write it.
		add_filter(
			'pre_http_request',
			function ( $preempt, array $parsed_args ) use ( $fixture_path ) {
				if ( isset( $parsed_args['filename'] ) && is_string( $parsed_args['filename'] ) ) {
					copy( $fixture_path, $parsed_args['filename'] );
				}
				return array(
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
				);
			},
			10,
			2
		);

		$result = $api->download_remote_file_to_private_uploads_and_create_post(
			file_url: 'https://example.org/sample.pdf',
			post_author_id: $author_user_id,
		);

		$this->assertFileExists( $result->file );

		$post = get_post( $result->post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );

		$this->assertSame( 'api_test_private', $post->post_type );
		$this->assertEquals( $author_user_id, $post->post_author );
		$this->assertSame( 'application/pdf', $post->post_mime_type );
	}

	/**
	 * Uploads happen on cron and WP-CLI where there is no logged-in user (user id 0). The API class must not
	 * require the `upload_files` capability – authorization is the caller's responsibility. This is the
	 * regression that motivated removing the capability check.
	 *
	 * @covers ::move_file_to_private_uploads
	 */
	public function test_move_file_to_private_uploads_succeeds_with_no_logged_in_user_during_cron(): void {

		$test_uploads_directory_name = uniqid( 'movenologinuser' );

		$api = $this->get_api_with_post_type( $test_uploads_directory_name );

		// Simulate a cron request: no logged-in user.
		wp_set_current_user( 0 );
		if ( ! defined( 'DOING_CRON' ) ) {
			define( 'DOING_CRON', true );
		}

		assert( ! current_user_can( 'upload_files' ) );

		$tmp_file = $this->copy_fixture_to_tmp_file( 'sample.pdf' );

		$result = $api->move_file_to_private_uploads(
			tmp_file: $tmp_file,
			filename: 'sample.pdf',
		);

		$yyyymm = ( new \DateTimeImmutable() )->format( 'Y/m' );

		$expected_file_path = sprintf(
			'%s/uploads/%s/%s/sample.pdf',
			constant( 'WP_CONTENT_DIR' ),
			$test_uploads_directory_name,
			$yyyymm
		);

		$this->assertSame( $expected_file_path, $result->file );
		$this->assertFileExists( $result->file );
	}

	/**
	 * Consumer plugins can veto an upload via the `bh_wp_private_uploads_can_upload` filter, which is
	 * passed the plugin slug and post type name so one handler can distinguish between instances.
	 *
	 * @covers ::move_file_to_private_uploads
	 */
	public function test_move_file_to_private_uploads_throws_when_can_upload_filter_returns_false(): void {

		$test_uploads_directory_name = uniqid( 'movecannotupload' );

		$api = $this->get_api_with_post_type( $test_uploads_directory_name );

		wp_set_current_user( 1 );

		add_filter(
			'bh_wp_private_uploads_can_upload',
			function ( bool $can_upload, string $plugin_slug, string $post_type_name, string $tmp_file, string $filename ): bool {

				$this->assertTrue( $can_upload );
				$this->assertSame( 'sample.pdf', $filename );
				$this->assertSame( 'bh-wp-private-uploads-test', $plugin_slug );
				$this->assertSame( 'api_test_private', $post_type_name );

				return false;
			},
			10,
			5
		);

		$tmp_file = $this->copy_fixture_to_tmp_file( 'sample.pdf' );

		$this->expectException( Private_Uploads_Exception::class );

		$api->move_file_to_private_uploads(
			tmp_file: $tmp_file,
			filename: 'sample.pdf',
		);
	}

	/**
	 * When `wp_handle_upload()` fails, the `upload_dir` filter must still be removed, otherwise every
	 * subsequent upload in the request is silently redirected into the private directory.
	 *
	 * @covers ::move_file_to_private_uploads
	 */
	public function test_upload_dir_filter_is_removed_when_wp_handle_upload_fails(): void {

		$test_uploads_directory_name = uniqid( 'uploaddirfilterremoved' );

		$api = $this->get_api_with_post_type( $test_uploads_directory_name );

		wp_set_current_user( 1 );

		// Force `wp_handle_upload()` to fail by making `wp_upload_dir()` report an error (priority 20 runs
		// after the API's own priority-10 filter).
		$force_error = function ( array $uploads ): array {
			$uploads['error'] = 'Forced upload_dir error for test.';
			return $uploads;
		};
		add_filter( 'upload_dir', $force_error, 20 );

		$tmp_file = $this->copy_fixture_to_tmp_file( 'sample.pdf' );

		try {
			$api->move_file_to_private_uploads( $tmp_file, 'sample.pdf' );
			$this->fail( 'Expected Private_Uploads_Exception' );
		} catch ( Private_Uploads_Exception $exception ) {
			$this->assertStringContainsString( 'Forced upload_dir error for test.', $exception->getMessage() );
		} finally {
			remove_filter( 'upload_dir', $force_error, 20 );
			// `wp_handle_upload()` was forced to fail, so the temp file was never moved – clean it up.
			if ( file_exists( $tmp_file ) ) {
				unlink( $tmp_file );
			}
		}

		$this->assertFalse( has_filter( 'upload_dir', array( $api, 'set_private_uploads_path' ) ) );

		// A subsequent plain `wp_upload_dir()` must return the non-private path.
		$upload = wp_upload_dir();
		$this->assertStringNotContainsString( $test_uploads_directory_name, $upload['basedir'] );
	}

	/**
	 * When `$_POST['action']` was not set before the call, it must be unset again afterwards, not left
	 * set to the library's internal `wp_handle_private_upload` value.
	 *
	 * phpcs:disable WordPress.Security.NonceVerification.Missing
	 *
	 * @covers ::move_file_to_private_uploads
	 */
	public function test_post_action_global_is_unset_after_upload_when_not_previously_set(): void {

		$api = $this->get_api_with_post_type( uniqid( 'postactionunset' ) );

		wp_set_current_user( 1 );

		unset( $_POST['action'] );

		$tmp_file = $this->copy_fixture_to_tmp_file( 'sample.pdf' );

		$api->move_file_to_private_uploads( $tmp_file, 'sample.pdf' );

		$this->assertArrayNotHasKey( 'action', $_POST );
	}

	/**
	 * When `$_POST['action']` was set before the call, its original value must be restored afterwards.
	 *
	 * phpcs:disable WordPress.Security.NonceVerification.Missing
	 * phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	 * phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash
	 *
	 * @covers ::move_file_to_private_uploads
	 */
	public function test_post_action_global_is_restored_after_upload_when_previously_set(): void {

		$api = $this->get_api_with_post_type( uniqid( 'postactionrestore' ) );

		wp_set_current_user( 1 );

		$_POST['action'] = 'some_other_action';

		$tmp_file = $this->copy_fixture_to_tmp_file( 'sample.pdf' );

		$api->move_file_to_private_uploads( $tmp_file, 'sample.pdf' );

		$this->assertSame( 'some_other_action', $_POST['action'] );

		unset( $_POST['action'] );
	}

	/**
	 * `create_directory()` must build the path from `wp_upload_dir()`, so it is created inside the
	 * relocated uploads directory on multisite / relocated-uploads installs (not `WP_CONTENT_DIR/uploads`).
	 *
	 * @covers ::create_directory
	 * @covers ::get_private_uploads_directory_path
	 */
	public function test_create_directory_uses_relocated_upload_dir(): void {

		$subdir            = uniqid( 'relocatedcreate' );
		$relocated_basedir = sys_get_temp_dir() . '/' . uniqid( 'relocated-uploads' );
		mkdir( $relocated_basedir, 0777, true );

		$relocate = function ( array $uploads ) use ( $relocated_basedir ): array {
			$uploads['basedir'] = $relocated_basedir;
			$uploads['baseurl'] = 'https://example.org/relocated-uploads';
			return $uploads;
		};
		add_filter( 'upload_dir', $relocate );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_uploads_subdirectory_name' => $subdir,
			)
		);

		$api = new API( $settings, $this->logger );

		$result = $api->create_directory();

		remove_filter( 'upload_dir', $relocate );

		$this->assertTrue( $result->created );
		$this->assertSame( "{$relocated_basedir}/{$subdir}", $result->dir );
		$this->assertDirectoryExists( "{$relocated_basedir}/{$subdir}" );

		// create_directory() also writes the index.php guard file; remove it before rmdir.
		array_map( 'unlink', glob( "{$relocated_basedir}/{$subdir}/*" ) ?: array() );
		rmdir( "{$relocated_basedir}/{$subdir}" );
		rmdir( $relocated_basedir );
	}

	/**
	 * `check_and_update_is_url_private()` must probe the URL built from `wp_upload_dir()`, so it targets
	 * the relocated uploads URL rather than `WP_CONTENT_URL/uploads`.
	 *
	 * @covers ::check_and_update_is_url_private
	 * @covers ::get_private_uploads_directory_path
	 * @covers ::get_private_uploads_directory_url
	 */
	public function test_check_url_uses_relocated_upload_dir_url(): void {

		$subdir            = uniqid( 'relocatedcheck' );
		$relocated_basedir = sys_get_temp_dir() . '/' . uniqid( 'relocated-uploads' );
		$relocated_baseurl = 'https://relocated.example.org/files';
		mkdir( "{$relocated_basedir}/{$subdir}", 0777, true );
		file_put_contents( "{$relocated_basedir}/{$subdir}/sample.pdf", '%PDF-1.4' );

		$relocate = function ( array $uploads ) use ( $relocated_basedir, $relocated_baseurl ): array {
			$uploads['basedir'] = $relocated_basedir;
			$uploads['baseurl'] = $relocated_baseurl;
			return $uploads;
		};
		add_filter( 'upload_dir', $relocate );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_uploads_subdirectory_name' => $subdir,
				'get_plugin_slug'               => 'relocated-test',
			)
		);

		$api = new API( $settings, $this->logger );

		$requested_url = null;
		$capture_url   = function ( $preempt, array $args, string $url ) use ( &$requested_url ) {
			$requested_url = $url;
			return array(
				'body'     => '',
				'response' => array( 'code' => 403 ),
			);
		};
		add_filter( 'pre_http_request', $capture_url, 10, 3 );

		$result = $api->check_and_update_is_url_private();

		remove_filter( 'pre_http_request', $capture_url, 10 );
		remove_filter( 'upload_dir', $relocate );

		$this->assertNotNull( $result );
		// The directory's own URL is requested first, and reported when nothing was readable.
		$this->assertStringStartsWith( "{$relocated_baseurl}/{$subdir}/", $result->url );
		// The last request is for the directory's name in another case.
		$this->assertStringStartsWith( "{$relocated_baseurl}/" . strtoupper( $subdir ) . '/', (string) $requested_url );

		unlink( "{$relocated_basedir}/{$subdir}/sample.pdf" );
		rmdir( "{$relocated_basedir}/{$subdir}" );
		rmdir( $relocated_basedir );
	}

	/**
	 * A guard file that cannot be written must be logged: nothing else would report it, because the
	 * public-URL check deliberately skips `index.php`.
	 *
	 * @covers ::create_directory
	 * @covers ::write_guard_file
	 */
	public function test_create_directory_logs_when_the_guard_file_cannot_be_written(): void {

		$subdir = uniqid( 'guardunwritable' );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_post_type_name'            => 'guard_unwritable_test',
				'get_uploads_subdirectory_name' => $subdir,
			)
		);

		$upload = wp_upload_dir();
		$dir    = $upload['basedir'] . '/' . $subdir;

		// The directory exists but cannot be written to, so `file_put_contents()` cannot create the file.
		mkdir( $dir, 0555, true );

		if ( is_writable( $dir ) ) {
			rmdir( $dir );
			$this->markTestSkipped( 'Running as a user who can write to a read-only directory (e.g. root).' );
		}

		$api = new API( $settings, $this->logger );

		$result = $api->create_directory();

		// The directory itself is usable, so this is not an error – but it must not pass silently.
		$this->assertFalse( $result->created );
		$this->assertFileDoesNotExist( "{$dir}/index.php" );
		$this->assertTrue( $this->logger->hasWarningRecords() );

		rmdir( $dir );
	}

	/**
	 * `create_directory()` writes an `index.php` guard file, to prevent directory listing.
	 *
	 * It must NOT write a deny-all `.htaccess`: Apache evaluates `Require all denied` in its auth phase,
	 * which runs before the fixup phase where the site-root `.htaccess` rewrite rule executes, so it would
	 * 403 the request before `Serve_Private_File` could serve the file to an authorised user.
	 *
	 * @covers ::create_directory
	 * @covers ::write_guard_file
	 */
	public function test_create_directory_writes_guard_files(): void {

		$subdir = uniqid( 'guardfiles' );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_post_type_name'            => 'guard_test',
				'get_uploads_subdirectory_name' => $subdir,
			)
		);

		$api = new API( $settings, $this->logger );

		$result = $api->create_directory();

		$upload = wp_upload_dir();
		$dir    = $upload['basedir'] . '/' . $subdir;

		$this->assertTrue( $result->created );
		$this->assertFileExists( "{$dir}/index.php" );
		$this->assertFileDoesNotExist( "{$dir}/.htaccess" );

		unlink( "{$dir}/index.php" );
		rmdir( $dir );
	}

	/**
	 * A second `create_directory()` call does not re-create the directory, but does restore a guard file
	 * that has gone missing – there is no cached "already done" flag to make it skip the check.
	 *
	 * @covers ::create_directory
	 */
	public function test_create_directory_second_call_restores_the_guard_file(): void {

		$subdir = uniqid( 'guardnoop' );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_post_type_name'            => 'guard_noop_test',
				'get_uploads_subdirectory_name' => $subdir,
			)
		);

		$api = new API( $settings, $this->logger );

		$first = $api->create_directory();
		$this->assertTrue( $first->created );

		$upload = wp_upload_dir();
		$dir    = $upload['basedir'] . '/' . $subdir;

		unlink( "{$dir}/index.php" );

		$second = $api->create_directory();

		$this->assertFalse( $second->created );
		$this->assertSame( 'Already exists', $second->message );
		$this->assertFileExists( "{$dir}/index.php" );

		unlink( "{$dir}/index.php" );
		rmdir( $dir );
	}

	/**
	 * Uploading via `move_file_to_private_uploads()` creates the private directory (and guard files) when
	 * it does not yet exist, so cron / WP-CLI uploads work even if `init`-time creation was skipped.
	 *
	 * @covers ::move_file_to_private_uploads
	 * @covers ::create_directory
	 */
	public function test_move_file_creates_directory_when_missing(): void {

		$subdir = uniqid( 'movecreatesdir' );

		$api = $this->get_api_with_post_type( $subdir );

		wp_set_current_user( 1 );

		$upload = wp_upload_dir();
		$dir    = $upload['basedir'] . '/' . $subdir;

		$this->assertDirectoryDoesNotExist( $dir );

		$tmp_file = $this->copy_fixture_to_tmp_file( 'sample.pdf' );

		$api->move_file_to_private_uploads( $tmp_file, 'sample.pdf' );

		$this->assertDirectoryExists( $dir );
		$this->assertFileExists( "{$dir}/index.php" );

		// Clean up the uploaded file (in a yyyy/mm subdir), the guard file, and the directory.
		array_map( 'unlink', glob( "{$dir}/*/*/*" ) ?: array() );
		array_map( 'rmdir', glob( "{$dir}/*/*", GLOB_ONLYDIR ) ?: array() );
		array_map( 'rmdir', glob( "{$dir}/*", GLOB_ONLYDIR ) ?: array() );
		array_map( 'unlink', glob( "{$dir}/*" ) ?: array() );
		rmdir( $dir );
	}

	/**
	 * The public-URL check must probe a real uploaded file, descending into the `yyyy/mm` subdirectory.
	 *
	 * Every other candidate returns 403 on a correctly-hardened-but-still-public server – a dotfile
	 * (Apache ships `<FilesMatch "^\.ht">` at server level), the `index.php` guard file (hosts commonly
	 * deny PHP execution inside uploads), and a directory URL (autoindex is off by default). Probing any
	 * of them would report "private" however exposed the directory is, permanently silencing the notice.
	 *
	 * @covers ::check_and_update_is_url_private
	 * @covers ::find_file_to_probe
	 */
	public function test_is_url_private_check_probes_a_real_uploaded_file(): void {

		$subdir = uniqid( 'probetarget' );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_post_type_name'            => 'probe_test',
				'get_plugin_slug'               => 'probe-test',
				'get_uploads_subdirectory_name' => $subdir,
			)
		);

		$api = new API( $settings, $this->logger );

		$api->create_directory();

		$upload = wp_upload_dir();
		$dir    = $upload['basedir'] . '/' . $subdir;

		// `scandir()` sorts these ahead of the uploaded file: `.htaccess`, then `2026/`, then `index.php`.
		file_put_contents( "{$dir}/.htaccess", 'Require all denied' );
		mkdir( "{$dir}/2026/07", 0777, true );
		file_put_contents( "{$dir}/2026/07/sample.pdf", '%PDF-1.4' );

		$requested_url = null;
		$capture_url   = function ( $preempt, array $args, string $url ) use ( &$requested_url ) {
			$requested_url = $url;
			return array(
				'body'     => '',
				'response' => array( 'code' => 200 ),
			);
		};
		add_filter( 'pre_http_request', $capture_url, 10, 3 );

		$result = $api->check_and_update_is_url_private();

		remove_filter( 'pre_http_request', $capture_url, 10 );

		$this->assertStringEndsWith( "/{$subdir}/2026/07/sample.pdf", (string) $requested_url );

		// A 200 on a real file means the directory is public – the notice must fire.
		$this->assertNotNull( $result );
		$this->assertFalse( $result->is_private );

		unlink( "{$dir}/.htaccess" );
		unlink( "{$dir}/2026/07/sample.pdf" );
		rmdir( "{$dir}/2026/07" );
		rmdir( "{$dir}/2026" );
		unlink( "{$dir}/index.php" );
		rmdir( $dir );
	}

	/**
	 * On a case-insensitive filesystem the webserver finds the file under `/SUBDIR/` too, so a rule which
	 * only matches `/subdir/` leaves it public. The check requests both, and reports the readable one.
	 *
	 * @covers ::check_and_update_is_url_private
	 * @covers ::get_urls_to_probe
	 * @covers ::probe_is_url_private
	 */
	public function test_is_url_private_check_also_probes_the_directory_in_another_case(): void {

		$subdir = uniqid( 'probecase' );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_post_type_name'            => 'probe_case_test',
				'get_plugin_slug'               => 'probe-case-test',
				'get_uploads_subdirectory_name' => $subdir,
			)
		);

		$api = new API( $settings, $this->logger );

		$api->create_directory();

		$upload = wp_upload_dir();
		$dir    = $upload['basedir'] . '/' . $subdir;

		file_put_contents( "{$dir}/sample.pdf", '%PDF-1.4' );

		$upper_subdir = strtoupper( $subdir );

		// The directory as it is named is protected; under another spelling the webserver serves the file.
		$requested_urls = array();
		$respond        = function ( $preempt, array $args, string $url ) use ( &$requested_urls, $upper_subdir ) {
			$requested_urls[] = $url;
			return array(
				'body'     => '',
				'response' => array( 'code' => str_contains( $url, "/{$upper_subdir}/" ) ? 200 : 403 ),
			);
		};
		add_filter( 'pre_http_request', $respond, 10, 3 );

		$result = $api->check_and_update_is_url_private();

		remove_filter( 'pre_http_request', $respond, 10 );

		unlink( "{$dir}/sample.pdf" );
		unlink( "{$dir}/index.php" );
		rmdir( $dir );

		$this->assertCount( 2, $requested_urls );
		$this->assertStringEndsWith( "/{$subdir}/sample.pdf", $requested_urls[0] );
		$this->assertStringEndsWith( "/{$upper_subdir}/sample.pdf", $requested_urls[1] );

		$this->assertNotNull( $result );
		$this->assertFalse( $result->is_private );
		$this->assertSame( 200, $result->http_response_code );
		$this->assertStringEndsWith( "/{$upper_subdir}/sample.pdf", $result->url );
	}

	/**
	 * A directory holding only the guard file has no uploaded files to protect, so there is nothing to
	 * check and no notice to show.
	 *
	 * @covers ::check_and_update_is_url_private
	 * @covers ::find_file_to_probe
	 */
	public function test_is_url_private_check_returns_null_when_no_files_uploaded(): void {

		$subdir = uniqid( 'probeempty' );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_post_type_name'            => 'probe_empty_test',
				'get_plugin_slug'               => 'probe-empty-test',
				'get_uploads_subdirectory_name' => $subdir,
			)
		);

		$api = new API( $settings, $this->logger );

		$api->create_directory();

		$upload = wp_upload_dir();
		$dir    = $upload['basedir'] . '/' . $subdir;

		$this->assertFileExists( "{$dir}/index.php" );

		$http_requested = false;
		$fail_on_http   = function ( $preempt ) use ( &$http_requested ) {
			$http_requested = true;
			return $preempt;
		};
		add_filter( 'pre_http_request', $fail_on_http );

		$result = $api->check_and_update_is_url_private();

		remove_filter( 'pre_http_request', $fail_on_http );

		$this->assertNull( $result );
		$this->assertFalse( $http_requested, 'No HTTP request should be made when there is nothing to probe.' );

		unlink( "{$dir}/index.php" );
		rmdir( $dir );
	}

	/**
	 * The probe result is saved as a JSON string of scalars, not as a serialized PHP object, so reading the
	 * transient never unserializes a class from the database. Reading it back rebuilds an equal result.
	 *
	 * @covers ::check_and_update_is_url_private
	 * @covers ::encode_is_private_result
	 * @covers ::get_last_checked_is_url_private
	 * @covers ::decode_is_private_result
	 */
	public function test_is_private_result_is_stored_as_json_and_read_back(): void {

		$test_uploads_directory_name = uniqid( 'jsontransient' );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_uploads_subdirectory_name' => $test_uploads_directory_name,
				'get_plugin_slug'               => 'json-transient-test',
				'get_post_type_name'            => 'json_transient_test',
			)
		);

		$dir = sprintf( '%s/uploads/%s/', constant( 'WP_CONTENT_DIR' ), $test_uploads_directory_name );
		mkdir( $dir, 0777, true );
		file_put_contents( "{$dir}sample.pdf", '%PDF-1.4' );

		$api = new API( $settings, $this->logger );

		add_filter(
			'pre_http_request',
			fn() => array(
				'body'     => '',
				'response' => array(
					'code' => 403,
				),
			)
		);

		$checked_result = $api->check_and_update_is_url_private();

		unlink( "{$dir}sample.pdf" );
		rmdir( $dir );

		$this->assertNotNull( $checked_result );

		$transient_name = 'bh_wp_private_uploads_json_transient_test_is_private';

		// What is in the database, before WordPress would `maybe_unserialize()` it.
		$stored_value = get_option( '_transient_' . $transient_name );

		$this->assertIsString( $stored_value );
		$this->assertStringNotContainsString( 'Is_Private_Result', $stored_value );
		$this->assertFalse( is_serialized( $stored_value ) );

		$decoded = json_decode( $stored_value, true );

		$this->assertIsArray( $decoded );
		$this->assertSame( array( 'url', 'is_private', 'http_response_code', 'last_checked' ), array_keys( $decoded ) );
		$this->assertSame( $checked_result->url, $decoded['url'] );
		$this->assertTrue( $decoded['is_private'] );
		$this->assertSame( 403, $decoded['http_response_code'] );
		// Stored in UTC.
		$this->assertIsString( $decoded['last_checked'] );
		$this->assertStringEndsWith( '+00:00', $decoded['last_checked'] );

		$read_result = $api->get_last_checked_is_url_private();

		$this->assertInstanceOf( Is_Private_Result::class, $read_result );
		$this->assertNotSame( $checked_result, $read_result );
		$this->assertSame( $checked_result->url, $read_result->url );
		$this->assertSame( $checked_result->is_private, $read_result->is_private );
		$this->assertSame( $checked_result->http_response_code, $read_result->http_response_code );
		$this->assertSame( $checked_result->last_checked->getTimestamp(), $read_result->last_checked->getTimestamp() );
	}

	/**
	 * Before 0.6.0 the `Is_Private_Result` object itself was stored. After upgrading, that value is discarded
	 * and a new check is scheduled, rather than the unserialized object being trusted.
	 *
	 * @covers ::get_last_checked_is_url_private
	 * @covers ::decode_is_private_result
	 */
	public function test_legacy_serialized_object_transient_is_discarded(): void {

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_plugin_slug'    => 'legacy-transient-test',
				'get_post_type_name' => 'legacy_transient_test',
			)
		);

		$api = new API( $settings, $this->logger );

		$transient_name = 'bh_wp_private_uploads_legacy_transient_test_is_private';

		set_transient(
			$transient_name,
			new Is_Private_Result( 'https://example.org/file.pdf', true, 403, new \DateTimeImmutable() ),
			HOUR_IN_SECONDS
		);

		$result = $api->get_last_checked_is_url_private();

		$this->assertNull( $result );
		$this->assertFalse( get_transient( $transient_name ) );
		$this->assertNotFalse( wp_next_scheduled( 'legacy_transient_test_private_uploads_check_url_legacy_transient_test' ) );
	}

	/**
	 * `create_post_for_file()` runs after the `upload_dir` filter is removed, so `_wp_attached_file` is
	 * relative to the uploads directory: `{private-subdirectory}/yyyy/mm/sample.pdf`.
	 *
	 * @covers ::get_posts_for_file
	 */
	public function test_get_posts_for_file_finds_post_created_by_api(): void {

		$api = $this->get_api_with_post_type( uniqid( 'postsforfileapi' ) );

		wp_set_current_user( 1 );

		$result = $api->move_file_to_private_uploads_and_create_post(
			tmp_file: $this->copy_fixture_to_tmp_file( 'sample.pdf' ),
			filename: 'sample.pdf',
		);

		$yyyymm = ( new \DateTimeImmutable() )->format( 'Y/m' );

		$posts = $api->get_posts_for_file( "{$yyyymm}/sample.pdf" );

		$this->assertSame( array( $result->post_id ), wp_list_pluck( $posts, 'ID' ) );
		$this->assertContainsOnlyInstancesOf( \WP_Post::class, $posts );

		$this->assertSame( array(), $api->get_posts_for_file( "{$yyyymm}/another.pdf" ) );
	}

	/**
	 * Uploads through REST and the media library save `_wp_attached_file` while the `upload_dir` filter is
	 * active, so it is relative to the private uploads directory: `yyyy/mm/sample.pdf`.
	 *
	 * Posts of other types with the same value are not this instance's files.
	 *
	 * @covers ::get_posts_for_file
	 */
	public function test_get_posts_for_file_matches_only_this_post_type(): void {

		$api = $this->get_api_with_post_type( uniqid( 'postsforfiletype' ) );

		$insert_post_for_file = function ( string $post_type ): int {
			$post_id = wp_insert_post(
				array(
					'post_type'   => $post_type,
					'post_status' => 'inherit',
					'post_title'  => 'doc',
				)
			);
			assert( $post_id > 0 );
			update_post_meta( $post_id, '_wp_attached_file', '2026/10/doc.pdf' );
			return $post_id;
		};

		$private_upload_post_id = $insert_post_for_file( 'api_test_private' );
		$insert_post_for_file( 'attachment' );
		$insert_post_for_file( 'another_private' );

		$posts = $api->get_posts_for_file( '2026/10/doc.pdf' );

		$this->assertSame( array( $private_upload_post_id ), wp_list_pluck( $posts, 'ID' ) );

		// A leading slash is the same file.
		$this->assertSame( array( $private_upload_post_id ), wp_list_pluck( $api->get_posts_for_file( '/2026/10/doc.pdf' ), 'ID' ) );
	}

	/**
	 * A request for the directory itself has no file.
	 *
	 * @covers ::get_posts_for_file
	 */
	public function test_get_posts_for_file_empty_path(): void {

		$api = $this->get_api_with_post_type( uniqid( 'postsforfileempty' ) );

		$this->assertSame( array(), $api->get_posts_for_file( '' ) );
		$this->assertSame( array(), $api->get_posts_for_file( '/' ) );
	}
}
