<?php
/**
 * Choosing the pages to check: suggestions of one page of each kind, and a
 * search over the site's own content for the settings screen.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Suggests and finds pages; the settings form stores them as before.
 */
class HSMON_Page_Picker {

	/**
	 * AJAX action of the search.
	 */
	const FIND_ACTION = 'hsmon_find_pages';

	/**
	 * Suggestions shown at most.
	 */
	const MAX_SUGGESTIONS = 6;

	/**
	 * Content that holds a form, from the common form plugins or plain HTML.
	 */
	const FORM_PATTERN = '/\[(contact-form-7|wpforms|gravityforms?|ninja_form|formidable|fluentform|forminator_form)\b|<!-- wp:(contact-form-7|wpforms|gravityforms|ninja-forms|formidable|fluentform|jetpack\/contact-form|forminator)|<form[\s>]/i';

	/**
	 * Hook the search.
	 */
	public static function init() {
		add_action( 'wp_ajax_' . self::FIND_ACTION, array( __CLASS__, 'handle_find' ) );
	}

	/**
	 * One page of each kind that breaks on its own template: store pages, a
	 * product and its category, a page with a form, a post and its category.
	 * Pages checked already are left out.
	 *
	 * @param string[] $chosen Addresses already on the list.
	 * @return array[] Each: label, address.
	 */
	public static function suggestions( array $chosen ) {
		$skip       = array_map( 'untrailingslashit', array_merge( HSMON_Page_Check::pages(), $chosen ) );
		$candidates = array();

		if ( function_exists( 'wc_get_page_id' ) ) {
			// No checkout: WooCommerce sends a visitor with an empty cart from the checkout to the cart, and the check has no cart.
			$store = array(
				'shop'      => __( 'Shop', 'hera-site-monitor' ),
				'myaccount' => __( 'My account', 'hera-site-monitor' ),
			);
			foreach ( $store as $page => $label ) {
				$candidates[] = array( $label, self::page_url( (int) wc_get_page_id( $page ) ) );
			}
			/* translators: %s: product name. */
			$candidates[] = self::latest( 'product', __( 'Product: %s', 'hera-site-monitor' ) );
			/* translators: %s: product category name. */
			$candidates[] = self::top_term( 'product_cat', __( 'Product category: %s', 'hera-site-monitor' ) );
		}
		$candidates[] = self::form_page();
		/* translators: %s: post title. */
		$candidates[] = self::latest( 'post', __( 'Post: %s', 'hera-site-monitor' ) );
		/* translators: %s: category name. */
		$candidates[] = self::top_term( 'category', __( 'Category: %s', 'hera-site-monitor' ) );

		$suggestions = array();
		foreach ( array_filter( $candidates ) as $candidate ) {
			$url = untrailingslashit( $candidate[1] );
			if ( '' === $url || ! HSMON_Page_Check::is_own_url( $candidate[1] ) || in_array( $url, $skip, true ) ) {
				continue;
			}
			$skip[]        = $url;
			$suggestions[] = array(
				'label'   => $candidate[0],
				'address' => HSMON_Page_Check::display_address( $candidate[1] ),
			);
			if ( count( $suggestions ) >= self::MAX_SUGGESTIONS ) {
				break;
			}
		}

		return $suggestions;
	}

	/**
	 * Published posts of any public type and public terms whose title matches.
	 *
	 * @param string $term What the owner typed.
	 * @return array[] Each: label, kind, address.
	 */
	public static function find( $term ) {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		$found = array();

		$posts = get_posts(
			array(
				'post_type'      => array_keys( $types ),
				'post_status'    => 'publish',
				's'              => $term,
				'posts_per_page' => 8,
				'no_found_rows'  => true,
			)
		);
		foreach ( $posts as $post ) {
			$found[] = array( get_the_title( $post ), $types[ $post->post_type ]->labels->singular_name, get_permalink( $post ) );
		}

		$taxonomies = get_taxonomies( array( 'public' => true ), 'objects' );
		unset( $taxonomies['post_format'] );
		$terms = $taxonomies ? get_terms(
			array(
				'taxonomy'   => array_keys( $taxonomies ),
				'search'     => $term,
				'number'     => 4,
				'hide_empty' => true,
			)
		) : array();
		foreach ( is_array( $terms ) ? $terms : array() as $found_term ) {
			$found[] = array( $found_term->name, $taxonomies[ $found_term->taxonomy ]->labels->singular_name, get_term_link( $found_term ) );
		}

		$results = array();
		foreach ( $found as $item ) {
			if ( ! is_string( $item[2] ) || ! HSMON_Page_Check::is_own_url( $item[2] ) ) {
				continue;
			}
			$results[] = array(
				'label'   => wp_strip_all_tags( $item[0] ),
				'kind'    => $item[1],
				'address' => HSMON_Page_Check::display_address( $item[2] ),
			);
		}

		return $results;
	}

	/**
	 * Answer the settings screen's search.
	 */
	public static function handle_find() {
		check_ajax_referer( self::FIND_ACTION );
		if ( ! current_user_can( HSMON_Admin::CAPABILITY ) ) {
			wp_send_json_error( null, 403 );
		}

		$term = isset( $_POST['term'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['term'] ) ) ) : '';

		wp_send_json_success( strlen( $term ) < 2 ? array() : self::find( $term ) );
	}

	/**
	 * A published page's address, or '' when there is none.
	 *
	 * @param int $id Page ID.
	 * @return string
	 */
	private static function page_url( $id ) {
		$url = $id > 0 && 'publish' === get_post_status( $id ) ? get_permalink( $id ) : '';

		return is_string( $url ) ? $url : '';
	}

	/**
	 * The newest published item of a post type.
	 *
	 * @param string $type   Post type.
	 * @param string $format Label with %s for the title.
	 * @return array|null Label and address.
	 */
	private static function latest( $type, $format ) {
		$posts = get_posts(
			array(
				'post_type'      => $type,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);

		return $posts ? array( sprintf( $format, get_the_title( $posts[0] ) ), get_permalink( $posts[0] ) ) : null;
	}

	/**
	 * The term with the most items, other than the default one.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $format   Label with %s for the name.
	 * @return array|null Label and address.
	 */
	private static function top_term( $taxonomy, $format ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return null;
		}
		// Two, so the default term can be skipped here rather than excluded in the query.
		$terms    = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => 2,
				'hide_empty' => true,
			)
		);
		$defaults = array( (int) get_option( 'default_category' ), (int) get_option( 'default_product_cat' ) );
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( in_array( (int) $term->term_id, $defaults, true ) ) {
				continue;
			}
			$link = get_term_link( $term );

			return is_string( $link ) ? array( sprintf( $format, $term->name ), $link ) : null;
		}

		return null;
	}

	/**
	 * A published page with a form, the kind a plugin update breaks without
	 * anyone noticing until visitors stop writing.
	 *
	 * @return array|null Label and address.
	 */
	private static function form_page() {
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'no_found_rows'  => true,
			)
		);
		foreach ( $pages as $page ) {
			if ( preg_match( self::FORM_PATTERN, (string) $page->post_content ) ) {
				/* translators: %s: page title. */
				return array( sprintf( __( 'Page with a form: %s', 'hera-site-monitor' ), get_the_title( $page ) ), get_permalink( $page ) );
			}
		}

		return null;
	}
}
