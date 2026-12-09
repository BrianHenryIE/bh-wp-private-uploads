![PHP](https://img.shields.io/badge/PHP-8.1-777BB4?logo=php&logoColor=white) [![WordPress tested 6.9](https://img.shields.io/badge/WordPress-v6.9%20tested-0073aa.svg)](#) [![PHPCS WPCS](https://img.shields.io/badge/PHPCS-WordPress%20Coding%20Standards%20-8892BF.svg)](https://github.com/WordPress-Coding-Standards/WordPress-Coding-Standards) [![PHPUnit ](.github/coverage.svg)](https://brianhenryie.github.io/bh-wp-private-uploads/) [![PHPStan ](https://img.shields.io/badge/PHPStan-Level%2010%20-2a5ea7.svg)](https://github.com/szepeviktor/phpstan-wordpress)

# BH WP Private Uploads

A library to easily create a WordPress uploads subdirectory whose contents cannot be publicly downloaded. Based on [Chris Dennis](https://github.com/StarsoftAnalysis) 's brilliant [Private Uploads](wordpress.org/plugins/private-uploads/) plugin. Adds convenience functions for uploading files to the protected directory, CLI and REST API commands, and displays an admin notice if the directory is public.

### Intro

I've needed this in various plugins and libraries:

e.g.
* [BH WP Logger](https://github.com/BrianHenryIE/bh-wp-logger) needs the "logs" directory to be private
* [BH WP Mailboxes](https://github.com/BrianHenryIE/bh-wp-mailboxes) needs the "attachments" directory to be private
* BH WC Auto Print Shipping Labels & Receipts needs its PDF directory to be private

The main feature is that it regularly runs a HTTP request to confirm the directory is protected. If it's not, it displays an admin notice.

Then, it allows admins to download all files from that directory, lets a file's owner and the readers of its non-public parent post download that file, and has a filter to allow other users to access the files.

It duplicates the Media/attachment UI, and metaboxes can be added to custom post types for uploading files.

It's far from polished, but there's a lot going on that's not mentioned in this README.

NB: Expect breaking changes with every release until v1.0.0.

If you decide to use this, I'm happy to jump on a call to talk about the direction of the library and how it can be improved.

Files can be tied to a specific user (the post's author), with broader permissions based on the parent post – see [Who can download a file](#who-can-download-a-file). The main feature in-progress is GDPR-compliant auto-deletion.

### Install

`composer require brianhenryie/bh-wp-private-uploads`

The following code expects you're prefixing your libraries' namespaces with a tool such as [brianhenryie/strauss](https://github.com/BrianHenryIE/strauss/).

### Instantiate

The following code will create a folder, `wp-content/uploads/my-plugin`, with a `.htaccess` protecting it (via WordPress rewrite rules), and creates a cron job to verify the URL is protected, otherwise it displays an admin notice warning the site admin.

```php
$settings = new class() implements \BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Interface {
	use \BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Trait;

	public function get_plugin_slug(): string {
		return 'my-plugin';
	}
};
$private_uploads = \BrianHenryIE\WP_Private_Uploads\Private_Uploads::instance( $settings );
```

The trait provides some sensible defaults based off the plugin slug, which can be easily overridden. It also allows forward-compatability, i.e. methods can be added to the settings interface and defaults provided by the trait.

### Use

That `$private_uploads` instance can be passed around, or the singleton can be accessed anywhere in the code without requiring the settings again.

```php
$private_uploads = \BrianHenryIE\WP_Private_Uploads\Private_Uploads::instance();
```

The `\BrianHenryIE\WP_Private_Uploads\API\API` class (which `Private_Uploads` extends) contains convenience functions for downloading and moving files to the private uploads folder. These methods use `wp_handle_upload` behind the scenes and return result objects with file information.

```php
// Download `https://example.org/doc.pdf` to `wp-content/uploads/my-plugin/2022/02/target-filename.pdf`.
$result = $private_uploads->download_remote_file_to_private_uploads( 'https://example.org/doc.pdf', 'target-filename.pdf' );
if ( $result->is_success() ) {
    $file_path = $result->get_file();
    $file_url = $result->get_url();
}

// Move `'/local/path/to/doc.pdf` to `wp-content/uploads/my-plugin/2022/02/target-filename.pdf`.
$result = $private_uploads->move_file_to_private_uploads( '/local/path/to/doc.pdf', 'target-filename.pdf' );
if ( $result->is_success() ) {
    $file_path = $result->get_file();
}
```

> [!IMPORTANT]
> The `API` class performs **no user-capability checks**. This is deliberate: uploads frequently happen on cron and WP-CLI where there is no logged-in user (user id `0`), and requiring `upload_files` would break those flows. Authorization is enforced at each request boundary instead (the REST controller's `create_item_permissions_check()`, admin-ajax capability checks, and WP-CLI being trusted). **If you expose these methods to a web request, check capabilities yourself first.** Consumer plugins that want an additional guard can hook the `bh_wp_private_uploads_can_upload` filter (return `false` to reject an upload).

The filter is passed the plugin slug and post type name of the instance the file is being uploaded to, so a single handler can distinguish between instances:

```php
add_filter( 'bh_wp_private_uploads_can_upload', 'reject_large_uploads', 10, 5 );

/**
 * @param bool $can_upload
 * @param string $plugin_slug
 * @param string $post_type_name
 * @param string $tmp_file Source filepath.
 * @param string $filename Destination filename.
 */
function reject_large_uploads( bool $can_upload, string $plugin_slug, string $post_type_name, string $tmp_file, string $filename ): bool {
	if ( 'my-plugin' !== $plugin_slug ) {
		return $can_upload;
	}
	return $can_upload && filesize( $tmp_file ) < 10_000_000;
}
```

Returning `false` causes the `API` method to throw a `Private_Uploads_Exception`.

The `..._and_create_post` variants additionally create a post of the registered custom post type recording the file – so it appears in the private media library UI – and assign it an owner (`post_author`) and optionally a parent post:

```php
// Move the file and record it with a post owned by the user, attached to e.g. a WooCommerce order.
$result = $private_uploads->move_file_to_private_uploads_and_create_post(
    tmp_file: '/local/path/to/doc.pdf',
    filename: 'target-filename.pdf',
    post_author_id: $user_id, // Omit for no owner (`post_author` = `0`).
    post_parent_id: $order_id,
);
$post_id = $result->post_id;

// Download a remote file and record it with a post.
$result = $private_uploads->download_remote_file_to_private_uploads_and_create_post(
    file_url: 'https://example.org/doc.pdf',
    filename: 'target-filename.pdf',
    post_author_id: $user_id,
);
```

### Who can download a file

A request for a file's URL is answered by WordPress, which serves the file to:

1. users with the `manage_options` capability (administrators) – every file;
2. the file's owner – the `post_author` of the post recording the file;
3. users who can read the post the file is attached to (its `post_parent`), when that post is **not public** – e.g. the author of a `private` post, or anyone with the capability to read it.

Everyone else gets a 403, or is sent to log in when they are logged out.

A parent post with a public status, such as a published post or page, does not grant access: every logged-in user can read it, so it says nothing about who the file is for. A file saved without a post (`move_file_to_private_uploads()`, the REST `/upload` route) has no owner or parent, so only administrators can download it.

This can be widened, or narrowed, with the filter, which runs last and has the final say:

```php
/**
 * Allow filtering for other users.
 *
 * @param bool     $should_serve_file The decision so far.
 * @param string   $plugin_slug
 * @param string   $post_type_name
 * @param string   $file              The requested path, relative to the private uploads directory.
 * @param ?WP_Post $post              The post recording the file, or null when there is none.
 */
$should_serve_file = apply_filters( 'bh_wp_private_uploads_allow', $should_serve_file, $plugin_slug, $post_type_name, $file, $post );
```

Check the specific object – the post's owner or parent – not just a role, and return the value you were passed when the file is not yours to decide on.

e.g. WooCommerce plugins probably always want shop-managers to be able to access files:

```php
add_filter( 'bh_wp_private_uploads_allow', 'add_shop_manager_to_allow', 10, 2 );
function add_shop_manager_to_allow( bool $should_serve_file, string $plugin_slug ): bool {
	if ( 'my-plugin' !== $plugin_slug ) {
		return $should_serve_file;
	}
	return $should_serve_file || current_user_can( 'manage_woocommerce' );
}
```

WooCommerce does not use `read_post` for a customer's own order, so a file attached to an order is not served to the customer by default. WooCommerce's own check is the `view_order` capability:

```php
add_filter( 'bh_wp_private_uploads_allow', 'allow_customer_to_download_their_orders_files', 10, 5 );
function allow_customer_to_download_their_orders_files( bool $should_serve_file, string $plugin_slug, string $post_type_name, string $file, ?WP_Post $post ): bool {
	if ( 'my-plugin' !== $plugin_slug || is_null( $post ) || $post->post_parent <= 0 ) {
		return $should_serve_file;
	}
	// `$post->post_parent` is the order id passed as `post_parent_id` when the file was saved.
	return $should_serve_file || current_user_can( 'view_order', $post->post_parent );
}
```

Elsewhere, `$private_uploads->get_posts_for_file( '2026/10/doc.pdf' )` returns the posts recording a file.

### Hooks

Every hook is passed the `$plugin_slug` and `$post_type_name` of the instance it fired for as its first two arguments, immediately after the value being filtered (or first, for actions), so one callback can serve several instances (or ignore the ones it does not own). Remember WordPress passes only the first argument unless you declare the argument count in `add_filter()` / `add_action()`.

| Hook | Type | Arguments |
|---|---|---|
| `bh_wp_private_uploads_can_upload` | filter | `$can_upload`, `$plugin_slug`, `$post_type_name`, `$tmp_file`, `$filename` |
| `bh_wp_private_uploads_allow` | filter | `$should_serve_file`, `$plugin_slug`, `$post_type_name`, `$file`, `$post` |
| `bh_wp_private_uploads_cache_control_max_age` | filter | `$max_age_seconds`, `$plugin_slug`, `$post_type_name`, `$file` |
| `bh_wp_private_uploads_redirect_to_login` | filter | `$redirect_to_login`, `$plugin_slug`, `$post_type_name`, `$file` |
| `bh_wp_private_uploads_response_headers` | filter | `$headers`, `$plugin_slug`, `$post_type_name`, `$file` |
| `bh_wp_private_uploads_url_is_public_warning` | filter | `$content`, `$plugin_slug`, `$post_type_name`, `$url` |
| `bh_wp_private_uploads_rest_upload` | action | `$plugin_slug`, `$post_type_name`, `$file`, `$request` |

The earlier per-post-type hook names – `bh_wp_private_uploads_{$post_type_name}_allow`, `bh_wp_private_uploads_url_is_public_warning_{$post_type_name}` and `rest_private_uploads_upload` – still fire, but are deprecated as of 0.4.0 and will be removed in a future release.


#### Response headers

Private files are served with `X-Content-Type-Options: nosniff`. Images (JPEG, PNG, GIF, WebP, AVIF), PDF, plain text, audio and video are displayed in the browser (`Content-Disposition: inline`); every other type, including HTML and SVG, is sent as a download (`attachment`) so it cannot run scripts on your site's origin. Inline images and plain text are also sent with `Content-Security-Policy: sandbox; default-src 'none'`.

Responses are `Cache-Control: private` with a max-age of one hour. Until the max-age passes, the user's browser may show its cached copy without the permission check running again. Change it, or return `0` so every view is revalidated, with:

```php
add_filter( 'bh_wp_private_uploads_cache_control_max_age', 'set_private_uploads_max_age', 10, 4 );

function set_private_uploads_max_age( int $max_age_seconds, string $plugin_slug, string $post_type_name, string $file ): int {
	return 'my-plugin' === $plugin_slug ? 5 * MINUTE_IN_SECONDS : $max_age_seconds;
}
```

`bh_wp_private_uploads_response_headers` filters the complete `name => value` array of headers last. Be careful making a type that can contain scripts `inline`.

### Advanced

#### Folder Name

The folder name can easily be changed, e.g. `wp-content/uploads/email-attachments`:

```php
$settings = new class() implements \BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Interface {
	use \BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Trait;

	public function get_plugin_slug(): string {
		return 'my-plugin';
	}
	
  /**
	 * Defaults to the plugin slug when using Private_Uploads_Settings_Trait.
	 */
	public function get_uploads_subdirectory_name(): string {
		return 'email-attachments';
	}

};
$private_uploads = \BrianHenryIE\WP_Private_Uploads\Private_Uploads::instance( $settings );
```

#### REST API

When the settings return a REST base, the standard attachment routes are registered for the private uploads post type at `/{plugin-slug}/v1/{rest-base}`, plus `POST /{plugin-slug}/v1/{rest-base}/upload` which saves a file without creating a post.

The `GET` routes require a logged-in user. A private upload's record is readable by the file's owner (its `post_author`) and by users with the post type's `edit_others_posts` capability; the list contains only the user's own files unless they have that capability. Logged-out requests are rejected with 401.

Both `POST` routes require `upload_files`, and accept two optional params which are authorized per object:

| Param | Meaning | Required permission |
| --- | --- | --- |
| `post_parent` | The id of the post the file belongs to, e.g. an order. | `edit_post` on that post. |
| `post_author` | The id of the user who owns the file. Omit for no owner (`post_author` = `0`). | None for the current user's own id; otherwise the post type's `edit_others_posts` capability. |

A request the user is not authorized for is rejected with 403 before the file is saved. An id that is not an integer, or not an existing post / user, is rejected with 400.

#### CLI Command

A CLI command is easily added during configuration:

```php
$settings = new class() implements \BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Interface {
	use \BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Trait;

	public function get_plugin_slug(): string {
		return 'my-plugin';
	}
	
	/**
	 * Defaults to no CLI commands when using Private_Uploads_Settings_Trait.
	 */
	public function get_cli_base(): ?string {
		return 'my-plugin';
	}

};
$private_uploads = \BrianHenryIE\WP_Private_Uploads\Private_Uploads::instance( $settings );
```

```
wp my-plugin download https://example.org/doc.pdf
wp my-plugin check
wp my-plugin status
```

`check` verifies the private uploads directory is not publicly accessible; it exits non-zero if the URL is public or the check could not be performed. `status` prints the directory's path, URL, the number of posts of the private uploads post type, and the most recent `check` result, without making a HTTP request.

#### !Singleton

There's no need to use the singleton.

```php
$private_uploads = new Private_Uploads( $private_uploads_settings, $logger );
// Add the hooks:
new BH_WP_Private_Uploads_Hooks( $private_uploads, $private_uploads_settings, $logger );
```

#### Quick Test

To quickly test the URL is private with cURL:

```
curl -o /dev/null --silent --head --write-out '%{http_code}\n' http://localhost:8080/bh-wp-private-uploads/wp-content/uploads/private/private.txt
```

### Contributing

See [CONTRIBUTING.md](https://github.com/BrianHenryIE/bh-wp-private-uploads/blob/master/CONTRIBUTING.md).

### Status

TODO:

* ~~Test API and serve private files classes~~
* ~~Focus settings on the post type, not the plugin slug~~ (maybe rename the settings interface to reflect this)
* Instantiate the hooks with API class as the parameter, not the Settings (i.e. avoid situation where wires could be crossed)
* Add documentation & screenshots for the media upload UI
* Update this documentation to include post type object filter.
* Verify all test steps in this README
* Test with bh-wp-logger
* ~~Some amount of PHPUnit, WPCS, PhpStan done, but lots to do~~ Now thoroughly PHPCS + PHPStan and lots of PHPUnit + Playwright
* User level permissions per file. (custom post type with filepath/url as GUID)
* Acceptance tests: https://github.com/gamajo/codeception-redirects
* ~~Unit test REST endpoint~~
* Does the rewrite rule work when WordPress is installed in a subdir?
* Add Nginx instructions
* Detect the user's hosting provider
* GDPR deletion
* REST API file upload -> webhook.
* When viewing an individual post edit screen, it should display information about auto-deleting
* Zip development plugin and add PLayground link on PRs & releases

#### Permissions: 

We already have registered a post type for registering the REST endpoint.
~~For files that need to be tied to a specific user, make them the author of the post~~ Done: the post's author can download the file.
~~For broader permissions, use the parent of the post~~ Done for non-public parent posts: anyone who can read the parent can download the file. For a WooCommerce order, see the `view_order` example in [Who can download a file](#who-can-download-a-file).
Also ties into privacy (GDPR deletion etc.)
