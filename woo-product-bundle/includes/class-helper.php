<?php
declare( strict_types=1 );
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPCleverWoosb_Helper' ) ) {
	class WPCleverWoosb_Helper {
		protected static $instance = null;
		protected static $settings = [];
		protected static $localization = [];
		protected static $image_size = 'woocommerce_thumbnail';
		protected static $types = [
			'bundle',
			'woosb',
			'composite',
			'grouped',
			'woosg',
			'external',
			'variable',
			'variation'
		];
		protected static $bundles_cache = [];
		protected static $bundled_cache = [];
		protected static ?bool $_check_variations_stock = null;
		protected static int $bundled_context_depth = 0;

		public static function instance(): self {
			if ( is_null( self::$instance ) ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		function __construct() {
			// settings
			self::$settings = (array) get_option( 'woosb_settings', [] );
			// localization
			self::$localization = (array) get_option( 'woosb_localization', [] );
		}

		public static function get_image_size(): string {
			return (string) apply_filters( 'woosb_image_size', self::$image_size );
		}

		public static function get_types(): array {
			return (array) apply_filters( 'woosb_types', self::$types );
		}

		public static function round_price( $price ): float {
			static $decimals = null;

			$price         = (float) $price;
			$rounded_price = $price;
			$should_round  = ! apply_filters( 'woosb_ignore_round_price', false );

			if ( apply_filters( 'woosb_round_price', $should_round ) ) {
				if ( $decimals === null ) {
					$decimals = (int) apply_filters( 'woosb_price_decimals', wc_get_price_decimals() );
				}

				$rounded_price = self::round_by_mode( $price, $decimals );
			}

			return (float) apply_filters( 'woosb_rounded_price', $rounded_price, $price );
		}

		/**
		 * Get the rounding mode for prices: round, floor or ceil. The same mode is used in JS (woosb_vars.round_mode).
		 */
		public static function get_round_mode(): string {
			$mode = (string) apply_filters( 'woosb_round_mode', 'round' );

			return in_array( $mode, [ 'round', 'floor', 'ceil' ], true ) ? $mode : 'round';
		}

		/**
		 * Number of decimals used when rounding prices. The same value is used in JS (woosb_vars.round_decimals).
		 */
		public static function get_round_decimals(): int {
			return (int) apply_filters( 'woosb_price_decimals', wc_get_price_decimals() );
		}

		/**
		 * Whether percentage discounts are rounded on the displayed price (the same way as JS) instead of the raw price.
		 */
		public static function is_round_display_price(): bool {
			return (bool) apply_filters( 'woosb_round_display_price', false );
		}

		/**
		 * Number of decimals of the discount amount converted from a percentage discount, -1 when disabled.
		 * Enable it via the filter woosb_discount_decimals (e.g. return 0 to get a whole-number discount).
		 * The same value is used in JS (woosb_vars.discount_decimals).
		 */
		public static function get_discount_decimals(): int {
			$decimals = apply_filters( 'woosb_discount_decimals', null );

			return ( $decimals === null || $decimals === false || $decimals === '' ) ? - 1 : max( 0, (int) $decimals );
		}

		/**
		 * Whether the percentage discount is converted to a rounded discount amount for the whole bundle.
		 */
		public static function is_round_discount(): bool {
			return self::get_discount_decimals() >= 0;
		}

		/**
		 * Rounding mode of the discount amount: round, floor or ceil. The same mode is used in JS (woosb_vars.discount_round_mode).
		 */
		public static function get_discount_round_mode(): string {
			$mode = (string) apply_filters( 'woosb_discount_round_mode', 'round' );

			return in_array( $mode, [ 'round', 'floor', 'ceil' ], true ) ? $mode : 'round';
		}

		/**
		 * Round the discount amount of the whole bundle (converted from the percentage discount).
		 * The prices of the bundled products are not rounded, only the discount is.
		 */
		public static function round_discount( $amount ) {
			$decimals = self::get_discount_decimals();

			if ( $decimals < 0 ) {
				return (float) $amount;
			}

			return (float) self::round_by_mode( (float) $amount, $decimals, self::get_discount_round_mode() );
		}

		public static function round_by_mode( $price, $decimals, $mode = null ) {
			$mode = $mode ?: self::get_round_mode();

			if ( $mode === 'round' ) {
				return round( $price, $decimals );
			}

			$factor = pow( 10, $decimals );
			// round first to remove float noise (e.g. 90.00000000000001) before floor/ceil
			$scaled = round( $price * $factor, 6 );

			return ( $mode === 'floor' ? floor( $scaled ) : ceil( $scaled ) ) / $factor;
		}

		/**
		 * Get the unit price of a bundled product after applying the percentage discount.
		 *
		 * By default the raw price is rounded. When the filter woosb_round_display_price is enabled, the displayed
		 * price (including/excluding tax) is rounded instead, then converted back to the raw price, so the price
		 * shown to the customer is always rounded the same way as in JS.
		 *
		 * @param WC_Product $product Bundled product.
		 * @param float|string $price Raw unit price.
		 * @param float|string $percentage Discount percentage.
		 * @param bool|null $incl_tax Display including tax, null to use the shop setting.
		 *
		 * @return float
		 */
		public static function get_discounted_price( $product, $price, $percentage, $incl_tax = null ) {
			$price      = (float) $price;
			$percentage = (float) $percentage;
			$discounted = $price * ( 100 - $percentage ) / 100;

			if ( ! $percentage || $price <= 0 || ! self::is_round_display_price() || ! wc_tax_enabled() ) {
				return self::round_price( $discounted );
			}

			$args = [ 'price' => $price, 'qty' => 1 ];

			if ( $incl_tax === null ) {
				$display = (float) wc_get_price_to_display( $product, $args );
			} elseif ( $incl_tax ) {
				$display = (float) wc_get_price_including_tax( $product, $args );
			} else {
				$display = (float) wc_get_price_excluding_tax( $product, $args );
			}

			if ( $display <= 0 ) {
				return self::round_price( $discounted );
			}

			return self::round_price( $display * ( 100 - $percentage ) / 100 ) / ( $display / $price );
		}

		public static function get_price( $product, $min_or_max = 'min', $for_display = false ) {
			if ( self::get_setting( 'bundled_price_from', 'sale_price' ) === 'regular_price' ) {
				if ( $product->is_type( 'variable' ) ) {
					if ( $min_or_max === 'max' ) {
						$price = $product->get_variation_regular_price( 'max', $for_display );
					} else {
						$price = $product->get_variation_regular_price( 'min', $for_display );
					}
				} else {
					$price = $product->get_regular_price();
				}
			} else {
				if ( $product->is_type( 'variable' ) ) {
					if ( $min_or_max === 'max' ) {
						$price = $product->get_variation_price( 'max', $for_display );
					} else {
						$price = $product->get_variation_price( 'min', $for_display );
					}
				} else {
					$price = $product->get_price();
				}
			}

			return apply_filters( 'woosb_get_price', (float) $price, $product, $min_or_max );
		}

		/**
		 * Get the displayed price (line total) of a bundled product after applying the percentage discount.
		 * Used to calculate the "From"/min/max prices, so they are rounded exactly like the cart and JS.
		 *
		 * @param WC_Product $product Bundled product.
		 * @param float|string $percentage Discount percentage (0 for none).
		 * @param float|int|string $qty Quantity.
		 * @param string $min_or_max Min or max price (variable products).
		 *
		 * @return float
		 */
		public static function get_discounted_price_to_display( $product, $percentage = 0, $qty = 1, $min_or_max = 'min' ) {
			$price = self::get_price( $product, $min_or_max );

			if ( (float) $percentage ) {
				$price = self::get_discounted_price( $product, $price, $percentage );
			}

			return self::get_price_to_display( $product, [ 'price' => $price, 'qty' => $qty ] );
		}

		public static function get_price_to_display( $product, $qty = 1, $min_or_max = 'min' ) {
			if ( is_array( $qty ) ) {
				$qty = array_merge( [ 'price' => self::get_price( $product, $min_or_max ), 'qty' => 1 ], $qty );

				return apply_filters( 'woosb_get_price_to_display', (float) wc_get_price_to_display( $product, [
					'price' => $qty['price'],
					'qty'   => $qty['qty']
				] ), $product, $qty, $min_or_max );
			} else {
				return apply_filters( 'woosb_get_price_to_display', (float) wc_get_price_to_display( $product, [
					'price' => self::get_price( $product, $min_or_max ),
					'qty'   => $qty
				] ), $product, $qty, $min_or_max );
			}
		}

		/**
		 * Refresh the WooCommerce product meta lookup table of a product.
		 *
		 * WooCommerce sorts and filters products by price using this table (min_price/max_price), so it must be refreshed
		 * every time the stored price (_price) is changed directly via update_post_meta().
		 *
		 * @param int $product_id Product ID.
		 */
		public static function refresh_lookup_table( $product_id ) {
			global $wpdb;

			$product_id = absint( $product_id );

			if ( ! $product_id ) {
				return;
			}

			try {
				$data_store = WC_Data_Store::load( 'product' );

				// public API of WooCommerce 10.8+
				if ( method_exists( $data_store->get_current_class_name(), 'refresh_product_lookup_table' ) ) {
					$data_store->refresh_product_lookup_table( $product_id );

					return;
				}
			} catch ( Throwable $e ) {
				// fall back to update the price columns directly
			}

			if ( empty( $wpdb->wc_product_meta_lookup ) ) {
				return;
			}

			$price_meta = (array) get_post_meta( $product_id, '_price', false );
			$price      = wc_format_decimal( get_post_meta( $product_id, '_price', true ) );
			$sale_price = wc_format_decimal( get_post_meta( $product_id, '_sale_price', true ) );

			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->wc_product_meta_lookup,
				[
					'min_price' => empty( $price_meta ) ? null : reset( $price_meta ),
					'max_price' => empty( $price_meta ) ? null : end( $price_meta ),
					'onsale'    => ( $sale_price && $price === $sale_price ) ? 1 : 0,
				],
				[ 'product_id' => $product_id ]
			);

			wp_cache_delete( 'lookup_table', 'object_' . $product_id );
		}

		public static function set_price( $product, $price = 0 ) {
			$product->set_regular_price( $price );
			$product->set_sale_price( $price );
			$product->set_price( $price );
		}

		/**
		 * Calculate the tax-agnostic (stored) sale price of an auto-priced bundle.
		 *
		 * The fixed discount amount is entered as a displayed price (the same way it is applied in the product page and the cart),
		 * so it is applied on the displayed (shop tax display) line totals, allocated proportionally, then converted back
		 * to the raw price basis used by WooCommerce (tax-exclusive when prices are entered excluding tax).
		 *
		 * @param array<int|string, array{product: WC_Product, qty: float|int|string}> $lines Bundled lines.
		 * @param float|string $discount_amount Fixed discount amount (displayed price).
		 * @param float|string $discount_percentage Discount percentage.
		 *
		 * @return float
		 */
		public static function calculate_sale_price( $lines, $discount_amount = 0, $discount_percentage = 0 ) {
			$discount_amount     = (float) $discount_amount;
			$discount_percentage = (float) $discount_percentage;
			$raw_lines           = [];
			$display_lines       = [];
			// the percentage discount is converted to a rounded discount amount of the whole bundle
			$round_discount = $discount_percentage > 0 && $discount_amount <= 0 && self::is_round_discount();

			foreach ( $lines as $key => $line ) {
				$_product = $line['product'] ?? null;

				if ( ! $_product ) {
					continue;
				}

				$_qty  = (float) ( $line['qty'] ?? 1 );
				$_line = self::get_price( $_product ) * $_qty;

				if ( $discount_percentage && ! $round_discount ) {
					if ( self::is_round_display_price() ) {
						$_line = self::get_discounted_price( $_product, self::get_price( $_product ), $discount_percentage ) * $_qty;
					} else {
						$_line = self::round_price( $_line * ( 100 - $discount_percentage ) / 100 );
					}
				}

				$raw_lines[ $key ] = $_line;

				if ( $discount_amount > 0 || $round_discount ) {
					$display_lines[ $key ] = (float) wc_get_price_to_display( $_product, [
						'price' => $_qty > 0 ? ( $_line / $_qty ) : 0,
						'qty'   => $_qty,
					] );
				}
			}

			if ( $round_discount ) {
				$discount_amount = self::round_discount( array_sum( $display_lines ) * $discount_percentage / 100 );
			}

			if ( $discount_amount <= 0 ) {
				return (float) array_sum( $raw_lines );
			}

			$allocations = self::allocate_discount_proportionally( $discount_amount, $display_lines );
			$sale_price  = 0.0;

			foreach ( $raw_lines as $key => $_line ) {
				$_display = $display_lines[ $key ] ?? 0.0;

				if ( $_line > 0 && $_display > 0 ) {
					// Convert the discounted displayed amount back to the raw price basis
					$sale_price += max( 0.0, $_display - ( $allocations[ $key ] ?? 0.0 ) ) / ( $_display / $_line );
				} else {
					$sale_price += max( 0.0, $_line - ( $allocations[ $key ] ?? 0.0 ) );
				}
			}

			return (float) self::round_price( $sale_price );
		}

		/**
		 * Allocate a total discount amount across items proportionally using Largest Remainder Method (Hare-Niemeyer).
		 * Ensures sum(allocated_discounts) == total_discount down to the last penny without rounding errors.
		 *
		 * @param float $total_discount Total discount amount to allocate.
		 * @param array<string|int, float> $item_amounts Map of item key => line amount.
		 * @param int|null $precision Currency decimal precision (null to use wc_get_price_decimals()).
		 * @return array<string|int, float> Map of item key => allocated discount.
		 */
		public static function allocate_discount_proportionally( $total_discount, $item_amounts, $precision = null ) {
			$total_discount = (float) $total_discount;
			$sum_amounts    = array_sum( $item_amounts );

			if ( $total_discount <= 0 || $sum_amounts <= 0 ) {
				return array_fill_keys( array_keys( $item_amounts ), 0.0 );
			}

			if ( $precision === null ) {
				$precision = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
			}

			$capped_discount = min( $total_discount, $sum_amounts );
			$scale           = pow( 10, $precision );
			$total_units     = (int) round( $capped_discount * $scale );

			$allocations         = [];
			$remainders          = [];
			$allocated_units_sum = 0;

			foreach ( $item_amounts as $key => $amount ) {
				if ( $amount <= 0 ) {
					$allocations[ $key ] = 0;
					$remainders[ $key ]  = 0.0;
					continue;
				}

				$exact_units         = ( $amount / $sum_amounts ) * $total_units;
				$floor_units         = (int) floor( $exact_units );
				$allocations[ $key ] = $floor_units;
				$remainders[ $key ]  = $exact_units - $floor_units;
				$allocated_units_sum += $floor_units;
			}

			$missing_units = $total_units - $allocated_units_sum;

			if ( $missing_units > 0 ) {
				arsort( $remainders );

				foreach ( array_keys( $remainders ) as $key ) {
					if ( $missing_units <= 0 ) {
						break;
					}
					$allocations[ $key ] += 1;
					$missing_units--;
				}
			}

			$result = [];
			foreach ( $allocations as $key => $units ) {
				$result[ $key ] = round( $units / $scale, $precision );
			}

			return $result;
		}


		/**
		 * Cache the woosb_check_variations_stock filter result (request-level).
		 */
		protected static function check_variations_stock(): bool {
			if ( self::$_check_variations_stock === null ) {
				self::$_check_variations_stock = (bool) apply_filters( 'woosb_check_variations_stock', true );
			}

			return self::$_check_variations_stock;
		}

		/**
		 * Mark the beginning of a bundled-item context (nestable).
		 */
		public static function start_bundled_context(): void {
			self::$bundled_context_depth ++;
		}

		/**
		 * Mark the end of a bundled-item context.
		 */
		public static function end_bundled_context(): void {
			self::$bundled_context_depth = max( 0, self::$bundled_context_depth - 1 );
		}

		/**
		 * Whether a product is currently being evaluated as a bundled item.
		 *
		 * @return bool
		 */
		public static function is_bundled_context(): bool {
			return (bool) apply_filters( 'woosb_is_bundled_context', self::$bundled_context_depth > 0 );
		}

		/**
		 * Check if a bundled product is purchasable, evaluated inside the bundled context.
		 *
		 * Plugins that force products to be unpurchasable (e.g. password protection)
		 * can use is_bundled_context() or the filters below to keep them purchasable within a bundle.
		 *
		 * @param WC_Product $product Bundled product.
		 * @param string     $context Where the check happens (e.g. validation, add_to_cart, display, price).
		 *
		 * @return bool
		 */
		public static function is_purchasable( $product, $context = '' ): bool {
			if ( ! is_a( $product, 'WC_Product' ) ) {
				return false;
			}

			self::start_bundled_context();

			try {
				$purchasable = (bool) $product->is_purchasable();
			} finally {
				self::end_bundled_context();
			}

			return (bool) apply_filters( 'woosb_bundled_is_purchasable', $purchasable, $product, $context );
		}

		public static function is_in_stock( $product ) {
			if ( $product->is_type( 'variable' ) ) {
				return $product->child_is_in_stock() || $product->child_is_on_backorder();
			} else {
				return $product->is_in_stock();
			}
		}

		public static function has_enough_stock( $product, $qty ) {
			if ( ! is_a( $product, 'WC_Product' ) ) {
				return false;
			}

			if ( $product->is_type( 'variable' ) && self::check_variations_stock() ) {
				$variations = $product->get_available_variations( 'objects' );

				foreach ( $variations as $variation ) {
					if ( $variation->has_enough_stock( $qty ) ) {
						return true;
					}
				}

				return false;
			} else {
				return $product->has_enough_stock( $qty );
			}
		}

		public static function get_stock_quantity( $product ) {
			if ( ! is_a( $product, 'WC_Product' ) ) {
				return null;
			}

			if ( $product->is_type( 'variable' ) && self::check_variations_stock() ) {
				$stock_quantity = null;
				$variations     = $product->get_available_variations( 'objects' );

				foreach ( $variations as $variation ) {
					if ( ( $variation->get_stock_quantity() !== null ) && ( $variation->get_stock_quantity() > (float) $stock_quantity ) ) {
						$stock_quantity = $variation->get_stock_quantity();
					}
				}

				return $stock_quantity;
			} else {
				return $product->get_stock_quantity();
			}
		}

		public static function sanitize_array( $arr ) {
			foreach ( (array) $arr as $k => $v ) {
				if ( is_array( $v ) ) {
					$arr[ $k ] = self::sanitize_array( $v );
				} else {
					$arr[ $k ] = sanitize_post_field( 'post_content', $v, 0, 'db' );
				}
			}

			return $arr;
		}

		public static function get_product_id_from_sku( $sku, $old_id = 0 ) {
			if ( $old_id && ( $parent_id = wp_get_post_parent_id( $old_id ) ) && ( $parent = wc_get_product( $parent_id ) ) ) {
				$parent_sku = $parent->get_sku();
			} else {
				$parent_sku = '';
			}

			if ( ! empty( $sku ) && ( $sku !== $parent_sku ) && ( $new_id = wc_get_product_id_by_sku( $sku ) ) ) {
				return $new_id;
			}

			return 0;
		}

		/**
		 * Normalize bundle ids received from user input (request, session, order meta).
		 * The result is rebuilt from whitelisted components only, so markup or any
		 * other arbitrary data can never be persisted in cart/order data.
		 *
		 * @param string|array $ids
		 *
		 * @return string|array
		 */
		public static function clean_ids( $ids ) {
			if ( is_array( $ids ) ) {
				$ids = self::clean_ids_array( $ids );
			} elseif ( is_scalar( $ids ) ) {
				$ids = self::clean_ids_string( (string) $ids );
			} else {
				$ids = '';
			}

			return apply_filters( 'woosb_clean_ids', $ids );
		}

		/**
		 * Clean a SKU, only keep safe characters.
		 */
		protected static function clean_ids_sku( $sku ) {
			$sku = sanitize_text_field( (string) $sku );
			$sku = preg_replace( '/[^\p{L}\p{N}\s_.\-+#@:()\[\]]/u', '', $sku );

			return trim( (string) $sku );
		}

		/**
		 * Clean a numeric value (quantity, min, max), always returns a finite float.
		 */
		protected static function clean_ids_number( $number ) {
			$number = is_scalar( $number ) ? (float) $number : 0.0;

			return is_finite( $number ) ? max( 0.0, $number ) : 0.0;
		}

		/**
		 * Repeatedly rawurldecode a string until no percent-encoded sequences remain,
		 * then validate UTF-8 so multi-encoded payloads cannot hide dangerous characters.
		 */
		protected static function rawurldecode_deep( string $str ): string {
			for ( $i = 0; $i < 10; $i ++ ) {
				$decoded = rawurldecode( $str );

				if ( $decoded === $str ) {
					break;
				}

				$str = $decoded;
			}

			return function_exists( 'wp_check_invalid_utf8' ) ? wp_check_invalid_utf8( $str ) : $str;
		}

		/**
		 * Build a request-cached map of legitimate variation attribute keys for a product (or its parent variable product).
		 * Returns an empty array when the product does not exist or is not a variable/variation product (e.g. simple product).
		 *
		 * @param int $product_id Product or variation ID.
		 *
		 * @return array<string, array{clean: string, wc: string}>
		 */
		protected static function get_valid_variation_attribute_keys( int $product_id ): array {
			static $cache = [];

			if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
				return [];
			}

			if ( isset( $cache[ $product_id ] ) ) {
				return $cache[ $product_id ];
			}

			$product = wc_get_product( $product_id );

			if ( ! $product ) {
				return $cache[ $product_id ] = [];
			}

			if ( $product->is_type( 'variation' ) ) {
				$parent = wc_get_product( $product->get_parent_id() );
			} elseif ( $product->is_type( 'variable' ) ) {
				$parent = $product;
			} else {
				return $cache[ $product_id ] = [];
			}

			if ( ! $parent || ! is_callable( [ $parent, 'get_attributes' ] ) ) {
				return $cache[ $product_id ] = [];
			}

			$keys = [];

			foreach ( (array) $parent->get_attributes() as $attribute ) {
				$is_variation = is_object( $attribute ) && is_callable( [ $attribute, 'get_variation' ] )
					? (bool) $attribute->get_variation()
					: ! empty( $attribute['is_variation'] );

				if ( ! $is_variation ) {
					continue;
				}

				$attr_name = is_object( $attribute ) && is_callable( [ $attribute, 'get_name' ] )
					? (string) $attribute->get_name()
					: (string) ( $attribute['name'] ?? '' );

				if ( $attr_name === '' ) {
					continue;
				}

				$wc_key    = 'attribute_' . sanitize_title( $attr_name );
				$decoded   = self::rawurldecode_deep( $wc_key );
				$clean_key = preg_replace( '/[^\p{L}\p{N}_\-]/u', '', $decoded );

				if ( $clean_key === null || $clean_key === '' || $clean_key === 'attribute_' ) {
					continue;
				}

				$lookup = function_exists( 'mb_strtolower' ) ? mb_strtolower( $clean_key, 'UTF-8' ) : strtolower( $clean_key );

				$keys[ $lookup ] = [
					'clean' => $clean_key,
					'wc'    => $wc_key,
				];
			}

			return $cache[ $product_id ] = $keys;
		}

		/**
		 * Check whether an attribute key matches a registered global WooCommerce product attribute taxonomy (attribute_pa_*).
		 */
		protected static function is_registered_product_attribute_key( string $clean_name ): bool {
			if ( ! preg_match( '/^attribute_[A-Za-z0-9_\-]+$/', $clean_name ) ) {
				return false;
			}

			$attr_slug = strtolower( substr( $clean_name, 10 ) );

			if ( function_exists( 'taxonomy_is_product_attribute' ) && taxonomy_is_product_attribute( $attr_slug ) ) {
				return taxonomy_exists( $attr_slug );
			}

			return false;
		}

		/**
		 * Clean variation attributes:
		 * - Fully rawurldecodes keys before applying a strict character whitelist without '%'.
		 * - Rejects any attribute key that does not match a legitimate WooCommerce variation attribute.
		 * - Only scalar values are allowed.
		 *
		 * @param mixed $attrs      Raw attributes map.
		 * @param int   $product_id Optional product or variation ID to validate per-product variation attributes against.
		 *
		 * @return array<string, string>
		 */
		public static function clean_ids_attrs( $attrs, $product_id = 0 ) {
			$clean = [];

			if ( ! is_array( $attrs ) || empty( $attrs ) ) {
				return $clean;
			}

			$product_id         = absint( $product_id );
			$valid_product_keys = ( $product_id > 0 && function_exists( 'wc_get_product' ) )
				? self::get_valid_variation_attribute_keys( $product_id )
				: null;

			// Non-variable / non-existent product cannot carry variation attributes
			if ( is_array( $valid_product_keys ) && empty( $valid_product_keys ) ) {
				return $clean;
			}

			foreach ( $attrs as $name => $value ) {
				if ( ! is_string( $name ) || ! is_scalar( $value ) ) {
					continue;
				}

				// Canonicalize key by decoding all percent-encoding layers first, then disallow '%' completely
				$decoded_name = self::rawurldecode_deep( $name );

				if ( $decoded_name === '' || str_contains( $decoded_name, '%' ) ) {
					continue;
				}

				$clean_name = preg_replace( '/[^\p{L}\p{N}_\-]/u', '', $decoded_name );

				if ( $clean_name === null || $clean_name === '' || ! str_starts_with( $clean_name, 'attribute_' ) ) {
					continue;
				}

				if ( substr( $clean_name, 10 ) === '' ) {
					continue;
				}

				if ( is_array( $valid_product_keys ) ) {
					$lookup = function_exists( 'mb_strtolower' ) ? mb_strtolower( $clean_name, 'UTF-8' ) : strtolower( $clean_name );

					if ( ! isset( $valid_product_keys[ $lookup ] ) ) {
						continue;
					}

					$final_key = $valid_product_keys[ $lookup ]['clean'];
				} else {
					if ( ! self::is_registered_product_attribute_key( $clean_name ) ) {
						continue;
					}

					$final_key = strtolower( $clean_name );
				}

				$clean[ $final_key ] = sanitize_text_field( self::rawurldecode_deep( (string) $value ) );
			}

			return $clean;
		}

		/**
		 * Filter and canonicalize variation attributes for a WC_Product_Variation before passing to WC_Cart::add_to_cart().
		 * Non-variation products always receive an empty array.
		 *
		 * @param mixed $attrs   Candidate attributes map.
		 * @param mixed $product Bundled product instance.
		 *
		 * @return array<string, string>
		 */
		public static function sanitize_variation_attributes( $attrs, $product ): array {
			if ( ! ( $product instanceof WC_Product_Variation ) ) {
				return [];
			}

			$valid_keys = self::get_valid_variation_attribute_keys( $product->get_id() );

			if ( empty( $valid_keys ) || ! is_array( $attrs ) || empty( $attrs ) ) {
				return [];
			}

			$cleaned   = self::clean_ids_attrs( $attrs, $product->get_id() );
			$variation = [];

			foreach ( $cleaned as $clean_key => $value ) {
				$lookup = function_exists( 'mb_strtolower' ) ? mb_strtolower( $clean_key, 'UTF-8' ) : strtolower( $clean_key );

				if ( isset( $valid_keys[ $lookup ] ) ) {
					$variation[ $valid_keys[ $lookup ]['wc'] ] = $value;
				}
			}

			return $variation;
		}

		/**
		 * Normalize ids in string format: id/key/qty/attrs,id/key/qty/attrs
		 */
		protected static function clean_ids_string( $ids_str ) {
			$clean = [];

			foreach ( explode( ',', $ids_str ) as $raw ) {
				$raw = trim( $raw );

				if ( $raw === '' ) {
					continue;
				}

				$data       = explode( '/', $raw );
				$id         = rawurldecode( $data[0] );
				$product_id = 0;

				if ( ctype_digit( $id ) ) {
					$product_id = absint( $id );
					$id         = (string) $product_id;

					if ( $id === '0' ) {
						continue;
					}
				} else {
					// SKU
					$id = self::clean_ids_sku( $id );

					if ( $id === '' || is_numeric( $id ) ) {
						continue;
					}

					if ( function_exists( 'wc_get_product_id_by_sku' ) ) {
						$product_id = (int) wc_get_product_id_by_sku( ltrim( $id, 'sku-' ) );
					}

					$id = rawurlencode( $id );
				}

				if ( ! isset( $data[1] ) ) {
					$clean[] = $id;
					continue;
				}

				if ( is_numeric( $data[1] ) && ! isset( $data[2] ) ) {
					// legacy format: id/qty
					$clean[] = $id . '/' . self::clean_ids_number( $data[1] );
					continue;
				}

				$key = preg_replace( '/[^A-Za-z0-9_\-]/', '', $data[1] );
				$key = $key !== '' ? $key : self::generate_key();
				$qty = self::clean_ids_number( $data[2] ?? 1 );

				$attrs = '';

				if ( ! empty( $data[3] ) ) {
					$attrs = self::clean_ids_attrs( json_decode( rawurldecode( $data[3] ), true ), $product_id );
					$attrs = ! empty( $attrs ) ? rawurlencode( wp_json_encode( $attrs ) ) : '';
				}

				$clean[] = $id . '/' . $key . '/' . $qty . '/' . $attrs;
			}

			return implode( ',', $clean );
		}

		/**
		 * Normalize ids in array format (v7.0+).
		 */
		protected static function clean_ids_array( $ids_arr ) {
			$clean = [];

			foreach ( $ids_arr as $key => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}

				$key            = is_int( $key ) ? $key : preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $key );
				$clean_row      = [];
				$row_product_id = isset( $item['id'] ) && is_scalar( $item['id'] ) ? absint( $item['id'] ) : 0;

				if ( ! $row_product_id && ! empty( $item['sku'] ) && is_scalar( $item['sku'] ) && function_exists( 'wc_get_product_id_by_sku' ) ) {
					$row_product_id = (int) wc_get_product_id_by_sku( self::clean_ids_sku( $item['sku'] ) );
				}

				foreach ( $item as $field => $value ) {
					$field = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $field );

					switch ( $field ) {
						case 'id':
							$clean_row['id'] = absint( $value );
							break;
						case 'sku':
							$clean_row['sku'] = self::clean_ids_sku( is_scalar( $value ) ? $value : '' );
							break;
						case 'qty':
							$clean_row['qty'] = self::clean_ids_number( $value );
							break;
						case 'min':
						case 'max':
							$clean_row[ $field ] = ( $value === '' || $value === null ) ? '' : self::clean_ids_number( $value );
							break;
						case 'attrs':
							$clean_row['attrs'] = self::clean_ids_attrs( $value, $row_product_id );
							break;
						default:
							if ( $field !== '' ) {
								$clean_row[ $field ] = self::clean( $value );
							}
					}
				}

				$clean[ $key ] = $clean_row;
			}

			return $clean;
		}

		public static function clean( $var ) {
			if ( is_array( $var ) ) {
				return array_map( [ __CLASS__, 'clean' ], $var );
			} else {
				return is_scalar( $var ) ? sanitize_text_field( $var ) : $var;
			}
		}

		public static function minify_items( $items ) {
			$minify_items = [];

			foreach ( $items as $item ) {
				if ( ! empty( $item['id'] ) ) {
					if ( empty( $minify_items ) ) {
						$minify_items[] = $item;
					} else {
						$has_item = false;

						foreach ( $minify_items as $key => $minify_item ) {
							if ( ( $minify_item['id'] === $item['id'] ) && ( $minify_item['attrs'] === $item['attrs'] ) ) {
								$minify_items[ $key ]['qty'] += $item['qty'];
								$has_item                    = true;
								break;
							}
						}

						if ( ! $has_item ) {
							$minify_items[] = $item;
						}
					}
				}
			}

			return apply_filters( 'woosb_minify_items', $minify_items, $items );
		}

		public static function get_settings() {
			return apply_filters( 'woosb_get_settings', self::$settings );
		}

		public static function get_setting( $name, $default = false ) {
			if ( ! empty( self::$settings ) && isset( self::$settings[ $name ] ) ) {
				$setting = self::$settings[ $name ];
			} else {
				$setting = get_option( 'woosb_' . $name, $default );
			}

			return apply_filters( 'woosb_get_setting', $setting, $name, $default );
		}

		public static function localization( $key = '', $default = '' ) {
			$str = '';

			if ( ! empty( $key ) && ! empty( self::$localization[ $key ] ) ) {
				$str = self::$localization[ $key ];
			} elseif ( ! empty( $default ) ) {
				$str = $default;
			}

			return apply_filters( 'woosb_localization_' . $key, $str );
		}

		public static function generate_key() {
			$key         = '';
			$key_str     = apply_filters( 'woosb_key_characters', 'abcdefghijklmnopqrstuvwxyz0123456789' );
			$key_str_len = strlen( $key_str );

			for ( $i = 0; $i < apply_filters( 'woosb_key_length', 4 ); $i ++ ) {
				$key .= $key_str[ random_int( 0, $key_str_len - 1 ) ];
			}

			if ( is_numeric( $key ) ) {
				$key = self::generate_key();
			}

			return apply_filters( 'woosb_generate_key', $key );
		}

		/**
		 * Get the stable bundle_id of a cart item (parent or child).
		 * It does not depend on cart item keys, which can change (e.g. WPML/WCML re-keying).
		 *
		 * @param array $cart_item Cart item data.
		 *
		 * @return string
		 */
		public static function get_bundle_id( $cart_item ): string {
			if ( ! is_array( $cart_item ) ) {
				return '';
			}

			if ( ! empty( $cart_item['woosb_bundle']['bundle_id'] ) ) {
				return (string) $cart_item['woosb_bundle']['bundle_id'];
			}

			if ( ! empty( $cart_item['woosb_group_key'] ) ) {
				return 'woosb_' . $cart_item['woosb_group_key'];
			}

			return '';
		}

		/**
		 * Check whether a cart item is a bundle parent.
		 *
		 * @param array $cart_item Cart item data.
		 *
		 * @return bool
		 */
		public static function is_bundle_parent( $cart_item ): bool {
			return is_array( $cart_item ) && ( ! empty( $cart_item['woosb_ids'] ) || ( ( $cart_item['woosb_bundle']['role'] ?? '' ) === 'parent' ) );
		}

		/**
		 * Check whether a cart item is a bundled (child) item.
		 *
		 * @param array $cart_item Cart item data.
		 *
		 * @return bool
		 */
		public static function is_bundle_child( $cart_item ): bool {
			return is_array( $cart_item ) && ! self::is_bundle_parent( $cart_item ) && ( ! empty( $cart_item['woosb_parent_key'] ) || ! empty( $cart_item['woosb_parent_id'] ) || ( ( $cart_item['woosb_bundle']['role'] ?? '' ) === 'child' ) );
		}

		/**
		 * Get cart item keys that belong to a bundle.
		 *
		 * @param array  $cart_contents Cart contents.
		 * @param string $bundle_id     Bundle ID.
		 * @param string $role          Optional role filter: 'parent' or 'child'.
		 *
		 * @return array
		 */
		public static function get_bundle_cart_keys( $cart_contents, $bundle_id, $role = '' ): array {
			$keys = [];

			if ( empty( $bundle_id ) || ! is_array( $cart_contents ) ) {
				return $keys;
			}

			foreach ( $cart_contents as $key => $item ) {
				if ( self::get_bundle_id( $item ) !== $bundle_id ) {
					continue;
				}

				if ( $role === 'parent' && ! self::is_bundle_parent( $item ) ) {
					continue;
				}

				if ( $role === 'child' && ! self::is_bundle_child( $item ) ) {
					continue;
				}

				$keys[] = $key;
			}

			return $keys;
		}

		/**
		 * Get the cart item key of the parent of a bundle.
		 *
		 * @param array  $cart_contents Cart contents.
		 * @param string $bundle_id     Bundle ID.
		 *
		 * @return string|null
		 */
		public static function get_bundle_parent_key( $cart_contents, $bundle_id ) {
			$keys = self::get_bundle_cart_keys( $cart_contents, $bundle_id, 'parent' );

			return $keys[0] ?? null;
		}

		public static function data_attributes( $attrs ) {
			$attrs_arr = [];

			foreach ( $attrs as $key => $attr ) {
				$attrs_arr[] = 'data-' . sanitize_title( str_replace( 'data-', '', $key ) ) . '="' . esc_attr( $attr ) . '"';
			}

			return implode( ' ', $attrs_arr );
		}

		/**
		 * Get the bundle_id (see get_bundle_id) saved in an order item.
		 *
		 * @param WC_Order_Item $order_item Order item.
		 *
		 * @return string
		 */
		public static function get_order_item_bundle_id( $order_item ): string {
			if ( ! is_a( $order_item, 'WC_Order_Item' ) ) {
				return '';
			}

			$bundle = $order_item->get_meta( '_woosb_bundle' );

			return is_array( $bundle ) ? self::get_bundle_id( [ 'woosb_bundle' => $bundle ] ) : '';
		}

		/**
		 * Get the name of a bundle to display next to its bundled products.
		 * When the bundle has been deleted from the catalogue, use the name saved in the order items.
		 *
		 * @param int|string $bundle_id Bundle product ID.
		 * @param mixed $item Cart item (array) or order item (WC_Order_Item).
		 *
		 * @return string
		 */
		public static function get_bundle_name( $bundle_id, $item = null ) {
			$name = get_the_title( $bundle_id );

			if ( $name !== '' ) {
				return $name;
			}

			if ( is_a( $item, 'WC_Order_Item_Product' ) && ( $order = $item->get_order() ) ) {
				// trace back the bundle from the order items (keys without the underscore are used by old versions)
				$candidates = [];
				$found_self = false;
				$bundle_key = self::get_order_item_bundle_id( $item );
				$child_ids  = array_filter( [ (int) $item->get_variation_id(), (int) $item->get_product_id() ] );

				foreach ( $order->get_items() as $_item_id => $_item ) {
					if ( (int) $_item_id === (int) $item->get_id() ) {
						$found_self = true;
					}

					if ( ! is_a( $_item, 'WC_Order_Item_Product' ) ) {
						continue;
					}

					$_ids = $_item->get_meta( '_woosb_ids' ) ?: $_item->get_meta( 'woosb_ids' );

					if ( empty( $_ids ) ) {
						continue;
					}

					// 1. the bundle_id saved in both the bundle and its bundled products, this is the most accurate way
					// (the same bundle product can be in the order more than once with different bundled products)
					if ( $bundle_key !== '' && self::get_order_item_bundle_id( $_item ) === $bundle_key ) {
						return (string) $_item->get_name();
					}

					$_contains = false;

					foreach ( (array) self::get_bundled( $_ids ) as $_bundled ) {
						if ( in_array( (int) ( $_bundled['id'] ?? 0 ), $child_ids, true ) ) {
							$_contains = true;
							break;
						}
					}

					$candidates[] = [
						'item'      => $_item,
						'same_id'   => (int) $_item->get_product_id() === (int) $bundle_id,
						'contains'  => $_contains,
						'preceding' => ! $found_self,
					];
				}

				// older orders without bundle_id: prefer the same bundle product which contains this bundled product,
				// then the bundle which contains it, then the same bundle product, then the nearest bundle before it
				$rules = [
					static function ( $c ) {
						return $c['same_id'] && $c['contains'];
					},
					static function ( $c ) {
						return $c['contains'];
					},
					static function ( $c ) {
						return $c['same_id'];
					},
					static function ( $c ) {
						return $c['preceding'];
					},
				];

				foreach ( $rules as $rule ) {
					$matched = array_values( array_filter( $candidates, $rule ) );

					if ( ! empty( $matched ) ) {
						// the nearest one before this bundled product when there are several, otherwise the first one
						$before = array_values( array_filter( $matched, static function ( $c ) {
							return $c['preceding'];
						} ) );
						$chosen = ! empty( $before ) ? end( $before ) : $matched[0];

						return (string) $chosen['item']->get_name();
					}
				}
			}

			return '';
		}

		/**
		 * Get the name of a bundled product to display in an order.
		 * When the product has been deleted from the catalogue, use the name saved in the order items.
		 *
		 * @param int|string $product_id Bundled product (or variation) ID.
		 * @param WC_Order_Item $order_item The bundle order item.
		 *
		 * @return string
		 */
		public static function get_order_bundled_item_name( $product_id, $order_item ) {
			$name = get_the_title( $product_id );

			if ( $name !== '' ) {
				return $name;
			}

			if ( is_a( $order_item, 'WC_Order_Item' ) && ( $order = $order_item->get_order() ) ) {
				foreach ( $order->get_items() as $_item ) {
					if ( ! is_a( $_item, 'WC_Order_Item_Product' ) || ! ( $_item->get_meta( '_woosb_parent_id' ) || $_item->get_meta( 'woosb_parent_id' ) ) ) {
						continue;
					}

					if ( (int) $_item->get_variation_id() === (int) $product_id || (int) $_item->get_product_id() === (int) $product_id ) {
						return (string) $_item->get_name();
					}
				}
			}

			return '#' . $product_id;
		}

		public static function get_bundled( $ids, $product = null ) {
			if ( empty( $ids ) ) {
				return apply_filters( 'woosb_get_bundled', [], $product );
			}

			// Use request cache
			$cache_key = is_array( $ids ) ? md5( serialize( $ids ) ) : $ids;
			if ( isset( self::$bundled_cache[ $cache_key ] ) ) {
				return apply_filters( 'woosb_get_bundled', self::$bundled_cache[ $cache_key ], $product );
			}

			$bundled    = [];
			$product_id = 0;

			// Use a null coalescing operator for cleaner product_id assignment
			if ( is_a( $product, 'WC_Product' ) ) {
				$product_id = $product->get_id();
			} elseif ( is_numeric( $product ) ) {
				$product_id = $product;
			}

			// Cache post meta values to reduce database calls
			$meta_cache = [
				'min'         => get_post_meta( $product_id, 'woosb_limit_each_min', true ),
				'min_default' => get_post_meta( $product_id, 'woosb_limit_each_min_default', true ) === 'on',
				'max'         => get_post_meta( $product_id, 'woosb_limit_each_max', true )
			];

			$use_sku = apply_filters( 'woosb_use_sku', false );

			if ( is_array( $ids ) ) {
				// Process array format
				foreach ( $ids as $key => $item ) {
					$item = array_merge( [
						'id'    => 0,
						'sku'   => '',
						'qty'   => 0,
						'attrs' => []
					], $item );

					if ( $use_sku && ! empty( $item['sku'] ) ) {
						$new_id = self::get_product_id_from_sku( $item['sku'] );

						if ( $new_id ) {
							$item['id'] = $new_id;
						}
					}

					$item['attrs'] = self::clean_ids_attrs( $item['attrs'], (int) $item['id'] );

					if ( ! isset( $item['min'] ) ) {
						$item['min'] = $meta_cache['min'];

						if ( $meta_cache['min_default'] ) {
							$item['min'] = (float) $item['qty'];
						}

						$item['max'] = $meta_cache['max'];
					}

					$bundled[ is_numeric( $key ) ? self::generate_key() : $key ] = $item;
				}
			} else {
				// Process string format
				$items = array_filter( explode( ',', $ids ) );

				foreach ( $items as $item ) {
					$data = explode( '/', $item );
					$id   = rawurldecode( $data[0] ?? 0 );

					// Determine key and quantity
					if ( isset( $data[1] ) ) {
						if ( is_numeric( $data[1] ) && ! isset( $data[2] ) ) {
							$key = self::generate_key();
							$qty = (float) $data[1];
						} else {
							$key = $data[1];
							$qty = (float) ( $data[2] ?? 1 );
						}
					} else {
						$key = self::generate_key();
						$qty = 1;
					}

					// Handle SKU or ID
					if ( ! is_numeric( $id ) ) {
						$sku = $id;
						$id  = wc_get_product_id_by_sku( ltrim( $id, 'sku-' ) );
					} else {
						$item_product = wc_get_product( $id );
						$sku          = $item_product ? $item_product->get_sku() : '';
					}

					if ( $id ) {
						$bundled[ $key ] = [
							'id'  => $id,
							'sku' => $sku,
							'qty' => $qty
						];
					}
				}
			}

			self::$bundled_cache[ $cache_key ] = $bundled;

			return apply_filters( 'woosb_get_bundled', $bundled, $product );
		}

		public static function get_bundles( $product_id, $per_page = 500, $offset = 0, $context = 'view' ) {
			// Use request cache
			if ( isset( self::$bundles_cache[ $product_id ] ) ) {
				return apply_filters( 'woosb_get_bundles', self::$bundles_cache[ $product_id ], $product_id );
			}

			$bundles = [];
			$sku     = get_post_meta( $product_id, '_sku', true );

			// Prepare search patterns at once
			$search_patterns = [];

			// Add product ID patterns
			$id_str            = $product_id . '/';
			$search_patterns[] = [
				'key'     => 'woosb_ids',
				'value'   => '"' . $product_id . '"',
				'compare' => 'LIKE'
			];
			$search_patterns[] = [
				'key'     => 'woosb_ids',
				'value'   => ',' . $id_str,
				'compare' => 'LIKE'
			];
			$search_patterns[] = [
				'key'     => 'woosb_ids',
				'value'   => '^' . $id_str,
				'compare' => 'REGEXP'
			];

			// Add SKU patterns if valid
			if ( ! empty( $sku ) && ! is_numeric( $sku ) ) {
				$sku_str = $sku . '/';
			} else {
				$sku     = 'woosb';
				$sku_str = 'woosb/';
			}

			$search_patterns[] = [
				'key'     => 'woosb_ids',
				'value'   => '"' . $sku . '"',
				'compare' => 'LIKE'
			];
			$search_patterns[] = [
				'key'     => 'woosb_ids',
				'value'   => ',' . $sku_str,
				'compare' => 'LIKE'
			];
			$search_patterns[] = [
				'key'     => 'woosb_ids',
				'value'   => '^' . $sku_str,
				'compare' => 'REGEXP'
			];

			// Build query args
			$query_args = [
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'posts_per_page'         => $per_page,
				'offset'                 => $offset,
				'no_found_rows'          => true, // Skip counting total rows when pagination is not needed
				'update_post_meta_cache' => false, // Skip loading post-meta data we don't need
				'update_post_term_cache' => false, // Skip loading term data we don't need
				'tax_query'              => [
					[
						'taxonomy' => 'product_type',
						'field'    => 'slug',
						'terms'    => [ 'woosb' ],
						'operator' => 'IN',
					]
				],
				'meta_query'             => array_merge(
					[ 'relation' => 'OR' ],
					$search_patterns
				)
			];

			$query = new WP_Query( $query_args );

			if ( $query->have_posts() ) {
				while ( $query->have_posts() ) {
					$query->the_post();
					$_product = wc_get_product( get_the_ID() );

					if ( ! $_product || ( ( $context !== 'edit' ) &&
					                      ! apply_filters( 'woosb_bundles_visible', $_product->is_visible(), $_product ) ) ) {
						continue;
					}

					$bundles[] = $_product;
				}

				wp_reset_postdata(); // Use wp_reset_postdata() instead of wp_reset_query()
			}

			self::$bundles_cache[ $product_id ] = $bundles;

			return apply_filters( 'woosb_get_bundles', $bundles, $product_id );
		}
	}

	function WPCleverWoosb_Helper() {
		return WPCleverWoosb_Helper::instance();
	}
}