<?php
/**
 * Whether the current user may download a private file by default, why, and the post recording the file.
 *
 * @package brianhenryie/bh-wp-private-uploads
 */

declare(strict_types=1);

namespace BrianHenryIE\WP_Private_Uploads\API;

use WP_Post;

/**
 * @used-by Private_File_Access::get_access_for_current_user()
 */
class Private_File_Access_Result {

	/**
	 * The user has `manage_options`.
	 */
	public const REASON_ADMIN = 'admin';

	/**
	 * The user is the `post_author` of a post recording the file.
	 */
	public const REASON_OWNER = 'owner';

	/**
	 * The user can read the non-public parent of a post recording the file.
	 */
	public const REASON_PARENT = 'parent';

	/**
	 * No post records the file, so only admins may download it.
	 */
	public const REASON_NO_POST = 'no_post';

	/**
	 * A post records the file, but nothing about it grants this user access.
	 */
	public const REASON_DENIED = 'denied';

	/**
	 * Constructor.
	 *
	 * @param bool     $is_allowed Whether the default policy allows the download.
	 * @param string   $reason     One of the `REASON_` constants.
	 * @param ?WP_Post $post       The post that granted access; otherwise the first post recording the file; null when there is none.
	 */
	public function __construct(
		public readonly bool $is_allowed,
		public readonly string $reason,
		public readonly ?WP_Post $post = null,
	) {
	}
}
