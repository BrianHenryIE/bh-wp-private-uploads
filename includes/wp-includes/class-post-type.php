<?php
/**
 * Seems to be the easiest way to register the REST route.
 *
 * @see register_post_type();
 *
 * @package    brianhenryie/bh-wp-private-uploads
 */

namespace BrianHenryIE\WP_Private_Uploads\WP_Includes;

use BrianHenryIE\WP_Private_Uploads\Private_Uploads_Settings_Interface;

/**
 * @uses Private_Uploads_Settings_Interface::get_post_type_name()
 * @uses Private_Uploads_Settings_Interface::get_post_type_label()
 * @uses Private_Uploads_Settings_Interface::get_plugin_slug()
 * @uses Private_Uploads_Settings_Interface::get_rest_base()
 */
class Post_Type {

	/**
	 * Constructor.
	 *
	 * @param Private_Uploads_Settings_Interface $settings The configuration.
	 */
	public function __construct(
		protected Private_Uploads_Settings_Interface $settings
	) {
	}

	/**
	 * Register the post type specified in Settings.
	 *
	 * Use filter `register_post_type_args` to further customise.
	 *
	 * @see Private_Uploads_Settings_Interface::get_post_type_name()
	 * @see \WP_Post_Type::set_props()
	 *
	 * @hooked init
	 */
	public function register_post_type(): void {

		$post_type_name = $this->settings->get_post_type_name();

		if ( empty( $post_type_name ) ) {
			return;
		} else {
			$post_type_name = strtolower( $post_type_name );
		}

		$post_type_config = array(
			'public'             => false,
			'publicly_queryable' => false,
			// No front-end page: no `/{post-type}/{slug}/` rewrite rules and no `?{post-type}={slug}` query var.
			'rewrite'            => false,
			'query_var'          => false,
			'delete_with_user'   => true,
			'supports'           => array( // Matches the default for attachments.
				'title',
				'author',
				'comments',
			),
			'label'              => $this->settings->get_post_type_label(),
			'show_ui'            => true,
			'show_in_menu'       => false, // Should the admin menu Media submenu be displayed?
			// Without a REST base there is no controller checking who may read: WordPress's own would serve a
			// post with the `inherit` status and no parent – every private upload – to anyone who asks by id.
			'show_in_rest'       => false,
			'_edit_link'         => "post.php?post=%d&post_type={$post_type_name}",
			'dependencies'       => array( 'settings' => $this->settings ), // Arbitrary data accessible via post type object.
		);

		if ( ! is_null( $this->settings->get_rest_base() ) ) {
			$post_type_config['show_in_rest']          = true;
			$post_type_config['rest_namespace']        = $this->settings->get_plugin_slug() . '/v1';
			$post_type_config['rest_base']             = $this->settings->get_rest_base();
			$post_type_config['rest_controller_class'] = REST_Private_Uploads_Controller::class;
		}

		register_post_type(
			$post_type_name,
			$post_type_config
		);
	}
}
