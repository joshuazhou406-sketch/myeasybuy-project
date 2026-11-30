<?php
/**
 * OneBound item_get API client (Taobao / JD / Weidian).
 *
 * @package Product_Purchase_Workflow
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class PPW_Item_Get {

	const META_KEY    = '_ppw_jd_num_iid';
	const META_KEY_TB = '_ppw_tb_num_iid';
	const META_KEY_WD = '_ppw_wd_num_iid';

	/**
	 * Fetch product detail by num_iid.
	 *
	 * @param string               $num_iid   Product ID.
	 * @param array<string, mixed> $fallback  Optional search-card snapshot.
	 * @param string               $platform  taobao|jd|weidian.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function fetch( string $num_iid, array $fallback = array(), string $platform = PPW_Platform::TAOBAO ) {
		$platform = PPW_Platform::normalize( $platform );
		$num_iid  = preg_replace( '/\D/', '', $num_iid );
		if ( '' === $num_iid ) {
			return new WP_Error( 'ppw_invalid_item_id', __( '无效的商品 ID。', 'product-purchase-workflow' ) );
		}

		$creds = PPW_Platform::item_get_credentials( $platform );
		if ( '' === $creds['key'] || '' === $creds['secret'] ) {
			return new WP_Error(
				'ppw_missing_item_get_credentials',
				sprintf(
					/* translators: %s: platform label */
					__( '请先在后台配置 %s item_get 的 API Key 和 Secret。', 'product-purchase-workflow' ),
					PPW_Platform::label( $platform )
				)
			);
		}

		$cache_key = 'ppw_item_v3_' . md5( $platform . '|' . $num_iid );
		$cached    = get_transient( $cache_key );

		if ( false !== $cached && is_array( $cached ) ) {
			return self::finalize_item( $cached, $platform, $cache_key );
		}

		// Taobao Global listings (region=GLOBAL) fail OneBound item_get with format_check=fail.
		$world_tried = false;
		if ( PPW_Platform::TAOBAO === $platform && ! empty( $fallback['global'] ) ) {
			$world_tried = true;
			$world       = self::fetch_from_world_page( $num_iid );
			if ( null !== $world ) {
				PPW_Logger::info( "[PPW_Item_Get] using world.taobao.com page for {$num_iid}." );
				return self::finalize_item( $world, $platform, $cache_key );
			}
		}

		$params        = self::build_request_params( $creds['key'], $creds['secret'], $num_iid, $platform );
		$servers       = PPW_Platform::item_get_servers( $creds['url'], $platform );
		$last_error    = null;
		$denied_path   = '';
		$unreadable    = false;
		$server_count  = count( $servers );

		for ( $i = 0; $i < $server_count; $i++ ) {
			$server_base = $servers[ $i ];
			$path        = untrailingslashit( (string) ( wp_parse_url( $server_base, PHP_URL_PATH ) ?: '' ) );
			if ( '' !== $denied_path && $path === $denied_path ) {
				continue;
			}

			$url      = rtrim( $server_base, '/' ) . '/?' . http_build_query( $params );
			$response = self::request_api( $url );

			if ( is_wp_error( $response ) ) {
				$last_error = $response;
				PPW_Logger::warning( '[PPW_Item_Get] Request failed on ' . $server_base . ': ' . $response->get_error_message() );
				continue;
			}

			$error = self::parse_api_error( $response );
			if ( is_wp_error( $error ) ) {
				$last_error = $error;
				PPW_Logger::warning( '[PPW_Item_Get] API error on ' . $server_base . ': ' . $error->get_error_message() );
				$code = (string) ( $response['error_code'] ?? '' );
				// 4005 means this API is not enabled; other hosts of the same endpoint will fail the same way.
				if ( '4005' === $code && '' !== $path ) {
					$denied_path = $path;
				}
				$raw_item = $response['item'] ?? null;
				if ( is_array( $raw_item ) && 'fail' === (string) ( $raw_item['format_check'] ?? '' ) ) {
					$unreadable = true;
					break;
				}
				continue;
			}

			$item = $response['item'] ?? null;
			if ( empty( $item ) || ! is_array( $item ) ) {
				$last_error = new WP_Error( 'ppw_item_get_empty', __( '未获取到商品详情。', 'product-purchase-workflow' ) );
				continue;
			}

			$normalized = self::normalize_item( $item, $num_iid, $platform );

			return self::finalize_item( $normalized, $platform, $cache_key );
		}

		$fallback_item = self::resolve_fallback_item( $num_iid, $fallback, $platform );
		if ( null !== $fallback_item ) {
			PPW_Logger::info( "[PPW_Item_Get] item_get unavailable for {$platform}:{$num_iid}, using search snapshot fallback." );
			return self::finalize_item( $fallback_item, $platform, '' );
		}

		if ( PPW_Platform::TAOBAO === $platform && $unreadable && ! $world_tried ) {
			$world = self::fetch_from_world_page( $num_iid );
			if ( null !== $world ) {
				PPW_Logger::info( "[PPW_Item_Get] item_get unreadable for {$num_iid}, using world.taobao.com page." );
				return self::finalize_item( $world, $platform, $cache_key );
			}
		}

		if ( $last_error instanceof WP_Error ) {
			$message = $last_error->get_error_message();
			return new WP_Error(
				$last_error->get_error_code(),
				$message . ' ' . __( '已尝试多个 OneBound 节点；可使用搜索列表数据上架，请刷新页面后重试。', 'product-purchase-workflow' )
			);
		}

		return new WP_Error( 'ppw_item_get_failed', __( '无法获取商品详情。', 'product-purchase-workflow' ) );
	}

	/**
	 * Cache a search-result snapshot for later item_get fallback.
	 *
	 * @param array<string, mixed> $product Normalized search product.
	 */
	public static function cache_search_snapshot( array $product ): void {
		$item_id  = preg_replace( '/\D/', '', (string) ( $product['item_id'] ?? '' ) );
		$platform = PPW_Platform::normalize( (string) ( $product['platform'] ?? PPW_Platform::TAOBAO ) );
		if ( '' === $item_id ) {
			return;
		}

		set_transient( self::search_snapshot_key( $item_id, $platform ), $product, DAY_IN_SECONDS );
	}

	/**
	 * @return array<string, string>
	 */
	private static function build_request_params( string $api_key, string $secret, string $num_iid, string $platform = PPW_Platform::JD ): array {
		$params = array(
			'key'         => $api_key,
			'secret'      => $secret,
			'num_iid'     => $num_iid,
			'cache'       => 'no',
			'lang'        => 'zh-CN',
			'result_type' => 'json',
		);

		if ( PPW_Platform::JD === PPW_Platform::normalize( $platform ) ) {
			$params['domain_type'] = 'jd';
			$params['watermark']   = '1';
		}

		return $params;
	}

	/**
	 * @deprecated Use PPW_Platform::item_get_servers().
	 * @return array<int, string>
	 */
	private static function get_api_servers( string $configured_url ): array {
		return PPW_Platform::item_get_servers( $configured_url, PPW_Platform::JD );
	}

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	private static function request_api( string $url, int $timeout = 25 ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => $timeout,
				'sslverify' => true,
				'headers'   => array(
					'Accept'     => 'application/json',
					'Connection' => 'close',
					'User-Agent' => 'MyEasyBuy-ProductPurchaseWorkflow/' . PPW_VERSION,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( $code >= 400 ) {
			return new WP_Error(
				'ppw_item_get_http',
				sprintf( __( '商品详情请求失败，HTTP %d', 'product-purchase-workflow' ), $code )
			);
		}

		try {
			$data = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
		} catch ( Throwable $e ) {
			return new WP_Error( 'ppw_item_get_json', $e->getMessage() );
		}

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'ppw_item_get_json', __( '商品详情响应格式无效。', 'product-purchase-workflow' ) );
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $fallback Client-provided snapshot.
	 * @return array<string, mixed>|null
	 */
	private static function resolve_fallback_item( string $num_iid, array $fallback, string $platform = PPW_Platform::JD ): ?array {
		if ( ! empty( $fallback['title'] ) && ! empty( $fallback['price_rmb'] ) ) {
			return self::normalize_from_search_snapshot( $fallback, $num_iid, $platform );
		}

		$cached = get_transient( self::search_snapshot_key( $num_iid, $platform ) );
		if ( is_array( $cached ) && ! empty( $cached['title'] ) ) {
			return self::normalize_from_search_snapshot( $cached, $num_iid, $platform );
		}

		return null;
	}

	/**
	 * Build item_get-shaped payload from item_search snapshot.
	 *
	 * @param array<string, mixed> $snapshot Search product row.
	 * @param string               $num_iid  Product ID.
	 * @return array<string, mixed>
	 */
	private static function normalize_from_search_snapshot( array $snapshot, string $num_iid, string $platform = PPW_Platform::TAOBAO ): array {
		$platform   = PPW_Platform::normalize( (string) ( $snapshot['platform'] ?? $platform ) );
		$pricing    = new PPW_Pricing_Agent();
		$price_rmb  = (float) ( $snapshot['price_rmb'] ?? 0 );
		$image      = self::normalize_image_url( (string) ( $snapshot['image'] ?? ( $snapshot['pic_url'] ?? '' ) ) );
		$detail_url = (string) ( $snapshot['url'] ?? ( $snapshot['detail_url'] ?? '' ) );

		if ( '' === $detail_url ) {
			$detail_url = PPW_Platform::default_item_url( $platform, $num_iid );
		}

		return array(
			'num_iid'              => $num_iid,
			'title'                => (string) ( $snapshot['title'] ?? '' ),
			'desc_short'           => (string) ( $snapshot['title'] ?? '' ),
			'desc'                 => '',
			'price_rmb'            => $price_rmb,
			'price_cad'            => $pricing->calculate_cad_price( $price_rmb ),
			'orginal_price'        => $price_rmb,
			'pic_url'              => $image,
			'images'               => $image ? array( $image ) : array(),
			'desc_images'          => array(),
			'detail_url'           => $detail_url,
			'shop'                 => (string) ( $snapshot['shop'] ?? '' ),
			'stock'                => 0,
			'props_list'           => array(),
			'skus'                 => array(),
			'platform'             => $platform,
			'from_search_fallback' => true,
		);
	}

	public static function search_snapshot_key( string $num_iid, string $platform = PPW_Platform::TAOBAO ): string {
		$platform = PPW_Platform::normalize( $platform );
		return 'ppw_search_item_' . $platform . '_' . md5( $num_iid );
	}

	/**
	 * @param array<string, mixed> $item Raw item.
	 * @param string               $num_iid Requested ID.
	 * @return array<string, mixed>
	 */
	private static function normalize_item( array $item, string $num_iid, string $platform = PPW_Platform::TAOBAO ): array {
		$platform = PPW_Platform::normalize( $platform );
		$pricing   = new PPW_Pricing_Agent();
		$price_rmb = self::extract_price( $item );
		$price_cad = $pricing->calculate_cad_price( $price_rmb );

		$images = array();
		$main   = self::normalize_image_url( (string) ( $item['pic_url'] ?? ( $item['sku_pic'] ?? '' ) ) );
		if ( $main ) {
			$images[] = $main;
		}

		if ( ! empty( $item['item_imgs'] ) && is_array( $item['item_imgs'] ) ) {
			foreach ( $item['item_imgs'] as $img ) {
				$url = is_array( $img ) ? ( $img['url'] ?? '' ) : (string) $img;
				$url = self::normalize_image_url( $url );
				if ( $url && ! in_array( $url, $images, true ) ) {
					$images[] = $url;
				}
			}
		}

		$desc_images = array();
		if ( ! empty( $item['desc_img'] ) && is_array( $item['desc_img'] ) ) {
			foreach ( $item['desc_img'] as $img ) {
				$url = is_array( $img ) ? ( $img['url'] ?? '' ) : (string) $img;
				$url = self::normalize_image_url( $url );
				if ( $url ) {
					$desc_images[] = $url;
				}
			}
		}

		$shop = '';
		if ( ! empty( $item['seller_info'] ) && is_array( $item['seller_info'] ) ) {
			$shop = (string) ( $item['seller_info']['shop_name'] ?? ( $item['seller_info']['nick'] ?? '' ) );
		}
		if ( '' === $shop ) {
			$shop = (string) ( $item['nick'] ?? '' );
		}

		$detail_url = (string) ( $item['detail_url'] ?? '' );
		if ( '' === $detail_url ) {
			$detail_url = PPW_Platform::default_item_url( $platform, $num_iid );
		}

		$skus       = self::normalize_skus( $item['skus'] ?? null );
		$attributes = self::build_attributes_from_item( $item, $skus );
		$embedded   = '';
		if ( ! empty( $item['video'] ) ) {
			$embedded = self::extract_video_url(
				is_array( $item['video'] ) ? array( 'video' => $item['video'] ) : array( 'video' => (string) $item['video'] )
			);
		}

		return array(
			'num_iid'              => (string) ( $item['num_iid'] ?? $num_iid ),
			'title'                => (string) ( $item['title'] ?? '' ),
			'desc_short'           => (string) ( $item['desc_short'] ?? '' ),
			'desc'                 => (string) ( $item['desc'] ?? '' ),
			'price_rmb'            => $price_rmb,
			'price_cad'            => $price_cad,
			'orginal_price'        => (float) ( $item['orginal_price'] ?? 0 ),
			'pic_url'              => $main,
			'images'               => $images,
			'desc_images'          => $desc_images,
			'detail_url'           => $detail_url,
			'shop'                 => $shop,
			'stock'                => (int) ( $item['num'] ?? 0 ),
			'props_list'           => is_array( $item['props_list'] ?? null ) ? $item['props_list'] : array(),
			'props_name'           => (string) ( $item['props_name'] ?? '' ),
			'attributes'           => $attributes,
			'skus'                 => $skus,
			'platform'             => $platform,
			'from_search_fallback' => false,
			'embedded_video_url'   => $embedded,
		);
	}

	/**
	 * @param mixed $skus Raw skus node.
	 * @return array<int, array<string, mixed>>
	 */
	private static function normalize_skus( $skus ): array {
		if ( empty( $skus ) || ! is_array( $skus ) ) {
			return array();
		}

		$list = $skus['sku'] ?? $skus;
		if ( isset( $list['sku_id'] ) || isset( $list['properties_name'] ) ) {
			$list = array( $list );
		}

		$result = array();
		foreach ( $list as $sku ) {
			if ( ! is_array( $sku ) ) {
				continue;
			}

			$properties_name = (string) ( $sku['properties_name'] ?? '' );
			$attributes      = self::parse_properties_name( $properties_name );

			// Fallback: properties may be "0:3;1:0" without names.
			if ( empty( $attributes ) && ! empty( $sku['properties'] ) ) {
				$attributes = array(
					__( '规格', 'product-purchase-workflow' ) => (string) $sku['properties'],
				);
			}

			$result[] = array(
				'sku_id'          => (string) ( $sku['sku_id'] ?? '' ),
				'properties'      => (string) ( $sku['properties'] ?? '' ),
				'properties_name' => $properties_name,
				'attributes'      => $attributes,
				'price'           => (float) preg_replace( '/[^\d.]/', '', (string) ( $sku['price'] ?? 0 ) ),
				'orginal_price'   => (float) preg_replace( '/[^\d.]/', '', (string) ( $sku['orginal_price'] ?? 0 ) ),
				'quantity'        => (int) ( $sku['quantity'] ?? 0 ),
				'sku_url'         => (string) ( $sku['sku_url'] ?? '' ),
			);
		}

		return $result;
	}

	/**
	 * Parse JD properties_name like "0:3:尺码:XL;1:0:颜色:花色".
	 *
	 * @return array<string, string> Attribute name => value.
	 */
	public static function parse_properties_name( string $properties_name ): array {
		$properties_name = trim( $properties_name );
		if ( '' === $properties_name ) {
			return array();
		}

		$attributes = array();
		$segments   = array_filter( array_map( 'trim', explode( ';', $properties_name ) ) );

		foreach ( $segments as $segment ) {
			$parts = explode( ':', $segment );
			if ( count( $parts ) >= 4 ) {
				// Format: attr_id:value_id:attr_name:value_name...
				$attr_name  = trim( (string) $parts[2] );
				$value_name = trim( implode( ':', array_slice( $parts, 3 ) ) );
				if ( '' !== $attr_name && '' !== $value_name ) {
					$attributes[ $attr_name ] = $value_name;
				}
				continue;
			}

			if ( 2 === count( $parts ) ) {
				// Format from props_list value: "尺码:XL".
				$attr_name  = trim( (string) $parts[0] );
				$value_name = trim( (string) $parts[1] );
				if ( '' !== $attr_name && '' !== $value_name ) {
					$attributes[ $attr_name ] = $value_name;
				}
			}
		}

		return $attributes;
	}

	/**
	 * Build WooCommerce-ready attribute map from props_list / props_name / skus.
	 *
	 * @param array<string, mixed>             $item Raw API item.
	 * @param array<int, array<string, mixed>> $skus Normalized SKUs.
	 * @return array<string, array<int, string>> Attribute name => unique values.
	 */
	private static function build_attributes_from_item( array $item, array $skus ): array {
		$attributes = array();

		// Prefer SKU attributes (customer-selectable options).
		foreach ( $skus as $sku ) {
			if ( empty( $sku['attributes'] ) || ! is_array( $sku['attributes'] ) ) {
				continue;
			}
			foreach ( $sku['attributes'] as $name => $value ) {
				$name  = (string) $name;
				$value = (string) $value;
				if ( '' === $name || '' === $value ) {
					continue;
				}
				if ( ! isset( $attributes[ $name ] ) ) {
					$attributes[ $name ] = array();
				}
				if ( ! in_array( $value, $attributes[ $name ], true ) ) {
					$attributes[ $name ][] = $value;
				}
			}
		}

		if ( ! empty( $attributes ) ) {
			return $attributes;
		}

		// Fallback: props_name "0:0:尺码:S;0:1:尺码:M;1:0:颜色:花色".
		$props_name = (string) ( $item['props_name'] ?? '' );
		if ( '' !== $props_name ) {
			foreach ( array_filter( array_map( 'trim', explode( ';', $props_name ) ) ) as $segment ) {
				$parts = explode( ':', $segment );
				if ( count( $parts ) < 4 ) {
					continue;
				}
				$name  = trim( (string) $parts[2] );
				$value = trim( implode( ':', array_slice( $parts, 3 ) ) );
				if ( '' === $name || '' === $value ) {
					continue;
				}
				if ( ! isset( $attributes[ $name ] ) ) {
					$attributes[ $name ] = array();
				}
				if ( ! in_array( $value, $attributes[ $name ], true ) ) {
					$attributes[ $name ][] = $value;
				}
			}
		}

		if ( ! empty( $attributes ) ) {
			return $attributes;
		}

		// Last fallback: props_list {"0:0":"尺码:S","1:0":"颜色:花色"}.
		if ( ! empty( $item['props_list'] ) && is_array( $item['props_list'] ) ) {
			foreach ( $item['props_list'] as $value ) {
				$parsed = self::parse_properties_name( (string) $value );
				foreach ( $parsed as $name => $option ) {
					if ( ! isset( $attributes[ $name ] ) ) {
						$attributes[ $name ] = array();
					}
					if ( ! in_array( $option, $attributes[ $name ], true ) ) {
						$attributes[ $name ][] = $option;
					}
				}
			}
		}

		return $attributes;
	}

	/**
	 * @param array<string, mixed> $item Item data.
	 */
	private static function extract_price( array $item ): float {
		$candidates = array(
			$item['price'] ?? null,
			$item['orginal_price'] ?? null,
			$item['total_price'] ?? null,
		);

		foreach ( $candidates as $candidate ) {
			if ( null === $candidate || '' === $candidate ) {
				continue;
			}
			$price = (float) preg_replace( '/[^\d.]/', '', (string) $candidate );
			if ( $price > 0 ) {
				return $price;
			}
		}

		return 0.0;
	}

	private static function normalize_image_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		if ( str_starts_with( $url, '//' ) ) {
			return 'https:' . $url;
		}
		return $url;
	}

	/**
	 * Taobao Global SEO page. OneBound item_get returns format_check=fail for these IDs.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function fetch_from_world_page( string $num_iid ): ?array {
		$url      = 'https://world.taobao.com/item/' . rawurlencode( $num_iid ) . '.htm';
		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => 20,
				'sslverify' => true,
				'headers'   => array(
					'Accept'          => 'text/html,application/xhtml+xml',
					'Accept-Language' => 'zh-CN,zh;q=0.9,en;q=0.8',
					'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			PPW_Logger::warning( '[PPW_Item_Get] world.taobao.com request failed: ' . $response->get_error_message() );
			return null;
		}

		if ( (int) wp_remote_retrieve_response_code( $response ) >= 400 ) {
			return null;
		}

		return self::parse_world_html( (string) wp_remote_retrieve_body( $response ), $num_iid, $url );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function parse_world_html( string $html, string $num_iid, string $page_url ): ?array {
		$normal = null;
		$marker = 'var b = ';
		$start  = strpos( $html, $marker );
		$end    = false !== $start ? strpos( $html, '};for (var k in a)', $start ) : false;
		if ( false !== $start && false !== $end ) {
			$json_start = $start + strlen( $marker );
			$json       = substr( $html, $json_start, $end - $json_start + 1 );
			$data       = json_decode( $json, true );
			if ( is_array( $data ) ) {
				$candidate = $data['loaderData']['pdp-pc']['data']['httpData']['normalItemResponse'] ?? null;
				if ( is_array( $candidate ) ) {
					$normal = $candidate;
				}
			}
		}

		$title  = '';
		$price  = 0.0;
		$images = array();
		$shop   = '';
		$desc   = '';
		$props  = array();

		if ( is_array( $normal ) && ! empty( $normal['itemExist'] ) && is_array( $normal['item'] ?? null ) ) {
			$item  = $normal['item'];
			$title = trim( (string) ( $item['title'] ?? '' ) );
			$price = (float) ( $normal['itemPrice']['promotionPrice'] ?? ( $normal['itemPrice']['originalPrice'] ?? 0 ) );
			foreach ( (array) ( $item['images'] ?? array() ) as $image ) {
				$image = self::normalize_image_url( (string) $image );
				if ( $image && ! in_array( $image, $images, true ) ) {
					$images[] = $image;
				}
			}
			if ( is_array( $normal['seller'] ?? null ) ) {
				$shop = trim( (string) ( $normal['seller']['shopName'] ?? '' ) );
			}
			$location = trim( (string) ( $item['location'] ?? '' ) );
			if ( '' !== $location ) {
				$props['发货地'] = $location;
			}
		}

		if ( '' === $title && preg_match( '/property="og:title"\s+content="([^"]+)"/i', $html, $m ) ) {
			$title = trim( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
			$title = preg_replace( '/\s*-\s*淘[宝寶]Taobao.*$/u', '', $title ) ?: $title;
		}
		if ( $price <= 0 && preg_match( '/class="text-basic currency">\s*([0-9]+(?:\.[0-9]+)?)\s*</', $html, $m ) ) {
			$price = (float) $m[1];
		}
		if ( empty( $images ) && preg_match( '/property="og:image"\s+content="([^"]+)"/i', $html, $m ) ) {
			$image = self::normalize_image_url( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
			if ( $image ) {
				$images[] = $image;
			}
		}
		if ( '' === $desc && preg_match( '/name="description"\s+content="([^"]+)"/i', $html, $m ) ) {
			$desc = trim( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
		}
		if ( '' === $shop && preg_match( '/class="view-basic title">([^<]{2,80})<\/div>/', $html, $m ) ) {
			$shop = trim( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
		}

		$title = trim( $title );
		if ( '' === $title || $price <= 0 ) {
			return null;
		}

		$pricing = new PPW_Pricing_Agent();

		return array(
			'num_iid'              => $num_iid,
			'title'                => $title,
			'desc_short'           => '' !== $desc ? $desc : $title,
			'desc'                 => $desc,
			'price_rmb'            => $price,
			'price_cad'            => $pricing->calculate_cad_price( $price ),
			'orginal_price'        => $price,
			'pic_url'              => $images[0] ?? '',
			'images'               => $images,
			'desc_images'          => array(),
			'detail_url'           => $page_url,
			'shop'                 => $shop,
			'stock'                => 0,
			'props_list'           => $props,
			'props_name'           => '',
			'attributes'           => array(),
			'skus'                 => array(),
			'platform'             => PPW_Platform::TAOBAO,
			'from_search_fallback' => false,
			'from_world_page'      => true,
		);
	}

	/**
	 * @param array<string, mixed> $data API response.
	 * @return true|WP_Error
	 */
	private static function parse_api_error( array $data ) {
		if ( ! empty( $data['error_code'] ) && '0000' === (string) $data['error_code'] ) {
			return true;
		}

		if ( ! empty( $data['error'] ) ) {
			$message = (string) $data['error'];
			if ( ! empty( $data['reason'] ) ) {
				$message = (string) $data['reason'];
			}
			if ( ! empty( $data['error_code'] ) ) {
				$message .= ' (code: ' . $data['error_code'] . ')';
			}
			return new WP_Error( 'ppw_onebound_error', $message );
		}

		if ( isset( $data['success'] ) && ( 0 === (int) $data['success'] || '0' === $data['success'] ) ) {
			return new WP_Error(
				'ppw_onebound_error',
				(string) ( $data['reason'] ?? __( 'OneBound API 请求失败。', 'product-purchase-workflow' ) )
			);
		}

		return true;
	}

	/**
	 * Attach item_get_video (same key/secret as item_get) and cache the detail payload.
	 *
	 * @param array<string, mixed> $item Item payload.
	 * @return array<string, mixed>
	 */
	private static function finalize_item( array $item, string $platform, string $cache_key ): array {
		$already = ! empty( $item['video_fetched'] );
		$item    = self::attach_video( $item, $platform );
		if ( '' !== $cache_key && ! $already ) {
			set_transient( $cache_key, $item, HOUR_IN_SECONDS );
		}
		return $item;
	}

	/**
	 * @param array<string, mixed> $item Item payload.
	 * @return array<string, mixed>
	 */
	private static function attach_video( array $item, string $platform ): array {
		if ( ! empty( $item['video_fetched'] ) ) {
			return $item;
		}

		$platform = PPW_Platform::normalize( (string) ( $item['platform'] ?? $platform ) );
		$num_iid  = preg_replace( '/\D/', '', (string) ( $item['num_iid'] ?? '' ) );
		$embedded = self::normalize_image_url( (string) ( $item['embedded_video_url'] ?? '' ) );

		$fetched = ( '' !== $num_iid ) ? self::fetch_video( $num_iid, $platform ) : array(
			'url'    => '',
			'cover'  => '',
			'failed' => true,
		);

		if ( ! empty( $fetched['failed'] ) ) {
			if ( '' !== $embedded ) {
				$item['video_url']   = $embedded;
				$item['video_cover'] = (string) ( $item['video_cover'] ?? ( $item['pic_url'] ?? '' ) );
			}
			return $item;
		}

		unset( $item['embedded_video_url'] );

		$url   = '' !== (string) ( $fetched['url'] ?? '' ) ? (string) $fetched['url'] : $embedded;
		$cover = '' !== (string) ( $fetched['cover'] ?? '' ) ? (string) $fetched['cover'] : (string) ( $item['pic_url'] ?? '' );

		$item['video_url']     = $url;
		$item['video_cover']   = $cover;
		$item['video_fetched'] = true;

		return $item;
	}

	/**
	 * OneBound item_get_video. Falls back to the documented item_video alias when the name is not enabled.
	 * JD needs a second call: num_iid returns video_id, then video_id returns the play URL.
	 *
	 * @return array{url: string, cover: string, failed: bool}
	 */
	private static function fetch_video( string $num_iid, string $platform ): array {
		$empty = array(
			'url'    => '',
			'cover'  => '',
			'failed' => false,
		);

		$creds = PPW_Platform::item_get_credentials( $platform );
		if ( '' === $creds['key'] || '' === $creds['secret'] ) {
			$empty['failed'] = true;
			return $empty;
		}

		$cache_key = 'ppw_item_video_v1_' . md5( $platform . '|' . $num_iid );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && array_key_exists( 'url', $cached ) ) {
			return array(
				'url'    => (string) ( $cached['url'] ?? '' ),
				'cover'  => (string) ( $cached['cover'] ?? '' ),
				'failed' => ! empty( $cached['failed'] ),
			);
		}

		$result = $empty;

		foreach ( array( 'item_get_video', 'item_video' ) as $api_name ) {
			$call = self::call_video_api( $creds, $num_iid, $platform, $api_name, '' );
			if ( ! empty( $call['not_found'] ) ) {
				continue;
			}
			if ( ! empty( $call['failed'] ) ) {
				$result['failed'] = true;
				break;
			}

			$url      = (string) ( $call['url'] ?? '' );
			$cover    = (string) ( $call['cover'] ?? '' );
			$video_id = (string) ( $call['video_id'] ?? '' );

			if ( '' === $url && '' !== $video_id && PPW_Platform::JD === PPW_Platform::normalize( $platform ) ) {
				$second = self::call_video_api( $creds, $num_iid, $platform, $api_name, $video_id );
				if ( empty( $second['failed'] ) && empty( $second['not_found'] ) ) {
					if ( '' !== (string) ( $second['url'] ?? '' ) ) {
						$url = (string) $second['url'];
					}
					if ( '' !== (string) ( $second['cover'] ?? '' ) ) {
						$cover = (string) $second['cover'];
					}
				}
			}

			$result = array(
				'url'    => $url,
				'cover'  => $cover,
				'failed' => false,
			);
			PPW_Logger::info( '[PPW_Item_Get] ' . $api_name . " {$platform}:{$num_iid} video=" . ( '' !== $url ? 'yes' : 'no' ) );
			break;
		}

		set_transient( $cache_key, $result, ! empty( $result['failed'] ) ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );

		return $result;
	}

	/**
	 * @param array{key: string, secret: string, url: string} $creds Credentials.
	 * @return array{url: string, cover: string, video_id: string, not_found: bool, failed: bool}
	 */
	private static function call_video_api( array $creds, string $num_iid, string $platform, string $api_name, string $video_id ): array {
		$blank = array(
			'url'       => '',
			'cover'     => '',
			'video_id'  => '',
			'not_found' => false,
			'failed'    => true,
		);

		$params = array(
			'key'         => $creds['key'],
			'secret'      => $creds['secret'],
			'num_iid'     => $num_iid,
			'cache'       => 'no',
			'lang'        => 'zh-CN',
			'result_type' => 'json',
		);

		if ( PPW_Platform::JD === PPW_Platform::normalize( $platform ) ) {
			$params['domain_type'] = 'jd';
			$params['video_id']    = $video_id;
		}

		$last_error = '';
		foreach ( self::video_servers( $platform, $api_name ) as $server_base ) {
			$url      = rtrim( $server_base, '/' ) . '/?' . http_build_query( $params );
			$response = self::request_api( $url, 18 );
			if ( is_wp_error( $response ) ) {
				$last_error = $response->get_error_message();
				if ( false !== strpos( $last_error, 'HTTP 404' ) ) {
					$blank['not_found'] = true;
					$blank['failed']    = false;
					return $blank;
				}
				continue;
			}

			$code = (string) ( $response['error_code'] ?? '' );
			if ( in_array( $code, array( '4010', '4012', '4005', '4006' ), true ) ) {
				$blank['not_found'] = true;
				$blank['failed']    = false;
				return $blank;
			}
			if ( in_array( $code, array( '4000', '4001', '4002', '4017', '5000' ), true ) ) {
				$last_error = (string) ( $response['reason'] ?? $response['error'] ?? $code );
				continue;
			}

			$parsed             = self::parse_video_response( $response );
			$parsed['not_found'] = false;
			$parsed['failed']    = false;
			return $parsed;
		}

		if ( '' !== $last_error ) {
			PPW_Logger::warning( '[PPW_Item_Get] ' . $api_name . " failed for {$platform}:{$num_iid}: {$last_error}" );
		}

		return $blank;
	}

	/**
	 * @return array<int, string>
	 */
	private static function video_servers( string $platform, string $api_name ): array {
		$platform = PPW_Platform::normalize( $platform );
		$path     = $platform . '/' . $api_name;
		$servers  = array();
		foreach ( array( 'api-gw', 'api-1', 'api-2' ) as $host ) {
			$servers[] = "https://{$host}.onebound.cn/{$path}";
		}
		return $servers;
	}

	/**
	 * @param array<string, mixed> $data API payload.
	 * @return array{url: string, cover: string, video_id: string}
	 */
	private static function parse_video_response( array $data ): array {
		return array(
			'url'      => self::normalize_image_url( self::extract_video_url( $data ) ),
			'cover'    => self::extract_video_cover( $data ),
			'video_id' => self::extract_video_id( $data ),
		);
	}

	/**
	 * @param array<string, mixed> $data API payload.
	 */
	private static function extract_video_id( array $data ): string {
		$nodes = array( $data );
		if ( isset( $data['item'] ) && is_array( $data['item'] ) ) {
			$nodes[] = $data['item'];
		}

		foreach ( $nodes as $node ) {
			foreach ( array( 'video_id', 'videoId', 'mediaId', 'media_id' ) as $key ) {
				if ( ! isset( $node[ $key ] ) || is_array( $node[ $key ] ) ) {
					continue;
				}
				$id = trim( (string) $node[ $key ] );
				if ( '' !== $id && 'null' !== strtolower( $id ) && '0' !== $id ) {
					return $id;
				}
			}
		}

		return '';
	}

	/**
	 * @param array<string, mixed> $data API payload.
	 */
	private static function extract_video_cover( array $data ): string {
		$nodes = array();
		if ( isset( $data['item'] ) && is_array( $data['item'] ) ) {
			$nodes[] = $data['item'];
		}
		$nodes[] = $data;

		foreach ( $nodes as $node ) {
			$video = $node['video'] ?? null;
			if ( is_array( $video ) ) {
				foreach ( array( 'pic', 'pic_url', 'cover', 'cover_url', 'coverUrl', 'imageUrl' ) as $key ) {
					if ( ! empty( $video[ $key ] ) && is_string( $video[ $key ] ) ) {
						return self::normalize_image_url( $video[ $key ] );
					}
				}
			}
			foreach ( array( 'video_cover', 'cover_url', 'coverUrl', 'pic_url' ) as $key ) {
				if ( ! empty( $node[ $key ] ) && is_string( $node[ $key ] ) && ! self::looks_like_video_url( $node[ $key ] ) ) {
					return self::normalize_image_url( $node[ $key ] );
				}
			}
		}

		return '';
	}

	/**
	 * @param mixed $node Response node.
	 */
	private static function extract_video_url( $node, int $depth = 0 ): string {
		if ( $depth > 6 ) {
			return '';
		}
		if ( is_string( $node ) ) {
			return self::looks_like_video_url( $node ) ? trim( $node ) : '';
		}
		if ( ! is_array( $node ) ) {
			return '';
		}

		foreach ( $node as $key => $value ) {
			$key_name = is_string( $key ) ? strtolower( $key ) : '';
			if ( is_string( $value ) ) {
				$value = trim( $value );
				if ( self::is_video_field( $key_name ) && self::looks_like_video_url( $value ) ) {
					return $value;
				}
				if ( self::looks_like_video_url( $value ) ) {
					return $value;
				}
				continue;
			}
			if ( is_array( $value ) ) {
				$found = self::extract_video_url( $value, $depth + 1 );
				if ( '' !== $found ) {
					return $found;
				}
			}
		}

		return '';
	}

	private static function is_video_field( string $key ): bool {
		return in_array(
			$key,
			array( 'video', 'video_url', 'videourl', 'play_url', 'playurl', 'mediaurl', 'media_url', 'videoplayaddress', 'play_address' ),
			true
		);
	}

	private static function looks_like_video_url( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url || self::looks_like_image_url( $url ) ) {
			return false;
		}
		if ( ! preg_match( '#^(https?:)?//#i', $url ) ) {
			return false;
		}

		return (bool) preg_match( '~\.(mp4|m3u8|webm|mov|m4v)(\?|#|$)~i', $url )
			|| (bool) preg_match( '#(cloud\.video\.taobao\.com|video\.taobao\.com|jvod\.300hu\.com|vod\.300hu\.com|video\.jd\.com)#i', $url );
	}

	private static function looks_like_image_url( string $url ): bool {
		return (bool) preg_match( '~\.(jpe?g|png|gif|webp|bmp|svg)(\?|#|$)~i', trim( $url ) );
	}
}
