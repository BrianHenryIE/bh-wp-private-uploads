<?php
/**
 * The primary methods that might be used by plugins.
 *
 * The library major version will change whenever a public API changes (after 1.x).
 *
 * @package brianhenryie/bh-wp-private-uploads
 */

namespace BrianHenryIE\WP_Private_Uploads;

use BrianHenryIE\WP_Private_Uploads\API\Create_Directory_Result;
use BrianHenryIE\WP_Private_Uploads\API\File_Upload_Result;
use BrianHenryIE\WP_Private_Uploads\API\File_Upload_With_Post_Result;
use BrianHenryIE\WP_Private_Uploads\API\Is_Private_Result;
use BrianHenryIE\WP_Private_Uploads\API\Private_Uploads_Exception;
use BrianHenryIE\WP_Private_Uploads\API\Status_Result;
use DateTimeInterface;
use WP_Post;

interface API_Interface {

	/**
	 * Given a remote URL, save the file to the private uploads directory.
	 *
	 * @param string             $file_url Remote URL to download file from.
	 * @param string|null        $filename Preferred filename; may be suffixed with `-1`,`-2` etc.
	 * @param ?DateTimeInterface $datetime A DateTime that should be used for the yyyy/mm directory.
	 *
	 * @throws Private_Uploads_Exception When the `bh_wp_private_uploads_can_upload` filter returns false|WordPress download_url() failure.
	 */
	public function download_remote_file_to_private_uploads( string $file_url, ?string $filename = null, ?DateTimeInterface $datetime = null ): File_Upload_Result;

	/**
	 * Given a local file, move the file to the private uploads directory.
	 *
	 * @param string             $tmp_file The source file.
	 * @param string             $filename Preferred filename; may be suffixed with `-1`,`-2` etc.
	 * @param ?DateTimeInterface $datetime A DateTime that the yyyy/mm directory should use.
	 * @param ?int               $filesize "The size, in bytes, of the uploaded file.", ideally.
	 *
	 * @throws Private_Uploads_Exception When the `bh_wp_private_uploads_can_upload` filter returns false|file exists failure.
	 */
	public function move_file_to_private_uploads( string $tmp_file, string $filename, ?DateTimeInterface $datetime = null, ?int $filesize = null ): File_Upload_Result;

	/**
	 * Given a remote URL, save the file to the private uploads directory and create a post of the
	 * configured custom post type to record it, assigning an owner (post_author).
	 *
	 * @param string             $file_url Remote URL to download file from.
	 * @param string|null        $filename Preferred filename; may be suffixed with `-1`,`-2` etc.
	 * @param ?int               $post_author_id User id to assign as owner. Default: none (`post_author` = `0`).
	 * @param ?int               $post_parent_id Post id to attach the file's post to, e.g. a WooCommerce order id.
	 * @param ?DateTimeInterface $datetime A DateTime that should be used for the yyyy/mm directory. Does not affect the post's date.
	 *
	 * @throws Private_Uploads_Exception When the `bh_wp_private_uploads_can_upload` filter returns false|WordPress download_url() failure|post creation failure.
	 */
	public function download_remote_file_to_private_uploads_and_create_post( string $file_url, ?string $filename = null, ?int $post_author_id = null, ?int $post_parent_id = null, ?DateTimeInterface $datetime = null ): File_Upload_With_Post_Result;

	/**
	 * Given a local file, move the file to the private uploads directory and create a post of the
	 * configured custom post type to record it, assigning an owner (post_author).
	 *
	 * @param string             $tmp_file The source file.
	 * @param string             $filename Preferred filename; may be suffixed with `-1`,`-2` etc.
	 * @param ?int               $post_author_id User id to assign as owner. Default: none (`post_author` = `0`).
	 * @param ?int               $post_parent_id Post id to attach the file's post to, e.g. a WooCommerce order id.
	 * @param ?DateTimeInterface $datetime A DateTime that the yyyy/mm directory should use. Does not affect the post's date.
	 * @param ?int               $filesize "The size, in bytes, of the uploaded file.", ideally.
	 *
	 * @throws Private_Uploads_Exception When the `bh_wp_private_uploads_can_upload` filter returns false|file exists failure|post creation failure.
	 */
	public function move_file_to_private_uploads_and_create_post( string $tmp_file, string $filename, ?int $post_author_id = null, ?int $post_parent_id = null, ?DateTimeInterface $datetime = null, ?int $filesize = null ): File_Upload_With_Post_Result;

	/**
	 * Find the posts of the instance's post type that record a file in the private uploads directory.
	 *
	 * Normally one, or none for a file saved without a post. E.g. to decide on the file's owner
	 * (`post_author`) or parent post in a `bh_wp_private_uploads_allow` filter.
	 *
	 * @param string $relative_file_path The file's path relative to the private uploads directory, e.g. `2026/10/doc.pdf`.
	 *
	 * @return WP_Post[] Oldest first.
	 */
	public function get_posts_for_file( string $relative_file_path ): array;

	/**
	 * Run a HTTP request against the private uploads folder to determine is it publicly accessible.
	 * Store the value in a transient for 15 minutes.
	 *
	 * Should be run on cron.
	 */
	public function check_and_update_is_url_private(): ?Is_Private_Result;

	/**
	 * Get the most recent checked result. I.e. avoid synchronous HTTP calls.
	 */
	public function get_last_checked_is_url_private(): ?Is_Private_Result;

	/**
	 * The private uploads directory's filesystem path and URL, the number of posts of the instance's
	 * post type, and the most recent is-the-URL-private check result (null when the URL has not been
	 * checked recently; a background check is scheduled).
	 */
	public function get_status(): Status_Result;

	/**
	 * Create the directory. TODO: this should be deferred until a file is saved there.
	 *
	 * Best-effort: never throws. A failure is logged and returned as a `created: false` result whose
	 * `message` is the error.
	 */
	public function create_directory(): Create_Directory_Result;
}
