<?php
/**
 * Plugin Name: MZ ส่วนหน้าแรก (YouTube / Facebook)
 * Description: เปิด/ปิด และเปลี่ยนลิงก์ช่อง YouTube / เพจ Facebook บนหน้าแรก จากเมนู wp-admin > ส่วนหน้าแรก
 * Version: 1.3.0
 *
 * วางไว้ใน wp-content/mu-plugins/
 * เปิด/ปิด: ไม่ได้แก้วิดเจ็ต แค่ไม่แสดงวิดเจ็ตนั้นบนหน้าเว็บ (เนื้อหาวิดเจ็ตยังอยู่ครบ)
 * เปลี่ยนลิงก์: แก้ลิงก์ในวิดเจ็ต custom_html-11 (YouTube), custom_html-10 (Facebook) และปุ่มใน "ติดตามเรา" (custom_html-6)
 *   ทุกครั้งที่แก้ จะเก็บเนื้อหาวิดเจ็ตเดิมไว้ใน option mz_home_sections_history (10 ครั้งล่าสุด)
 * แหล่งโพสต์ Facebook (option mz_home_sections_fbmode): 'plugin' = Smash Balloon (เพจที่เชื่อมไว้),
 *   'embed' = กล่องโพสต์ทางการของ Facebook (Page Plugin) จากลิงก์เพจ ไม่ต้องเชื่อมบัญชี
 * ถอนการติดตั้ง: ลบไฟล์นี้ ทั้งสองส่วนจะกลับมาแสดง (ลิงก์ที่แก้แล้วยังเป็นค่าล่าสุด)
 */

defined( 'ABSPATH' ) || exit;

final class MZ_Home_Sections {

	const OPT     = 'mz_home_sections';
	const HISTORY = 'mz_home_sections_history';
	const SLUG    = 'mz-home-sections';
	const CAP     = 'mz_manage_banners'; // คนเดียวกับที่จัดการแบนเนอร์ได้ (ผู้ดูแล บรรณาธิการ ผู้ใช้ mz-thailand).
	const FBMODE  = 'mz_home_sections_fbmode';
	const FOLLOW  = 6;                   // วิดเจ็ต "ติดตามเรา" (custom_html-6).

	/** ส่วนที่เปิด/ปิดได้: key => รายละเอียด. วิดเจ็ตหาได้จาก id หรือจากข้อความในเนื้อหา (กันกรณี id เปลี่ยน). */
	public static function sections() {
		return array(
			'youtube'  => array(
				'title'  => 'วิดีโอล่าสุดจาก YouTube',
				'icon'   => 'dashicons-video-alt3',
				'where'  => 'หน้าแรก ส่วนล่าง ต่อจาก Facebook',
				'widget' => 'custom_html-11',
				'match'  => '[mz_youtube',
				'link'   => 'mz-ytfeed__all',
				'follow' => 'yt',
			),
			'facebook' => array(
				'title'  => 'โพสต์ล่าสุดจาก Facebook',
				'icon'   => 'dashicons-facebook',
				'where'  => 'หน้าแรก ส่วนล่าง ต่อจาก "ข่าวล่าสุด"',
				'widget' => 'custom_html-10',
				'match'  => '[custom-facebook-feed',
				'link'   => 'mz-fbfeed__all',
				'follow' => 'fb',
			),
		);
	}

	public static function init() {
		add_filter( 'widget_display_callback', array( __CLASS__, 'filter_widget' ), 10, 3 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_post_mz_home_sections_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_mz_home_sections_url', array( __CLASS__, 'save_url' ) );
		add_filter( 'widget_text', array( __CLASS__, 'fb_embed' ), 5, 3 ); // ก่อน do_shortcode.
	}

	/** แหล่งโพสต์ Facebook: 'plugin' หรือ 'embed'. */
	public static function fb_mode() {
		return 'embed' === get_option( self::FBMODE, 'plugin' ) ? 'embed' : 'plugin';
	}

	/** โหมด embed: แทน [custom-facebook-feed] ด้วยกล่องโพสต์ทางการของ Facebook จากลิงก์ "ไปที่เพจ". */
	public static function fb_embed( $content, $instance = array(), $widget = null ) {
		if ( is_admin() || 'embed' !== self::fb_mode() || false === strpos( (string) $content, '[custom-facebook-feed' ) ) {
			return $content;
		}
		$url = self::href_of( $content, 'mz-fbfeed__all' );
		if ( ! self::parse_facebook( $url ) ) {
			return $content;
		}
		$height = 600; // ความสูงฐานของกล่อง Facebook (ก่อนขยาย).
		$src    = add_query_arg(
			array(
				'href'                  => rawurlencode( $url ),
				'tabs'                  => 'timeline',
				'width'                 => 500,
				'height'                => $height,
				'small_header'          => 'false',
				'adapt_container_width' => 'true',
				'hide_cover'            => 'false',
				'show_facepile'         => 'false',
				'locale'                => 'th_TH',
			),
			'https://www.facebook.com/plugins/page.php'
		);
		$slug = self::fb_slug( $url );
		$name = $slug ? '@' . $slug : 'เพจของเรา';
		// กล่องของ Facebook กว้างได้สูงสุด 500px: สคริปต์ขยายทั้งกล่อง (scale) ให้เต็มความกว้างคอลัมน์ สูงสุด 1.45 เท่า
		// ตัวอักษรจึงใหญ่ขึ้นตาม (ยังคมชัด) และกดลิงก์ในกล่องได้ตามปกติ. ไม่มี JS = กล่อง 500px กลางหน้าแบบเดิม.
		$html = '<style>.mz-fbfeed.mz-fbfeed--embed{display:block!important}'
			. '.mz-fbembed{position:relative;overflow:hidden;border-radius:16px;background:#fff;box-shadow:var(--mz-shadow);max-width:725px;margin:0 auto}'
			. '.mz-fbembed iframe{display:block;width:100%;max-width:500px;height:' . $height . 'px;border:0;margin:0 auto;transform-origin:50% 0}'
			. '.mz-fbcta{box-sizing:border-box;display:flex;align-items:center;gap:14px;max-width:725px;margin:14px auto 0;padding:14px 16px;background:var(--mz-surface);border:1px solid var(--mz-border);border-radius:16px;box-shadow:var(--mz-shadow);color:var(--mz-text)}'
			. '.mz-fbcta__icon{flex:none;display:grid;place-items:center;width:46px;height:46px;border-radius:50%;background:#1877f2;color:#fff;font-size:22px}'
			. '.mz-fbcta__txt{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}'
			. '.mz-fbcta__txt b{font:600 17px/1.35 \'Prompt\',sans-serif;color:var(--mz-text)}'
			. '.mz-fbcta__txt small{font:400 15px/1.45 \'Sarabun\',\'Prompt\',sans-serif;color:var(--mz-muted)}'
			. '.mz-fbcta__btn{box-sizing:border-box;flex:none;display:inline-flex;align-items:center;gap:8px;padding:11px 20px;border-radius:999px;background:#1877f2;color:#fff!important;font:600 16px/1 \'Prompt\',sans-serif;text-decoration:none!important;transition:filter .2s,transform .2s}'
			. '.mz-fbcta__btn:hover{filter:brightness(1.08);transform:translateY(-1px)}'
			. '.mz-fbcta__btn:focus-visible{outline:2px solid var(--mz-accent);outline-offset:2px}'
			. '@media (max-width:600px){.mz-fbcta{flex-wrap:wrap}.mz-fbcta__btn{width:100%;justify-content:center}}</style>'
			. '<div class="mz-fbembed"><iframe src="' . esc_url( $src ) . '" data-h="' . $height . '" title="โพสต์ล่าสุดจาก Facebook" loading="lazy" scrolling="no" allow="encrypted-media; clipboard-write; web-share"></iframe></div>'
			. '<div class="mz-fbcta"><span class="mz-fbcta__icon" aria-hidden="true"><i class="fa-brands fa-facebook-f"></i></span>'
			. '<div class="mz-fbcta__txt"><b>ติดตาม ' . esc_html( $name ) . ' บน Facebook</b><small>ข่าวรถใหม่ รีวิว และโปรโมชั่น อัปเดตทุกวัน</small></div>'
			. '<a class="mz-fbcta__btn" href="' . esc_url( $url ) . '" target="_blank" rel="noopener"><i class="fa-brands fa-facebook-f" aria-hidden="true"></i> ติดตามเพจ</a></div>'
			. '<script>(function(){var MAX=1.45,t;function fit(){var b=document.querySelectorAll(".mz-fbembed");for(var i=0;i<b.length;i++){var box=b[i],f=box.querySelector("iframe"),W=box.clientWidth;if(!f||!W)continue;var H=+f.getAttribute("data-h")||600,base=Math.max(180,Math.min(500,Math.floor(W))),s=W>500?Math.min(MAX,W/500):1,src=f.getAttribute("src"),want=src.replace(/([?&](?:amp;|#038;)?width=)\d+/,"$1"+base);if(want!==src)f.setAttribute("src",want);f.style.width=base+"px";f.style.maxWidth="none";f.style.transform=s>1?"scale("+s.toFixed(3)+")":"";box.style.height=Math.ceil(H*s)+"px";}}fit();addEventListener("resize",function(){clearTimeout(t);t=setTimeout(fit,250);});})();</script>';
		$content = preg_replace_callback( '/\[custom-facebook-feed[^\]]*\]/', function () use ( $html ) { return $html; }, $content, 1 );
		return str_replace( 'class="mz-fbfeed"', 'class="mz-fbfeed mz-fbfeed--embed"', $content );
	}

	/** สถานะทุกส่วน (ค่าเริ่มต้น = เปิด). */
	public static function states() {
		$saved = get_option( self::OPT, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( array_keys( self::sections() ) as $key ) {
			$out[ $key ] = ! isset( $saved[ $key ] ) || (bool) $saved[ $key ];
		}
		return $out;
	}

	public static function is_on( $key ) {
		$s = self::states();
		return ! isset( $s[ $key ] ) || $s[ $key ];
	}

	/** หาว่าวิดเจ็ตนี้เป็นส่วนไหน (หรือ null). */
	private static function section_of( $widget, $instance ) {
		$content = is_array( $instance ) && isset( $instance['content'] ) ? (string) $instance['content'] : '';
		foreach ( self::sections() as $key => $s ) {
			if ( ( isset( $widget->id ) && $widget->id === $s['widget'] ) || ( '' !== $content && false !== strpos( $content, $s['match'] ) ) ) {
				return $key;
			}
		}
		return null;
	}

	/** ไม่แสดงวิดเจ็ตของส่วนที่ปิดอยู่ (เฉพาะหน้าเว็บ). */
	public static function filter_widget( $instance, $widget, $args ) {
		if ( false === $instance || is_admin() ) {
			return $instance;
		}
		$key = self::section_of( $widget, $instance );
		return ( $key && ! self::is_on( $key ) ) ? false : $instance;
	}

	/** วิดเจ็ตจริงที่พบใน sidebar: array( 'n' => หมายเลข, 'id' => ..., 'content' => ... ) หรือ null. */
	private static function find_widget( $key ) {
		$s      = self::sections()[ $key ];
		$all    = get_option( 'widget_custom_html', array() );
		$active = wp_get_sidebars_widgets();
		foreach ( (array) $active as $sidebar => $ids ) {
			if ( 'wp_inactive_widgets' === $sidebar || ! is_array( $ids ) ) {
				continue;
			}
			foreach ( $ids as $id ) {
				if ( 0 !== strpos( $id, 'custom_html-' ) ) {
					continue;
				}
				$n = (int) substr( $id, 12 );
				$c = isset( $all[ $n ]['content'] ) ? (string) $all[ $n ]['content'] : '';
				if ( $id === $s['widget'] || false !== strpos( $c, $s['match'] ) ) {
					return array( 'n' => $n, 'id' => $id, 'content' => $c );
				}
			}
		}
		return null;
	}

	/** href ของลิงก์ที่มี class นี้ (หรือ ''). */
	private static function href_of( $content, $class ) {
		return preg_match( '/class="' . preg_quote( $class, '/' ) . '"\s+href="([^"]*)"/', $content, $m ) ? html_entity_decode( $m[1] ) : '';
	}

	/** เปลี่ยน href ของลิงก์ที่มี class นี้. */
	private static function set_href( $content, $class, $url ) {
		return preg_replace_callback(
			'/(class="' . preg_quote( $class, '/' ) . '"\s+href=")[^"]*(")/',
			function ( $m ) use ( $url ) {
				return $m[1] . esc_url( $url ) . $m[2];
			},
			$content
		);
	}

	/** ค่าปัจจุบันของ shortcode YouTube. */
	private static function yt_atts( $content ) {
		$out = array( 'handle' => '', 'shorts' => false );
		if ( preg_match( '/\[mz_youtube[^\]]*\]/', $content, $m ) ) {
			$atts          = shortcode_parse_atts( trim( substr( $m[0], 11, -1 ) ) );
			$out['handle'] = isset( $atts['handle'] ) ? ltrim( (string) $atts['handle'], '@' ) : '';
			$out['shorts'] = isset( $atts['shorts'] ) && 'yes' === $atts['shorts'];
		}
		return $out;
	}

	/** แปลงสิ่งที่ผู้ใช้กรอกเป็น @handle หรือ channel id (UC...) หรือ null. */
	private static function parse_youtube( $raw ) {
		$raw = trim( (string) $raw );
		if ( preg_match( '#youtube\.com/channel/(UC[\w-]{22})#i', $raw, $m ) || preg_match( '/^(UC[\w-]{22})$/', $raw, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '#^(?:https?://)?(?:www\.|m\.)?youtube\.com/@([\w.\-]+)#i', $raw, $m ) || preg_match( '/^@?([\w.\-]{3,100})$/', $raw, $m ) ) {
			return $m[1];
		}
		return null;
	}

	private static function youtube_url( $handle ) {
		return preg_match( '/^UC[\w-]{22}$/', $handle ) ? 'https://www.youtube.com/channel/' . $handle : 'https://www.youtube.com/@' . $handle;
	}

	/** ลิงก์เพจ Facebook ที่ถูกต้อง (https) หรือ null. */
	private static function parse_facebook( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' !== $raw && ! preg_match( '#^https?://#i', $raw ) ) {
			$raw = 'https://' . $raw;
		}
		if ( ! preg_match( '#^https?://((?:www\.|m\.|web\.)?(?:facebook\.com|fb\.com)|fb\.me)/\S+#i', $raw ) ) {
			return null;
		}
		$url = esc_url_raw( preg_replace( '#^http://#i', 'https://', $raw ), array( 'https' ) );
		return '' === $url ? null : $url;
	}

	/** ชื่อเพจจากลิงก์ (facebook.com/<ชื่อ>) หรือ '' ถ้าเป็นลิงก์แบบอื่น. */
	private static function fb_slug( $url ) {
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$seg  = explode( '/', $path )[0];
		return ( preg_match( '/^[A-Za-z0-9.\-]{3,80}$/', $seg ) && ! in_array( strtolower( $seg ), array( 'profile.php', 'share', 'pages', 'people', 'groups', 'watch' ), true ) ) ? $seg : '';
	}

	/** เพจที่เชื่อมไว้ใน Smash Balloon (ชื่อ) หรือ ''. */
	private static function fb_source_name() {
		global $wpdb;
		$t = $wpdb->prefix . 'cff_sources';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return '';
		}
		return (string) $wpdb->get_var( "SELECT username FROM {$t} ORDER BY id ASC LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* ---------------------------------------------------------------- หลังบ้าน */

	public static function menu() {
		add_menu_page( 'ส่วนหน้าแรก (YouTube / Facebook)', 'ส่วนหน้าแรก', self::CAP, self::SLUG, array( __CLASS__, 'render' ), 'dashicons-welcome-widgets-menus', 4 );
	}

	private static function back( $args ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	public static function save() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'mz_home_sections_save' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$key = isset( $_POST['section'] ) ? sanitize_key( wp_unslash( $_POST['section'] ) ) : '';
		if ( ! isset( self::sections()[ $key ] ) ) {
			wp_die( 'ไม่รู้จักส่วนนี้' );
		}
		$on     = ! empty( $_POST['on'] );
		$states = self::states();
		$was    = $states[ $key ];
		$states[ $key ] = $on;
		update_option( self::OPT, array_map( 'intval', $states ), true );
		if ( $was !== $on ) {
			do_action( 'litespeed_purge_all' ); // หน้าเว็บที่แคชไว้ต้องสร้างใหม่.
		}
		self::back( array( 'mzh' => $key . '-' . ( $on ? 'on' : 'off' ) ) );
	}

	public static function save_url() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'mz_home_sections_url' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$key = isset( $_POST['section'] ) ? sanitize_key( wp_unslash( $_POST['section'] ) ) : '';
		if ( ! isset( self::sections()[ $key ] ) ) {
			wp_die( 'ไม่รู้จักส่วนนี้' );
		}
		$s     = self::sections()[ $key ];
		$raw   = isset( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$found = self::find_widget( $key );
		if ( ! $found ) {
			self::back( array( 'mzerr' => $key . '-nowidget' ) );
		}
		$content = $found['content'];
		$extra   = array();

		if ( 'youtube' === $key ) {
			$handle = self::parse_youtube( $raw );
			if ( ! $handle ) {
				self::back( array( 'mzerr' => 'youtube-format' ) );
			}
			$shorts = ! empty( $_POST['shorts'] );
			if ( class_exists( 'MZ_YouTube_Feed' ) ) {
				delete_transient( 'mz_yt_cid_' . md5( strtolower( $handle ) ) . '_fail' );
				if ( ! MZ_YouTube_Feed::channel_id( $handle ) ) {
					self::back( array( 'mzerr' => 'youtube-notfound' ) );
				}
				$extra['n'] = count( MZ_YouTube_Feed::videos( $handle, $shorts ) );
			}
			$url     = self::youtube_url( $handle );
			$content = preg_replace_callback(
				'/\[mz_youtube[^\]]*\]/',
				function ( $m ) use ( $handle, $shorts ) {
					$sc = preg_match( '/handle="[^"]*"/', $m[0] ) ? preg_replace( '/handle="[^"]*"/', 'handle="' . $handle . '"', $m[0] ) : substr( $m[0], 0, -1 ) . ' handle="' . $handle . '"]';
					$sc = preg_match( '/shorts="[^"]*"/', $sc ) ? preg_replace( '/shorts="[^"]*"/', 'shorts="' . ( $shorts ? 'yes' : 'no' ) . '"', $sc ) : substr( $sc, 0, -1 ) . ' shorts="' . ( $shorts ? 'yes' : 'no' ) . '"]';
					return $sc;
				},
				$content,
				1
			);
		} else {
			$url = self::parse_facebook( $raw );
			if ( ! $url ) {
				self::back( array( 'mzerr' => 'facebook-format' ) );
			}
			$mode = ( isset( $_POST['fbmode'] ) && 'embed' === $_POST['fbmode'] ) ? 'embed' : 'plugin';
			if ( 'embed' === $mode && preg_match( '#/share/|fb\.me/#i', $url ) ) {
				self::back( array( 'mzerr' => 'facebook-share' ) );
			}
			update_option( self::FBMODE, $mode, true );
			$extra['m'] = $mode;
		}
		$content = self::set_href( $content, $s['link'], $url );

		$all  = get_option( 'widget_custom_html', array() );
		$prev = array(
			'time'    => current_time( 'mysql' ),
			'user'    => wp_get_current_user()->user_login,
			'section' => $key,
			'widgets' => array( $found['n'] => $all[ $found['n'] ]['content'] ),
		);
		$all[ $found['n'] ]['content'] = $content;
		if ( isset( $all[ self::FOLLOW ]['content'] ) ) {
			$prev['widgets'][ self::FOLLOW ]  = $all[ self::FOLLOW ]['content'];
			$all[ self::FOLLOW ]['content'] = self::set_href( $all[ self::FOLLOW ]['content'], 'mz-follow__btn ' . $s['follow'], $url );
		}
		$history = get_option( self::HISTORY, array() );
		$history = is_array( $history ) ? $history : array();
		array_unshift( $history, $prev );
		update_option( self::HISTORY, array_slice( $history, 0, 10 ), false );
		update_option( 'widget_custom_html', $all );
		do_action( 'litespeed_purge_all' );

		self::back( array_merge( array( 'mzh' => $key . '-url' ), $extra ) );
	}

	private static function notice() {
		$sec = self::sections();
		$err = isset( $_GET['mzerr'] ) ? sanitize_key( wp_unslash( $_GET['mzerr'] ) ) : '';
		if ( $err ) {
			$msgs = array(
				'youtube-format'    => 'ลิงก์ช่อง YouTube ไม่ถูกต้อง ใช้แบบ https://www.youtube.com/@ชื่อช่อง',
				'youtube-notfound'  => 'หาช่อง YouTube นี้ไม่เจอ ลองเปิดลิงก์ในเบราว์เซอร์ดูว่าถูกต้อง แล้วคัดลอกจากแถบที่อยู่มาวาง',
				'facebook-format'   => 'ลิงก์เพจ Facebook ไม่ถูกต้อง ต้องขึ้นต้นด้วย https://www.facebook.com/',
				'facebook-share'    => 'กล่องโพสต์ของ Facebook ต้องใช้ลิงก์เพจจริง เช่น https://www.facebook.com/ชื่อเพจ (ลิงก์แบบ /share/ ใช้ไม่ได้) จึงยังไม่ได้บันทึก',
				'youtube-nowidget'  => 'ไม่พบวิดเจ็ต YouTube บนหน้าแรก จึงยังไม่ได้บันทึก',
				'facebook-nowidget' => 'ไม่พบวิดเจ็ต Facebook บนหน้าแรก จึงยังไม่ได้บันทึก',
			);
			if ( isset( $msgs[ $err ] ) ) {
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $msgs[ $err ] ) . '</p></div>';
			}
			return;
		}
		$msg = isset( $_GET['mzh'] ) ? sanitize_key( wp_unslash( $_GET['mzh'] ) ) : '';
		if ( ! $msg ) {
			return;
		}
		$parts = explode( '-', $msg );
		if ( ! isset( $sec[ $parts[0] ] ) ) {
			return;
		}
		$what = end( $parts );
		if ( 'url' === $what ) {
			$text = 'บันทึกลิงก์ใหม่ของ "' . $sec[ $parts[0] ]['title'] . '" แล้ว (ปุ่มในกล่อง "ติดตามเรา" เปลี่ยนตามให้ด้วย)';
			$type = 'success';
			if ( 'facebook' === $parts[0] && isset( $_GET['m'] ) ) {
				$text .= 'embed' === $_GET['m'] ? ' หน้าแรกแสดงโพสต์จากเพจนี้ผ่านกล่องโพสต์ของ Facebook' : ' หน้าแรกแสดงโพสต์จากเพจที่เชื่อมไว้ในปลั๊กอิน Facebook Feed';
			}
			if ( 'youtube' === $parts[0] && isset( $_GET['n'] ) ) {
				$n     = (int) $_GET['n'];
				$text .= $n ? ' พบ ' . $n . ' คลิปล่าสุดจากช่องนี้' : ' แต่ยังไม่พบคลิปจากช่องนี้ ถ้าช่องมีแต่ Shorts ให้ติ๊ก "รวมคลิป Shorts" แล้วบันทึกอีกครั้ง';
				$type  = $n ? 'success' : 'warning';
			}
		} else {
			$text = ( 'on' === $what ? 'เปิดแสดง' : 'ซ่อน' ) . ' "' . $sec[ $parts[0] ]['title'] . '" แล้ว';
			$type = 'success';
		}
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$states = self::states();
		?>
		<div class="wrap mzh">
			<h1>ส่วนหน้าแรก (YouTube / Facebook)</h1>
			<p class="description">กดสวิตช์เพื่อแสดงหรือซ่อนแต่ละส่วนบนหน้าแรก หรือวางลิงก์ใหม่แล้วกด "บันทึกลิงก์" มีผลทันที (ระบบล้างแคชให้อัตโนมัติ)</p>
			<?php self::notice(); ?>
			<div class="mzh-list">
			<?php
			foreach ( self::sections() as $key => $s ) :
				$on    = $states[ $key ];
				$found = self::find_widget( $key );
				$cur   = $found ? self::href_of( $found['content'], $s['link'] ) : '';
				$yt    = ( 'youtube' === $key && $found ) ? self::yt_atts( $found['content'] ) : null;
				if ( $yt && $yt['handle'] ) {
					$cur = self::youtube_url( $yt['handle'] );
				}
				?>
				<div class="mzh-card <?php echo $on ? 'is-on' : 'is-off'; ?>">
					<div class="mzh-top">
						<span class="dashicons <?php echo esc_attr( $s['icon'] ); ?> mzh-icon"></span>
						<div class="mzh-body">
							<h2><?php echo esc_html( $s['title'] ); ?></h2>
							<p class="mzh-status"><span class="mzh-dot"></span> <?php echo $on ? 'กำลังแสดงบนหน้าแรก' : 'ซ่อนอยู่ ผู้เข้าชมไม่เห็นส่วนนี้'; ?></p>
							<p class="description">ตำแหน่ง: <?php echo esc_html( $s['where'] ); ?></p>
						</div>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mzh-toggle">
							<?php wp_nonce_field( 'mz_home_sections_save' ); ?>
							<input type="hidden" name="action" value="mz_home_sections_save">
							<input type="hidden" name="section" value="<?php echo esc_attr( $key ); ?>">
							<input type="hidden" name="on" value="<?php echo $on ? '0' : '1'; ?>">
							<button type="submit" class="mzh-switch" role="switch" aria-checked="<?php echo $on ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr( ( $on ? 'ปิด ' : 'เปิด ' ) . $s['title'] ); ?>">
								<span class="mzh-knob"></span>
							</button>
							<span class="mzh-label"><?php echo $on ? 'เปิด' : 'ปิด'; ?></span>
						</form>
					</div>
					<?php if ( ! $found ) : ?>
						<p class="mzh-warn">ไม่พบวิดเจ็ตของส่วนนี้บนหน้าแรก (อาจถูกลบออกจากหน้า วิดเจ็ต) จึงแก้ลิงก์ไม่ได้</p>
					<?php else : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mzh-url">
							<?php wp_nonce_field( 'mz_home_sections_url' ); ?>
							<input type="hidden" name="action" value="mz_home_sections_url">
							<input type="hidden" name="section" value="<?php echo esc_attr( $key ); ?>">
							<label for="mzh-url-<?php echo esc_attr( $key ); ?>"><?php echo 'youtube' === $key ? 'ลิงก์ช่อง YouTube' : 'ลิงก์เพจ Facebook'; ?></label>
							<div class="mzh-row">
								<input type="text" inputmode="url" id="mzh-url-<?php echo esc_attr( $key ); ?>" name="url" class="regular-text" value="<?php echo esc_attr( $cur ); ?>" placeholder="<?php echo 'youtube' === $key ? 'https://www.youtube.com/@ชื่อช่อง' : 'https://www.facebook.com/ชื่อเพจ'; ?>" required>
								<button type="submit" class="button button-primary">บันทึกลิงก์</button>
								<?php if ( $cur ) : ?>
									<a class="button" href="<?php echo esc_url( $cur ); ?>" target="_blank" rel="noopener">เปิดดู ↗</a>
								<?php endif; ?>
							</div>
							<?php if ( 'youtube' === $key ) : ?>
								<label class="mzh-check"><input type="checkbox" name="shorts" value="1" <?php checked( $yt && $yt['shorts'] ); ?>> รวมคลิป Shorts (ติ๊กไว้ถ้าช่องลงคลิปสั้นเป็นหลัก)</label>
								<p class="description">หน้าแรกจะดึงคลิปล่าสุดของช่องนี้มาแสดงเอง (อัปเดตทุก 1 ชั่วโมง) ลิงก์ "ไปที่ช่อง" และปุ่ม YouTube ในกล่อง "ติดตามเรา" เปลี่ยนตามให้ด้วย</p>
							<?php else : ?>
								<?php
								$mode = self::fb_mode();
								$src  = self::fb_source_name();
								?>
								<fieldset class="mzh-modes">
									<legend>โพสต์ที่แสดงบนหน้าแรก ดึงมาจาก</legend>
									<label><input type="radio" name="fbmode" value="embed" <?php checked( 'embed', $mode ); ?>> <strong>เพจตามลิงก์ด้านบน</strong> ผ่านกล่องโพสต์ทางการของ Facebook (ไม่ต้องเชื่อมบัญชี ใช้ได้กับเพจสาธารณะ หน้าตาเป็นแบบของ Facebook ระบบขยายให้เต็มความกว้างคอลัมน์ และเป็นพื้นขาวเสมอ)</label>
									<label><input type="radio" name="fbmode" value="plugin" <?php checked( 'plugin', $mode ); ?>> <strong>ปลั๊กอิน Facebook Feed</strong><?php echo $src ? ' (เพจที่เชื่อมไว้: ' . esc_html( $src ) . ')' : ''; ?> แสดงเป็นการ์ดตามธีมเว็บ แต่ต้องเชื่อมเพจด้วยบัญชีผู้ดูแลเพจ<?php if ( current_user_can( 'manage_options' ) ) { echo ' <a href="' . esc_url( admin_url( 'admin.php?page=cff-feed-builder' ) ) . '">ไปที่ Facebook Feed ›</a>'; } ?></label>
								</fieldset>
								<p class="description">ลิงก์ "ไปที่เพจ" และปุ่ม Facebook ในกล่อง "ติดตามเรา" จะเปลี่ยนเป็นลิงก์นี้ด้วย</p>
							<?php endif; ?>
						</form>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			</div>
			<p><a class="button" href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener">ดูหน้าแรก ↗</a></p>
		</div>
		<style>
			.mzh-list{max-width:820px;display:grid;gap:14px;margin:18px 0}
			.mzh-card{background:#fff;border:1px solid #dcdcde;border-left:4px solid #00a32a;border-radius:8px;padding:16px 18px}
			.mzh-card.is-off{border-left-color:#a7aaad;background:#f6f7f7}
			.mzh-top{display:flex;align-items:center;gap:16px}
			.mzh-icon{font-size:34px;width:34px;height:34px;color:#1d2327}
			.mzh-card.is-off .mzh-icon{color:#8c8f94}
			.mzh-body{flex:1;min-width:0}
			.mzh-body h2{margin:0 0 4px;font-size:16px}
			.mzh-body p{margin:2px 0}
			.mzh-status{font-weight:600}
			.mzh-dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:#00a32a;margin-right:4px}
			.is-off .mzh-dot{background:#a7aaad}
			.mzh-toggle{display:flex;flex-direction:column;align-items:center;gap:4px;margin:0}
			.mzh-switch{position:relative;width:58px;height:32px;border-radius:16px;border:0;cursor:pointer;background:#a7aaad;padding:0;transition:background .2s}
			.is-on .mzh-switch{background:#00a32a}
			.mzh-knob{position:absolute;top:4px;left:4px;width:24px;height:24px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.3);transition:left .2s}
			.is-on .mzh-knob{left:30px}
			.mzh-switch:focus-visible{outline:2px solid #2271b1;outline-offset:2px}
			.mzh-label{font-size:12px;color:#50575e}
			.mzh-url{margin:14px 0 0;padding-top:14px;border-top:1px solid #f0f0f1}
			.mzh-url>label{display:block;font-weight:600;margin-bottom:6px}
			.mzh-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
			.mzh-row input[type=text]{flex:1;min-width:220px}
			.mzh-check{display:block;margin:8px 0 4px}
			.mzh-url .description{margin:6px 0 0}
			.mzh-modes{margin:10px 0 0;padding:0;border:0}.mzh-modes legend{font-weight:600;margin-bottom:4px}.mzh-modes label{display:block;margin:4px 0;line-height:1.5}
			.mzh-warn{margin:12px 0 0;color:#b32d2e;font-weight:600}
			@media (max-width:600px){.mzh-icon{display:none}}
		</style>
		<?php
	}
}

MZ_Home_Sections::init();
