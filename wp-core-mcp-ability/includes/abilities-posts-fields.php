<?php
/**
 * Post fields beyond title/content/excerpt/status/date/parent, shared by
 * create-post, update-post, get-post and list-posts: slug, author, menu
 * order, comment/ping status, sticky, featured image and term
 * assignment. Plus untrash-post and list-post-types.
 *
 * The permission rules mirror WordPress's own posts REST controller:
 * setting another author needs edit_others_posts, sticky needs
 * edit_others_posts or publish_posts, each taxonomy needs its
 * assign_terms capability. Everything is validated before the first
 * write, so a bad term id or a non-image featured_media never leaves a
 * half-updated post behind.
 *
 * @package WPCoreMCPAbility
 */

namespace WPCoreMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PostFields {

	/** Input key => wp_insert_post() argument, for plain post columns. */
	const COLUMNS = array(
		'slug'           => 'post_name',
		'author'         => 'post_author',
		'menu_order'     => 'menu_order',
		'comment_status' => 'comment_status',
		'ping_status'    => 'ping_status',
	);

	const KEYS = array( 'slug', 'author', 'menu_order', 'comment_status', 'ping_status', 'sticky', 'featured_media', 'terms' );

	public static function schema(): array {
		return array(
			'slug'           => array(
				'type'        => 'string',
				'description' => 'URL slug (post_name). WordPress sanitizes it and makes it unique.',
			),
			'author'         => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Author user id. Any user other than yourself needs the edit_others_posts capability.',
			),
			'menu_order'     => array(
				'type'        => 'integer',
				'description' => 'Order among siblings (page order).',
			),
			'comment_status' => array(
				'type' => 'string',
				'enum' => array( 'open', 'closed' ),
			),
			'ping_status'    => array(
				'type' => 'string',
				'enum' => array( 'open', 'closed' ),
			),
			'sticky'         => array(
				'type'        => 'boolean',
				'description' => 'Stick to the top of the blog ("post" type only). Needs edit_others_posts or publish_posts.',
			),
			'featured_media' => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Featured image: an image attachment id, or 0 to remove it. The post type must support thumbnails.',
			),
			'terms'          => array(
				'type'                 => 'object',
				'description'          => 'Taxonomy => term ids, e.g. {"category":[3,5],"post_tag":[7]}. Replaces the post\'s terms in each taxonomy given ([] clears it); taxonomies not given are left alone. Each taxonomy must belong to the post type, and you need its assign_terms capability.',
				'additionalProperties' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer', 'minimum' => 1 ),
				),
			),
		);
	}

	public static function given( $input ): bool {
		foreach ( self::KEYS as $key ) {
			if ( is_array( $input ) && array_key_exists( $key, $input ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Capability checks for the extra fields. Returns true, false or a
	 * WP_Error that names the field.
	 */
	public static function permission( $input, string $post_type ) {
		if ( ! is_array( $input ) ) {
			return true;
		}
		$type = get_post_type_object( $post_type );
		if ( ! $type ) {
			return false;
		}
		if ( isset( $input['author'] ) && (int) $input['author'] !== get_current_user_id() ) {
			if ( ! current_user_can( $type->cap->edit_others_posts ) ) {
				return false;
			}
		}
		if ( ! empty( $input['sticky'] ) && ! current_user_can( $type->cap->edit_others_posts ) && ! current_user_can( $type->cap->publish_posts ) ) {
			return false;
		}
		if ( isset( $input['terms'] ) && is_array( $input['terms'] ) ) {
			foreach ( array_keys( $input['terms'] ) as $taxonomy ) {
				$tax = get_taxonomy( (string) $taxonomy );
				if ( ! $tax || ! Plugin::is_allowed_taxonomy( (string) $taxonomy ) || ! is_object_in_taxonomy( $post_type, (string) $taxonomy ) ) {
					return new \WP_Error(
						'invalid_taxonomy',
						/* translators: 1: taxonomy, 2: post type */
						sprintf( __( 'Taxonomy "%1$s" is not registered for post type "%2$s". See list-post-types.', 'wp-core-mcp-ability' ), $taxonomy, $post_type )
					);
				}
				if ( ! current_user_can( $tax->cap->assign_terms ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Data checks that need no capability: run before any write.
	 */
	public static function validate( $input, string $post_type ) {
		if ( isset( $input['author'] ) && ! get_userdata( (int) $input['author'] ) ) {
			return new \WP_Error( 'invalid_author', __( 'No user exists with the given author id.', 'wp-core-mcp-ability' ) );
		}
		if ( array_key_exists( 'sticky', $input ) && 'post' !== $post_type ) {
			return new \WP_Error( 'sticky_not_supported', __( 'Only posts of type "post" can be sticky.', 'wp-core-mcp-ability' ) );
		}
		if ( array_key_exists( 'featured_media', $input ) ) {
			if ( ! post_type_supports( $post_type, 'thumbnail' ) ) {
				return new \WP_Error( 'thumbnail_not_supported', __( 'This post type does not support featured images.', 'wp-core-mcp-ability' ) );
			}
			$media = (int) $input['featured_media'];
			if ( $media > 0 && ( 'attachment' !== get_post_type( $media ) || ! wp_attachment_is_image( $media ) ) ) {
				return new \WP_Error( 'invalid_featured_media', __( 'featured_media must be the id of an image attachment.', 'wp-core-mcp-ability' ) );
			}
		}
		if ( isset( $input['terms'] ) && is_array( $input['terms'] ) ) {
			foreach ( $input['terms'] as $taxonomy => $ids ) {
				foreach ( (array) $ids as $term_id ) {
					$term = get_term( (int) $term_id, (string) $taxonomy );
					if ( ! $term || is_wp_error( $term ) ) {
						return new \WP_Error(
							'invalid_term',
							/* translators: 1: term id, 2: taxonomy */
							sprintf( __( 'Term %1$d does not exist in taxonomy "%2$s".', 'wp-core-mcp-ability' ), (int) $term_id, $taxonomy )
						);
					}
				}
			}
		}
		return null;
	}

	/** Adds the plain-column fields to wp_insert_post()/wp_update_post() args. */
	public static function add_columns( array $args, $input ): array {
		foreach ( self::COLUMNS as $key => $column ) {
			if ( array_key_exists( $key, $input ) ) {
				$args[ $column ] = 'post_author' === $column || 'menu_order' === $column ? (int) $input[ $key ] : (string) $input[ $key ];
			}
		}
		return $args;
	}

	/** Writes the fields that live outside the posts table. */
	public static function apply_relations( int $id, $input ) {
		if ( array_key_exists( 'sticky', $input ) ) {
			if ( $input['sticky'] ) {
				stick_post( $id );
			} else {
				unstick_post( $id );
			}
		}
		if ( array_key_exists( 'featured_media', $input ) ) {
			$media = (int) $input['featured_media'];
			if ( $media > 0 ) {
				set_post_thumbnail( $id, $media );
			} else {
				delete_post_thumbnail( $id );
			}
		}
		if ( isset( $input['terms'] ) && is_array( $input['terms'] ) ) {
			foreach ( $input['terms'] as $taxonomy => $ids ) {
				$result = wp_set_object_terms( $id, array_map( 'intval', (array) $ids ), (string) $taxonomy );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		}
		return null;
	}

	/** Current value of every field the input names, for {old, new}. */
	public static function snapshot( \WP_Post $post, $input ): array {
		$out = array();
		foreach ( self::COLUMNS as $key => $column ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = 'post_author' === $column || 'menu_order' === $column ? (int) $post->$column : $post->$column;
			}
		}
		if ( array_key_exists( 'sticky', $input ) ) {
			$out['sticky'] = is_sticky( $post->ID );
		}
		if ( array_key_exists( 'featured_media', $input ) ) {
			$out['featured_media'] = (int) get_post_thumbnail_id( $post->ID );
		}
		if ( isset( $input['terms'] ) && is_array( $input['terms'] ) ) {
			foreach ( array_keys( $input['terms'] ) as $taxonomy ) {
				$ids = wp_get_object_terms( $post->ID, (string) $taxonomy, array( 'fields' => 'ids' ) );
				$ids = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
				sort( $ids );
				$out[ 'terms.' . $taxonomy ] = $ids;
			}
		}
		return $out;
	}

	/** Extra fields for get-post output. */
	public static function describe( \WP_Post $post ): array {
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			if ( ! Plugin::is_allowed_taxonomy( $taxonomy ) ) {
				continue;
			}
			$list = get_the_terms( $post, $taxonomy );
			if ( is_array( $list ) ) {
				$terms[ $taxonomy ] = array_map(
					static function ( $t ) {
						return array( 'id' => (int) $t->term_id, 'name' => $t->name );
					},
					$list
				);
			}
		}
		return array(
			'menu_order'     => (int) $post->menu_order,
			'comment_status' => $post->comment_status,
			'ping_status'    => $post->ping_status,
			'sticky'         => 'post' === $post->post_type ? is_sticky( $post->ID ) : false,
			'featured_media' => (int) get_post_thumbnail_id( $post->ID ),
			'terms'          => (object) $terms,
		);
	}

	// ---------------------------------------------------------------------
	// untrash-post, list-post-types
	// ---------------------------------------------------------------------

	public static function register(): void {
		wp_register_ability(
			'wp-core-mcp/untrash-post',
			array(
				'label'               => __( 'Restore a post from the trash', 'wp-core-mcp-ability' ),
				'description'         => __( 'Restores a trashed post, like Restore on the Trash screen. WordPress puts it back as a draft (since 5.6), unless a plugin filters that; publish it again with update-post. Needs the delete_post capability for the post, as in wp-admin.', 'wp-core-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Post id.',
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "id", "old" ("trash") and "new" (the restored status).',
				),
				'execute_callback'    => array( __CLASS__, 'cb_untrash' ),
				'permission_callback' => array( Posts::class, 'permission_delete_post' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);

		wp_register_ability(
			'wp-core-mcp/list-post-types',
			array(
				'label'               => __( 'List post types', 'wp-core-mcp-ability' ),
				'description'         => __( 'Lists the post types the post abilities work on, with their labels, whether they are hierarchical, which features they support (thumbnail, excerpt, comments...) and which taxonomies they use. Use it to find valid post_type and terms values.', 'wp-core-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "post_types": array of {name, label, hierarchical, public, supports, taxonomies}.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_list_post_types' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'meta'                => Plugin::meta( true, false, true ),
			)
		);
	}

	public static function cb_untrash( $input ) {
		$id   = (int) $input['id'];
		$post = get_post( $id );
		if ( ! $post || ! Plugin::is_allowed_post_type( $post->post_type ) ) {
			return new \WP_Error( 'post_not_found', __( 'No post exists with the given ID.', 'wp-core-mcp-ability' ) );
		}
		if ( 'trash' !== $post->post_status ) {
			return new \WP_Error( 'not_trashed', __( 'The post is not in the trash.', 'wp-core-mcp-ability' ) );
		}
		$result = wp_untrash_post( $id );
		if ( ! $result ) {
			return new \WP_Error( 'untrash_failed', __( 'The post could not be restored.', 'wp-core-mcp-ability' ) );
		}
		return array(
			'id'  => $id,
			'old' => 'trash',
			'new' => get_post_status( $id ),
		);
	}

	public static function cb_list_post_types() {
		$out = array();
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( ! Plugin::is_allowed_post_type( $type->name ) || ! current_user_can( $type->cap->edit_posts ) ) {
				continue;
			}
			$out[] = array(
				'name'         => $type->name,
				'label'        => $type->label,
				'hierarchical' => (bool) $type->hierarchical,
				'public'       => (bool) $type->public,
				'supports'     => array_keys( array_filter( (array) get_all_post_type_supports( $type->name ) ) ),
				'taxonomies'   => array_values( array_filter( get_object_taxonomies( $type->name ), array( Plugin::class, 'is_allowed_taxonomy' ) ) ),
			);
		}
		return array( 'post_types' => $out );
	}
}
