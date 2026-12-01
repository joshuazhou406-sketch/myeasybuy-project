<?php
/**
 * Marketplace platform helpers (Taobao / JD / Weidian).
 *
 * @package Product_Purchase_Workflow
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class PPW_Platform {

	public const TAOBAO  = 'taobao';
	public const JD      = 'jd';
	public const WEIDIAN = 'weidian';

	/**
	 * Supported platform slugs in switcher order.
	 *
	 * @return array<int, string>
	 */
	public static function all(): array {
		return array( self::TAOBAO, self::JD, self::WEIDIAN );
	}

	/**
	 * Normalize platform slug. Default: taobao.
	 */
	public static function normalize( string $platform ): string {
		$platform = strtolower( trim( $platform ) );
		if ( in_array( $platform, array( self::WEIDIAN, 'micro', 'wd', 'weidian.com' ), true ) ) {
			return self::WEIDIAN;
		}
		return self::JD === $platform ? self::JD : self::TAOBAO;
	}

	/**
	 * Human label.
	 */
	public static function label( string $platform ): string {
		$platform = self::normalize( $platform );
		if ( self::WEIDIAN === $platform ) {
			return __( '微店', 'product-purchase-workflow' );
		}
		return self::JD === $platform
			? __( 'JD', 'product-purchase-workflow' )
			: __( 'Taobao', 'product-purchase-workflow' );
	}

	/**
	 * Product ID meta key for WC sync.
	 */
	public static function meta_num_iid( string $platform ): string {
		$platform = self::normalize( $platform );
		if ( self::WEIDIAN === $platform ) {
			return '_ppw_wd_num_iid';
		}
		return self::JD === $platform ? '_ppw_jd_num_iid' : '_ppw_tb_num_iid';
	}

	/**
	 * Source URL meta key.
	 */
	public static function meta_source_url( string $platform ): string {
		$platform = self::normalize( $platform );
		if ( self::WEIDIAN === $platform ) {
			return '_ppw_wd_source_url';
		}
		return self::JD === $platform ? '_ppw_jd_source_url' : '_ppw_tb_source_url';
	}

	/**
	 * WC SKU prefix.
	 */
	public static function sku_prefix( string $platform ): string {
		$platform = self::normalize( $platform );
		if ( self::WEIDIAN === $platform ) {
			return 'wd-';
		}
		return self::JD === $platform ? 'jd-' : 'tb-';
	}

	/**
	 * Default product detail URL.
	 */
	public static function default_item_url( string $platform, string $num_iid ): string {
		$num_iid = preg_replace( '/\D/', '', $num_iid ) ?: $num_iid;
		$platform = self::normalize( $platform );
		if ( self::WEIDIAN === $platform ) {
			return 'https://weidian.com/item.html?itemID=' . $num_iid;
		}
		if ( self::JD === $platform ) {
			return 'https://item.jd.com/' . $num_iid . '.html';
		}
		return 'https://item.taobao.com/item.htm?id=' . $num_iid;
	}

	/**
	 * Whether input looks like a marketplace product URL, short link, or share paste (vs keyword).
	 */
	public static function looks_like_product_url( string $input ): bool {
		$input = trim( $input );
		if ( '' === $input ) {
			return false;
		}

		if ( self::is_weixin_shop_code( $input ) ) {
			return true;
		}

		if ( preg_match( '#^https?://#i', $input ) ) {
			return true;
		}

		// Share text or scheme-less paste: item.jd.com, weidian.com, k.youshop10.com, etc.
		return (bool) preg_match(
			'#(?:^|://|www\.)?(?:item\.|detail\.|product\.|m\.|a\.m\.|u\.|e\.|k\.)?(?:jd\.(?:com|hk)|taobao\.com|tmall\.(?:com|hk)|tb\.cn|tmall\.tv|weidian\.com|youshop10\.com)#i',
			$input
		);
	}

	/**
	 * Parse a Taobao / JD / Weidian product URL or share paste into platform + item id.
	 *
	 * Follows common short-link redirects (m.tb.cn, u.jd.com, k.youshop10.com) when needed.
	 *
	 * @return array{platform: string, num_iid: string, url: string, global: bool, sku_id: string}|null
	 */
	public static function parse_product_url( string $input ): ?array {
		$resolved = self::resolve_pasted_input( $input );
		return is_wp_error( $resolved ) ? null : $resolved;
	}

	/**
	 * Resolve a pasted query (URL, short link, or messy share text).
	 *
	 * @return array{platform: string, num_iid: string, url: string, global: bool, sku_id: string}|\WP_Error
	 */
	public static function resolve_pasted_input( string $input ) {
		$input = self::clean_pasted_text( $input );
		if ( '' === $input ) {
			return new \WP_Error(
				'ppw_empty_link',
				__( '请粘贴淘宝、京东或微店商品链接。', 'product-purchase-workflow' )
			);
		}

		if ( self::is_weixin_shop_code( $input ) ) {
			return new \WP_Error(
				'ppw_weixin_shop_unsupported',
				__( '微信小店口令暂不支持，请发商品截图或名称', 'product-purchase-workflow' )
			);
		}

		// 1) Prefer an itemID already present in the original string (weidian.com/item.html or /i/{id}).
		$direct = self::extract_weidian_item_from_text( $input );
		if ( null !== $direct ) {
			return $direct;
		}

		if ( self::is_weidian_shop_only( $input ) ) {
			return new \WP_Error(
				'ppw_weidian_shop_link',
				__( '这是店铺链接，请粘贴商品链接', 'product-purchase-workflow' )
			);
		}

		$saw_shop_only     = false;
		$tried_wd_redirect = false;
		$extracted_urls    = self::extract_urls_from_text( $input );
		$skip_redirect     = (bool) apply_filters( 'ppw_weidian_skip_shortlink_redirect', false, $input );

		foreach ( $extracted_urls as $url ) {
			if ( self::is_weidian_shop_only( $url ) ) {
				$saw_shop_only = true;
				continue;
			}

			$parsed = self::extract_id_from_url( $url );
			if ( null !== $parsed ) {
				return $parsed;
			}

			if ( self::is_weidian_short_link( $url ) ) {
				if ( $skip_redirect ) {
					$tried_wd_redirect = true;
					continue;
				}
				$tried_wd_redirect = true;
				$resolved          = self::resolve_weidian_short_link( $url );
				if ( $resolved ) {
					if ( self::is_weidian_shop_only( $resolved ) ) {
						$saw_shop_only = true;
						continue;
					}
					$parsed = self::extract_id_from_url( $resolved );
					if ( null !== $parsed ) {
						return $parsed;
					}
				}
			}
		}

		// 2) Existing Taobao / JD short-link and URL parsing (unchanged behavior).
		$tb_jd = self::parse_taobao_jd_url( $input, $extracted_urls );
		if ( null !== $tb_jd ) {
			return $tb_jd;
		}

		// 3) Fallback: POST micro/item_password when no itemID yet and this looks like Weidian.
		$should_password = $tried_wd_redirect || $skip_redirect || self::looks_like_weidian_paste( $input );
		if ( $should_password ) {
			$password = self::resolve_via_item_password( $input );
			if ( ! is_wp_error( $password ) ) {
				return $password;
			}
			// If we already know this is only a shop homepage, prefer that message.
			if ( $saw_shop_only ) {
				return new \WP_Error(
					'ppw_weidian_shop_link',
					__( '这是店铺链接，请粘贴商品链接', 'product-purchase-workflow' )
				);
			}
			return $password;
		}

		if ( $saw_shop_only ) {
			return new \WP_Error(
				'ppw_weidian_shop_link',
				__( '这是店铺链接，请粘贴商品链接', 'product-purchase-workflow' )
			);
		}

		return new \WP_Error(
			'ppw_link_unresolved',
			__( '无法从链接中解析商品 ID，请检查链接是否完整。', 'product-purchase-workflow' )
		);
	}

	/**
	 * Strip zero-width / odd whitespace from a paste.
	 */
	private static function clean_pasted_text( string $input ): string {
		$input = preg_replace( '/[\x{200B}-\x{200F}\x{FEFF}\x{2060}]/u', '', $input ) ?? $input;
		return trim( $input );
	}

	/**
	 * WeChat Channels shop (微信小店) share codes — not 微店, not parseable here.
	 */
	public static function is_weixin_shop_code( string $input ): bool {
		return (bool) preg_match( '/#?\s*微信小店\s*:\/\//u', $input )
			|| (bool) preg_match( '#(?:^|://|www\.)store\.weixin\.qq\.com/#i', $input );
	}

	/**
	 * Shop homepage (userid) with no itemID.
	 */
	public static function is_weidian_shop_only( string $input ): bool {
		if ( ! preg_match( '/(?:^|https?:\/\/|\/\/)(?:[\w-]+\.)?weidian\.com/i', $input ) ) {
			return false;
		}
		if ( preg_match( '/(?:itemID|itemId|item_id|num_iid)=(\d{5,})/i', $input ) ) {
			return false;
		}
		if ( preg_match( '#weidian\.com/i/(\d{5,})#i', $input ) ) {
			return false;
		}
		return (bool) preg_match( '/(?:\?|&|#|&amp;)?userid=\d+/i', $input );
	}

	/**
	 * k.youshop10.com / youshop10.com short share links.
	 */
	public static function is_weidian_short_link( string $url ): bool {
		$host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' ) );
		return (bool) preg_match( '/(?:^|\.)youshop10\.com$/i', $host );
	}

	/**
	 * Whether the paste is Weidian-related (short link or weidian.com, not 微信小店).
	 */
	private static function looks_like_weidian_paste( string $input ): bool {
		return (bool) preg_match( '/(?:weidian\.com|youshop10\.com)/i', $input );
	}

	/**
	 * Pull a Weidian itemID already present in the pasted text.
	 *
	 * @return array{platform: string, num_iid: string, url: string, global: bool, sku_id: string}|null
	 */
	private static function extract_weidian_item_from_text( string $input ): ?array {
		if ( preg_match( '#(?:weidian\.com)/i/(\d{5,})#i', $input, $m ) ) {
			return self::build_parsed_item( self::WEIDIAN, $m[1], '' );
		}
		if ( preg_match( '/weidian\.com/i', $input ) && preg_match( '/(?:itemID|itemId|item_id|num_iid)=(\d{5,})/i', $input, $m ) ) {
			return self::build_parsed_item( self::WEIDIAN, $m[1], '' );
		}
		return null;
	}

	/**
	 * Extract http(s) URLs, including scheme-less weidian / youshop / tb / jd hosts.
	 *
	 * @return array<int, string>
	 */
	private static function extract_urls_from_text( string $input ): array {
		$found = array();
		if ( preg_match_all( '#https?://[^\s<>"\']+#i', $input, $ms ) ) {
			foreach ( $ms[0] as $raw ) {
				$found[] = rtrim( $raw, '.,);]》）' );
			}
		}
		if ( preg_match_all( '#(?:^|[\s])((?:(?:k|www)\.)?(?:youshop10\.com|weidian\.com|item\.jd\.com|item\.taobao\.com|detail\.tmall\.com|m\.tb\.cn|e\.tb\.cn|u\.jd\.com|3\.cn)[^\s<>"\']*)#i', $input, $ms ) ) {
			foreach ( $ms[1] as $raw ) {
				$found[] = rtrim( $raw, '.,);]》）' );
			}
		}

		$urls = array();
		foreach ( $found as $raw ) {
			$url = self::normalize_url_candidate( $raw );
			if ( '' !== $url ) {
				$urls[] = $url;
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Follow k.youshop10.com redirects; stop at the first Location that has an itemID.
	 */
	private static function resolve_weidian_short_link( string $url ): string {
		$current = $url;
		$ua      = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

		for ( $i = 0; $i < 3; $i++ ) {
			$response = wp_remote_get(
				$current,
				array(
					'timeout'     => 8,
					'redirection' => 0,
					'sslverify'   => true,
					'headers'     => array(
						'User-Agent' => $ua,
						'Accept'     => 'text/html,application/xhtml+xml',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				break;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$loc  = trim( (string) wp_remote_retrieve_header( $response, 'location' ) );
			if ( ! $loc || $code < 300 || $code >= 400 ) {
				break;
			}

			if ( ! preg_match( '#^https?://#i', $loc ) ) {
				$parts = wp_parse_url( $current );
				$base  = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
				$loc   = str_starts_with( $loc, '/' ) ? $base . $loc : rtrim( $base, '/' ) . '/' . $loc;
			}

			$current = $loc;
			if ( preg_match( '#h5\.weidian\.com/m/abnormal/#i', $current ) ) {
				break;
			}
			if ( null !== self::extract_id_from_url( $current ) || self::is_weidian_shop_only( $current ) ) {
				return $current;
			}
		}

		return $current;
	}

	/**
	 * POST micro/item_password (never GET) and parse itemID from item.detail_url.
	 *
	 * @return array{platform: string, num_iid: string, url: string, global: bool, sku_id: string}|\WP_Error
	 */
	private static function resolve_via_item_password( string $word ) {
		$creds = self::search_credentials( self::WEIDIAN );
		if ( '' === $creds['key'] || '' === $creds['secret'] ) {
			return new \WP_Error(
				'ppw_missing_credentials',
				__( '无法解析该微店口令：未配置 OneBound 接口。', 'product-purchase-workflow' )
			);
		}

		$settings = get_option( 'ppw_settings', ppw_default_settings() );
		$endpoint = (string) ( $settings['wd_item_password_api_url'] ?? 'https://api-gw.onebound.cn/micro/item_password' );
		if ( '' === $endpoint ) {
			$endpoint = 'https://api-gw.onebound.cn/micro/item_password';
		}
		$endpoint = untrailingslashit( $endpoint ) . '/';

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8',
					'User-Agent'   => 'MyEasyBuy-PPW/' . ( defined( 'PPW_VERSION' ) ? PPW_VERSION : '1.0' ),
				),
				'body'        => array(
					'key'         => $creds['key'],
					'secret'      => $creds['secret'],
					'word'        => $word,
					'cache'       => 'no',
					'lang'        => 'zh-CN',
					'result_type' => 'json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'ppw_item_password_http',
				__( '无法解析该微店口令，请改用商品链接。', 'product-purchase-workflow' )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			return new \WP_Error(
				'ppw_item_password_http',
				__( '无法解析该微店口令，请改用商品链接。', 'product-purchase-workflow' )
			);
		}

		$error_code = (string) ( $data['error_code'] ?? '' );
		$detail_url = '';
		if ( isset( $data['item']['detail_url'] ) && is_string( $data['item']['detail_url'] ) ) {
			$detail_url = $data['item']['detail_url'];
		} elseif ( isset( $data['item']['url'] ) && is_string( $data['item']['url'] ) ) {
			$detail_url = $data['item']['url'];
		}

		if ( '0000' === $error_code && '' !== $detail_url ) {
			$parsed = self::extract_id_from_url( $detail_url );
			if ( null === $parsed ) {
				$parsed = self::extract_weidian_item_from_text( $detail_url );
			}
			if ( null !== $parsed ) {
				return $parsed;
			}
		}

		if ( '' !== $detail_url && self::is_weidian_shop_only( $detail_url ) ) {
			return new \WP_Error(
				'ppw_weidian_shop_link',
				__( '这是店铺链接，请粘贴商品链接', 'product-purchase-workflow' )
			);
		}

		return new \WP_Error(
			'ppw_item_password_failed',
			__( '无法解析该微店口令，请改用商品链接。', 'product-purchase-workflow' )
		);
	}

	/**
	 * Taobao / JD parse path (direct ID or short-link redirect).
	 *
	 * @param array<int, string> $extracted_urls URLs found in the paste.
	 * @return array{platform: string, num_iid: string, url: string, global: bool, sku_id: string}|null
	 */
	private static function parse_taobao_jd_url( string $input, array $extracted_urls ): ?array {
		$candidates = $extracted_urls;
		if ( preg_match( '#^https?://#i', $input ) || self::looks_like_product_url( $input ) ) {
			// Only normalize the whole string when it is already a single URL, not share text.
			if ( preg_match( '#^https?://\S+$#i', $input ) || preg_match( '#^(?:item\.|detail\.|m\.|u\.|e\.)?(?:jd\.|taobao\.|tmall\.|tb\.)#i', $input ) ) {
				$candidates[] = self::normalize_url_candidate( $input );
			}
		}
		$candidates = array_values( array_unique( $candidates ) );

		foreach ( $candidates as $url ) {
			$host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' ) );
			if ( preg_match( '/(?:^|\.)(?:weidian\.com|youshop10\.com)$/i', $host ) ) {
				continue;
			}
			$parsed = self::extract_id_from_url( $url );
			if ( null !== $parsed ) {
				return $parsed;
			}
			if ( self::is_short_or_share_link( $url ) ) {
				$resolved = self::resolve_redirect_url( $url );
				if ( $resolved && $resolved !== $url ) {
					$parsed = self::extract_id_from_url( $resolved );
					if ( null !== $parsed ) {
						return $parsed;
					}
				}
			}
		}

		return null;
	}

	/**
	 * Ensure a usable absolute URL string.
	 */
	private static function normalize_url_candidate( string $input ): string {
		$input = trim( $input );
		if ( ! preg_match( '#^https?://#i', $input ) ) {
			$input = 'https://' . ltrim( $input, '/' );
		}

		// Strip tracking wrappers that nest the real URL in a query param.
		$parts = wp_parse_url( $input );
		if ( ! empty( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $query );
			foreach ( array( 'url', 'target', 'redirect_url', 'to' ) as $key ) {
				if ( ! empty( $query[ $key ] ) && is_string( $query[ $key ] ) && self::looks_like_product_url( $query[ $key ] ) ) {
					return self::normalize_url_candidate( rawurldecode( $query[ $key ] ) );
				}
			}
		}

		return $input;
	}

	/**
	 * @return array{platform: string, num_iid: string, url: string, global: bool, sku_id: string}
	 */
	private static function build_parsed_item( string $platform, string $num_iid, string $sku_id, bool $global = false ): array {
		$platform = self::normalize( $platform );
		$num_iid  = preg_replace( '/\D/', '', $num_iid ) ?: $num_iid;
		$item_url = self::default_item_url( $platform, $num_iid );
		if ( $global ) {
			$item_url = 'https://world.taobao.com/item/' . $num_iid . '.htm';
		}

		return array(
			'platform' => $platform,
			'num_iid'  => $num_iid,
			'url'      => $item_url,
			'global'   => $global,
			'sku_id'   => $sku_id,
		);
	}

	/**
	 * @return array{platform: string, num_iid: string, url: string, global: bool, sku_id: string}|null
	 */
	private static function extract_id_from_url( string $url ): ?array {
		$host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' ) );
		$path = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?: '' );
		$query_string = (string) ( wp_parse_url( $url, PHP_URL_QUERY ) ?: '' );
		parse_str( $query_string, $query );

		$is_jd = (bool) preg_match( '/(?:^|\.)jd\.(?:com|hk)$/i', $host );
		$is_tb = (bool) preg_match( '/(?:^|\.)(?:taobao\.com|tmall\.com|tmall\.hk|tb\.cn|tmall\.tv)$/i', $host );
		$is_wd = (bool) preg_match( '/(?:^|\.)weidian\.com$/i', $host );

		if ( ! $is_jd && ! $is_tb && ! $is_wd ) {
			return null;
		}

		$platform = $is_wd ? self::WEIDIAN : ( $is_jd ? self::JD : self::TAOBAO );
		$num_iid  = '';

		if ( $is_wd ) {
			foreach ( array( 'itemID', 'itemId', 'item_id', 'num_iid', 'id' ) as $key ) {
				if ( ! empty( $query[ $key ] ) && preg_match( '/^\d{5,}$/', (string) $query[ $key ] ) ) {
					$num_iid = (string) $query[ $key ];
					break;
				}
			}
			if ( '' === $num_iid && preg_match( '#/i/(\d{5,})#i', $path, $m ) ) {
				$num_iid = $m[1];
			}
			if ( '' === $num_iid && preg_match( '#/(?:item|detail)[^/]*/(\d{5,})#i', $path, $m ) ) {
				$num_iid = $m[1];
			}
		} elseif ( $is_jd ) {
			foreach ( array( 'sku', 'wareId', 'wareid', 'productId', 'id' ) as $key ) {
				if ( ! empty( $query[ $key ] ) && preg_match( '/^\d{5,}$/', (string) $query[ $key ] ) ) {
					$num_iid = (string) $query[ $key ];
					break;
				}
			}
			if ( '' === $num_iid && preg_match( '#/(?:product/)?(\d{5,})\.html#i', $path, $m ) ) {
				$num_iid = $m[1];
			}
			if ( '' === $num_iid && preg_match( '#/(\d{5,})/?$#', $path, $m ) ) {
				$num_iid = $m[1];
			}
		} else {
			foreach ( array( 'id', 'item_id', 'itemId', 'num_iid' ) as $key ) {
				if ( ! empty( $query[ $key ] ) && preg_match( '/^\d{5,}$/', (string) $query[ $key ] ) ) {
					$num_iid = (string) $query[ $key ];
					break;
				}
			}
			// pages-fast.m.taobao.com share pages (xsms / e.tb.cn) use itemIds=...
			if ( '' === $num_iid ) {
				foreach ( array( 'itemIds', 'itemids', 'item_ids' ) as $key ) {
					if ( empty( $query[ $key ] ) || ! is_scalar( $query[ $key ] ) ) {
						continue;
					}
					if ( preg_match( '/(?:^|,)(\d{5,})(?:[,|]|$)/', (string) $query[ $key ], $m ) ) {
						$num_iid = $m[1];
						break;
					}
				}
			}
			// a.m.taobao.com/i123456.htm
			if ( '' === $num_iid && preg_match( '#/i(\d{5,})\.htm#i', $path, $m ) ) {
				$num_iid = $m[1];
			}
			if ( '' === $num_iid && preg_match( '#(?:item|detail)[^/]*/(\d{5,})#i', $path, $m ) ) {
				$num_iid = $m[1];
			}
		}

		$num_iid = preg_replace( '/\D/', '', $num_iid ) ?: '';
		if ( '' === $num_iid ) {
			return null;
		}

		$sku_id = '';
		foreach ( array( 'skuId', 'sku_id', 'skuid' ) as $key ) {
			if ( ! empty( $query[ $key ] ) && preg_match( '/^\d{5,}$/', (string) $query[ $key ] ) ) {
				$sku_id = (string) $query[ $key ];
				break;
			}
		}

		$global = $is_tb && (
			(bool) preg_match( '/(?:^|\.)world\.taobao\.com$/i', $host )
			|| ( ! empty( $query['region'] ) && 'GLOBAL' === strtoupper( (string) $query['region'] ) )
		);

		return self::build_parsed_item( $platform, $num_iid, $sku_id, $global );
	}

	private static function is_short_or_share_link( string $url ): bool {
		$host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' ) );
		return (bool) preg_match( '/(?:^|\.)(?:tb\.cn|u\.jd\.com|3\.cn|youshop10\.com)$/i', $host )
			|| (bool) preg_match( '#/(?:h\.|s/)#i', (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?: '' ) );
	}

	/**
	 * Follow Location redirects to uncover the real item URL.
	 */
	private static function resolve_redirect_url( string $url ): string {
		$current = $url;
		for ( $i = 0; $i < 6; $i++ ) {
			$response = wp_remote_get(
				$current,
				array(
					'timeout'     => 12,
					'redirection' => 0,
					'sslverify'   => true,
					'headers'     => array(
						'User-Agent' => 'Mozilla/5.0 (compatible; MyEasyBuy-PPW/' . ( defined( 'PPW_VERSION' ) ? PPW_VERSION : '1.0' ) . ')',
						'Accept'     => 'text/html,application/xhtml+xml',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				break;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$loc  = trim( (string) wp_remote_retrieve_header( $response, 'location' ) );

			if ( $loc && $code >= 300 && $code < 400 ) {
				if ( ! preg_match( '#^https?://#i', $loc ) ) {
					$parts = wp_parse_url( $current );
					$base  = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
					$loc   = str_starts_with( $loc, '/' ) ? $base . $loc : rtrim( $base, '/' ) . '/' . $loc;
				}
				$current = $loc;
				$parsed  = self::extract_id_from_url( $current );
				if ( null !== $parsed ) {
					return $current;
				}
				continue;
			}

			// Some share pages embed the real URL in HTML.
			$body = (string) wp_remote_retrieve_body( $response );
			if ( $body && preg_match( '#https?://(?:item\.taobao\.com|detail\.tmall\.com|item\.jd\.com)/[^"\'\s<>]+#i', $body, $m ) ) {
				return html_entity_decode( $m[0], ENT_QUOTES );
			}

			// e.tb.cn / m.tb.cn share pages often return HTTP 200 with a JS
			// bounce (var url = 'https://pages-g.m.taobao.com/...?id=...')
			// instead of a 30x Location header.
			$embedded = self::extract_embedded_taobao_item_url( $body );
			if ( $embedded ) {
				return $embedded;
			}

			break;
		}

		return $current;
	}

	/**
	 * Extract a Taobao/Tmall item URL from a short-link HTML/JS bounce page.
	 *
	 * Only allows taobao/tmall hosts and URLs from which extract_id_from_url
	 * can read a numeric item id (rejects scanError.htm and similar).
	 */
	private static function extract_embedded_taobao_item_url( string $body ): ?string {
		if ( '' === trim( $body ) ) {
			return null;
		}

		$candidates = array();

		if ( preg_match_all( '/\bvar\s+url\s*=\s*[\'"]([^\'"]+)[\'"]/i', $body, $ms ) ) {
			foreach ( $ms[1] as $raw ) {
				$candidates[] = $raw;
			}
		}

		if ( preg_match_all( '#https?://(?:(?:[\w-]+\.)*(?:taobao\.com|tmall\.com|tmall\.hk|tmall\.tv|tb\.cn))[^"\'\s<>]*#i', $body, $ms ) ) {
			foreach ( $ms[0] as $raw ) {
				$candidates[] = $raw;
			}
		}

		foreach ( $candidates as $raw ) {
			$candidate = html_entity_decode( (string) $raw, ENT_QUOTES );
			$candidate = str_replace( '\\/', '/', $candidate );
			$candidate = trim( $candidate );
			if ( ! preg_match( '#^https?://#i', $candidate ) ) {
				continue;
			}

			$host = strtolower( (string) ( wp_parse_url( $candidate, PHP_URL_HOST ) ?: '' ) );
			if ( ! preg_match( '/(?:^|\.)(?:taobao\.com|tmall\.com|tmall\.hk|tb\.cn|tmall\.tv)$/i', $host ) ) {
				continue;
			}

			if ( null !== self::extract_id_from_url( $candidate ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Search API credentials + URL for a platform.
	 *
	 * @return array{key: string, secret: string, url: string}
	 */
	public static function search_credentials( string $platform ): array {
		$settings = get_option( 'ppw_settings', ppw_default_settings() );
		$platform = self::normalize( $platform );

		if ( self::WEIDIAN === $platform ) {
			$key    = trim( (string) ( $settings['tb_api_key'] ?? '' ) );
			$secret = trim( (string) ( $settings['tb_api_secret'] ?? '' ) );
			if ( '' === $key ) {
				$key = trim( (string) ( $settings['api_key'] ?? '' ) );
			}
			if ( '' === $secret ) {
				$secret = trim( (string) ( $settings['api_secret'] ?? '' ) );
			}

			return array(
				'key'    => $key,
				'secret' => $secret,
				'url'    => (string) ( $settings['wd_api_url'] ?? 'https://api-gw.onebound.cn/micro/item_search' ),
			);
		}

		if ( self::JD === $platform ) {
			return array(
				'key'    => trim( (string) ( $settings['api_key'] ?? '' ) ),
				'secret' => trim( (string) ( $settings['api_secret'] ?? '' ) ),
				'url'    => (string) ( $settings['api_url'] ?? 'https://api-gw.onebound.cn/jd/item_search' ),
			);
		}

		$key    = trim( (string) ( $settings['tb_api_key'] ?? '' ) );
		$secret = trim( (string) ( $settings['tb_api_secret'] ?? '' ) );
		// Fall back to shared OneBound key if Taobao-specific blank.
		if ( '' === $key ) {
			$key = trim( (string) ( $settings['api_key'] ?? '' ) );
		}
		if ( '' === $secret ) {
			$secret = trim( (string) ( $settings['api_secret'] ?? '' ) );
		}

		return array(
			'key'    => $key,
			'secret' => $secret,
			'url'    => (string) ( $settings['tb_api_url'] ?? 'https://api-gw.onebound.cn/taobao/item_search' ),
		);
	}

	/**
	 * item_get credentials + URL for a platform.
	 *
	 * @return array{key: string, secret: string, url: string}
	 */
	public static function item_get_credentials( string $platform ): array {
		$settings = get_option( 'ppw_settings', ppw_default_settings() );
		$platform = self::normalize( $platform );
		$search   = self::search_credentials( $platform );

		if ( self::WEIDIAN === $platform ) {
			$key    = '';
			$secret = '';
			$url    = (string) ( $settings['wd_item_get_api_url'] ?? 'https://api-gw.onebound.cn/micro/item_get' );
		} elseif ( self::JD === $platform ) {
			$key    = trim( (string) ( $settings['item_get_api_key'] ?? '' ) );
			$secret = trim( (string) ( $settings['item_get_api_secret'] ?? '' ) );
			$url    = (string) ( $settings['item_get_api_url'] ?? 'https://api-gw.onebound.cn/jd/item_get' );
		} else {
			$key    = trim( (string) ( $settings['tb_item_get_api_key'] ?? '' ) );
			$secret = trim( (string) ( $settings['tb_item_get_api_secret'] ?? '' ) );
			$url    = (string) ( $settings['tb_item_get_api_url'] ?? 'https://api-gw.onebound.cn/taobao/item_get_pro' );
		}

		if ( '' === $key ) {
			$key = $search['key'];
		}
		if ( '' === $secret ) {
			$secret = $search['secret'];
		}

		return array(
			'key'    => $key,
			'secret' => $secret,
			'url'    => $url,
		);
	}

	/**
	 * API server fallbacks for search.
	 *
	 * @return array<int, string>
	 */
	public static function search_servers( string $configured_url, string $platform ): array {
		$platform = self::normalize( $platform );
		if ( self::WEIDIAN === $platform ) {
			// Official micro keyword search; do not fan out to api-1..4 (quota).
			$servers = array(
				$configured_url,
				'https://api-gw.onebound.cn/micro/item_search',
			);
			return array_values( array_unique( array_filter( $servers ) ) );
		}

		$path    = self::JD === $platform ? 'jd/item_search' : 'taobao/item_search';
		$servers = array( $configured_url );

		foreach ( array( 'api-gw', 'api-1', 'api-2', 'api-3', 'api-4' ) as $host ) {
			$servers[] = "https://{$host}.onebound.cn/{$path}";
		}

		return array_values( array_unique( array_filter( $servers ) ) );
	}

	/**
	 * API server fallbacks for image search (item_search_img).
	 *
	 * @return array<int, string>
	 */
	public static function img_search_servers( string $platform ): array {
		$platform = self::normalize( $platform );
		$path     = self::JD === $platform ? 'jd/item_search_img' : 'taobao/item_search_img';
		$servers  = array();

		foreach ( array( 'api-gw', 'api-1', 'api-2', 'api-3', 'api-4' ) as $host ) {
			$servers[] = "https://{$host}.onebound.cn/{$path}";
		}

		return $servers;
	}

	/**
	 * API server fallbacks for upload_img (prepare imgid for image search).
	 *
	 * @return array<int, string>
	 */
	public static function upload_img_servers( string $platform ): array {
		$platform = self::normalize( $platform );
		$path     = self::JD === $platform ? 'jd/upload_img' : 'taobao/upload_img';
		$servers  = array();

		foreach ( array( 'api-gw', 'api-1', 'api-2', 'api-3', 'api-4' ) as $host ) {
			$servers[] = "https://{$host}.onebound.cn/{$path}";
		}

		return $servers;
	}

	/**
	 * API server fallbacks for item_get.
	 *
	 * @return array<int, string>
	 */
	public static function item_get_servers( string $configured_url, string $platform ): array {
		$platform = self::normalize( $platform );
		if ( self::WEIDIAN === $platform ) {
			$servers = array(
				$configured_url,
				'https://api-gw.onebound.cn/micro/item_get',
			);
			return array_values( array_unique( array_filter( $servers ) ) );
		}

		$endpoints = self::JD === $platform
			? array( 'jd/item_get', 'jd/item_get_pro' )
			: array( 'taobao/item_get_pro', 'taobao/item_get' );

		$servers = array( $configured_url );
		foreach ( $endpoints as $endpoint ) {
			foreach ( array( 'api-gw', 'api-1', 'api-2', 'api-3', 'api-4' ) as $host ) {
				$servers[] = "https://{$host}.onebound.cn/{$endpoint}";
			}
		}

		return array_values( array_unique( array_filter( $servers ) ) );
	}
}
