<?php
/**
 * Plugin Name: MZ SEO
 * Description: SEO พื้นฐานของเว็บ: meta description, Open Graph (แชร์ Facebook/LINE แล้วมีภาพและสรุป), schema บทความข่าว (NewsArticle) และปรับ sitemap ของ WordPress ให้ AI Writer เขียน meta description ให้บทความที่ยังไม่มี ทั้งบทความใหม่และย้อนหลัง
 * Version: 1.0.0
 *
 * วางไว้ใน wp-content/mu-plugins/ เปิด/ปิดที่ wp-admin > Package Control (การ์ด "SEO") ตั้งค่าที่ Package Control > SEO
 * โหมด (option mz_seo['mode']):
 *   auto   = ใส่แท็ก SEO ทุกหน้า + บทความที่เผยแพร่โดยยังไม่มีคำอธิบาย ให้ AI Writer เขียนให้เองภายในไม่กี่นาที
 *   manual = ใส่แท็ก SEO ทุกหน้า แต่ AI เขียนเฉพาะตอนกดปุ่ม (ในหน้าแก้ไขบทความ หรือปุ่มเติมย้อนหลัง)
 *   off    = ไม่ใส่อะไรเลย (AI Writer ยังใส่ meta description ให้บทความที่มันเขียนเองเหมือนเดิม)
 * คำอธิบายของบทความ: post meta _mz_seo_desc (แก้ได้ในกล่อง "SEO" หน้าแก้ไขบทความ)
 *   ถ้าไม่มี ใช้ _mz_ai_seo_desc (ที่ AI Writer เขียนตอนสร้างบทความ) แล้วจึงใช้ excerpt / ต้นบทความ
 * AI: ใช้ API key ของ AI Writer (MZ_AI_Writer::settings()) กับโมเดลเล็ก ส่งแค่หัวข้อ + ต้นบทความ ~1,500 ตัวอักษร
 *   ไม่นับโควตาบทความของ AI Writer จำกัดไม่เกิน DAILY_CAP ครั้งต่อวัน ยอดใช้สะสมใน option mz_seo_usage
 *   ถ้า Package Control ตั้ง "AI เขียนบทความ" = ปิด ส่วน AI ของไฟล์นี้ก็ปิดด้วย (แท็ก SEO ยังทำงาน)
 * ถ้ามี Yoast SEO หรือ Rank Math ไฟล์นี้จะไม่ใส่แท็กซ้ำ
 * ถอนการติดตั้ง: ลบไฟล์นี้ คำอธิบายที่เขียนไว้ยังอยู่ใน post meta แล้วลบ option mz_seo, mz_seo_usage ได้ถ้าต้องการ
 */

defined( 'ABSPATH' ) || exit;

final class MZ_SEO {

	const VERSION   = '1.0.0';
	const OPT       = 'mz_seo';
	const USAGE     = 'mz_seo_usage';
	const SLUG      = 'mz-seo';
	const CAP       = 'manage_options';
	const META      = '_mz_seo_desc';
	const META_AI   = '_mz_ai_seo_desc';   // ที่ AI Writer เขียนตอนสร้างบทความ.
	const META_SKIP = '_mz_seo_ai_skip';   // บทความที่ AI เขียนให้ไม่ได้ (เหตุผล) จะไม่ถูกหยิบซ้ำในการเติมย้อนหลัง.
	const HOOK      = 'mz_seo_generate';
	const MODEL     = 'claude-haiku-5-5';
	const API_VER   = '2026-10-21';
	const MIGRATED  = 'joomla-migrated';   // แท็กของบทความที่ย้ายมาจากเว็บเดิม.
	const DAILY_CAP = 300;
	const BATCH     = 4;
	const DESC_MAX  = 160;
	const USD_THB   = 36;                  // ใช้ประมาณค่าใช้จ่ายในหน้าตั้งค่าเท่านั้น.
	const PRICE_IN  = 0.10;                // USD ต่อ 1 ล้าน token (โมเดลเล็ก).
	const PRICE_OUT = 0.50;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'takeover_ai_writer_meta' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'head' ), 1 );
		add_filter( 'wp_sitemaps_add_provider', array( __CLASS__, 'sitemap_providers' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies', array( __CLASS__, 'sitemap_taxonomies' ) );
		add_filter( 'wp_sitemaps_posts_entry', array( __CLASS__, 'sitemap_entry' ), 10, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_publish' ), 10, 3 );
		add_action( self::HOOK, array( __CLASS__, 'cron_generate' ) );
		add_action( 'add_meta_boxes_post', array( __CLASS__, 'meta_box' ) );
		add_action( 'save_post_post', array( __CLASS__, 'save_box' ), 10, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_mz_seo_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'wp_ajax_mz_seo_ai', array( __CLASS__, 'ajax_one' ) );
		add_action( 'wp_ajax_mz_seo_backfill', array( __CLASS__, 'ajax_backfill' ) );
	}

	/* ------------------------------------------------------------ ตั้งค่า / โหมด */

	public static function defaults() {
		return array(
			'mode'          => 'auto',
			'home_desc'     => '',
			'default_image' => '',
		);
	}

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return array_merge( self::defaults(), is_array( $s ) ? $s : array() );
	}

	public static function mode() {
		$m = self::settings()['mode'];
		return in_array( $m, array( 'auto', 'manual', 'off' ), true ) ? $m : 'auto';
	}

	/** ใช้โดย Package Control. */
	public static function set_mode( $mode ) {
		if ( ! in_array( $mode, array( 'auto', 'manual', 'off' ), true ) ) {
			return false;
		}
		$s         = self::settings();
		$s['mode'] = $mode;
		update_option( self::OPT, $s, true );
		if ( 'off' === $mode ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
		do_action( 'litespeed_purge_all' ); // หน้าที่แคชไว้ต้องสร้างใหม่ให้มี/ไม่มีแท็ก.
		return true;
	}

	public static function on() {
		return 'off' !== self::mode() && ! defined( 'WPSEO_VERSION' ) && ! defined( 'RANK_MATH_VERSION' );
	}

	/** ใช้ AI ได้ไหม: มี AI Writer + key และ Package Control ไม่ได้ปิด AI. คืน true หรือข้อความภาษาไทย. */
	public static function ai_ready() {
		if ( ! class_exists( 'MZ_AI_Writer' ) || ! is_callable( array( 'MZ_AI_Writer', 'settings' ) ) ) {
			return 'ไม่พบ AI Writer บนเว็บ';
		}
		if ( class_exists( 'MZ_Control_Panel' ) && is_callable( array( 'MZ_Control_Panel', 'ai_level' ) ) && 'off' === MZ_Control_Panel::ai_level() ) {
			return 'AI Writer ถูกปิดใน Package Control';
		}
		$s = MZ_AI_Writer::settings();
		if ( empty( $s['anthropic_key'] ) ) {
			return 'ยังไม่ได้ใส่ API key ของ AI Writer';
		}
		return true;
	}

	/** ผู้ใช้คนนี้กดให้ AI เขียนได้ไหม (ตามสิทธิ์ AI Writer ใน Package Control). */
	private static function user_can_ai() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		if ( class_exists( 'MZ_Control_Panel' ) && is_callable( array( 'MZ_Control_Panel', 'ai_allowed' ) ) ) {
			return MZ_Control_Panel::ai_allowed();
		}
		return true;
	}

	/** ข้อความสั้นสำหรับ Package Control. */
	public static function summary() {
		$c = self::counts();
		$t = 'มีคำอธิบายแล้ว ' . number_format_i18n( $c['total'] - $c['missing'] ) . ' / ' . number_format_i18n( $c['total'] ) . ' บทความ';
		$r = self::ai_ready();
		return true === $r ? $t : $t . ' (' . $r . ')';
	}

	/** AI Writer ใส่ meta description ของตัวเองใน wp_head อยู่แล้ว ถ้าไฟล์นี้เปิดอยู่ให้ไฟล์นี้ใส่แทน (ไม่ซ้ำ 2 แท็ก). */
	public static function takeover_ai_writer_meta() {
		if ( self::on() && class_exists( 'MZ_AI_Writer' ) ) {
			remove_action( 'wp_head', array( 'MZ_AI_Writer', 'meta_description' ), 2 );
		}
	}

	/* ------------------------------------------------------------ คำอธิบาย */

	/** ทำความสะอาดข้อความให้เป็นบรรทัดเดียว. */
	public static function clean( $text ) {
		$text = preg_replace( '#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', ' $0', (string) $text ); // กันคำติดกันเมื่อถอดแท็ก.
		$text = wp_strip_all_tags( strip_shortcodes( $text ) );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}

	/** ตัดให้ไม่เกิน $max ตัวอักษร ตัดที่ช่องว่างถ้าทำได้. */
	public static function cut( $text, $max = self::DESC_MAX ) {
		$text = self::clean( $text );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$t   = mb_substr( $text, 0, $max - 1 );
		$pos = mb_strrpos( $t, ' ' );
		if ( false !== $pos && $pos > $max * 0.6 ) {
			$t = mb_substr( $t, 0, $pos );
		}
		return rtrim( $t, " ,.;:-" ) . '…';
	}

	/** คำอธิบายที่เขียนไว้แล้ว (ของไฟล์นี้ หรือของ AI Writer) หรือ ''. */
	public static function saved_desc( $post_id ) {
		$d = (string) get_post_meta( $post_id, self::META, true );
		if ( '' === trim( $d ) ) {
			$d = (string) get_post_meta( $post_id, self::META_AI, true );
		}
		return self::clean( $d );
	}

	/** คำอธิบายที่ใช้จริงบนหน้าเว็บ: ที่เขียนไว้ > excerpt > ต้นบทความ. */
	public static function post_desc( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return '';
		}
		$d = self::saved_desc( $post->ID );
		if ( '' === $d && '' !== trim( $post->post_excerpt ) ) {
			$d = $post->post_excerpt;
		}
		if ( '' === trim( $d ) ) {
			$d = $post->post_content;
		}
		return self::cut( $d );
	}

	/* ------------------------------------------------------------ แท็กใน <head> */

	public static function head() {
		if ( ! self::on() || is_feed() || is_404() ) {
			return;
		}
		$s     = self::settings();
		$site  = get_bloginfo( 'name' );
		$tags  = array();
		$graph = array();
		$org   = self::organization();

		if ( is_front_page() || is_home() ) {
			$url   = home_url( '/' );
			$desc  = self::cut( '' !== trim( $s['home_desc'] ) ? $s['home_desc'] : get_bloginfo( 'description' ) );
			$img   = self::fallback_image();
			$title = $site;
			$type  = 'website';
		} elseif ( is_singular() ) {
			$post  = get_queried_object();
			$url   = get_permalink( $post );
			$desc  = self::post_desc( $post );
			$img   = self::post_image( $post );
			$title = self::clean( get_the_title( $post ) );
			$type  = 'post' === $post->post_type ? 'article' : 'website';
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term  = get_queried_object();
			$url   = get_term_link( $term );
			$desc  = self::cut( '' !== trim( $term->description ) ? $term->description : sprintf( 'รวม%s ล่าสุดจาก %s', $term->name, $site ) );
			$img   = self::fallback_image();
			$title = self::clean( $term->name );
			$type  = 'website';
		} else {
			return; // หน้าค้นหา / ผู้เขียน / วันที่: ไม่ใส่.
		}
		if ( is_wp_error( $url ) ) {
			return;
		}

		if ( '' !== $desc ) {
			$tags[] = array( 'name', 'description', $desc );
		}
		$tags[] = array( 'property', 'og:locale', 'th_TH' );
		$tags[] = array( 'property', 'og:type', $type );
		$tags[] = array( 'property', 'og:site_name', $site );
		$tags[] = array( 'property', 'og:title', $title );
		if ( '' !== $desc ) {
			$tags[] = array( 'property', 'og:description', $desc );
		}
		$tags[] = array( 'property', 'og:url', $url );
		if ( $img ) {
			$tags[] = array( 'property', 'og:image', $img['url'] );
			if ( $img['width'] && $img['height'] ) {
				$tags[] = array( 'property', 'og:image:width', (string) $img['width'] );
				$tags[] = array( 'property', 'og:image:height', (string) $img['height'] );
			}
			if ( '' !== $img['alt'] ) {
				$tags[] = array( 'property', 'og:image:alt', $img['alt'] );
			}
		}
		$tags[] = array( 'name', 'twitter:card', $img ? 'summary_large_image' : 'summary' );

		if ( 'article' === $type ) {
			$tags[] = array( 'property', 'article:published_time', get_post_time( 'c', true, $post ) );
			$tags[] = array( 'property', 'article:modified_time', get_post_modified_time( 'c', true, $post ) );
			$cat    = self::primary_category( $post );
			if ( $cat ) {
				$tags[] = array( 'property', 'article:section', $cat->name );
			}
			foreach ( self::keywords( $post ) as $k ) {
				$tags[] = array( 'property', 'article:tag', $k );
			}
			$graph[] = self::article_schema( $post, $url, $title, $desc, $img, $cat );
			$graph[] = self::breadcrumb_schema( $post, $url, $title, $cat );
			$graph[] = $org;
		} elseif ( is_front_page() || is_home() ) {
			$graph[] = array(
				'@type'           => 'WebSite',
				'@id'             => home_url( '/#website' ),
				'url'             => home_url( '/' ),
				'name'            => $site,
				'description'     => $desc,
				'inLanguage'      => 'th-TH',
				'publisher'       => array( '@id' => $org['@id'] ),
				'potentialAction' => array(
					'@type'       => 'SearchAction',
					'target'      => home_url( '/?s={search_term_string}' ),
					'query-input' => 'required name=search_term_string',
				),
			);
			$graph[] = $org;
		}

		echo "\n<!-- MZ SEO " . esc_html( self::VERSION ) . " -->\n";
		foreach ( $tags as $t ) {
			printf( '<meta %s="%s" content="%s" />' . "\n", $t[0], esc_attr( $t[1] ), esc_attr( $t[2] ) );
		}
		if ( $graph ) {
			$json = wp_json_encode(
				array( '@context' => 'https://schema.org', '@graph' => $graph ),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
			);
			echo '<script type="application/ld+json">' . $json . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON_HEX_TAG กัน </script>.
		}
		echo "<!-- /MZ SEO -->\n";
	}

	private static function organization() {
		$logo = '';
		$id   = (int) get_theme_mod( 'custom_logo' );
		if ( $id ) {
			$src  = wp_get_attachment_image_src( $id, 'full' );
			$logo = $src ? $src[0] : '';
		}
		if ( ! $logo ) {
			$logo = get_site_icon_url( 512 );
		}
		$o = array(
			'@type' => 'Organization',
			'@id'   => home_url( '/#organization' ),
			'name'  => get_bloginfo( 'name' ),
			'url'   => home_url( '/' ),
		);
		if ( $logo ) {
			$o['logo'] = array( '@type' => 'ImageObject', 'url' => $logo );
		}
		return $o;
	}

	/** ภาพของบทความ: ภาพปก > ภาพแรกในเนื้อหา > ภาพเริ่มต้นของเว็บ. คืน array(url, width, height, alt) หรือ null. */
	public static function post_image( $post ) {
		$id = (int) get_post_thumbnail_id( $post );
		if ( $id ) {
			$src = wp_get_attachment_image_src( $id, 'full' );
			if ( $src ) {
				return array(
					'url'    => $src[0],
					'width'  => (int) $src[1],
					'height' => (int) $src[2],
					'alt'    => self::clean( get_post_meta( $id, '_wp_attachment_image_alt', true ) ),
				);
			}
		}
		if ( preg_match( '#<img[^>]+src=["\']([^"\']+)["\']#i', (string) $post->post_content, $m ) ) {
			$url = esc_url_raw( $m[1] );
			if ( $url && 0 === strpos( $url, 'http' ) ) {
				return array( 'url' => $url, 'width' => 0, 'height' => 0, 'alt' => '' );
			}
		}
		return self::fallback_image();
	}

	public static function fallback_image() {
		$s   = self::settings();
		$url = esc_url_raw( $s['default_image'] );
		if ( ! $url ) {
			$url = get_site_icon_url( 512 );
		}
		return $url ? array( 'url' => $url, 'width' => 0, 'height' => 0, 'alt' => '' ) : null;
	}

	private static function primary_category( $post ) {
		$cats = get_the_category( $post->ID );
		return $cats ? $cats[0] : null;
	}

	/** แท็กของบทความ (ไม่รวมแท็กภายในอย่าง joomla-migrated) สูงสุด 8 คำ. */
	private static function keywords( $post ) {
		$out  = array();
		$tags = get_the_tags( $post->ID );
		foreach ( is_array( $tags ) ? $tags : array() as $t ) {
			if ( self::MIGRATED !== $t->slug ) {
				$out[] = self::clean( $t->name );
			}
		}
		return array_slice( array_filter( $out ), 0, 8 );
	}

	private static function article_schema( $post, $url, $title, $desc, $img, $cat ) {
		$author = get_userdata( (int) $post->post_author );
		$a      = array(
			'@type'            => 'NewsArticle',
			'@id'              => $url . '#article',
			'mainEntityOfPage' => $url,
			'headline'         => mb_substr( $title, 0, 110 ),
			'description'      => $desc,
			'datePublished'    => get_post_time( 'c', true, $post ),
			'dateModified'     => get_post_modified_time( 'c', true, $post ),
			'inLanguage'       => 'th-TH',
			'publisher'        => array( '@id' => home_url( '/#organization' ) ),
			'author'           => $author
				? array( '@type' => 'Person', 'name' => $author->display_name, 'url' => get_author_posts_url( $author->ID ) )
				: array( '@id' => home_url( '/#organization' ) ),
		);
		if ( $img ) {
			$a['image'] = array( $img['url'] );
		}
		if ( $cat ) {
			$a['articleSection'] = $cat->name;
		}
		$k = self::keywords( $post );
		if ( $k ) {
			$a['keywords'] = implode( ', ', $k );
		}
		return $a;
	}

	private static function breadcrumb_schema( $post, $url, $title, $cat ) {
		$items = array( array( 'หน้าแรก', home_url( '/' ) ) );
		if ( $cat ) {
			$link = get_category_link( $cat );
			if ( $link && ! is_wp_error( $link ) ) {
				$items[] = array( $cat->name, $link );
			}
		}
		$items[] = array( $title, $url );
		$list    = array();
		foreach ( $items as $i => $it ) {
			$list[] = array( '@type' => 'ListItem', 'position' => $i + 1, 'name' => $it[0], 'item' => $it[1] );
		}
		return array( '@type' => 'BreadcrumbList', '@id' => $url . '#breadcrumb', 'itemListElement' => $list );
	}

	/* ------------------------------------------------------------ Sitemap (wp-sitemap.xml ของ WordPress) */

	/** ไม่ต้องมี sitemap ของผู้ใช้ (เปิดเผยชื่อบัญชี และไม่มีประโยชน์กับ SEO). */
	public static function sitemap_providers( $provider, $name ) {
		return ( self::on() && 'users' === $name ) ? false : $provider;
	}

	/** เก็บเฉพาะหมวดหมู่ แท็กมีหลายร้อยหน้าและเนื้อหาซ้ำกับบทความ. */
	public static function sitemap_taxonomies( $taxonomies ) {
		if ( self::on() ) {
			unset( $taxonomies['post_tag'] );
		}
		return $taxonomies;
	}

	public static function sitemap_entry( $entry, $post ) {
		if ( self::on() ) {
			$entry['lastmod'] = get_post_modified_time( 'c', true, $post );
		}
		return $entry;
	}

	/* ------------------------------------------------------------ AI เขียนคำอธิบาย */

	/**
	 * ให้ AI เขียนคำอธิบายของบทความ คืน array( 'desc' => ..., 'in' => tokens, 'out' => tokens ) หรือ WP_Error.
	 * error code 'mzseo_stop' = ปัญหาทั้งระบบ (key / เครดิต / ถี่เกิน) ควรหยุดทั้งชุด; 'mzseo_post' = เฉพาะบทความนี้.
	 */
	public static function ai_describe( $title, $content, $category = '' ) {
		$ready = self::ai_ready();
		if ( true !== $ready ) {
			return new WP_Error( 'mzseo_stop', $ready );
		}
		if ( self::today_count() >= self::DAILY_CAP ) {
			return new WP_Error( 'mzseo_stop', 'วันนี้ AI เขียนคำอธิบายครบ ' . self::DAILY_CAP . ' บทความแล้ว (กันค่าใช้จ่ายบานปลาย) พรุ่งนี้กดต่อได้' );
		}
		$title = self::clean( $title );
		$body  = mb_substr( self::clean( $content ), 0, 1500 );
		if ( '' === $title && mb_strlen( $body ) < 40 ) {
			return new WP_Error( 'mzseo_post', 'บทความไม่มีหัวข้อและเนื้อหาให้สรุป' );
		}

		$system = "คุณเขียน meta description ภาษาไทยให้เว็บข่าวและรีวิวรถยนต์ MZ Thailand\n"
			. "- ยาว 90-150 ตัวอักษร 1-2 ประโยค สรุปใจความสำคัญที่สุดของบทความ ให้คนค้นหาอยากคลิก\n"
			. "- ใส่ชื่อรุ่น/ยี่ห้อ/ประเด็นหลักตามที่อยู่ในบทความอย่างเป็นธรรมชาติ\n"
			. "- ใช้เฉพาะข้อมูลที่อยู่ในบทความ ห้ามแต่งราคา สเปก หรือวันที่เพิ่ม\n"
			. "- ไม่ขึ้นต้นด้วย \"บทความนี้\" ไม่ใส่อีโมจิ ไม่ใส่เครื่องหมายคำพูดครอบ ไม่ใช้คำเกินจริงแบบคลิกเบต\n"
			. "ตอบเป็น JSON ตาม schema เท่านั้น";
		$user   = 'หัวข้อ: ' . $title . "\n" . ( $category ? 'หมวด: ' . $category . "\n" : '' ) . "เนื้อหาช่วงต้น:\n" . ( '' !== $body ? $body : '(ไม่มีเนื้อหาข้อความ สรุปจากหัวข้อ)' );

		$req = array(
			'model'         => self::MODEL,
			'max_tokens'    => 1024,
			'system'        => $system,
			'messages'      => array( array( 'role' => 'user', 'content' => $user ) ),
			'thinking'      => array( 'type' => 'disabled' ),
			'output_config' => array(
				'effort' => 'low',
				'format' => array(
					'type'   => 'json_schema',
					'schema' => array(
						'type'                 => 'object',
						'properties'           => array( 'description' => array( 'type' => 'string' ) ),
						'required'             => array( 'description' ),
						'additionalProperties' => false,
					),
				),
			),
		);
		$res = self::api( $req );
		if ( is_wp_error( $res ) && 'mzseo_thinking' === $res->get_error_code() ) {
			unset( $req['thinking'] ); // ถ้า API ไม่รับการปิด thinking ให้ลองแบบค่าเริ่มต้น.
			$res = self::api( $req );
		}
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		self::count_usage( $res['in'], $res['out'] );
		$desc = self::clean( isset( $res['json']['description'] ) ? $res['json']['description'] : '' );
		$desc = trim( $desc, " \"'“”‘’" );
		if ( mb_strlen( $desc ) < 30 ) {
			return new WP_Error( 'mzseo_post', 'AI Writer ตอบคำอธิบายสั้นเกินไป' );
		}
		$res['desc'] = self::cut( $desc );
		return $res;
	}

	/** เรียก Messages API (HTTP ตรง เพราะโฮสต์ติดตั้ง SDK ไม่ได้ แบบเดียวกับ AI Writer). */
	private static function api( $req ) {
		$s = MZ_AI_Writer::settings();
		$r = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			array(
				'timeout' => 60,
				'headers' => array(
					'x-api-key'         => $s['anthropic_key'],
					'anthropic-version' => self::API_VER,
					'content-type'      => 'application/json',
				),
				'body'    => wp_json_encode( $req ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'mzseo_stop', 'เชื่อมต่อ AI Writer ไม่ได้: ' . $r->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$j    = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== $code ) {
			$msg = isset( $j['error']['message'] ) ? (string) $j['error']['message'] : 'HTTP ' . $code;
			if ( 400 === $code && isset( $req['thinking'] ) && false !== stripos( $msg, 'thinking' ) ) {
				return new WP_Error( 'mzseo_thinking', $msg );
			}
			if ( 400 === $code && false !== stripos( $msg, 'credit' ) ) {
				return new WP_Error( 'mzseo_stop', 'เครดิต AI Writer หมด กรุณาเติมเงินก่อน' );
			}
			$th = array(
				401 => 'API key ของ AI Writer ไม่ถูกต้อง',
				402 => 'เครดิต AI Writer หมด กรุณาเติมเงินก่อน',
				403 => 'API key ของ AI Writer ไม่มีสิทธิ์ใช้โมเดลนี้',
				429 => 'เรียกใช้ถี่เกินไป รอสักครู่แล้วกดต่อ',
				529 => 'ระบบ AI มีผู้ใช้หนาแน่น รอสักครู่แล้วกดต่อ',
			);
			return new WP_Error( 'mzseo_stop', ( isset( $th[ $code ] ) ? $th[ $code ] : 'AI Writer แจ้งข้อผิดพลาด' ) . ' (' . $msg . ')' );
		}
		$stop = isset( $j['stop_reason'] ) ? $j['stop_reason'] : '';
		if ( 'refusal' === $stop ) {
			return new WP_Error( 'mzseo_post', 'AI Writer ไม่เขียนคำอธิบายให้บทความนี้' );
		}
		$text = '';
		foreach ( (array) ( isset( $j['content'] ) ? $j['content'] : array() ) as $block ) {
			if ( isset( $block['type'] ) && 'text' === $block['type'] ) {
				$text .= $block['text'];
			}
		}
		$json = json_decode( $text, true );
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'mzseo_post', 'อ่านคำตอบของ AI Writer ไม่ได้' );
		}
		return array(
			'json' => $json,
			'in'   => isset( $j['usage']['input_tokens'] ) ? (int) $j['usage']['input_tokens'] : 0,
			'out'  => isset( $j['usage']['output_tokens'] ) ? (int) $j['usage']['output_tokens'] : 0,
		);
	}

	/** เขียนคำอธิบายให้บทความที่บันทึกไว้แล้ว แล้วเก็บลง post meta. */
	public static function generate_for( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'post' !== $post->post_type ) {
			return new WP_Error( 'mzseo_post', 'ไม่พบบทความ' );
		}
		$cat = self::primary_category( $post );
		$res = self::ai_describe( $post->post_title, $post->post_content, $cat ? $cat->name : '' );
		if ( is_wp_error( $res ) ) {
			if ( 'mzseo_post' === $res->get_error_code() ) {
				update_post_meta( $post_id, self::META_SKIP, $res->get_error_message() );
			}
			return $res;
		}
		update_post_meta( $post_id, self::META, $res['desc'] );
		delete_post_meta( $post_id, self::META_SKIP );
		do_action( 'litespeed_purge_post', $post_id );
		return $res['desc'];
	}

	private static function today_count() {
		$u = self::usage();
		return wp_date( 'Y-m-d' ) === $u['day'] ? (int) $u['today'] : 0;
	}

	public static function usage() {
		$u = get_option( self::USAGE, array() );
		return array_merge( array( 'count' => 0, 'in' => 0, 'out' => 0, 'day' => '', 'today' => 0 ), is_array( $u ) ? $u : array() );
	}

	private static function count_usage( $in, $out ) {
		$u          = self::usage();
		$today      = wp_date( 'Y-m-d' );
		$u['today'] = $today === $u['day'] ? $u['today'] + 1 : 1;
		$u['day']   = $today;
		$u['count'] = (int) $u['count'] + 1;
		$u['in']    = (int) $u['in'] + (int) $in;
		$u['out']   = (int) $u['out'] + (int) $out;
		update_option( self::USAGE, $u, false );
	}

	/** ค่าใช้จ่ายโดยประมาณ (บาท) จาก token ที่ใช้ไป. */
	public static function cost_thb( $in, $out ) {
		return ( $in * self::PRICE_IN + $out * self::PRICE_OUT ) / 1000000 * self::USD_THB;
	}

	/* ------------------------------------------------------------ บทความใหม่: อัตโนมัติ */

	/** เผยแพร่ (หรือตั้งเวลา) บทความที่ยังไม่มีคำอธิบาย -> ให้ AI เขียนเบื้องหลังใน 1 นาที (ไม่ทำให้การกดเผยแพร่ช้า). */
	public static function on_publish( $new, $old, $post ) {
		if ( 'post' !== $post->post_type || ! in_array( $new, array( 'publish', 'future' ), true ) || in_array( $old, array( 'publish', 'future' ), true ) ) {
			return;
		}
		if ( 'auto' !== self::mode() || ! self::on() || '' !== self::saved_desc( $post->ID ) || true !== self::ai_ready() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK, array( (int) $post->ID ) ) ) {
			wp_schedule_single_event( time() + 60, self::HOOK, array( (int) $post->ID ) );
		}
	}

	public static function cron_generate( $post_id ) {
		if ( 'auto' === self::mode() && self::on() && '' === self::saved_desc( $post_id ) ) {
			self::generate_for( (int) $post_id );
		}
	}

	/* ------------------------------------------------------------ กล่อง SEO ในหน้าแก้ไขบทความ */

	public static function meta_box() {
		if ( ! self::on() ) {
			return;
		}
		add_meta_box( 'mz-seo', 'SEO: คำอธิบายในผลค้นหา Google', array( __CLASS__, 'render_box' ), 'post', 'normal', 'high' );
	}

	public static function render_box( $post ) {
		$own   = (string) get_post_meta( $post->ID, self::META, true );
		$ai    = (string) get_post_meta( $post->ID, self::META_AI, true );
		$val   = '' !== trim( $own ) ? $own : $ai;
		$ready = self::ai_ready();
		$can   = true === $ready && self::user_can_ai();
		wp_nonce_field( 'mz_seo_box', 'mz_seo_nonce' );
		?>
		<div class="mzseo-box">
			<p style="margin-top:0">ข้อความสั้น ๆ ใต้ลิงก์ใน Google และตอนแชร์ลง Facebook / LINE ควรยาว 90-160 ตัวอักษร
				<?php echo 'auto' === self::mode() ? 'ถ้าเว้นว่างไว้ AI Writer จะเขียนให้เองหลังเผยแพร่' : 'ถ้าเว้นว่างไว้ จะใช้ข้อความต้นบทความแทน'; ?></p>
			<textarea name="mz_seo_desc" id="mz-seo-desc" rows="3" style="width:100%" maxlength="300" placeholder="<?php echo esc_attr( self::post_desc( $post ) ); ?>"><?php echo esc_textarea( $val ); ?></textarea>
			<p style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:6px 0">
				<span id="mz-seo-count"></span>
				<?php if ( $can ) : ?>
					<button type="button" class="button" id="mz-seo-ai" data-post="<?php echo (int) $post->ID; ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'mz_seo_ai' ) ); ?>">✨ ให้ AI Writer เขียน</button>
					<span id="mz-seo-status" aria-live="polite"></span>
				<?php elseif ( true !== $ready ) : ?>
					<span style="color:#646970">AI เขียนให้ไม่ได้: <?php echo esc_html( $ready ); ?></span>
				<?php endif; ?>
			</p>
			<div style="border:1px solid #dcdcde;border-radius:8px;padding:10px 12px;max-width:600px;font-family:arial,sans-serif">
				<div style="color:#1a0dab;font-size:18px;line-height:1.3" id="mz-seo-pv-title"><?php echo esc_html( get_the_title( $post ) ); ?></div>
				<div style="color:#006621;font-size:13px"><?php echo esc_html( preg_replace( '#^https?://#', '', home_url() ) ); ?></div>
				<div style="color:#4d5156;font-size:14px;line-height:1.5" id="mz-seo-pv"></div>
			</div>
		</div>
		<script>
		(function () {
			var ta = document.getElementById('mz-seo-desc'), cnt = document.getElementById('mz-seo-count'), pv = document.getElementById('mz-seo-pv');
			function upd() {
				var n = Array.from(ta.value.trim()).length;
				cnt.textContent = n + ' ตัวอักษร' + (n === 0 ? '' : (n < 70 ? ' (สั้นไป)' : (n > 160 ? ' (ยาวไป Google จะตัด)' : ' (พอดี)')));
				cnt.style.color = n === 0 || (n >= 70 && n <= 160) ? '#007017' : '#b32d2e';
				pv.textContent = ta.value.trim() || ta.getAttribute('placeholder');
			}
			ta.addEventListener('input', upd); upd();
			var btn = document.getElementById('mz-seo-ai');
			if (!btn) { return; }
			var st = document.getElementById('mz-seo-status');
			btn.addEventListener('click', function () {
				var fd = new FormData(), title = '', content = '';
				try {
					var ed = window.wp && wp.data && wp.data.select('core/editor');
					if (ed) { title = ed.getEditedPostAttribute('title') || ''; content = ed.getEditedPostContent() || ''; }
				} catch (e) {}
				if (!title && document.getElementById('title')) { title = document.getElementById('title').value; }
				if (!content && document.getElementById('content')) { content = document.getElementById('content').value; }
				fd.append('action', 'mz_seo_ai'); fd.append('post', btn.dataset.post); fd.append('_ajax_nonce', btn.dataset.nonce);
				fd.append('title', title); fd.append('content', content);
				btn.disabled = true; st.textContent = 'AI Writer กำลังเขียน…'; st.style.color = '';
				fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
					if (j && j.success) { ta.value = j.data.desc; upd(); st.textContent = 'เขียนแล้ว ตรวจแล้วกดบันทึก/อัปเดตบทความ'; st.style.color = '#007017'; }
					else { st.textContent = (j && j.data && j.data.message) || 'เขียนไม่สำเร็จ'; st.style.color = '#b32d2e'; }
				}).catch(function () { st.textContent = 'เขียนไม่สำเร็จ ลองใหม่'; st.style.color = '#b32d2e'; }).then(function () { btn.disabled = false; });
			});
		})();
		</script>
		<?php
	}

	public static function save_box( $post_id, $post ) {
		if ( ! isset( $_POST['mz_seo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mz_seo_nonce'] ) ), 'mz_seo_box' ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! isset( $_POST['mz_seo_desc'] ) ) {
			return;
		}
		$d  = self::clean( sanitize_textarea_field( wp_unslash( $_POST['mz_seo_desc'] ) ) );
		$ai = self::clean( (string) get_post_meta( $post_id, self::META_AI, true ) );
		if ( '' === $d ) {
			delete_post_meta( $post_id, self::META );
		} elseif ( $d !== $ai || '' !== (string) get_post_meta( $post_id, self::META, true ) ) {
			update_post_meta( $post_id, self::META, mb_substr( $d, 0, 300 ) );
		}
	}

	/** ปุ่ม "ให้ AI Writer เขียน" ในหน้าแก้ไขบทความ: ใช้หัวข้อ/เนื้อหาที่กำลังแก้ (ยังไม่ต้องบันทึก) ไม่เขียนทับจนกว่าจะกดบันทึก. */
	public static function ajax_one() {
		check_ajax_referer( 'mz_seo_ai' );
		$id = isset( $_POST['post'] ) ? (int) $_POST['post'] : 0;
		if ( ! $id || ! current_user_can( 'edit_post', $id ) || ! self::user_can_ai() ) {
			wp_send_json_error( array( 'message' => 'ไม่มีสิทธิ์ใช้ AI Writer' ), 403 );
		}
		$post    = get_post( $id );
		$title   = isset( $_POST['title'] ) ? wp_unslash( $_POST['title'] ) : ''; // phpcs:ignore -- ทำความสะอาดใน clean().
		$content = isset( $_POST['content'] ) ? wp_unslash( $_POST['content'] ) : ''; // phpcs:ignore
		if ( '' === trim( $title ) && $post ) {
			$title = $post->post_title;
		}
		if ( '' === trim( self::clean( $content ) ) && $post ) {
			$content = $post->post_content;
		}
		$cat = $post ? self::primary_category( $post ) : null;
		$res = self::ai_describe( $title, $content, $cat ? $cat->name : '' );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array( 'desc' => $res['desc'] ) );
	}

	/* ------------------------------------------------------------ เติมย้อนหลัง */

	/** query args ของบทความที่ยังไม่มีคำอธิบาย. $scope: 'migrated' (ที่ย้ายมาจากเว็บเดิม) หรือ 'all'. */
	private static function missing_args( $scope, $limit ) {
		$args = array(
			'post_type'              => 'post',
			'post_status'            => array( 'publish', 'future', 'draft', 'pending', 'private' ),
			'posts_per_page'         => $limit,
			'fields'                 => 'ids',
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'no_found_rows'          => $limit > 0,
			'update_post_term_cache' => false,
			'meta_query'             => array(
				'relation' => 'AND',
				array(
					'relation' => 'OR',
					array( 'key' => self::META, 'compare' => 'NOT EXISTS' ),
					array( 'key' => self::META, 'value' => '' ),
				),
				array(
					'relation' => 'OR',
					array( 'key' => self::META_AI, 'compare' => 'NOT EXISTS' ),
					array( 'key' => self::META_AI, 'value' => '' ),
				),
				array( 'key' => self::META_SKIP, 'compare' => 'NOT EXISTS' ),
			),
		);
		if ( 'migrated' === $scope ) {
			$args['tag'] = self::MIGRATED;
		}
		return $args;
	}

	private static function count_query( $args ) {
		$args['posts_per_page'] = 1;
		$args['no_found_rows']  = false;
		$q                      = new WP_Query( $args );
		return (int) $q->found_posts;
	}

	/** จำนวนบทความ: total, missing, migrated_missing, skipped. */
	public static function counts() {
		$c = wp_cache_get( 'counts', 'mz_seo' );
		if ( is_array( $c ) ) {
			return $c;
		}
		$all     = self::missing_args( 'all', 1 );
		$total   = $all;
		$skipped = $all;
		unset( $total['meta_query'] );
		$skipped['meta_query'] = array( array( 'key' => self::META_SKIP, 'compare' => 'EXISTS' ) );
		$c                     = array(
			'total'            => self::count_query( $total ),
			'missing'          => self::count_query( $all ),
			'migrated_missing' => self::count_query( self::missing_args( 'migrated', 1 ) ),
			'skipped'          => self::count_query( $skipped ),
		);
		$c['missing']         += $c['skipped']; // ข้ามไว้ก็ยังนับว่ายังไม่มีคำอธิบาย.
		wp_cache_set( 'counts', $c, 'mz_seo', 30 );
		return $c;
	}

	/** เติมย้อนหลังทีละชุด (เบราว์เซอร์เรียกซ้ำจนหมด หรือจนกดหยุด). */
	public static function ajax_backfill() {
		check_ajax_referer( 'mz_seo_backfill' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'ไม่มีสิทธิ์' ), 403 );
		}
		$scope = isset( $_POST['scope'] ) && 'all' === $_POST['scope'] ? 'all' : 'migrated';
		$ready = self::ai_ready();
		if ( true !== $ready ) {
			wp_send_json_error( array( 'message' => $ready ) );
		}
		$q    = new WP_Query( self::missing_args( $scope, self::BATCH ) );
		$done = array();
		$stop = '';
		foreach ( $q->posts as $id ) {
			$r = self::generate_for( $id );
			if ( is_wp_error( $r ) ) {
				$done[] = array( 'id' => $id, 'title' => get_the_title( $id ), 'ok' => false, 'text' => $r->get_error_message() );
				if ( 'mzseo_stop' === $r->get_error_code() ) {
					$stop = $r->get_error_message();
					break;
				}
				continue;
			}
			$done[] = array( 'id' => $id, 'title' => get_the_title( $id ), 'ok' => true, 'text' => $r );
		}
		wp_cache_delete( 'counts', 'mz_seo' );
		$left = self::count_query( self::missing_args( $scope, 1 ) );
		$u    = self::usage();
		wp_send_json_success(
			array(
				'done' => $done,
				'left' => $stop ? $left : ( $q->posts ? $left : 0 ),
				'stop' => $stop,
				'cost' => number_format_i18n( self::cost_thb( $u['in'], $u['out'] ), 2 ),
			)
		);
	}

	/* ------------------------------------------------------------ หน้าตั้งค่า (Package Control > SEO) */

	public static function menu() {
		$parent = class_exists( 'MZ_Control_Panel' ) ? MZ_Control_Panel::SLUG : 'options-general.php';
		add_submenu_page( $parent, 'SEO', 'SEO', self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function save_settings() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'mz_seo_settings' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$s                  = self::settings();
		$s['home_desc']     = isset( $_POST['home_desc'] ) ? mb_substr( self::clean( sanitize_textarea_field( wp_unslash( $_POST['home_desc'] ) ) ), 0, 300 ) : '';
		$s['default_image'] = isset( $_POST['default_image'] ) ? esc_url_raw( trim( wp_unslash( $_POST['default_image'] ) ), array( 'http', 'https' ) ) : '';
		update_option( self::OPT, $s, true );
		do_action( 'litespeed_purge_all' );
		wp_safe_redirect( add_query_arg( 'saved', '1', admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'ไม่มีสิทธิ์เข้าหน้านี้' );
		}
		$s     = self::settings();
		$c     = self::counts();
		$u     = self::usage();
		$ready = self::ai_ready();
		$modes = array( 'auto' => 'เปิด + AI เขียนให้อัตโนมัติ', 'manual' => 'เปิด (AI เขียนเมื่อกดเท่านั้น)', 'off' => 'ปิด' );
		echo '<div class="wrap mzseo"><h1>SEO</h1>';
		if ( ! empty( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>บันทึกแล้ว</p></div>';
		}
		if ( defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) ) {
			echo '<div class="notice notice-warning"><p>เว็บนี้มีปลั๊กอิน SEO ตัวอื่น (Yoast / Rank Math) อยู่ ไฟล์นี้จึงไม่ใส่แท็กซ้ำ</p></div>';
		}
		echo '<p>สถานะ: <strong>' . esc_html( $modes[ self::mode() ] ) . '</strong> &nbsp; <a href="' . esc_url( admin_url( 'admin.php?page=mz-control#mzc-seo' ) ) . '">เปลี่ยนที่ Package Control &rarr;</a></p>';
		echo '<p>ทำให้: meta description, Open Graph (ภาพ + สรุปตอนแชร์ Facebook / LINE), schema บทความข่าว (NewsArticle + breadcrumb), sitemap ที่ <a href="' . esc_url( home_url( '/wp-sitemap.xml' ) ) . '" target="_blank" rel="noopener">wp-sitemap.xml</a> (บทความ หน้า หมวดหมู่ พร้อมวันที่แก้ไขล่าสุด)</p>';

		echo '<h2>เติมคำอธิบายให้บทความเก่า</h2>';
		echo '<p>มีคำอธิบายแล้ว <strong>' . esc_html( number_format_i18n( $c['total'] - $c['missing'] ) ) . '</strong> จาก ' . esc_html( number_format_i18n( $c['total'] ) ) . ' บทความ';
		if ( $c['skipped'] ) {
			echo ' (AI ข้ามไป ' . esc_html( number_format_i18n( $c['skipped'] ) ) . ' บทความเพราะไม่มีเนื้อหาให้สรุป)';
		}
		echo '<br>AI Writer เขียนเฉพาะบทความที่ยังไม่มีคำอธิบาย ไม่ทับของที่เขียนไว้แล้ว ทำทีละ ' . (int) self::BATCH . ' บทความจนครบ (กดหยุดได้ทุกเมื่อ) ค่าใช้จ่ายประมาณ 0.01-0.05 บาทต่อบทความ</p>';
		if ( true !== $ready ) {
			echo '<p style="color:#b32d2e">ยังใช้ AI ไม่ได้: ' . esc_html( $ready ) . '</p>';
		} else {
			echo '<p class="mzseo-actions">';
			echo '<button type="button" class="button button-primary" data-scope="migrated"' . disabled( 0, $c['migrated_missing'], false ) . '>เติมให้บทความที่ย้ายมาจากเว็บเดิม (' . esc_html( number_format_i18n( $c['migrated_missing'] ) ) . ')</button> ';
			echo '<button type="button" class="button" data-scope="all"' . disabled( 0, $c['missing'] - $c['skipped'], false ) . '>เติมให้ทุกบทความที่ยังไม่มี (' . esc_html( number_format_i18n( $c['missing'] - $c['skipped'] ) ) . ')</button> ';
			echo '<button type="button" class="button" id="mzseo-stop" hidden>หยุด</button></p>';
			echo '<p id="mzseo-status" aria-live="polite"></p><ol id="mzseo-log" class="mzseo-log"></ol>';
		}
		echo '<p class="description">ใช้ไปทั้งหมด ' . esc_html( number_format_i18n( $u['count'] ) ) . ' ครั้ง ประมาณ ' . esc_html( number_format_i18n( self::cost_thb( $u['in'], $u['out'] ), 2 ) ) . ' บาท (ไม่นับรวมโควตาบทความของ AI Writer) จำกัดวันละ ' . (int) self::DAILY_CAP . ' ครั้ง</p>';

		echo '<h2>ตั้งค่า</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'mz_seo_settings' );
		echo '<input type="hidden" name="action" value="mz_seo_settings"><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="home_desc">คำอธิบายหน้าแรก</label></th><td><textarea name="home_desc" id="home_desc" rows="3" class="large-text" maxlength="300" placeholder="' . esc_attr( get_bloginfo( 'description' ) ) . '">' . esc_textarea( $s['home_desc'] ) . '</textarea><p class="description">เว้นว่าง = ใช้คำโปรยของเว็บ (ตั้งค่า &gt; ทั่วไป) ควรยาว 90-160 ตัวอักษร</p></td></tr>';
		echo '<tr><th scope="row"><label for="default_image">ภาพเริ่มต้นตอนแชร์</label></th><td><input type="url" name="default_image" id="default_image" class="large-text" value="' . esc_attr( $s['default_image'] ) . '" placeholder="https://.../share-1200x630.jpg"><p class="description">ใช้กับหน้าแรก หน้าหมวด และบทความที่ไม่มีภาพปก ขนาดแนะนำ 1200×630 (เว้นว่าง = ใช้ไอคอนเว็บ)</p></td></tr>';
		echo '</table>';
		submit_button( 'บันทึก' );
		echo '</form></div>';
		if ( true === $ready ) {
			self::backfill_script();
		}
	}

	private static function backfill_script() {
		?>
		<style>.mzseo-log{max-height:360px;overflow:auto;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:8px 8px 8px 32px}.mzseo-log:empty{display:none}.mzseo-log li{margin:0 0 6px}.mzseo-log .bad{color:#b32d2e}.mzseo-log small{display:block;color:#50575e}</style>
		<script>
		(function () {
			var nonce = <?php echo wp_json_encode( wp_create_nonce( 'mz_seo_backfill' ) ); ?>;
			var btns = document.querySelectorAll('.mzseo-actions [data-scope]'), stopBtn = document.getElementById('mzseo-stop');
			var st = document.getElementById('mzseo-status'), log = document.getElementById('mzseo-log'), stop = false, n = 0;
			function busy(b) { btns.forEach(function (x) { x.disabled = b; }); stopBtn.hidden = !b; }
			function add(item) {
				var li = document.createElement('li'), a = document.createElement('a'), sm = document.createElement('small');
				a.href = 'post.php?action=edit&post=' + item.id; a.textContent = item.title || ('#' + item.id); a.target = '_blank';
				sm.textContent = item.text; if (!item.ok) { li.className = 'bad'; }
				li.appendChild(a); li.appendChild(sm); log.appendChild(li); log.scrollTop = log.scrollHeight;
			}
			function run(scope) {
				var fd = new FormData();
				fd.append('action', 'mz_seo_backfill'); fd.append('scope', scope); fd.append('_ajax_nonce', nonce);
				fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
					if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || 'เกิดข้อผิดพลาด'); }
					j.data.done.forEach(function (it) { add(it); if (it.ok) { n++; } });
					st.textContent = 'เขียนแล้ว ' + n + ' บทความ เหลือ ' + j.data.left + ' (ค่าใช้จ่ายสะสมประมาณ ' + j.data.cost + ' บาท)';
					if (j.data.stop) { throw new Error(j.data.stop); }
					if (j.data.left > 0 && j.data.done.length && !stop) { run(scope); return; }
					st.textContent += stop ? ' หยุดแล้ว' : ' เสร็จแล้ว';
					busy(false);
				}).catch(function (e) { st.textContent = 'หยุด: ' + e.message + ' (เขียนไปแล้ว ' + n + ' บทความ กดอีกครั้งเพื่อทำต่อ)'; busy(false); });
			}
			btns.forEach(function (b) { b.addEventListener('click', function () { stop = false; n = 0; busy(true); st.textContent = 'AI Writer กำลังเขียน…'; run(b.dataset.scope); }); });
			stopBtn.addEventListener('click', function () { stop = true; st.textContent = 'กำลังหยุดหลังชุดนี้…'; });
		})();
		</script>
		<?php
	}
}

MZ_SEO::init();
