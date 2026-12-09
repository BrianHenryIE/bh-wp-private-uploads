<?php

namespace BrianHenryIE\WP_Private_Uploads\API;

use BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Interface;
use BrianHenryIE\WP_Private_Uploads\WP_Includes\Post_Type;
use BrianHenryIE\WP_Private_Uploads\WPUnit_Testcase;

/**
 * @coversDefaultClass \BrianHenryIE\WP_Private_Uploads\API\Private_File_Access
 */
class Private_File_Access_WPUnit_Test extends WPUnit_Testcase {

	protected const POST_TYPE_NAME = 'access_test_private';

	protected const RELATIVE_FILE_PATH = '2026/10/statement.pdf';

	protected string $uploads_subdirectory_name;

	protected Private_File_Access $sut;

	protected function setUp(): void {
		parent::setUp();

		$this->uploads_subdirectory_name = uniqid( 'accesstest' );

		$settings = $this->makeEmpty(
			Private_Uploads_Settings_Interface::class,
			array(
				'get_plugin_slug'               => 'bh-wp-private-uploads-test',
				'get_post_type_name'            => self::POST_TYPE_NAME,
				'get_post_type_label'           => 'Access Test Uploads',
				'get_rest_base'                 => null,
				'get_uploads_subdirectory_name' => $this->uploads_subdirectory_name,
			)
		);

		( new Post_Type( $settings ) )->register_post_type();

		$this->sut = new Private_File_Access( new API( $settings, $this->logger ) );
	}

	/**
	 * Record a private upload in the database. The access decision never touches the filesystem, so no file is written.
	 *
	 * @param int    $post_author_id     The owner's user id, `0` for none.
	 * @param int    $post_parent_id     The parent post's id, `0` for none.
	 * @param string $relative_file_path The file's path relative to the private uploads directory.
	 */
	protected function create_private_upload_post( int $post_author_id = 0, int $post_parent_id = 0, string $relative_file_path = self::RELATIVE_FILE_PATH ): int {

		$post_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE_NAME,
				'post_status' => 'inherit',
				'post_title'  => 'statement',
				'post_author' => $post_author_id,
				'post_parent' => $post_parent_id,
			)
		);
		assert( $post_id > 0 );

		update_post_meta( $post_id, '_wp_attached_file', "{$this->uploads_subdirectory_name}/{$relative_file_path}" );

		return $post_id;
	}

	/**
	 * `wp_create_user()` creates a subscriber, the default role.
	 */
	protected function create_subscriber(): int {
		$subscriber_id = wp_create_user( uniqid( 'subscriber' ), wp_generate_password(), uniqid( 'subscriber' ) . '@example.org' );
		assert( is_int( $subscriber_id ) );
		return $subscriber_id;
	}

	/**
	 * @param string $post_status    The parent's status, e.g. `private`, `publish`.
	 * @param int    $post_author_id The parent's author.
	 * @param string $post_type      The parent's post type.
	 */
	protected function create_parent_post( string $post_status, int $post_author_id = 0, string $post_type = 'post' ): int {
		$parent_post_id = wp_insert_post(
			array(
				'post_title'  => 'parent',
				'post_status' => $post_status,
				'post_author' => $post_author_id,
				'post_type'   => $post_type,
			)
		);
		assert( $parent_post_id > 0 );
		return $parent_post_id;
	}

	/**
	 * @covers ::get_access_for_current_user
	 */
	public function test_admin_is_allowed_and_given_the_post(): void {

		$post_id = $this->create_private_upload_post();

		wp_set_current_user( 1 );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertTrue( $result->is_allowed );
		$this->assertSame( Private_File_Access_Result::REASON_ADMIN, $result->reason );
		$this->assertSame( $post_id, $result->post?->ID );
	}

	/**
	 * @covers ::get_access_for_current_user
	 */
	public function test_admin_is_allowed_a_file_with_no_post(): void {

		wp_set_current_user( 1 );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertTrue( $result->is_allowed );
		$this->assertNull( $result->post );
	}

	/**
	 * A file nobody recorded with a post stays admin-only.
	 *
	 * @covers ::get_access_for_current_user
	 */
	public function test_subscriber_is_denied_a_file_with_no_post(): void {

		wp_set_current_user( $this->create_subscriber() );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertFalse( $result->is_allowed );
		$this->assertSame( Private_File_Access_Result::REASON_NO_POST, $result->reason );
		$this->assertNull( $result->post );
	}

	/**
	 * @covers ::get_access_for_current_user
	 * @covers ::is_owner
	 */
	public function test_owner_is_allowed(): void {

		$owner_id = $this->create_subscriber();
		$post_id  = $this->create_private_upload_post( $owner_id );

		wp_set_current_user( $owner_id );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertTrue( $result->is_allowed );
		$this->assertSame( Private_File_Access_Result::REASON_OWNER, $result->reason );
		$this->assertSame( $post_id, $result->post?->ID );
	}

	/**
	 * @covers ::get_access_for_current_user
	 * @covers ::is_owner
	 */
	public function test_another_subscriber_is_denied(): void {

		$post_id = $this->create_private_upload_post( $this->create_subscriber() );

		wp_set_current_user( $this->create_subscriber() );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertFalse( $result->is_allowed );
		$this->assertSame( Private_File_Access_Result::REASON_DENIED, $result->reason );
		$this->assertSame( $post_id, $result->post?->ID );
	}

	/**
	 * @covers ::get_access_for_current_user
	 */
	public function test_logged_out_visitor_is_denied(): void {

		$this->create_private_upload_post( $this->create_subscriber() );

		wp_set_current_user( 0 );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertFalse( $result->is_allowed );
	}

	/**
	 * A post with no owner has `post_author` `0`, which is also the id of a logged-out visitor.
	 *
	 * @covers ::get_access_for_current_user
	 * @covers ::is_owner
	 */
	public function test_logged_out_visitor_does_not_own_a_post_with_no_owner(): void {

		$this->create_private_upload_post( 0 );

		wp_set_current_user( 0 );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertFalse( $result->is_allowed );
	}

	/**
	 * A private post is readable by its author: being able to read it is a per-object check.
	 *
	 * @covers ::get_access_for_current_user
	 * @covers ::can_read_non_public_parent
	 */
	public function test_reader_of_a_private_parent_is_allowed(): void {

		$parent_author_id = $this->create_subscriber();
		$parent_post_id   = $this->create_parent_post( 'private', $parent_author_id );
		$post_id          = $this->create_private_upload_post( 0, $parent_post_id );

		wp_set_current_user( $parent_author_id );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertTrue( $result->is_allowed );
		$this->assertSame( Private_File_Access_Result::REASON_PARENT, $result->reason );
		$this->assertSame( $post_id, $result->post?->ID );
	}

	/**
	 * @covers ::get_access_for_current_user
	 * @covers ::can_read_non_public_parent
	 */
	public function test_subscriber_who_cannot_read_the_private_parent_is_denied(): void {

		$parent_post_id = $this->create_parent_post( 'private', $this->create_subscriber() );
		$this->create_private_upload_post( 0, $parent_post_id );

		wp_set_current_user( $this->create_subscriber() );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertFalse( $result->is_allowed );
		$this->assertSame( Private_File_Access_Result::REASON_DENIED, $result->reason );
	}

	/**
	 * Every logged-in user can read a published post, so it says nothing about who the file is for.
	 *
	 * @covers ::get_access_for_current_user
	 * @covers ::can_read_non_public_parent
	 */
	public function test_published_parent_does_not_grant_access(): void {

		$parent_post_id = $this->create_parent_post( 'publish' );
		$this->create_private_upload_post( 0, $parent_post_id );

		$subscriber_id = $this->create_subscriber();
		wp_set_current_user( $subscriber_id );

		assert( user_can( $subscriber_id, 'read_post', $parent_post_id ) );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertFalse( $result->is_allowed );
	}

	/**
	 * A published post of a post type with no front-end is not "publicly viewable", but every logged-in user
	 * still passes `read_post` on it.
	 *
	 * @covers ::get_access_for_current_user
	 * @covers ::can_read_non_public_parent
	 */
	public function test_published_parent_of_a_non_public_post_type_does_not_grant_access(): void {

		register_post_type( 'access_internal', array( 'public' => false ) );

		$parent_post_id = $this->create_parent_post( 'publish', 0, 'access_internal' );
		$this->create_private_upload_post( 0, $parent_post_id );

		$subscriber_id = $this->create_subscriber();
		wp_set_current_user( $subscriber_id );

		assert( user_can( $subscriber_id, 'read_post', $parent_post_id ) );
		assert( ! is_post_publicly_viewable( $parent_post_id ) );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertFalse( $result->is_allowed );
	}

	/**
	 * @covers ::get_access_for_current_user
	 * @covers ::can_read_non_public_parent
	 */
	public function test_parent_that_no_longer_exists_does_not_grant_access(): void {

		$parent_author_id = $this->create_subscriber();
		$parent_post_id   = $this->create_parent_post( 'private', $parent_author_id );
		$this->create_private_upload_post( 0, $parent_post_id );

		wp_delete_post( $parent_post_id, true );

		wp_set_current_user( $parent_author_id );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertFalse( $result->is_allowed );
	}

	/**
	 * @covers ::get_access_for_current_user
	 */
	public function test_allowed_when_any_post_for_the_file_grants_access(): void {

		$owner_id = $this->create_subscriber();

		$this->create_private_upload_post( $this->create_subscriber() );
		$owned_post_id = $this->create_private_upload_post( $owner_id );

		wp_set_current_user( $owner_id );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertTrue( $result->is_allowed );
		$this->assertSame( $owned_post_id, $result->post?->ID );
	}

	/**
	 * Owning one file is not owning another.
	 *
	 * @covers ::get_access_for_current_user
	 */
	public function test_owner_of_another_file_is_denied(): void {

		$owner_id = $this->create_subscriber();
		$this->create_private_upload_post( $owner_id, 0, '2026/10/another.pdf' );
		$this->create_private_upload_post( $this->create_subscriber() );

		wp_set_current_user( $owner_id );

		$result = $this->sut->get_access_for_current_user( self::RELATIVE_FILE_PATH );

		$this->assertFalse( $result->is_allowed );
	}
}
