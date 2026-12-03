<?php
/**
 * The Offer Link edit screen and list table.
 *
 * @package AffLinkCloaker
 */

declare(strict_types=1);

namespace AffLinkCloaker\Admin;

use AffLinkCloaker\App;
use AffLinkCloaker\Clicks;
use AffLinkCloaker\Links;
use AffLinkCloaker\Settings;
use WP_Post;

final class LinkEditor {

	private const NONCE = 'alc_save_link';

	public static function init(): void {
		add_action( 'add_meta_boxes_' . Links::POST_TYPE, array( self::class, 'metaBoxes' ) );
		add_filter( 'wp_insert_post_data', array( self::class, 'filterSlug' ), 10, 2 );
		add_action( 'save_post_' . Links::POST_TYPE, array( self::class, 'save' ) );
		add_filter( 'manage_' . Links::POST_TYPE . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . Links::POST_TYPE . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'views_edit-' . Links::POST_TYPE, array( self::class, 'intro' ) );
	}

	/**
	 * A line under the Offer Links title saying what the links are for, with a link to Import
	 * Offers until there are some. Printed from the views filter, which runs just below the title.
	 *
	 * @param array<string, string> $views Status links above the list.
	 * @return array<string, string>
	 */
	public static function intro( array $views ): array {
		echo '<p class="alc-intro">' . esc_html__( 'Short, cloaked links to your affiliate offers from WarriorPlus, JVZoo and any other network.', 'offer-link-cloaker' );
		$counts = (array) wp_count_posts( Links::POST_TYPE );
		if ( 0 === array_sum( array_map( 'intval', $counts ) ) && current_user_can( 'edit_posts' ) ) {
			printf(
				' <a href="%1$s">%2$s</a>',
				esc_url( add_query_arg( array( 'post_type' => Links::POST_TYPE, 'page' => ImportPage::SLUG ), admin_url( 'edit.php' ) ) ),
				esc_html__( 'Import your affiliate offers', 'offer-link-cloaker' )
			);
		}
		echo '</p>';
		return $views;
	}

	public static function assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || Links::POST_TYPE !== $screen->post_type ) {
			return;
		}
		wp_enqueue_script( 'alc-admin', App::url( 'assets/admin.js' ), array(), App::version(), true );
		wp_localize_script( 'alc-admin', 'alcAdmin', array( 'copied' => __( 'Copied!', 'offer-link-cloaker' ) ) );
		wp_enqueue_style( 'alc-admin', App::url( 'assets/admin.css' ), array(), App::version() );
	}

	/** The shortcode that renders a link on this site. */
	public static function shortcode( WP_Post $post ): string {
		return sprintf( '[alc_link slug="%s"]', $post->post_name );
	}

	/** A read-only field with a Copy button, for a URL or a shortcode. */
	public static function copyField( string $url ): string {
		return sprintf(
			'<span class="alc-copy"><input type="text" readonly value="%1$s" onfocus="this.select()" /> <button type="button" class="button button-small alc-copy-btn" data-url="%1$s">%2$s</button></span>',
			esc_attr( $url ),
			esc_html__( 'Copy', 'offer-link-cloaker' )
		);
	}

	public static function statusBadge( int $post_id ): string {
		$request = Links::meta( $post_id, 'request_status' );
		$offer   = Links::meta( $post_id, 'offer_status' );
		if ( '' === $request && '' === $offer ) {
			return '';
		}
		$dead  = Links::isDead( $post_id );
		$label = 'inactive' === $offer ? __( 'Offer ended', 'offer-link-cloaker' ) : ( '' !== $request ? $request : __( 'Active', 'offer-link-cloaker' ) );
		return sprintf( '<span class="alc-badge %s">%s</span>', $dead ? 'alc-badge-dead' : 'alc-badge-ok', esc_html( $label ) );
	}

	/* -------------------------------------------------------------- */

	public static function metaBoxes(): void {
		add_meta_box( 'alc_link_details', __( 'Link Details', 'offer-link-cloaker' ), array( self::class, 'renderDetails' ), null, 'normal', 'high' );
		add_meta_box( 'alc_link_stats', __( 'Clicks', 'offer-link-cloaker' ), array( self::class, 'renderStats' ), null, 'side' );

		// The post type supports excerpts so the text has somewhere to live; show it as a
		// short description instead of WordPress's Excerpt box and its help text about themes.
		remove_meta_box( 'postexcerpt', Links::POST_TYPE, 'normal' );
		add_meta_box( 'alc_description', __( 'Short description', 'offer-link-cloaker' ), array( self::class, 'renderDescription' ), null, 'normal', 'default' );
	}

	public static function renderDescription( WP_Post $post ): void {
		printf(
			'<label class="screen-reader-text" for="excerpt">%s</label><textarea rows="3" cols="40" name="excerpt" id="excerpt" class="large-text">%s</textarea><p class="description">%s</p>',
			esc_html__( 'Short description', 'offer-link-cloaker' ),
			esc_textarea( $post->post_excerpt ),
			esc_html__( 'A sentence or two about the product, for your own reference. It isn’t shown on the site yet.', 'offer-link-cloaker' )
		);
	}

	public static function renderDetails( WP_Post $post ): void {
		wp_nonce_field( self::NONCE, 'alc_nonce' );
		$cloaked = 'publish' === $post->post_status ? Links::cloakedUrl( $post->ID ) : '';
		$dest    = Links::destination( $post->ID );
		$source  = App::instance()->sources->get( Links::meta( $post->ID, 'source' ) );
		$synced  = (int) Links::meta( $post->ID, 'synced_at' );
		?>
		<table class="form-table alc-form">
			<tr>
				<th><?php esc_html_e( 'Cloaked link', 'offer-link-cloaker' ); ?></th>
				<td>
					<?php
					if ( $cloaked ) {
						echo self::copyField( $cloaked ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in copyField().
					} else {
						echo '<em>' . esc_html__( 'Publish this link to activate its cloaked URL.', 'offer-link-cloaker' ) . '</em>';
					}
					?>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Shortcode', 'offer-link-cloaker' ); ?></th>
				<td>
					<?php
					if ( $cloaked ) {
						echo self::copyField( self::shortcode( $post ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in copyField().
						echo '<p class="description">' . esc_html__( 'Paste into a post or page to show this link. Add text between [alc_link …] and [/alc_link] to change the link text.', 'offer-link-cloaker' ) . '</p>';
					} else {
						echo '<em>' . esc_html__( 'Available once the link is published.', 'offer-link-cloaker' ) . '</em>';
					}
					?>
				</td>
			</tr>
			<tr>
				<th><label for="alc_slug"><?php esc_html_e( 'Slug', 'offer-link-cloaker' ); ?></label></th>
				<td>
					<code><?php echo esc_html( trailingslashit( home_url( (string) Settings::get( 'prefix' ) ) ) ); ?></code>
					<input type="text" id="alc_slug" name="alc_slug" value="<?php echo esc_attr( $post->post_name ); ?>" class="regular-text" />
				</td>
			</tr>
			<tr>
				<th><label for="alc_target_url"><?php esc_html_e( 'Affiliate URL', 'offer-link-cloaker' ); ?></label></th>
				<td>
					<input type="url" id="alc_target_url" name="alc_target_url" value="<?php echo esc_attr( Links::meta( $post->ID, 'target_url' ) ); ?>" class="large-text" placeholder="https://" />
					<?php if ( $source && $source->hasOfferApi() ) : ?>
						<p class="description"><?php echo esc_html( sprintf( /* translators: %s: network name */ __( 'Kept up to date by the %s sync.', 'offer-link-cloaker' ), $source->label() ) ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<?php if ( $source ) : ?>
			<tr>
				<th><?php esc_html_e( 'Offer', 'offer-link-cloaker' ); ?></th>
				<td>
					<?php
					echo esc_html( $source->label() );
					foreach ( array( 'vendor', 'offer_id' ) as $key ) {
						$value = Links::meta( $post->ID, $key );
						if ( '' !== $value ) {
							echo ' · ' . esc_html( $value );
						}
					}
					echo ' ' . self::statusBadge( $post->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in statusBadge().
					if ( $synced ) {
						/* translators: %s: time ago */
						echo '<p class="description">' . esc_html( sprintf( __( 'Last synced %s ago.', 'offer-link-cloaker' ), human_time_diff( $synced ) ) ) . '</p>';
					}
					?>
				</td>
			</tr>
			<?php endif; ?>
			<tr>
				<th><?php esc_html_e( 'Clicks go to', 'offer-link-cloaker' ); ?></th>
				<td>
					<?php if ( $dest ) : ?>
						<a href="<?php echo esc_url( $dest ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $dest ); ?></a>
					<?php else : ?>
						<span class="alc-warn"><?php esc_html_e( 'No valid destination: this link shows a 404.', 'offer-link-cloaker' ); ?></span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th><label for="alc_redirect_type"><?php esc_html_e( 'Redirect type', 'offer-link-cloaker' ); ?></label></th>
				<td>
					<select id="alc_redirect_type" name="alc_redirect_type">
						<option value=""><?php esc_html_e( 'Site default', 'offer-link-cloaker' ); ?></option>
						<?php foreach ( Settings::redirectTypes() as $code => $label ) : ?>
							<option value="<?php echo esc_attr( (string) $code ); ?>" <?php selected( (int) Links::meta( $post->ID, 'redirect_type' ), $code ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
		</table>
		<?php
	}

	public static function renderStats( WP_Post $post ): void {
		printf(
			'<p>%s <strong>%s</strong><br>%s <strong>%s</strong><br>%s <strong>%s</strong></p>',
			esc_html__( 'Total:', 'offer-link-cloaker' ),
			esc_html( number_format_i18n( Clicks::count( $post->ID ) ) ),
			esc_html__( 'Last 30 days:', 'offer-link-cloaker' ),
			esc_html( number_format_i18n( Clicks::count( $post->ID, 30 ) ) ),
			esc_html__( 'Last 7 days:', 'offer-link-cloaker' ),
			esc_html( number_format_i18n( Clicks::count( $post->ID, 7 ) ) )
		);
	}

	private static function nonceOk(): bool {
		return isset( $_POST['alc_nonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_POST['alc_nonce'] ) ), self::NONCE );
	}

	/**
	 * The post type isn't public, so WordPress shows no permalink editor; take the slug field.
	 *
	 * @param array<string, mixed> $data    Post data.
	 * @param array<string, mixed> $postarr Raw post array.
	 * @return array<string, mixed>
	 */
	public static function filterSlug( array $data, array $postarr ): array {
		if ( Links::POST_TYPE !== $data['post_type'] || ! isset( $_POST['alc_slug'] ) || ! self::nonceOk() ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in nonceOk().
			return $data;
		}
		$slug = sanitize_title( wp_unslash( $_POST['alc_slug'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in nonceOk().
		if ( '' !== $slug ) {
			$data['post_name'] = wp_unique_post_slug( $slug, (int) ( $postarr['ID'] ?? 0 ), (string) $data['post_status'], Links::POST_TYPE, 0 );
		}
		return $data;
	}

	public static function save( int $post_id ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! self::nonceOk() || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$url = esc_url_raw( wp_unslash( $_POST['alc_target_url'] ?? '' ), array( 'http', 'https' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in nonceOk().
		Links::setMeta( $post_id, 'target_url', $url );

		$type = absint( $_POST['alc_redirect_type'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in nonceOk().
		Links::setMeta( $post_id, 'redirect_type', array_key_exists( $type, Settings::redirectTypes() ) ? $type : '' );
	}

	/* -------------------------------------------------------------- */

	/**
	 * @param array<string, string> $cols Columns.
	 * @return array<string, string>
	 */
	public static function columns( array $cols ): array {
		$new = array();
		foreach ( $cols as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['alc_url']       = __( 'Cloaked URL', 'offer-link-cloaker' );
				$new['alc_shortcode'] = __( 'Shortcode', 'offer-link-cloaker' );
				$new['alc_source'] = __( 'Source', 'offer-link-cloaker' );
				$new['alc_clicks'] = __( 'Clicks (30d / total)', 'offer-link-cloaker' );
			}
		}
		return $new;
	}

	public static function column( string $col, int $post_id ): void {
		switch ( $col ) {
			case 'alc_url':
				echo 'publish' === get_post_status( $post_id ) ? self::copyField( Links::cloakedUrl( $post_id ) ) : '&mdash;'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'alc_shortcode':
				$post = get_post( $post_id );
				echo $post && 'publish' === $post->post_status ? self::copyField( self::shortcode( $post ) ) : '&mdash;'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'alc_source':
				$source = App::instance()->sources->get( Links::meta( $post_id, 'source' ) );
				echo esc_html( $source ? $source->label() : __( 'Manual', 'offer-link-cloaker' ) );
				$vendor = Links::meta( $post_id, 'vendor' );
				if ( '' !== $vendor ) {
					echo '<br><small>' . esc_html( $vendor ) . '</small>';
				}
				echo ' ' . self::statusBadge( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'alc_clicks':
				echo (int) Clicks::count( $post_id, 30 ) . ' / ' . (int) Clicks::count( $post_id );
				break;
		}
	}
}
