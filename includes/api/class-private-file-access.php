<?php
/**
 * The default policy for who may download a private file.
 *
 * Admins; the file's owner; and users who can read the non-public post the file is attached to.
 *
 * @package brianhenryie/bh-wp-private-uploads
 */

declare(strict_types=1);

namespace BrianHenryIE\WP_Private_Uploads\API;

use BrianHenryIE\WP_Private_Uploads\API_Interface;
use WP_Post;

/**
 * @used-by \BrianHenryIE\WP_Private_Uploads\Frontend\Serve_Private_File::get_response_for_request()
 */
class Private_File_Access {

	/**
	 * Constructor.
	 *
	 * @param API_Interface $api To find the posts recording a file.
	 */
	public function __construct(
		protected API_Interface $api
	) {
	}

	/**
	 * Decide whether the current user may download the file, before any filters are applied.
	 *
	 * A file that no post records has no owner and no parent, so stays admin-only.
	 *
	 * When more than one post records the file, access is allowed when any of them grants it.
	 *
	 * @param string $relative_file_path The sanitized path of the file, relative to the private uploads directory.
	 */
	public function get_access_for_current_user( string $relative_file_path ): Private_File_Access_Result {

		$posts      = $this->api->get_posts_for_file( $relative_file_path );
		$first_post = $posts[0] ?? null;

		/**
		 * `manage_options` is a capability (unlike the `administrator` role name), so it also matches
		 * multisite super admins who have no explicit role on the site.
		 */
		if ( current_user_can( 'manage_options' ) ) {
			return new Private_File_Access_Result( true, Private_File_Access_Result::REASON_ADMIN, $first_post );
		}

		if ( null === $first_post ) {
			return new Private_File_Access_Result( false, Private_File_Access_Result::REASON_NO_POST );
		}

		$current_user_id = get_current_user_id();

		if ( 0 === $current_user_id ) {
			return new Private_File_Access_Result( false, Private_File_Access_Result::REASON_DENIED, $first_post );
		}

		foreach ( $posts as $post ) {
			if ( $this->is_owner( $current_user_id, $post ) ) {
				return new Private_File_Access_Result( true, Private_File_Access_Result::REASON_OWNER, $post );
			}
		}

		foreach ( $posts as $post ) {
			if ( $this->can_read_non_public_parent( $post ) ) {
				return new Private_File_Access_Result( true, Private_File_Access_Result::REASON_PARENT, $post );
			}
		}

		return new Private_File_Access_Result( false, Private_File_Access_Result::REASON_DENIED, $first_post );
	}

	/**
	 * Is the user the `post_author` of the post recording the file?
	 *
	 * A post with no owner has `post_author` `0`, which is also the id of a logged-out visitor, so `0` never matches.
	 *
	 * @param int     $user_id The current user's id.
	 * @param WP_Post $post    A post recording the file.
	 */
	protected function is_owner( int $user_id, WP_Post $post ): bool {
		return 0 !== $user_id && (int) $post->post_author === $user_id;
	}

	/**
	 * Is the file attached to a post that is not public, and which the current user can read?
	 *
	 * `read_post` on a post with a public status, e.g. `publish`, needs only the `read` capability, which every
	 * logged-in user has: it says nothing about who the file is for. On any other status it is a check of the
	 * specific post – its author, or a user with the post type's capability to read or edit it.
	 *
	 * The status is checked, not {@see is_post_publicly_viewable()}: a published post of a post type with no
	 * front-end is not "publicly viewable", yet every logged-in user passes `read_post` on it.
	 *
	 * @see map_meta_cap()
	 *
	 * @param WP_Post $post A post recording the file.
	 */
	protected function can_read_non_public_parent( WP_Post $post ): bool {

		if ( $post->post_parent <= 0 ) {
			return false;
		}

		$parent_post = get_post( $post->post_parent );

		if ( ! ( $parent_post instanceof WP_Post ) ) {
			return false;
		}

		$parent_post_status = get_post_status( $parent_post );

		if ( false === $parent_post_status ) {
			return false;
		}

		$parent_post_status_object = get_post_status_object( $parent_post_status );

		// An unregistered status is treated as public by `map_meta_cap()`.
		if ( null === $parent_post_status_object || $parent_post_status_object->public ) {
			return false;
		}

		return current_user_can( 'read_post', $parent_post->ID );
	}
}
