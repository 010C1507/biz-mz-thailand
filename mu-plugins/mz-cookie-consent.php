<?php
/**
 * Plugin Name: MZ Cookie Consent (PDPA)
 * Description: แบนเนอร์ขอความยินยอมใช้คุกกี้ตาม PDPA: ยอมรับทั้งหมด / ปฏิเสธ / ตั้งค่า แยกประเภท (จำเป็น, สถิติ, สื่อภายนอก)
 *   และยังไม่โหลด YouTube, Facebook หรือสคริปต์สถิติจนกว่าผู้ใช้จะยินยอม พร้อมหน้านโยบายความเป็นส่วนตัว
 * Version: 1.0.0
 *
 * วางไว้ใน wp-content/mu-plugins/ เมนู: wp-admin > Package Control > คุกกี้ PDPA (เฉพาะ Administrator)
 * ค่า:   option mz_cookie   (mode on/off, ข้อความ, หน้านโยบาย, version ของความยินยอม)
 *        option mz_cookie_stats (ยอดกดเลือกรายวัน ไม่ระบุตัวตน เก็บ 180 วัน)
 * คุกกี้ที่ตั้ง: mz_consent = v{version}.a{0|1}.m{0|1}.{รหัสสุ่ม}.{เวลา} อายุ 12 เดือน
 * วิธีบล็อก:
 *   - iframe/script จากโดเมนภายนอก (YouTube, Facebook, Instagram, TikTok, X, Google Maps, Vimeo, Spotify) ใน HTML ของหน้า
 *     ถูกเปลี่ยน src เป็น data-mzc-src ตั้งแต่ฝั่งเซิร์ฟเวอร์ (แคชได้ เพราะทุกคนได้ HTML เดียวกัน) แล้ว JS ค่อยโหลดเมื่อยินยอม
 *   - วิดีโอที่สร้างด้วย JS ตอนกดเล่น (ส่วนวิดีโอล่าสุด, YouTube feed) ถูกดักคลิกและถามก่อนเล่น
 *   - สคริปต์อื่นรอได้ด้วย window.MZConsent.when('analytics'|'media', fn) (สถิติแบนเนอร์ 1.2.0 ใช้แบบนี้)
 * ถอนการติดตั้ง: ลบไฟล์นี้ (เว็บกลับไปโหลดทุกอย่างทันทีแบบเดิม) หน้า "นโยบายความเป็นส่วนตัว" ยังอยู่
 */

defined( 'ABSPATH' ) || exit;

final class MZ_Cookie_Consent {

	const VERSION = '1.0.0';
	const OPT     = 'mz_cookie';
	const STATS   = 'mz_cookie_stats';
	const SLUG    = 'mz-cookie';
	const CAP     = 'manage_options';
	const COOKIE  = 'mz_consent';

	/** โดเมนที่ต้องได้รับความยินยอม "สื่อภายนอก" ก่อนโหลด => ชื่อที่แสดง. */
	public static function providers() {
		return apply_filters(
			'mz_cookie_providers',
			array(
				'youtube.com'          => 'YouTube',
				'youtube-nocookie.com' => 'YouTube',
				'youtu.be'             => 'YouTube',
				'facebook.com'         => 'Facebook',
				'facebook.net'         => 'Facebook',
				'fb.com'               => 'Facebook',
				'instagram.com'        => 'Instagram',
				'tiktok.com'           => 'TikTok',
				'twitter.com'          => 'X (Twitter)',
				'x.com'                => 'X (Twitter)',
				'twimg.com'            => 'X (Twitter)',
				'vimeo.com'            => 'Vimeo',
				'spotify.com'          => 'Spotify',
				'maps.google.com'      => 'Google Maps',
				'google.com/maps'      => 'Google Maps',
			)
		);
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'ensure_page' ), 20 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_mz_cookie_save', array( __CLASS__, 'save' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_shortcode( 'mz_cookie_settings', array( __CLASS__, 'shortcode' ) );
		if ( self::is_on() ) {
			add_action( 'template_redirect', array( __CLASS__, 'start_buffer' ), 0 );
			add_action( 'wp_head', array( __CLASS__, 'head' ), 1 );
			add_action( 'wp_footer', array( __CLASS__, 'footer' ), 5 );
		}
	}

	/* ------------------------------------------------------------ ค่า */

	public static function defaults() {
		return array(
			'mode'    => 'on',
			'version' => 1,
			'page_id' => 0,
			'title'   => 'เว็บไซต์นี้ใช้คุกกี้',
			'text'    => 'เราใช้คุกกี้ที่จำเป็นเพื่อให้เว็บทำงาน และขอความยินยอมใช้คุกกี้เพื่อวัดผลแบนเนอร์ และแสดงวิดีโอหรือโพสต์จาก YouTube และ Facebook คุณเลือกได้เองและเปลี่ยนใจได้ทุกเมื่อที่ "ตั้งค่าคุกกี้" ท้ายเว็บ',
		);
	}

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	public static function mode() {
		return 'off' === self::settings()['mode'] ? 'off' : 'on';
	}

	public static function is_on() {
		return 'on' === self::mode();
	}

	/** ใช้จาก Package Control ด้วย. */
	public static function set_mode( $mode ) {
		$s         = self::settings();
		$s['mode'] = 'off' === $mode ? 'off' : 'on';
		update_option( self::OPT, $s, true );
		do_action( 'litespeed_purge_all' );
	}

	public static function summary() {
		$s     = self::settings();
		$stats = self::stats_sum( 30 );
		$total = array_sum( $stats );
		$txt   = 'ชุดความยินยอม v' . (int) $s['version'];
		if ( $total ) {
			$txt .= ' · 30 วัน: ยอมรับทั้งหมด ' . number_format_i18n( $stats['all'] ) . ', ปฏิเสธ ' . number_format_i18n( $stats['none'] ) . ', เลือกเอง ' . number_format_i18n( $stats['custom'] );
		}
		return $txt;
	}

	public static function policy_url() {
		$id = (int) self::settings()['page_id'];
		if ( ! $id ) {
			$id = (int) get_option( 'wp_page_for_privacy_policy' );
		}
		return ( $id && 'publish' === get_post_status( $id ) ) ? get_permalink( $id ) : '';
	}

	/* ------------------------------------------------------------ หน้านโยบาย */

	/** สร้างหน้า "นโยบายความเป็นส่วนตัว" ครั้งเดียว ถ้ายังไม่มีหน้าที่ตั้งไว้. */
	public static function ensure_page() {
		$s = self::settings();
		if ( $s['page_id'] && get_post( $s['page_id'] ) ) {
			return;
		}
		if ( ! add_option( 'mz_cookie_page_lock', time(), '', false ) ) {
			$t = (int) get_option( 'mz_cookie_page_lock' );
			if ( time() - $t < 60 ) {
				return; // อีก request กำลังสร้างอยู่.
			}
			update_option( 'mz_cookie_page_lock', time(), false );
		}
		$existing = get_page_by_path( 'privacy-policy' );
		if ( $existing && 'publish' === $existing->post_status && false !== strpos( $existing->post_content, 'mz_cookie_settings' ) ) {
			$id = $existing->ID;
		} else {
			$id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => 'นโยบายความเป็นส่วนตัวและการใช้คุกกี้',
					'post_name'    => $existing ? 'privacy-cookie-policy' : 'privacy-policy',
					'post_content' => self::policy_content(),
					'post_author'  => self::admin_id(),
					'comment_status' => 'closed',
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				delete_option( 'mz_cookie_page_lock' );
				return;
			}
		}
		$s['page_id'] = (int) $id;
		update_option( self::OPT, $s, true );
		update_option( 'wp_page_for_privacy_policy', (int) $id );
		delete_option( 'mz_cookie_page_lock' );
		do_action( 'litespeed_purge_all' );
	}

	private static function admin_id() {
		$u = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		return $u ? (int) $u[0] : 0;
	}

	/** เนื้อหาเริ่มต้นของหน้านโยบาย (แก้ไขต่อได้ในหน้าแก้ไขเพจ). */
	public static function policy_content() {
		$site    = get_bloginfo( 'name' );
		$contact = home_url( '/contact/' );
		$p       = function ( $t ) {
			return "<!-- wp:paragraph -->\n<p>$t</p>\n<!-- /wp:paragraph -->\n\n";
		};
		$h       = function ( $t ) {
			return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">$t</h2>\n<!-- /wp:heading -->\n\n";
		};
		$ul      = function ( $items ) {
			return "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode( '', array_map( function ( $i ) {
				return "<!-- wp:list-item -->\n<li>$i</li>\n<!-- /wp:list-item -->";
			}, $items ) ) . "</ul>\n<!-- /wp:list -->\n\n";
		};
		$site_e = esc_html( $site );
		$c      = $p( 'ปรับปรุงล่าสุด: ' . esc_html( wp_date( 'j F Y' ) ) );
		$c     .= $p( "เว็บไซต์ {$site_e} (\"เรา\") ให้ความสำคัญกับข้อมูลส่วนบุคคลของผู้ใช้งาน นโยบายนี้อธิบายว่าเราเก็บ ใช้ และเปิดเผยข้อมูลอะไร เพื่ออะไร และคุณมีสิทธิอะไรบ้าง ตามพระราชบัญญัติคุ้มครองข้อมูลส่วนบุคคล พ.ศ. 2562 (PDPA)" );

		$c .= $h( '1. ผู้ควบคุมข้อมูลส่วนบุคคล' );
		$c .= $p( "{$site_e} เป็นผู้ควบคุมข้อมูลส่วนบุคคลที่เก็บผ่านเว็บไซต์นี้ ติดต่อเราได้ที่หน้า <a href=\"" . esc_url( $contact ) . '">ติดต่อเรา</a>' );

		$c .= $h( '2. ข้อมูลที่เราเก็บ' );
		$c .= $ul(
			array(
				'<strong>ข้อมูลที่คุณให้เรา</strong> เช่น ชื่อ อีเมล เบอร์โทร และข้อความ เมื่อคุณติดต่อเรา แสดงความคิดเห็น หรือสมัครรับข่าวสาร',
				'<strong>ข้อมูลทางเทคนิค</strong> เช่น หมายเลข IP ชนิดเบราว์เซอร์ และเวลาที่เข้าใช้ ซึ่งเซิร์ฟเวอร์บันทึกโดยอัตโนมัติเพื่อความปลอดภัยและแก้ปัญหาของระบบ',
				'<strong>คุกกี้และเทคโนโลยีคล้ายกัน</strong> ตามรายละเอียดในข้อ 4',
			)
		);

		$c .= $h( '3. วัตถุประสงค์และฐานทางกฎหมาย' );
		$c .= $ul(
			array(
				'ให้บริการเว็บไซต์ จดจำการตั้งค่าของคุณ และรักษาความปลอดภัย (ประโยชน์โดยชอบด้วยกฎหมาย)',
				'ตอบกลับการติดต่อ การลงโฆษณา หรือการส่งข่าวประชาสัมพันธ์ (การดำเนินการตามคำขอของคุณ)',
				'ส่งข่าวสารให้ผู้ที่สมัครรับ (ความยินยอม ยกเลิกได้ทุกเมื่อ)',
				'นับยอดการแสดงและการคลิกแบนเนอร์โฆษณาเป็นยอดรวม เพื่อรายงานผลให้ผู้ลงโฆษณา (ความยินยอม)',
				'แสดงวิดีโอและโพสต์จาก YouTube และ Facebook ภายในเว็บไซต์ (ความยินยอม)',
			)
		);

		$c .= $h( '4. คุกกี้ที่เราใช้' );
		$c .= $p( 'คุกกี้คือไฟล์ขนาดเล็กที่เว็บไซต์บันทึกไว้ในเบราว์เซอร์ของคุณ เราแบ่งคุกกี้เป็น 3 ประเภท และจะใช้ประเภทที่ไม่จำเป็นก็ต่อเมื่อคุณยินยอมเท่านั้น' );
		$c .= "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><thead><tr><th>ประเภท</th><th>ใช้ทำอะไร</th><th>ต้องได้รับความยินยอม</th></tr></thead><tbody>"
			. '<tr><td><strong>จำเป็น</strong></td><td>จดจำการเลือกคุกกี้ของคุณ (คุกกี้ mz_consent อายุ 12 เดือน) จดจำโหมดสว่าง/มืด (เก็บในเบราว์เซอร์) และการเข้าสู่ระบบของทีมงาน</td><td>ไม่ต้อง เพราะเว็บทำงานไม่ได้หากไม่มี</td></tr>'
			. '<tr><td><strong>สถิติ</strong></td><td>นับยอดการเห็นและการคลิกแบนเนอร์โฆษณา เก็บเป็นยอดรวมรายวัน ไม่เก็บ IP หรือข้อมูลที่ระบุตัวคุณ</td><td>ต้อง</td></tr>'
			. '<tr><td><strong>สื่อภายนอกและโซเชียลมีเดีย</strong></td><td>แสดงวิดีโอ YouTube และกล่องโพสต์ Facebook ผู้ให้บริการเหล่านี้อาจตั้งคุกกี้และเก็บข้อมูลการใช้งานตามนโยบายของตนเอง</td><td>ต้อง</td></tr>'
			. "</tbody></table></figure>\n<!-- /wp:table -->\n\n";
		$c .= $p( 'คุณเปลี่ยนการตั้งค่าหรือถอนความยินยอมได้ทุกเมื่อ: [mz_cookie_settings] หรือที่ลิงก์ "ตั้งค่าคุกกี้" ท้ายทุกหน้า นอกจากนี้ยังลบหรือบล็อกคุกกี้ได้จากการตั้งค่าเบราว์เซอร์' );

		$c .= $h( '5. การเปิดเผยข้อมูล' );
		$c .= $p( 'เราไม่ขายข้อมูลส่วนบุคคลของคุณ เราอาจเปิดเผยข้อมูลให้ผู้ให้บริการที่จำเป็นต่อการทำงานของเว็บไซต์ ได้แก่ ผู้ให้บริการโฮสติ้ง และเมื่อคุณยินยอม Google (YouTube) และ Meta (Facebook) ซึ่งอาจประมวลผลข้อมูลนอกประเทศไทยภายใต้มาตรการคุ้มครองของผู้ให้บริการนั้น รวมถึงหน่วยงานรัฐเมื่อกฎหมายกำหนด' );

		$c .= $h( '6. ระยะเวลาเก็บรักษา' );
		$c .= $p( 'เราเก็บข้อมูลเท่าที่จำเป็นตามวัตถุประสงค์ เช่น ข้อมูลการติดต่อเก็บไม่เกิน 2 ปีนับจากการติดต่อครั้งล่าสุด บันทึกของเซิร์ฟเวอร์เก็บตามรอบของผู้ให้บริการโฮสติ้ง และคุกกี้ความยินยอมมีอายุ 12 เดือน' );

		$c .= $h( '7. สิทธิของคุณ' );
		$c .= $p( 'ภายใต้ PDPA คุณมีสิทธิขอเข้าถึงและขอสำเนาข้อมูล ขอให้โอนย้ายข้อมูล คัดค้านการประมวลผล ขอให้ลบหรือทำลาย ขอให้ระงับการใช้ ขอให้แก้ไขให้ถูกต้อง และถอนความยินยอมได้ทุกเมื่อ (การถอนไม่กระทบสิ่งที่ทำไปก่อนหน้า) ใช้สิทธิได้ผ่านหน้า <a href="' . esc_url( $contact ) . '">ติดต่อเรา</a> เราจะตอบภายใน 30 วัน และคุณมีสิทธิร้องเรียนต่อสำนักงานคณะกรรมการคุ้มครองข้อมูลส่วนบุคคล (สคส.)' );

		$c .= $h( '8. ความปลอดภัยของข้อมูล' );
		$c .= $p( 'เราใช้การเชื่อมต่อแบบเข้ารหัส (HTTPS) จำกัดสิทธิ์ผู้ที่เข้าถึงระบบหลังบ้าน และสำรองข้อมูลอย่างสม่ำเสมอ' );

		$c .= $h( '9. การเปลี่ยนแปลงนโยบาย' );
		$c .= $p( 'เราอาจปรับปรุงนโยบายนี้เป็นครั้งคราว โดยแสดงวันที่ปรับปรุงล่าสุดไว้ด้านบน หากเปลี่ยนแปลงเรื่องคุกกี้อย่างมีนัยสำคัญ เราจะขอความยินยอมจากคุณใหม่' );

		return $c;
	}

	/* ------------------------------------------------------------ หน้าเว็บ */

	public static function shortcode() {
		return '<a href="#mz-cookie-settings" class="mz-cookie-settings">ตั้งค่าคุกกี้</a>';
	}

	private static function skip_request() {
		return is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| is_feed() || is_robots() || is_customize_preview() || is_embed() || ( function_exists( 'is_favicon' ) && is_favicon() );
	}

	public static function start_buffer() {
		if ( self::skip_request() ) {
			return;
		}
		ob_start( array( __CLASS__, 'filter_html' ) );
	}

	/** host + path ของ URL ตรงกับผู้ให้บริการในรายการไหม คืนชื่อผู้ให้บริการหรือ ''. */
	public static function provider_of( $url ) {
		$url = html_entity_decode( (string) $url, ENT_QUOTES );
		if ( ! preg_match( '#^(?:https?:)?//([^/?\#:]+)(/[^?\#]*)?#i', trim( $url ), $m ) ) {
			return '';
		}
		$host = strtolower( $m[1] );
		$path = isset( $m[2] ) ? strtolower( $m[2] ) : '';
		foreach ( self::providers() as $dom => $name ) {
			$parts = explode( '/', $dom, 2 );
			$d     = $parts[0];
			if ( $host === $d || substr( $host, -strlen( '.' . $d ) ) === '.' . $d ) {
				if ( isset( $parts[1] ) && 0 !== strpos( $path, '/' . $parts[1] ) ) {
					continue;
				}
				return $name;
			}
		}
		return '';
	}

	/** เปลี่ยน src ของ iframe/script ภายนอกเป็น data-mzc-src (JS โหลดให้เมื่อยินยอม). */
	public static function filter_html( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<html' ) ) {
			return $html;
		}
		$attr  = '#\ssrc\s*=\s*(["\'])(.*?)\1#is';
		$parts = preg_split( '#(<script\b[^>]*>.*?</script>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $html; // regex ล้มเหลว (หน้าใหญ่ผิดปกติ): ส่งหน้าเดิม ดีกว่าหน้าเปล่า.
		}
		foreach ( $parts as $i => $part ) {
			// ส่วนคี่ = บล็อก <script> ทั้งก้อน: แก้แค่แท็กเปิด ไม่แตะโค้ดข้างใน (กันไปแก้ HTML ที่อยู่ในสตริงของ JS).
			$new         = ( $i % 2 ) ? self::filter_script( $part, $attr ) : self::filter_iframes( $part, $attr );
			$parts[ $i ] = is_string( $new ) ? $new : $part;
		}
		return implode( '', $parts );
	}

	private static function filter_iframes( $html, $attr ) {
		return preg_replace_callback(
			'#<iframe\b[^>]*>#is',
			function ( $m ) use ( $attr ) {
				$tag = $m[0];
				if ( false !== stripos( $tag, 'data-mzc-src' ) || ! preg_match( $attr, $tag, $s ) ) {
					return $tag;
				}
				$name = self::provider_of( $s[2] );
				if ( '' === $name ) {
					return $tag;
				}
				$new = ' src="about:blank" data-mzc-src=' . $s[1] . $s[2] . $s[1] . ' data-mzc="media" data-mzc-name="' . esc_attr( $name ) . '"';
				return preg_replace_callback( $attr, function () use ( $new ) {
					return $new;
				}, $tag, 1 );
			},
			$html
		);
	}

	private static function filter_script( $block, $attr ) {
		return preg_replace_callback(
			'#^<script\b[^>]*>#is',
			function ( $m ) use ( $attr ) {
				$tag = $m[0];
				if ( false !== stripos( $tag, 'data-mzc' ) || ! preg_match( $attr, $tag, $s ) ) {
					return $tag;
				}
				$name = self::provider_of( $s[2] );
				if ( '' === $name ) {
					return $tag;
				}
				$tag = preg_replace( '#\stype\s*=\s*(["\']).*?\1#is', '', $tag );
				$new = ' type="text/plain" data-mzc-src=' . $s[1] . $s[2] . $s[1] . ' data-mzc="media" data-mzc-name="' . esc_attr( $name ) . '"';
				return preg_replace_callback( $attr, function () use ( $new ) {
					return $new;
				}, $tag, 1 );
			},
			$block,
			1
		);
	}

	/** ตัวกลางความยินยอม (โหลดก่อนสคริปต์อื่น) + CSS. */
	public static function head() {
		if ( self::skip_request() ) {
			return;
		}
		$s   = self::settings();
		$cfg = array(
			'v'      => (int) $s['version'],
			'days'   => 365,
			'log'    => esc_url_raw( rest_url( 'mzc/v1/log' ) ),
			'policy' => self::policy_url(),
			'title'  => (string) $s['title'],
			'text'   => (string) $s['text'],
			'hosts'  => array_keys( self::providers() ),
			'names'  => array_values( self::providers() ),
		);
		?>
<script id="mz-consent-core">
(function(w,d){
	var C=<?php echo wp_json_encode( $cfg ); ?>,state=read(),q={analytics:[],media:[]};
	function read(){var m=d.cookie.match(/(?:^|;\s*)mz_consent=([^;]*)/);if(!m)return null;var p=decodeURIComponent(m[1]).split('.');
		if(p[0]!=='v'+C.v||p.length<5)return null;return {analytics:p[1]==='a1',media:p[2]==='m1',id:p[3],t:+p[4]*1000};}
	function has(c){return !!(state&&state[c]);}
	function run(c){var l=q[c];q[c]=[];for(var i=0;i<l.length;i++){try{l[i]();}catch(e){}}}
	function when(c,fn){if(has(c)){try{fn();}catch(e){}}else if(q[c])q[c].push(fn);}
	function rid(){var a='abcdefghijkmnpqrstuvwxyz23456789',s='';for(var i=0;i<10;i++)s+=a.charAt(Math.floor(Math.random()*a.length));return s;}
	function save(a,m,kind){
		var prev=state,id=(state&&state.id)||rid(),now=Date.now();
		state={analytics:!!a,media:!!m,id:id,t:now};
		d.cookie='mz_consent='+['v'+C.v,'a'+(a?1:0),'m'+(m?1:0),id,Math.floor(now/1000)].join('.')+';path=/;max-age='+(C.days*86400)+';SameSite=Lax'+(location.protocol==='https:'?';Secure':'');
		try{var b=JSON.stringify({k:kind||'custom'});if(!(navigator.sendBeacon&&navigator.sendBeacon(C.log,new Blob([b],{type:'text/plain'}))))fetch(C.log,{method:'POST',body:b,keepalive:true,headers:{'Content-Type':'text/plain'}});}catch(e){}
		try{d.dispatchEvent(new CustomEvent('mzconsent',{detail:state}));}catch(e){}
		/* ถอนความยินยอมที่เคยให้: สิ่งที่โหลดไปแล้วเอาออกจากหน้าไม่ได้ จึงโหลดหน้าใหม่ */
		if(prev&&((prev.analytics&&!a)||(prev.media&&!m))){location.reload();return;}
		if(a)run('analytics');if(m)run('media');
	}
	w.MZConsent={config:C,has:has,when:when,save:save,state:function(){return state;},decided:function(){return !!state;}};
})(window,document);
</script>
<style id="mz-consent-css">
.mzc-bar,.mzc-bar *,.mzc-modal,.mzc-modal *,.mzc-ask,.mzc-ask *,.mzc-blocked{box-sizing:border-box}
.mzc-bar{position:fixed;left:16px;right:16px;bottom:16px;z-index:100000;max-width:980px;margin:0 auto;background:var(--mz-surface,#fff);color:var(--mz-text,#111827);border:1px solid var(--mz-border,rgba(0,0,0,.08));border-radius:16px;box-shadow:0 18px 50px -12px rgba(0,0,0,.45);padding:18px 20px;display:flex;gap:18px;align-items:center;font-family:'Sarabun',system-ui,sans-serif;font-size:15px;line-height:1.55;animation:mzcUp .35s ease}
.mzc-bar[hidden],.mzc-modal[hidden],.mzc-ask[hidden]{display:none!important}
.mzc-bar__body{flex:1;min-width:0}
.mzc-bar__title{font-family:'Prompt','Sarabun',sans-serif;font-weight:600;font-size:16px;margin:0 0 4px;display:flex;align-items:center;gap:8px;color:inherit}
.mzc-bar__title svg{width:20px;height:20px;color:var(--mz-accent,#e11d48);flex:none}
.mzc-bar p{margin:0;color:var(--mz-muted,#4b5563);font-size:14px}
.mzc-bar a,.mzc-modal a{color:var(--mz-accent,#e11d48)!important;text-decoration:underline}
.mzc-actions{display:flex;gap:8px;flex-wrap:wrap;flex:none}
/* ธีมใส่พื้นไล่สีให้ทุก <button> จึงต้อง !important ให้ปุ่มรองเป็นแบบขอบ */
.mzc-btn{appearance:none;border:1.5px solid var(--mz-border,rgba(0,0,0,.15))!important;background:transparent!important;background-image:none!important;color:var(--mz-text,#111827)!important;box-shadow:none!important;text-shadow:none!important;border-radius:999px!important;padding:9px 18px!important;margin:0!important;font:600 14px/1.2 'Prompt','Sarabun',sans-serif!important;cursor:pointer;white-space:nowrap;transition:background .15s,transform .1s;min-height:0;height:auto;width:auto}
html[data-theme="dark"] .mzc-btn{border-color:rgba(255,255,255,.22)!important}
.mzc-btn:hover{background:rgba(127,127,127,.12)!important}.mzc-btn:active{transform:scale(.97)}
.mzc-btn--primary,.mzc-btn--primary:hover{background:var(--mz-grad,var(--mz-accent,#e11d48))!important;border-color:transparent!important;border-color:var(--mz-accent,#e11d48)!important;color:#fff!important}
.mzc-btn--primary:hover{filter:brightness(1.08)}
.mzc-btn:focus-visible,.mzc-switch input:focus-visible+span{outline:2px solid var(--mz-accent,#e11d48);outline-offset:2px}
.mzc-modal{position:fixed;inset:0;z-index:100001;background:rgba(5,7,12,.6);display:flex;align-items:center;justify-content:center;padding:16px;font-family:'Sarabun',system-ui,sans-serif}
.mzc-dialog{background:var(--mz-surface,#fff);color:var(--mz-text,#111827);border-radius:18px;max-width:560px;width:100%;max-height:calc(100vh - 32px);overflow:auto;box-shadow:0 30px 80px -20px rgba(0,0,0,.6);padding:22px 22px 18px}
.mzc-dialog h2{font:600 19px/1.3 'Prompt','Sarabun',sans-serif;margin:0 0 6px;color:inherit}
.mzc-dialog>p{margin:0 0 14px;color:var(--mz-muted,#4b5563);font-size:14px;line-height:1.55}
.mzc-cat{border:1px solid var(--mz-border,rgba(0,0,0,.1));border-radius:12px;padding:12px 14px;margin:0 0 10px;display:flex;gap:12px;align-items:flex-start}
.mzc-cat div{flex:1}.mzc-cat b{display:block;font:600 15px/1.3 'Prompt','Sarabun',sans-serif}
.mzc-cat small{display:block;color:var(--mz-muted,#4b5563);font-size:13px;line-height:1.5;margin-top:3px}
.mzc-switch{position:relative;flex:none;width:44px;height:26px;margin-top:2px}
.mzc-switch input{position:absolute;opacity:0;width:100%;height:100%;margin:0;cursor:pointer;z-index:1}
.mzc-switch span{position:absolute;inset:0;border-radius:99px;background:#9aa3b2;transition:background .2s}
.mzc-switch span:after{content:"";position:absolute;left:3px;top:3px;width:20px;height:20px;border-radius:50%;background:#fff;transition:transform .2s;box-shadow:0 1px 3px rgba(0,0,0,.3)}
.mzc-switch input:checked+span{background:var(--mz-accent,#e11d48)}
.mzc-switch input:checked+span:after{transform:translateX(18px)}
.mzc-switch input:disabled{cursor:not-allowed}.mzc-switch input:disabled+span{opacity:.55}
.mzc-dialog .mzc-actions{justify-content:flex-end;margin-top:14px}
.mzc-blocked{position:absolute;inset:0;z-index:2;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;text-align:center;padding:18px;background:var(--mz-surface-2,#f3f4f6);color:var(--mz-text,#111827);border-radius:inherit;font-family:'Sarabun',system-ui,sans-serif;font-size:14px;line-height:1.5}
.mzc-blocked b{font:600 15px/1.3 'Prompt','Sarabun',sans-serif}
.mzc-blocked small{color:var(--mz-muted,#4b5563);max-width:340px}
.mzc-blocked .mzc-link{background:none!important;background-image:none!important;border:0!important;box-shadow:none!important;padding:0!important;color:var(--mz-muted,#4b5563)!important;text-decoration:underline;cursor:pointer;font-size:13px!important}
.mzc-ask{position:fixed;inset:0;z-index:100001;background:rgba(5,7,12,.6);display:flex;align-items:center;justify-content:center;padding:16px}
.mzc-ask .mzc-dialog{max-width:420px;text-align:center}
.mzc-ask .mzc-dialog .mzc-actions{justify-content:center}
.mzc-foot-links{white-space:nowrap}
.mzc-foot-links a{margin-left:4px}
@keyframes mzcUp{from{transform:translateY(20px);opacity:0}to{transform:none;opacity:1}}
@media (max-width:720px){
	.mzc-bar{flex-direction:column;align-items:stretch;left:8px;right:8px;bottom:8px;padding:16px;gap:12px}
	.mzc-bar .mzc-actions,.mzc-modal .mzc-actions{display:grid;grid-template-columns:1fr 1fr}
	.mzc-bar .mzc-btn--primary,.mzc-modal .mzc-btn--primary{grid-column:1/-1;order:-1}
	.mzc-dialog{padding:18px 16px 14px}
	.mzc-btn{padding:11px 14px;text-align:center}
}
@media (prefers-reduced-motion:reduce){.mzc-bar{animation:none}.mzc-switch span,.mzc-switch span:after{transition:none}}
</style>
		<?php
	}

	/** แบนเนอร์ หน้าตั้งค่า กล่องแทนเนื้อหาที่ถูกบล็อก และตัวดักคลิกวิดีโอ. */
	public static function footer() {
		if ( self::skip_request() ) {
			return;
		}
		?>
<script id="mz-consent-ui">
(function(w,d){
	var M=w.MZConsent;if(!M)return;var C=M.config,bar,modal,ask,lastFocus;
	var GATE='.mz-video__poster button,.mz-video__list button,.mz-ytfeed__thumb,[data-mzc-gate]';
	var ICON='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2a10 10 0 1 0 10 10 4 4 0 0 1-5-5 4 4 0 0 1-5-5"/><circle cx="8.5" cy="8.5" r=".5" fill="currentColor"/><circle cx="16" cy="15.5" r=".5" fill="currentColor"/><circle cx="12" cy="12" r=".5" fill="currentColor"/><circle cx="11" cy="17" r=".5" fill="currentColor"/><circle cx="7" cy="14" r=".5" fill="currentColor"/></svg>';
	function el(tag,cls,html){var e=d.createElement(tag);if(cls)e.className=cls;if(html!=null)e.innerHTML=html;return e;}
	function btn(txt,cls,fn){var b=el('button','mzc-btn'+(cls?' '+cls:''));b.type='button';b.textContent=txt;b.addEventListener('click',fn);return b;}
	function policyLink(){if(!C.policy)return null;var a=el('a');a.href=C.policy;a.textContent='นโยบายความเป็นส่วนตัว';return a;}
	function providerOf(src){try{var u=new URL(src,location.href),h=u.hostname.toLowerCase(),p=u.pathname.toLowerCase();for(var i=0;i<C.hosts.length;i++){var x=C.hosts[i].split('/'),dm=x[0];if(h===dm||h.slice(-dm.length-1)==='.'+dm){if(x[1]&&p.indexOf('/'+x[1])!==0)continue;return C.names[i];}}}catch(e){}return '';}

	/* ---------- ตัวโหลดเนื้อหาที่บล็อกไว้ ---------- */
	function unblock(){
		var fs=d.querySelectorAll('iframe[data-mzc-src]');
		for(var i=0;i<fs.length;i++){var f=fs[i],ov=f.__mzcOv;f.setAttribute('src',f.getAttribute('data-mzc-src'));f.removeAttribute('data-mzc-src');if(ov&&ov.parentNode)ov.parentNode.removeChild(ov);}
		var ss=d.querySelectorAll('script[type="text/plain"][data-mzc-src]');
		for(var j=0;j<ss.length;j++){var o=ss[j],n=d.createElement('script');for(var k=0;k<o.attributes.length;k++){var a=o.attributes[k];if(a.name!=='type'&&a.name!=='data-mzc-src')n.setAttribute(a.name,a.value);}n.src=o.getAttribute('data-mzc-src');o.parentNode.replaceChild(n,o);}
		if(fs.length)setTimeout(function(){w.dispatchEvent(new Event('resize'));},50);
	}
	function placeholder(f){
		if(f.__mzcOv)return;var p=f.parentNode;if(!p)return;
		if(getComputedStyle(p).position==='static')p.style.position='relative';
		if(f.offsetHeight<140&&!p.style.minHeight)p.style.minHeight='220px';
		var name=f.getAttribute('data-mzc-name')||'ภายนอก',ov=el('div','mzc-blocked');
		ov.appendChild(el('b',null,'')).textContent='เนื้อหาจาก '+name;
		ov.appendChild(el('small',null,'')).textContent='ส่วนนี้โหลดจาก '+name+' ซึ่งอาจตั้งคุกกี้ของตนเอง จะแสดงเมื่อคุณยินยอมคุกกี้สื่อภายนอก';
		ov.appendChild(btn('แสดงเนื้อหา','mzc-btn--primary',function(){M.save(M.has('analytics'),true,'media');}));
		var l=el('button','mzc-link');l.type='button';l.textContent='ตั้งค่าคุกกี้';l.addEventListener('click',openModal);ov.appendChild(l);
		p.insertBefore(ov,f.nextSibling);f.__mzcOv=ov;
	}
	function scan(){if(M.has('media')){unblock();return;}var fs=d.querySelectorAll('iframe[data-mzc-src]');for(var i=0;i<fs.length;i++)placeholder(fs[i]);}
	/* iframe ที่สคริปต์อื่นสร้างทีหลัง (นอกเหนือจากที่ดักคลิกไว้) */
	if('MutationObserver' in w){new MutationObserver(function(ms){if(M.has('media')){if(d.querySelector('iframe[data-mzc-src],script[type="text/plain"][data-mzc-src]'))unblock();return;}for(var i=0;i<ms.length;i++){var ns=ms[i].addedNodes;for(var j=0;j<ns.length;j++){var n=ns[j];if(n.nodeType!==1)continue;var fs=n.tagName==='IFRAME'?[n]:n.querySelectorAll?n.querySelectorAll('iframe'):[];for(var k=0;k<fs.length;k++){var f=fs[k],src=f.getAttribute('src')||'';if(!f.hasAttribute('data-mzc-src')&&providerOf(src)){f.setAttribute('data-mzc-name',providerOf(src));f.setAttribute('data-mzc-src',src);f.setAttribute('src','about:blank');placeholder(f);}}}}}).observe(d.documentElement,{childList:true,subtree:true});}
	d.addEventListener('mzconsent',function(){if(M.has('media'))unblock();});

	/* ---------- ดักคลิกเล่นวิดีโอ YouTube ---------- */
	d.addEventListener('click',function(e){
		var t=e.target.closest&&e.target.closest(GATE);if(!t||M.has('media'))return;
		e.preventDefault();e.stopImmediatePropagation();openAsk(t);
	},true);
	function openAsk(target){
		if(!ask){ask=el('div','mzc-ask');ask.setAttribute('hidden','');ask.innerHTML='<div class="mzc-dialog" role="dialog" aria-modal="true" aria-labelledby="mzc-ask-t"><h2 id="mzc-ask-t">เล่นวิดีโอจาก YouTube?</h2><p>วิดีโอนี้เล่นผ่าน YouTube ซึ่งอาจตั้งคุกกี้และเก็บข้อมูลการรับชมตามนโยบายของ Google การกดเล่นถือว่าคุณยินยอมคุกกี้สื่อภายนอก (เปลี่ยนได้ที่ "ตั้งค่าคุกกี้")</p><div class="mzc-actions"></div></div>';d.body.appendChild(ask);
			ask.addEventListener('click',function(e){if(e.target===ask)closeAsk();});}
		var acts=ask.querySelector('.mzc-actions');acts.innerHTML='';
		acts.appendChild(btn('ยกเลิก','',closeAsk));
		acts.appendChild(btn('อนุญาตและเล่น','mzc-btn--primary',function(){closeAsk();M.save(M.has('analytics'),true,'media');hideBar();setTimeout(function(){target.click();},0);}));
		lastFocus=target;ask.removeAttribute('hidden');acts.lastChild.focus();
	}
	function closeAsk(){if(ask)ask.setAttribute('hidden','');if(lastFocus&&lastFocus.focus)lastFocus.focus();}

	/* ---------- แบนเนอร์ ---------- */
	function showBar(){
		if(!bar){bar=el('div','mzc-bar');bar.setAttribute('role','region');bar.setAttribute('aria-label','การใช้คุกกี้');
			var body=el('div','mzc-bar__body'),h=el('p','mzc-bar__title',ICON),txt=el('p');h.appendChild(d.createTextNode(C.title));txt.textContent=C.text+' ';
			var pl=policyLink();if(pl)txt.appendChild(pl);body.appendChild(h);body.appendChild(txt);
			var acts=el('div','mzc-actions');
			acts.appendChild(btn('ตั้งค่า','',openModal));
			acts.appendChild(btn('ปฏิเสธ','',function(){M.save(false,false,'none');hideBar();}));
			acts.appendChild(btn('ยอมรับทั้งหมด','mzc-btn--primary',function(){M.save(true,true,'all');hideBar();}));
			bar.appendChild(body);bar.appendChild(acts);d.body.appendChild(bar);}
		bar.removeAttribute('hidden');
	}
	function hideBar(){if(bar)bar.setAttribute('hidden','');}

	/* ---------- หน้าตั้งค่า ---------- */
	function cat(id,title,desc,checked,locked){
		var row=el('div','mzc-cat'),txt=el('div'),b=el('b'),s=el('small'),sw=el('label','mzc-switch'),inp=el('input');
		b.textContent=title;s.textContent=desc;txt.appendChild(b);txt.appendChild(s);
		inp.type='checkbox';inp.checked=checked;inp.disabled=!!locked;inp.id='mzc-'+id;inp.setAttribute('aria-label',title);
		sw.appendChild(inp);sw.appendChild(el('span'));row.appendChild(txt);row.appendChild(sw);return row;
	}
	function openModal(e){
		if(e&&e.preventDefault)e.preventDefault();
		if(modal&&modal.parentNode)modal.parentNode.removeChild(modal);
		lastFocus=d.activeElement;
		modal=el('div','mzc-modal');var dlg=el('div','mzc-dialog');dlg.setAttribute('role','dialog');dlg.setAttribute('aria-modal','true');dlg.setAttribute('aria-labelledby','mzc-m-t');
		var h=el('h2');h.id='mzc-m-t';h.textContent='ตั้งค่าคุกกี้';var p=el('p');p.textContent='เลือกประเภทคุกกี้ที่ยินยอมให้เราใช้ คุณเปลี่ยนใจได้ทุกเมื่อที่ลิงก์ "ตั้งค่าคุกกี้" ท้ายเว็บ ';var pl=policyLink();if(pl)p.appendChild(pl);
		dlg.appendChild(h);dlg.appendChild(p);
		dlg.appendChild(cat('need','จำเป็น (เปิดตลอด)','ให้เว็บทำงานได้ จดจำการเลือกคุกกี้ และโหมดสว่าง/มืด ไม่ใช้ติดตามคุณ',true,true));
		dlg.appendChild(cat('analytics','สถิติ','นับยอดการเห็นและการคลิกแบนเนอร์เป็นยอดรวม ไม่เก็บ IP หรือข้อมูลที่ระบุตัวคุณ',M.has('analytics')));
		dlg.appendChild(cat('media','สื่อภายนอกและโซเชียลมีเดีย','แสดงวิดีโอ YouTube และโพสต์ Facebook ในหน้าเว็บ ผู้ให้บริการเหล่านี้อาจตั้งคุกกี้ของตนเอง',M.has('media')));
		var acts=el('div','mzc-actions');
		acts.appendChild(btn('ปฏิเสธทั้งหมด','',function(){done(false,false,'none');}));
		acts.appendChild(btn('บันทึกที่เลือก','',function(){done(d.getElementById('mzc-analytics').checked,d.getElementById('mzc-media').checked,'custom');}));
		acts.appendChild(btn('ยอมรับทั้งหมด','mzc-btn--primary',function(){done(true,true,'all');}));
		dlg.appendChild(acts);modal.appendChild(dlg);d.body.appendChild(modal);
		modal.addEventListener('click',function(ev){if(ev.target===modal)closeModal();});
		d.getElementById('mzc-analytics').focus();
	}
	function done(a,m,k){closeModal();hideBar();M.save(a,m,k);}
	function closeModal(){if(modal&&modal.parentNode)modal.parentNode.removeChild(modal);modal=null;if(lastFocus&&lastFocus.focus)try{lastFocus.focus();}catch(e){}}
	d.addEventListener('keydown',function(e){if(e.key==='Escape'){if(modal)closeModal();else if(ask&&!ask.hasAttribute('hidden'))closeAsk();}});
	d.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a[href="#mz-cookie-settings"],.mz-cookie-settings');if(a){e.preventDefault();openModal();}});
	w.MZConsent.open=openModal;

	/* ---------- ลิงก์ท้ายเว็บ ---------- */
	function footLinks(){
		var cp=d.querySelectorAll('.cm-copyright');if(!cp.length)return;
		for(var i=0;i<cp.length;i++){var s=el('span','mzc-foot-links');s.appendChild(d.createTextNode(' · '));var pl=policyLink();if(pl){s.appendChild(pl);s.appendChild(d.createTextNode(' · '));}
			var a=el('a','mz-cookie-settings');a.href='#mz-cookie-settings';a.textContent='ตั้งค่าคุกกี้';s.appendChild(a);cp[i].appendChild(s);}
	}

	function boot(){scan();footLinks();if(!M.decided())showBar();}
	if(d.readyState==='loading')d.addEventListener('DOMContentLoaded',boot);else boot();
})(window,document);
</script>
		<?php
	}

	/* ------------------------------------------------------------ สถิติการเลือก (ไม่ระบุตัวตน) */

	public static function routes() {
		register_rest_route(
			'mzc/v1',
			'/log',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'log' ),
			)
		);
	}

	public static function log( WP_REST_Request $req ) {
		$body = json_decode( (string) $req->get_body(), true );
		$k    = is_array( $body ) && isset( $body['k'] ) ? (string) $body['k'] : '';
		if ( 'media' === $k ) {
			$k = 'custom';
		}
		if ( ! in_array( $k, array( 'all', 'none', 'custom' ), true ) ) {
			return new WP_REST_Response( null, 400 );
		}
		$st  = get_option( self::STATS, array() );
		$st  = is_array( $st ) ? $st : array();
		$day = wp_date( 'Y-m-d' );
		if ( ! isset( $st[ $day ] ) ) {
			$st[ $day ] = array( 'all' => 0, 'none' => 0, 'custom' => 0 );
			ksort( $st );
			$st = array_slice( $st, -180, null, true );
		}
		$st[ $day ][ $k ] = (int) $st[ $day ][ $k ] + 1;
		update_option( self::STATS, $st, false );
		return new WP_REST_Response( null, 204 );
	}

	public static function stats_sum( $days ) {
		$st   = get_option( self::STATS, array() );
		$out  = array( 'all' => 0, 'none' => 0, 'custom' => 0 );
		$from = wp_date( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		if ( is_array( $st ) ) {
			foreach ( $st as $day => $row ) {
				if ( $day >= $from ) {
					foreach ( $out as $k => $v ) {
						$out[ $k ] += isset( $row[ $k ] ) ? (int) $row[ $k ] : 0;
					}
				}
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ หลังบ้าน */

	public static function menu() {
		$parent = class_exists( 'MZ_Control_Panel' ) ? 'mz-control' : 'options-general.php';
		add_submenu_page( $parent, 'คุกกี้ PDPA', 'คุกกี้ PDPA', self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function save() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'mz_cookie_save' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$s = self::settings();
		if ( isset( $_POST['reask'] ) ) {
			$s['version'] = (int) $s['version'] + 1;
			$msg          = 'reask';
		} else {
			$s['mode']    = ( isset( $_POST['mode'] ) && 'off' === $_POST['mode'] ) ? 'off' : 'on';
			$s['title']   = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : $s['title'];
			$s['text']    = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : $s['text'];
			$s['page_id'] = isset( $_POST['page_id'] ) ? absint( $_POST['page_id'] ) : $s['page_id'];
			if ( '' === trim( $s['title'] ) ) {
				$s['title'] = self::defaults()['title'];
			}
			if ( '' === trim( $s['text'] ) ) {
				$s['text'] = self::defaults()['text'];
			}
			if ( $s['page_id'] ) {
				update_option( 'wp_page_for_privacy_policy', $s['page_id'] );
			}
			$msg = 'saved';
		}
		update_option( self::OPT, $s, true );
		do_action( 'litespeed_purge_all' );
		wp_safe_redirect( add_query_arg( 'mzk', $msg, admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'ไม่มีสิทธิ์เข้าหน้านี้' );
		}
		$s    = self::settings();
		$done = isset( $_GET['mzk'] ) ? sanitize_key( wp_unslash( $_GET['mzk'] ) ) : '';
		$sum  = self::stats_sum( 30 );
		$tot  = array_sum( $sum );
		echo '<div class="wrap"><h1>คุกกี้ PDPA</h1>';
		if ( 'saved' === $done ) {
			echo '<div class="notice notice-success is-dismissible"><p>บันทึกแล้ว หน้าเว็บอัปเดตภายในไม่กี่วินาที</p></div>';
		} elseif ( 'reask' === $done ) {
			echo '<div class="notice notice-success is-dismissible"><p>เริ่มชุดความยินยอมใหม่แล้ว ผู้เข้าชมทุกคนจะเห็นแบนเนอร์อีกครั้ง</p></div>';
		}
		echo '<p>แบนเนอร์ขอความยินยอมใช้คุกกี้ตาม PDPA มีปุ่ม ยอมรับทั้งหมด / ปฏิเสธ / ตั้งค่า และยังไม่โหลด YouTube, Facebook หรือสถิติแบนเนอร์จนกว่าผู้เข้าชมจะยินยอม</p>';
		echo '<h2>ยอดการเลือก 30 วันล่าสุด</h2>';
		if ( $tot ) {
			$pct = function ( $n ) use ( $tot ) {
				return number_format_i18n( $n ) . ' (' . round( $n * 100 / $tot ) . '%)';
			};
			echo '<p>ยอมรับทั้งหมด <strong>' . esc_html( $pct( $sum['all'] ) ) . '</strong> · ปฏิเสธ <strong>' . esc_html( $pct( $sum['none'] ) ) . '</strong> · เลือกเอง/อนุญาตเฉพาะวิดีโอ <strong>' . esc_html( $pct( $sum['custom'] ) ) . '</strong></p>';
		} else {
			echo '<p>ยังไม่มีข้อมูล</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'mz_cookie_save' );
		echo '<input type="hidden" name="action" value="mz_cookie_save"><table class="form-table" role="presentation">';
		echo '<tr><th scope="row">สถานะ</th><td><label><input type="radio" name="mode" value="on"' . checked( 'on', $s['mode'], false ) . '> เปิด (แสดงแบนเนอร์และบล็อกจนกว่าจะยินยอม)</label><br><label><input type="radio" name="mode" value="off"' . checked( 'off', $s['mode'], false ) . '> ปิด (ไม่แสดงแบนเนอร์ โหลดทุกอย่างทันทีแบบเดิม)</label></td></tr>';
		echo '<tr><th scope="row"><label for="mzk-title">หัวข้อแบนเนอร์</label></th><td><input id="mzk-title" class="regular-text" name="title" value="' . esc_attr( $s['title'] ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="mzk-text">ข้อความ</label></th><td><textarea id="mzk-text" class="large-text" rows="3" name="text">' . esc_textarea( $s['text'] ) . '</textarea><p class="description">ลิงก์ "นโยบายความเป็นส่วนตัว" ต่อท้ายให้เอง</p></td></tr>';
		echo '<tr><th scope="row"><label for="mzk-page">หน้านโยบาย</label></th><td>';
		wp_dropdown_pages( array( 'name' => 'page_id', 'id' => 'mzk-page', 'selected' => (int) $s['page_id'], 'show_option_none' => '— ไม่มี —', 'option_none_value' => 0, 'post_status' => array( 'publish', 'draft' ) ) );
		if ( $s['page_id'] ) {
			echo ' <a href="' . esc_url( get_edit_post_link( $s['page_id'] ) ) . '">แก้ไขหน้า</a> · <a href="' . esc_url( get_permalink( $s['page_id'] ) ) . '" target="_blank">ดูหน้า</a>';
		}
		echo '<p class="description">ใส่ปุ่มเปิดหน้าตั้งค่าในเนื้อหาได้ด้วย shortcode <code>[mz_cookie_settings]</code></p></td></tr>';
		echo '</table>';
		submit_button( 'บันทึก' );
		echo '<hr><h2>ขอความยินยอมใหม่</h2><p>ใช้เมื่อเพิ่มบริการภายนอกหรือแก้นโยบายคุกกี้อย่างมีนัยสำคัญ ทุกคนจะเห็นแบนเนอร์อีกครั้ง (ตอนนี้: ชุดที่ ' . (int) $s['version'] . ')</p>';
		echo '<p><button type="submit" name="reask" value="1" class="button" onclick="return confirm(\'ให้ผู้เข้าชมทุกคนเลือกคุกกี้ใหม่?\')">เริ่มชุดความยินยอมใหม่</button></p>';
		echo '</form></div>';
	}
}

MZ_Cookie_Consent::init();
