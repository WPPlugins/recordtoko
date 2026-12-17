<?php
/**
 * WooCommerce → Fair/Shop Scan: the mode (Fair: stock only; Shop: each scan
 * is also a completed order), the app address, the price on the stickers,
 * what else is on them (0.8.2, the same choice as the gear in the app) and
 * the link to the app.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RTFS_Settings {
	const PAGE  = 'rtfs-settings';
	const GROUP = 'rtfs_settings';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		// options.php asks for manage_options; let shop managers, who see this page, also save it (Fable check 20-11).
		add_filter( 'option_page_capability_' . self::GROUP, array( __CLASS__, 'capability' ) );
		add_action( 'update_option_' . RTFS_App::SLUG_OPTION, array( __CLASS__, 'slug_changed' ), 10, 2 );
	}

	public static function menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Fair/Shop Scan', 'recordtoko' ),
			__( 'Fair/Shop Scan', 'recordtoko' ),
			'manage_woocommerce',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	public static function register(): void {
		register_setting(
			self::GROUP,
			RTFS_Sales::ORDER_OPTION,
			array(
				'type'              => 'string',
				'default'           => '0',
				'sanitize_callback' => array( __CLASS__, 'sanitize_flag' ),
			)
		);
		register_setting(
			self::GROUP,
			RTFS_App::SLUG_OPTION,
			array(
				'type'              => 'string',
				'default'           => RTFS_App::SLUG,
				'sanitize_callback' => array( __CLASS__, 'sanitize_slug' ),
			)
		);
		register_setting(
			self::GROUP,
			RTFS_Products::PRICE_OPTION,
			array(
				'type'              => 'string',
				'default'           => \RecordToko\FairScan\StickerPrice::NONE,
				'sanitize_callback' => array( __CLASS__, 'sanitize_price_mode' ),
			)
		);
		register_setting(
			self::GROUP,
			RTFS_Products::LAYOUT_OPTION,
			array(
				'type'              => 'array',
				'default'           => \RecordToko\FairScan\StickerLayout::defaults()->toArray(),
				'sanitize_callback' => array( __CLASS__, 'sanitize_layout' ),
			)
		);
	}

	public static function capability(): string {
		return 'manage_woocommerce';
	}

	public static function sanitize_flag( $value ): string {
		return '1' === (string) $value ? '1' : '0';
	}

	/**
	 * What is on the sticker, from this page's form (0.8.2): a switch the
	 * form does not post is off. Without the layout in the post at all
	 * (options.php hands null for an option of the group it did not get),
	 * what is saved stays: the app may have saved it.
	 */
	public static function sanitize_layout( $value ): array {
		if ( is_array( $value ) ) {
			return \RecordToko\FairScan\StickerLayout::fromForm( $value )->toArray();
		}
		return RTFS_Products::sticker_layout()->toArray();
	}

	/** The form name of one switch of the sticker layout. */
	private static function layout_name( string $key ): string {
		return RTFS_Products::LAYOUT_OPTION . '[' . $key . ']';
	}

	/** Strict: one of the three choices, anything else is "no price". */
	public static function sanitize_price_mode( $value ): string {
		return \RecordToko\FairScan\StickerPrice::mode( $value );
	}

	/**
	 * A new app address must be a simple slug that no page, post or product
	 * uses; otherwise the current address stays and a message says why.
	 */
	public static function sanitize_slug( $value ): string {
		$current = RTFS_App::slug();
		$slug    = \RecordToko\FairScan\AppPath::clean( (string) $value );
		if ( null === $slug ) {
			add_settings_error( RTFS_App::SLUG_OPTION, 'rtfs_slug', __( 'App address not changed: use 3 to 40 lowercase letters, digits or dashes, and not a WordPress or WooCommerce address.', 'recordtoko' ) );
			return $current;
		}
		if ( $slug !== $current && self::slug_taken( $slug ) ) {
			add_settings_error( RTFS_App::SLUG_OPTION, 'rtfs_slug', __( 'App address not changed: a page, post or product, or another part of your shop, already uses that address.', 'recordtoko' ) );
			return $current;
		}
		return $slug;
	}

	/**
	 * Is the address in use already: by content, by a WooCommerce, taxonomy or
	 * post type base, or by another rewrite rule? The app's rules come first,
	 * so it would hide whatever lives there.
	 */
	public static function slug_taken( string $slug ): bool {
		if ( null !== get_page_by_path( $slug, OBJECT, array( 'page', 'post', 'product' ) ) ) {
			return true;
		}
		$bases = array();
		if ( function_exists( 'wc_get_permalink_structure' ) ) {
			$wc = (array) wc_get_permalink_structure();
			foreach ( array( 'product_base', 'category_base', 'tag_base', 'attribute_base' ) as $key ) {
				$bases[] = (string) ( $wc[ $key ] ?? '' );
			}
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			if ( is_array( $tax->rewrite ) && ! empty( $tax->rewrite['slug'] ) ) {
				$bases[] = (string) $tax->rewrite['slug'];
			}
		}
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( is_array( $type->rewrite ) && ! empty( $type->rewrite['slug'] ) ) {
				$bases[] = (string) $type->rewrite['slug'];
			}
			if ( is_string( $type->has_archive ) ) {
				$bases[] = $type->has_archive;
			}
		}
		foreach ( $bases as $base ) {
			if ( strtok( trim( $base, '/' ), '/' ) === $slug ) {
				return true;
			}
		}
		global $wp_rewrite;
		foreach ( (array) $wp_rewrite->wp_rewrite_rules() as $regex => $target ) {
			$r = ltrim( (string) $regex, '^' );
			if ( ( 0 === strpos( $r, $slug . '/' ) || 0 === strpos( $r, $slug . '(' ) ) && false === strpos( (string) $target, 'rtfs_' ) ) {
				return true;
			}
		}
		return false;
	}

	/** The old address keeps working: it redirects to the new one. */
	public static function slug_changed( $old, $new ): void {
		$old = \RecordToko\FairScan\AppPath::clean( (string) $old );
		if ( null === $old || $old === $new ) {
			return;
		}
		$previous   = (array) get_option( RTFS_App::OLD_SLUGS, array() );
		$previous[] = $old;
		update_option( RTFS_App::OLD_SLUGS, array_slice( array_values( array_unique( array_map( 'strval', $previous ) ) ), -10 ), false );
	}

	public static function app_url(): string {
		return RTFS_App::url();
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$url   = self::app_url();
		$shop  = RTFS_Sales::order_mode();
		$rtk   = RTFS_App::recordtoko_state();
		$price  = RTFS_Products::price_mode();
		$layout = RTFS_Products::sticker_layout();
		$on     = $layout->toArray();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Fair/Shop Scan', 'recordtoko' ); ?></h1>
			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag set by options.php after its own nonce check.
			if ( isset( $_GET['settings-updated'] ) && ! get_settings_errors( RTFS_App::SLUG_OPTION ) ) {
				add_settings_error( RTFS_App::SLUG_OPTION, 'rtfs_saved', __( 'Settings saved.', 'recordtoko' ), 'success' );
			}
			settings_errors( RTFS_App::SLUG_OPTION );
			?>
			<p><?php esc_html_e( 'Sell a record by scanning the QR sticker on its sleeve with your phone: the shop stock goes down and RecordToko takes the Discogs side. Customers who scan the same sticker land on the record\'s Discogs listing.', 'recordtoko' ); ?></p>
			<p>
				<?php esc_html_e( 'Open the app on your phone and add it to your home screen:', 'recordtoko' ); ?>
				<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><strong><?php echo esc_html( $url ); ?></strong></a>
			</p>
			<p><?php esc_html_e( 'A scan lowers the shop stock by one; RecordToko then takes the Discogs listing offline (single copy) or lowers its quantity.', 'recordtoko' ); ?>
				<?php if ( ! $rtk['deletes'] ) : ?>
					<?php esc_html_e( 'RecordToko is set to Draft: nothing is deleted on Discogs.', 'recordtoko' ); ?>
				<?php endif; ?>
			</p>
			<?php if ( $rtk['deletes'] ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Careful: RecordToko deletes the Discogs listing on a sale instead of setting it to Draft (setting).', 'recordtoko' ); ?></p></div>
			<?php endif; ?>
			<?php if ( null !== $rtk['reason'] ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( self::reason_text( (string) $rtk['reason'] ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' === (string) get_option( 'permalink_structure' ) ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'The app and the sticker addresses need pretty permalinks: choose any setting other than "Plain" under Settings → Permalinks.', 'recordtoko' ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Mode', 'recordtoko' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Mode', 'recordtoko' ); ?></legend>
								<label>
									<input type="radio" name="<?php echo esc_attr( RTFS_Sales::ORDER_OPTION ); ?>" value="0" <?php checked( ! $shop ); ?> />
									<strong><?php echo esc_html_x( 'Fair', 'Fair/Shop Scan mode', 'recordtoko' ); ?></strong> — <?php esc_html_e( 'a scan only lowers the stock: no order, revenue or invoice is created.', 'recordtoko' ); ?>
								</label><br />
								<label>
									<input type="radio" name="<?php echo esc_attr( RTFS_Sales::ORDER_OPTION ); ?>" value="1" <?php checked( $shop ); ?> />
									<strong><?php echo esc_html_x( 'Shop', 'Fair/Shop Scan mode', 'recordtoko' ); ?></strong> — <?php esc_html_e( 'each scan is also recorded as a completed order at the shop price, so it shows in your orders and reports. An undo cancels that order.', 'recordtoko' ); ?>
								</label>
							</fieldset>
							<p class="description"><strong><?php esc_html_e( 'Selling as a business? Then you will normally have to keep your own records of these sales (for example date, price and how it was paid); what is required differs per country, so ask your accountant. In Fair mode the app keeps none.', 'recordtoko' ); ?></strong></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="rtfs-slug"><?php esc_html_e( 'App address', 'recordtoko' ); ?></label></th>
						<td>
							<code><?php echo esc_html( home_url( '/' ) ); ?></code><input type="text" id="rtfs-slug" name="<?php echo esc_attr( RTFS_App::SLUG_OPTION ); ?>" value="<?php echo esc_attr( RTFS_App::slug() ); ?>" class="regular-text" style="max-width:14em" pattern="[a-z0-9][a-z0-9\-]{1,38}[a-z0-9]" /><code>/</code>
							<p class="description"><?php esc_html_e( 'Default: scanner. After a change, phones that installed the app at the old address are sent to the new one; install it again there when convenient.', 'recordtoko' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Price on sticker', 'recordtoko' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Price on sticker', 'recordtoko' ); ?></legend>
								<label>
									<input type="radio" name="<?php echo esc_attr( RTFS_Products::PRICE_OPTION ); ?>" value="<?php echo esc_attr( \RecordToko\FairScan\StickerPrice::NONE ); ?>" <?php checked( \RecordToko\FairScan\StickerPrice::NONE, $price ); ?> />
									<strong><?php esc_html_e( 'No price', 'recordtoko' ); ?></strong> — <?php esc_html_e( 'no price line on the sticker.', 'recordtoko' ); ?>
								</label><br />
								<label>
									<input type="radio" name="<?php echo esc_attr( RTFS_Products::PRICE_OPTION ); ?>" value="<?php echo esc_attr( \RecordToko\FairScan\StickerPrice::SHOP ); ?>" <?php checked( \RecordToko\FairScan\StickerPrice::SHOP, $price ); ?> />
									<strong><?php esc_html_e( 'Shop price', 'recordtoko' ); ?></strong> — <?php esc_html_e( 'the price your shop shows for the record, sale price and tax display included.', 'recordtoko' ); ?>
								</label><br />
								<label>
									<input type="radio" name="<?php echo esc_attr( RTFS_Products::PRICE_OPTION ); ?>" value="<?php echo esc_attr( \RecordToko\FairScan\StickerPrice::DISCOGS ); ?>" <?php checked( \RecordToko\FairScan\StickerPrice::DISCOGS, $price ); ?> />
									<strong><?php esc_html_e( 'Discogs price', 'recordtoko' ); ?></strong> — <?php esc_html_e( 'the price of the record\'s Discogs listing, which is what a customer sees after scanning the sticker. A record without a known Discogs price gets the shop price; the Stickers list in the app says so.', 'recordtoko' ); ?>
								</label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'The price is printed large at the bottom of the sticker. A printed price does not change with the shop: the Stickers list in the app shows the price each sticker gets and marks the stickers whose price changed since you confirmed printing them.', 'recordtoko' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'On the sticker', 'recordtoko' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'On the sticker', 'recordtoko' ); ?></legend>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::layout_name( 'title' ) ); ?>" value="1" <?php checked( $on['title'] ); ?> />
									<?php esc_html_e( 'Artist – Title', 'recordtoko' ); ?>
								</label>
								<label style="margin-left:1em">
									<input type="radio" name="<?php echo esc_attr( self::layout_name( 'title_lines' ) ); ?>" value="1" <?php checked( 1, $on['title_lines'] ); ?> />
									<?php esc_html_e( '1 line', 'recordtoko' ); ?>
								</label>
								<label style="margin-left:.5em">
									<input type="radio" name="<?php echo esc_attr( self::layout_name( 'title_lines' ) ); ?>" value="2" <?php checked( 2, $on['title_lines'] ); ?> />
									<?php esc_html_e( '2 lines', 'recordtoko' ); ?>
								</label><br />
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::layout_name( 'label' ) ); ?>" value="1" <?php checked( $on['label'] ); ?> />
									<?php esc_html_e( 'Label · cat. no.', 'recordtoko' ); ?>
								</label><br />
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::layout_name( 'format' ) ); ?>" value="1" <?php checked( $on['format'] ); ?> />
									<?php esc_html_e( 'Format · year', 'recordtoko' ); ?>
								</label><br />
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::layout_name( 'grade' ) ); ?>" value="1" <?php checked( $on['grade'] ); ?> />
									<?php esc_html_e( 'Grading', 'recordtoko' ); ?>
								</label><br />
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::layout_name( 'location' ) ); ?>" value="1" <?php checked( $on['location'] ); ?> />
									<?php esc_html_e( 'Location (black bar)', 'recordtoko' ); ?>
								</label>
							</fieldset>
							<p class="description">
								<?php
								/* translators: 1: sticker length in millimetres, 2: about how many stickers fit on one roll */
								echo esc_html( sprintf( __( 'Sticker size now: 29 × %1$s mm, about %2$d per roll. Each line you add makes the sticker a little longer; the app shows a preview under its gear.', 'recordtoko' ), number_format_i18n( $layout->lengthMm(), 1 ), $layout->perRoll() ) );
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Who can scan', 'recordtoko' ); ?></th>
						<td>
							<p class="description"><?php esc_html_e( 'Shop managers and administrators. To let someone else scan (a helper at the fair), give their user or role the capability recordtoko_scan, for example with a role editor plugin. Such a helper sees and sells published records only and gets no other access to your shop admin. The scan log keeps for 30 days who scanned what.', 'recordtoko' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	private static function reason_text( string $reason ): string {
		switch ( $reason ) {
			case 'inactive':
				return __( 'RecordToko is not active: Discogs is not updated.', 'recordtoko' );
			case 'practice':
				return __( 'RecordToko is in practice mode: Discogs is not updated.', 'recordtoko' );
			case 'no_token':
				return __( 'RecordToko has no Discogs token: Discogs is not updated.', 'recordtoko' );
			default:
				return __( 'RecordToko does not send shop sales to Discogs (setting off): Discogs is not updated.', 'recordtoko' );
		}
	}
}
