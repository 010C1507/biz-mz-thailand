<?php
/**
 * Plugin Name: MZ เปรียบเทียบรถ
 * Description: หน้า "เปรียบเทียบรถ" (รถใหม่ทุกรุ่นที่ขายในไทย) เทียบมิติตัวถัง ที่จอดรถ ราคา สูงสุด 4 รุ่น พร้อมหน้ารวมทุกรุ่นและตัวกรอง ตรวจรายชื่อรุ่นวันละครั้ง ส่วนรายละเอียดดึงจากเว็บผู้ผลิตเมื่อมีคนเลือกรุ่นนั้น จัดการที่เมนู เปรียบเทียบรถ เปิด/ปิดได้ใน Package Control
 * Version: 1.1.0
 *
 * วางไว้ใน wp-content/mu-plugins/ คู่กับโฟลเดอร์ mz-car-compare/ (app.js, app.css, seed.json)
 * หน้าเว็บ: shortcode [mz_car_compare] ปลั๊กอินสร้างหน้า "เปรียบเทียบรถ" (/car-compare/) และเพิ่มในเมนูหลักให้เองครั้งแรกที่ผู้ดูแลเข้าหลังบ้าน
 * ข้อมูล: option mz_cc_models (รุ่นรถ), mz_cc_pending (รอตรวจ), mz_cc_settings, mz_cc_state, mz_cc_log, mz_cc_spend
 * งานรายวัน (wp-cron mz_cc_daily) เก็บแค่ "รายชื่อรุ่น" (ชื่อ ประเภทตัวถัง ลิงก์หน้ารุ่นทางการ) ไม่ดึงราคา/สเปก:
 *   1) โปรแกรมธรรมดา (ไม่ใช้ AI): อ่านหัวข่าว RSS รถไทย และหน้ารวมรุ่นทางการของยี่ห้อที่ใส่ลิงก์ไว้ เทียบกับเมื่อวาน
 *   2) Claude Haiku อ่านหัวข่าววันละ 1 ครั้ง (ไม่ค้นเว็บ) บอกว่ายี่ห้อไหนมีรุ่นใหม่/เลิกขาย
 *   3) เรียก Claude + web search เฉพาะยี่ห้อที่มีการเปลี่ยนแปลง ยังไม่เคยมีข้อมูล หรือครบรอบตรวจ (ค่าเริ่มต้น 30 วัน) ทีละยี่ห้อผ่าน mz_cc_step
 *   รุ่นหายหลายรุ่นพร้อมกันเข้าคิวรอตรวจ รุ่นที่ไม่พบ 3 รอบติดกันจึงถูกนำออก
 * รายละเอียด (ราคา ขุมพลัง มิติตัวถัง) ดึงเฉพาะเมื่อผู้ชมเลือกรุ่นนั้น (AJAX mzcc_spec -> คิว mz_cc_spec_step) แล้วเก็บไว้
 *   ไม่มีการดึงเองเบื้องหลัง กันยิงด้วยจำนวนต่อวัน จำนวนต่อ IP ต่อชั่วโมง และเพดานงบรายเดือน (USD)
 *   ใช้ API key เดียวกับ AI เขียนบทความ ไม่เก็บ key ใหม่
 * ถอนการติดตั้ง: ลบไฟล์นี้และโฟลเดอร์ mz-car-compare/ หน้า "เปรียบเทียบรถ" จะเหลือแค่ข้อความ shortcode (ลบหน้าและเมนูได้ในหลังบ้าน)
 */

defined( 'ABSPATH' ) || exit;

final class MZ_Car_Compare {

	const VERSION   = '1.1.0';
	const OPT       = 'mz_cc_settings';
	const DATA      = 'mz_cc_models';
	const PENDING   = 'mz_cc_pending';
	const STATE     = 'mz_cc_state';
	const LOG       = 'mz_cc_log';
	const SPEND     = 'mz_cc_spend';
	const CRON      = 'mz_cc_daily';
	const STEP      = 'mz_cc_step';
	const LOCK      = 'mz_cc_lock';
	const SPECQ     = 'mz_cc_specq';
	const SPECDAY   = 'mz_cc_specday';
	const SPEC_STEP = 'mz_cc_spec_step';
	const SPEC_LOCK = 'mz_cc_spec_lock';
	const CAP       = 'manage_options';
	const SLUG      = 'mz-car-compare';
	const API_VER   = '2026-10-21';
	const PAGE_SLUG = 'car-compare';

	/** ราคา USD ต่อ 1 ล้าน token (input, output) ใช้ประมาณค่าใช้จ่าย; ค้นเว็บครั้งละ 0.01 USD. */
	const PRICES = array(
		'claude-haiku-5-5'  => array( 0.10, 0.50 ),
		'claude-sonnet-5-5' => array( 2.00, 10.00 ),
		'claude-opus-5-5'   => array( 4.00, 20.00 ),
	);
	const SEARCH_USD = 0.01;

	public static function models_ai() {
		return array(
			'claude-haiku-5-5'  => 'Claude Haiku 5.5 (แนะนำ ถูกที่สุด ประมาณ 2-3 บาทต่อยี่ห้อ)',
			'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (อ่านสเปกแม่นกว่า ประมาณ 6-10 บาทต่อยี่ห้อ)',
			'claude-opus-5-5'   => 'Claude Opus 5.5 (แม่นที่สุด ประมาณ 10-20 บาทต่อยี่ห้อ)',
		);
	}

	public static function modes() {
		return array(
			'auto'   => array( 'อัปเดตอัตโนมัติ', 'ทุกวัน ค่าที่ผิดปกติรอตรวจก่อน' ),
			'review' => array( 'รอตรวจทุกครั้ง', 'ทุกวัน แต่ขึ้นเว็บเมื่อกดอนุมัติ' ),
			'off'    => array( 'ปิด', 'ซ่อนเมนู/หน้า และหยุดอัปเดต' ),
		);
	}

	public static function bodies() {
		return array(
			'sedan'     => 'รถเก๋ง',
			'hatchback' => 'แฮทช์แบ็ก',
			'suv'       => 'SUV / ครอสโอเวอร์',
			'ppv'       => 'PPV',
			'pickup'    => 'กระบะ',
			'mpv'       => 'MPV',
			'van'       => 'รถตู้',
			'wagon'     => 'แวกอน',
			'sports'    => 'สปอร์ต / คูเป้ / เปิดประทุน',
		);
	}

	public static function powers() {
		return array(
			'ICE'  => 'เบนซิน / ดีเซล',
			'HEV'  => 'ไฮบริด (HEV/MHEV/e-POWER)',
			'PHEV' => 'ปลั๊กอินไฮบริด / EREV',
			'EV'   => 'ไฟฟ้า 100%',
		);
	}

	public static function default_brands() {
		return implode(
			"\n",
			array( 'Toyota', 'Honda', 'Isuzu', 'Mitsubishi', 'Nissan', 'Mazda', 'Suzuki', 'Ford', 'MG', 'Hyundai', 'Kia', 'BYD', 'Denza', 'GWM (Haval, ORA, Tank, WEY)', 'Chery (Omoda, Jaecoo)', 'Changan (Deepal, Avatr)', 'GAC (AION, Hyptec)', 'Neta', 'Zeekr', 'XPENG', 'Li Auto', 'Voyah', 'Wuling', 'Leapmotor', 'Geely', 'BAW', 'Farizon', 'Foton', 'Mercedes-Benz', 'BMW', 'MINI', 'Audi', 'Volkswagen', 'Porsche', 'Volvo', 'Lexus', 'Peugeot', 'Subaru', 'Tesla', 'Land Rover', 'Jaguar', 'Lotus', 'Ferrari', 'Lamborghini', 'Rolls-Royce', 'Bentley' )
		);
	}

	/** แหล่งข่าวรถไทย (RSS ฟรี) บรรทัดละ "ชื่อ | URL". */
	public static function default_feeds() {
		$g = function ( $q ) {
			return 'https://news.google.com/rss/search?q=' . rawurlencode( $q . ' when:2d' ) . '&hl=th&gl=TH&ceid=TH:th';
		};
		return implode(
			"\n",
			array(
				'ข่าวเปิดตัว/ราคารถใหม่ | ' . $g( 'เปิดตัว ราคา รถยนต์ ไทย' ),
				'ข่าวรถ EV | ' . $g( 'รถยนต์ไฟฟ้า ราคา เปิดตัว ไทย' ),
				'ข่าวเลิกขาย | ' . $g( 'ยุติการจำหน่าย OR ยุติการผลิต รถยนต์ ไทย' ),
			)
		);
	}

	public static function defaults() {
		return array(
			'mode'        => 'auto',
			'ai_model'    => 'claude-haiku-5-5',
			'full_days'   => 30,    // ตรวจเต็มทุกยี่ห้อทุกกี่วัน แม้ไม่มีข่าว (กันตกหล่น).
			'max_per_day' => 10,    // ตรวจด้วย AI ได้สูงสุดกี่ยี่ห้อต่อวัน (ไม่นับกดเอง).
			'news_scan'   => 1,     // ให้ Haiku อ่านหัวข่าว RSS วันละครั้ง.
			'run_hour'    => 3,     // เริ่มงานรายวันกี่โมง (เวลาเว็บ).
			'budget_usd'  => 15,    // เพดานค่าใช้จ่ายต่อเดือน (USD) 0 = ไม่จำกัด.
			'max_search'  => 3,     // ค้นเว็บได้สูงสุดกี่ครั้งต่อยี่ห้อ (หาแค่ชื่อรุ่น).
			'spec_daily_max' => 80, // ดึงสเปกรวมทุกทางไม่เกินกี่รุ่นต่อวัน.
			'spec_per_ip'    => 6,  // ผู้ชม 1 คน (IP) ขอดึงสเปกได้กี่รุ่นต่อชั่วโมง.
			'detail_days'    => 30, // รายละเอียดเก่ากว่านี้ ดึงใหม่เมื่อมีคนเลือกรุ่นนั้น.
			'spec_source'    => 'news', // official = เว็บผู้ผลิตอย่างเดียว, news = เว็บผู้ผลิตก่อน แล้วสำรองด้วยเว็บข่าวรถไทย.
			'brands'      => self::default_brands(),
			'feeds'       => self::default_feeds(),
			'blocked'     => 'bangkokmotorhaus.com', // เว็บที่ห้ามดึงข้อมูลอัตโนมัติตามข้อตกลงของเขา: AI จะไม่ค้น/เปิดเว็บเหล่านี้.
			'default_ids' => 'toyota-alphard-hev,denza-d9,xpeng-x9,honda-stepwgn',
			'page_id'     => 0,
			'menu_done'   => 0,
		);
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_seed' ), 5 );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_shortcode( 'mz_car_compare', array( __CLASS__, 'shortcode' ) );
		add_filter( 'wp_nav_menu_objects', array( __CLASS__, 'hide_menu_item' ) );
		add_action( self::CRON, array( __CLASS__, 'cron_daily' ) );
		add_action( self::STEP, array( __CLASS__, 'cron_step' ) );
		add_action( self::SPEC_STEP, array( __CLASS__, 'cron_spec_step' ) );
		add_action( 'wp_ajax_mzcc_spec', array( __CLASS__, 'ajax_spec' ) );
		add_action( 'wp_ajax_nopriv_mzcc_spec', array( __CLASS__, 'ajax_spec' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_create_page' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		foreach ( array( 'save', 'run', 'review', 'model', 'import' ) as $a ) {
			add_action( 'admin_post_mz_cc_' . $a, array( __CLASS__, 'action_' . $a ) );
		}
	}

	/* ------------------------------------------------------------ ค่าตั้ง / ข้อมูล */

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	private static function save_settings( $s ) {
		update_option( self::OPT, $s, false );
	}

	public static function mode() {
		$m = self::settings()['mode'];
		return isset( self::modes()[ $m ] ) ? $m : 'auto';
	}

	/** เปลี่ยนโหมด (ใช้โดย Package Control และหน้าตั้งค่า). */
	public static function set_mode( $mode ) {
		if ( ! isset( self::modes()[ $mode ] ) ) {
			return false;
		}
		$s         = self::settings();
		$s['mode'] = $mode;
		self::save_settings( $s );
		self::schedule();
		do_action( 'litespeed_purge_all' );
		return true;
	}

	/** สรุปสั้น ๆ ใต้การ์ด Package Control. */
	public static function summary() {
		$st    = self::state();
		$spend = self::spend();
		$out   = number_format_i18n( count( self::active_models() ) ) . ' รุ่น';
		if ( ! empty( $st['last_done'] ) ) {
			$out .= ' · อัปเดตล่าสุด ' . wp_date( 'j M H:i', (int) $st['last_done'] );
		}
		$pend = self::pending_count();
		if ( $pend ) {
			$out .= ' · รอตรวจ ' . $pend . ' รายการ';
		}
		return $out . ' · เดือนนี้ใช้ไป ~$' . number_format( $spend['usd'], 2 );
	}

	public static function models() {
		$m = get_option( self::DATA, array() );
		return is_array( $m ) ? $m : array();
	}

	private static function save_models( $m ) {
		ksort( $m );
		update_option( self::DATA, $m, false );
	}

	/** รุ่นที่แสดงบนหน้าเว็บ (ไม่ซ่อน). */
	public static function active_models() {
		return array_filter(
			self::models(),
			function ( $r ) {
				return empty( $r['hidden'] );
			}
		);
	}

	public static function state() {
		$s = get_option( self::STATE, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array( 'queue' => array(), 'running' => 0, 'started' => 0, 'last_done' => 0, 'brands' => array(), 'note' => '' )
		);
	}

	private static function save_state( $s ) {
		update_option( self::STATE, $s, false );
	}

	public static function log( $msg, $brand = '' ) {
		$log   = get_option( self::LOG, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array( 't' => time(), 'brand' => $brand, 'msg' => $msg );
		update_option( self::LOG, array_slice( $log, -60 ), false );
	}

	/** ค่าใช้จ่ายเดือนนี้ (ประมาณจาก usage ของ API). */
	public static function spend() {
		$s     = get_option( self::SPEND, array() );
		$month = wp_date( 'Y-m' );
		if ( ! is_array( $s ) || ! isset( $s['month'] ) || $s['month'] !== $month ) {
			$s = array( 'month' => $month, 'usd' => 0.0, 'calls' => 0, 'searches' => 0 );
		}
		return $s;
	}

	private static function add_spend( $model, $usage ) {
		$s   = self::spend();
		$p   = isset( self::PRICES[ $model ] ) ? self::PRICES[ $model ] : self::PRICES['claude-opus-5-5'];
		$in  = (int) ( isset( $usage['input_tokens'] ) ? $usage['input_tokens'] : 0 )
			+ (int) ( isset( $usage['cache_creation_input_tokens'] ) ? $usage['cache_creation_input_tokens'] : 0 )
			+ (int) ( isset( $usage['cache_read_input_tokens'] ) ? $usage['cache_read_input_tokens'] : 0 ) / 10;
		$out = (int) ( isset( $usage['output_tokens'] ) ? $usage['output_tokens'] : 0 );
		$web = (int) ( isset( $usage['server_tool_use']['web_search_requests'] ) ? $usage['server_tool_use']['web_search_requests'] : 0 );
		$s['usd']      += $in / 1e6 * $p[0] + $out / 1e6 * $p[1] + $web * self::SEARCH_USD;
		$s['calls']    += 1;
		$s['searches'] += $web;
		update_option( self::SPEND, $s, false );
	}

	public static function over_budget() {
		$b = (float) self::settings()['budget_usd'];
		return $b > 0 && self::spend()['usd'] >= $b;
	}

	/** ยี่ห้อที่ติดตาม: key => "ชื่อ (แบรนด์ย่อย)". บรรทัดในตั้งค่าใส่ "| ลิงก์หน้าราคา" ต่อท้ายได้. */
	public static function brand_list() {
		$out = array();
		foreach ( self::brand_rows() as $key => $row ) {
			$out[ $key ] = $row['line'];
		}
		return $out;
	}

	public static function brand_rows() {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) self::settings()['brands'] ) as $line ) {
			$parts = array_map( 'trim', explode( '|', wp_strip_all_tags( $line ), 2 ) );
			if ( '' === $parts[0] ) {
				continue;
			}
			$url                                  = isset( $parts[1] ) ? esc_url_raw( $parts[1], array( 'http', 'https' ) ) : '';
			$out[ self::brand_key( $parts[0] ) ] = array( 'line' => $parts[0], 'url' => $url );
		}
		return $out;
	}

	/** โดเมนที่ AI ห้ามค้น/เปิด (คั่นด้วยจุลภาคหรือขึ้นบรรทัด). */
	public static function blocked_domains() {
		$out = array();
		foreach ( preg_split( '/[\s,]+/', strtolower( (string) self::settings()['blocked'] ) ) as $d ) {
			$d = preg_replace( '#^https?://|/.*$|^www\.#', '', trim( $d ) );
			if ( preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $d ) ) {
				$out[] = $d;
			}
		}
		return array_values( array_unique( array_slice( $out, 0, 30 ) ) );
	}

	public static function feed_list() {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) self::settings()['feeds'] ) as $line ) {
			$parts = array_map( 'trim', explode( '|', $line, 2 ) );
			$url   = esc_url_raw( isset( $parts[1] ) ? $parts[1] : $parts[0], array( 'http', 'https' ) );
			if ( $url ) {
				$out[] = array( 'name' => isset( $parts[1] ) ? sanitize_text_field( $parts[0] ) : wp_parse_url( $url, PHP_URL_HOST ), 'url' => $url );
			}
		}
		return array_slice( $out, 0, 10 );
	}

	/** ชื่อยี่ห้อหลัก (ตัดวงเล็บ) เช่น "GWM (Haval, ORA)" -> "GWM". */
	public static function brand_name( $line ) {
		return trim( preg_replace( '/\s*[(|].*$/', '', $line ) );
	}

	public static function brand_key( $line ) {
		return sanitize_title( self::brand_name( $line ) );
	}

	/** ข้อมูลตั้งต้น (37 รุ่น MPV) ใส่ครั้งแรกเมื่อยังไม่มีข้อมูล. */
	public static function maybe_seed() {
		if ( false !== get_option( self::DATA, false ) ) {
			return;
		}
		$file = __DIR__ . '/mz-car-compare/seed.json';
		$rows = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$c = self::clean_model( $r, isset( $r['brand'] ) ? $r['brand'] : '' );
			if ( $c ) {
				$c['id']         = sanitize_title( $r['id'] );
				$c['checked']    = isset( $r['checked'] ) ? sanitize_text_field( $r['checked'] ) : '';
				$c['spec_checked'] = $c['spec'] ? $c['checked'] : '';
				$out[ $c['id'] ] = $c;
			}
		}
		add_option( self::DATA, $out, '', false );
	}

	/* ------------------------------------------------------------ ตรวจ/ทำความสะอาดข้อมูลรุ่น */

	private static function int_in( $v, $min, $max ) {
		if ( ! is_numeric( $v ) ) {
			return null;
		}
		$v = (int) round( (float) $v );
		return ( $v >= $min && $v <= $max ) ? $v : null;
	}

	/** ค่าของรายชื่อรุ่น (ตรวจรายวัน) และค่าสเปก (ดึงจากเว็บผู้ผลิตทีละรุ่น เก็บไว้). */
	/** งานรายวันเก็บแค่นี้: ชื่อรุ่น ประเภทตัวถัง และลิงก์หน้ารุ่นบนเว็บทางการ. */
	const LINEUP_KEYS = array( 'name', 'short', 'body', 'url' );
	/** รายละเอียดที่ดึงเมื่อผู้ชมเลือกรุ่นนั้นเท่านั้น. */
	const INFO_KEYS = array( 'segmentLabel', 'powerType', 'powerDetail', 'priceMin', 'priceMax', 'note' );
	const SPEC_KEYS = array( 'length', 'width', 'height', 'wheelbase', 'groundClearance', 'turningRadius', 'seats', 'doors' );

	/** ค่าสเปกที่ผ่านการตรวจ หรือ null ถ้าไม่มี ยาว กว้าง สูง ที่ใช้ได้. */
	public static function clean_specs( $r ) {
		if ( ! is_array( $r ) ) {
			return null;
		}
		$len = self::int_in( isset( $r['length'] ) ? $r['length'] : null, 2400, 6500 );
		$wid = self::int_in( isset( $r['width'] ) ? $r['width'] : null, 1300, 2300 );
		$hei = self::int_in( isset( $r['height'] ) ? $r['height'] : null, 1000, 2600 );
		if ( ! $len || ! $wid || ! $hei ) {
			return null;
		}
		$tr = isset( $r['turningRadius'] ) && is_numeric( $r['turningRadius'] ) ? round( (float) $r['turningRadius'], 2 ) : null;
		if ( null !== $tr && ( $tr < 3.5 || $tr > 8.5 ) ) {
			$tr = null;
		}
		$txt = function ( $k ) use ( $r ) {
			return isset( $r[ $k ] ) && is_scalar( $r[ $k ] ) ? mb_substr( trim( sanitize_text_field( (string) $r[ $k ] ) ), 0, 40 ) : '';
		};
		return array(
			'length'          => $len,
			'width'           => $wid,
			'height'          => $hei,
			'wheelbase'       => self::int_in( isset( $r['wheelbase'] ) ? $r['wheelbase'] : null, 1700, 4200 ),
			'groundClearance' => self::int_in( isset( $r['groundClearance'] ) ? $r['groundClearance'] : null, 70, 400 ),
			'turningRadius'   => $tr,
			'seats'           => $txt( 'seats' ),
			'doors'           => $txt( 'doors' ),
		);
	}

	public static function clean_urls( $list, $max = 4 ) {
		$src = array();
		foreach ( (array) $list as $u ) {
			$u = is_string( $u ) ? esc_url_raw( trim( $u ), array( 'http', 'https' ) ) : '';
			$h = $u ? strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( $u, PHP_URL_HOST ) ) ) : '';
			if ( ! $u || ! $h || in_array( $h, self::blocked_domains(), true ) ) {
				continue;
			}
			if ( ! in_array( $u, $src, true ) && count( $src ) < $max ) {
				$src[] = $u;
			}
		}
		return $src;
	}

	/**
	 * คืน array ที่สะอาดของรุ่นหนึ่ง หรือ null ถ้าไม่มีชื่อ.
	 * ถ้ามี ยาว กว้าง สูง ที่ใช้ได้ = มีสเปก ('spec' => true) ไม่งั้นค่าสเปกเป็น null รอดึงจากเว็บผู้ผลิต.
	 */
	public static function clean_model( $r, $brand ) {
		if ( ! is_array( $r ) ) {
			return null;
		}
		$txt  = function ( $k, $len = 120 ) use ( $r ) {
			return isset( $r[ $k ] ) && is_scalar( $r[ $k ] ) ? mb_substr( trim( sanitize_text_field( (string) $r[ $k ] ) ), 0, $len ) : '';
		};
		$name = $txt( 'name', 90 );
		if ( '' === $name ) {
			return null;
		}
		$spec = self::clean_specs( $r );
		$body  = isset( $r['body'] ) && isset( self::bodies()[ $r['body'] ] ) ? $r['body'] : 'suv';
		$power = isset( $r['powerType'] ) && isset( self::powers()[ $r['powerType'] ] ) ? $r['powerType'] : '';
		$pmin  = self::int_in( isset( $r['priceMin'] ) ? $r['priceMin'] : null, 150000, 90000000 );
		$pmax  = self::int_in( isset( $r['priceMax'] ) ? $r['priceMax'] : null, 150000, 90000000 );
		if ( $pmin && ( ! $pmax || $pmax < $pmin ) ) {
			$pmax = $pmin;
		}
		if ( ! $pmin && $pmax ) {
			$pmin = $pmax;
		}
		$brand = '' !== $brand ? self::brand_name( $brand ) : $txt( 'brand', 40 );
		$short = $txt( 'short', 40 );
		$url   = self::clean_urls( array( isset( $r['url'] ) ? $r['url'] : '' ), 1 );
		$empty = array_fill_keys( self::SPEC_KEYS, null );
		$empty['seats'] = $txt( 'seats', 40 );
		$empty['doors'] = $txt( 'doors', 40 );
		return array(
			'name'            => $name,
			'short'           => '' !== $short ? $short : $name,
			'brand'           => mb_substr( sanitize_text_field( $brand ), 0, 40 ),
			'body'            => $body,
			'segmentLabel'    => $txt( 'segmentLabel', 60 ),
			'powerType'       => $power,
			'powerDetail'     => $txt( 'powerDetail', 90 ),
			'priceMin'        => $pmin,
			'priceMax'        => $pmax,
			'note'            => $txt( 'note', 160 ),
			'url'             => $url ? $url[0] : '',
			'sources'         => self::clean_urls( isset( $r['sources'] ) ? $r['sources'] : array() ),
			'spec'            => (bool) $spec,
		) + ( $spec ? $spec : $empty );
	}

	/* ------------------------------------------------------------ cron */

	public static function schedule() {
		$next = wp_next_scheduled( self::CRON );
		if ( 'off' === self::mode() ) {
			if ( $next ) {
				wp_clear_scheduled_hook( self::CRON );
			}
			wp_clear_scheduled_hook( self::STEP );
			wp_clear_scheduled_hook( self::SPEC_STEP );
			return;
		}
		$hour = max( 0, min( 23, (int) self::settings()['run_hour'] ) );
		if ( $next ) {
			$h = (int) wp_date( 'G', $next );
			if ( $h === $hour ) {
				return;
			}
			wp_clear_scheduled_hook( self::CRON );
		}
		$d = new DateTime( 'today ' . sprintf( '%02d:00', $hour ), wp_timezone() );
		if ( $d->getTimestamp() <= time() ) {
			$d->modify( '+1 day' );
		}
		wp_schedule_event( $d->getTimestamp(), 'daily', self::CRON );
	}

	/**
	 * งานรายวัน (ประหยัด): หาว่ายี่ห้อไหนควรตรวจด้วย AI วันนี้ แล้วเริ่มคิว.
	 * เหตุผล: ยังไม่มีข้อมูล > หน้าราคาทางการเปลี่ยน > มีข่าว > ครบรอบตรวจเต็ม. จำกัดไม่เกิน max_per_day ยี่ห้อ.
	 */
	public static function cron_daily() {
		if ( 'off' === self::mode() || self::over_budget() ) {
			return;
		}
		$s      = self::settings();
		$rows   = self::brand_rows();
		$st     = self::state();
		$why    = array();
		$have   = array();
		foreach ( self::models() as $r ) {
			$have[ self::brand_key( $r['brand'] ) ] = 1;
		}
		foreach ( $rows as $key => $row ) {
			if ( empty( $have[ $key ] ) && empty( $st['brands'][ $key ]['t'] ) ) {
				$why[ $key ] = 'ยังไม่มีข้อมูล';
			}
		}
		// หน้าราคาทางการ: เทียบชุดตัวเลขราคากับรอบก่อน (ไม่ใช้ AI).
		foreach ( $rows as $key => $row ) {
			if ( ! $row['url'] ) {
				continue;
			}
			$hash = self::price_page_hash( $row['url'] );
			if ( '' === $hash ) {
				continue;
			}
			$old = isset( $st['hashes'][ $key ] ) ? $st['hashes'][ $key ] : '';
			$st['hashes'][ $key ] = $hash;
			if ( $old && $old !== $hash && ! isset( $why[ $key ] ) ) {
				$why[ $key ] = 'หน้ารวมรุ่นทางการเปลี่ยน';
			}
		}
		self::save_state( $st );
		// หัวข่าว: Haiku อ่านวันละครั้ง.
		if ( ! empty( $s['news_scan'] ) ) {
			$news = self::scan_news( $rows );
			if ( is_wp_error( $news ) ) {
				self::log( 'อ่านข่าวไม่สำเร็จ: ' . $news->get_error_message() );
			} else {
				foreach ( $news as $key => $reason ) {
					if ( ! isset( $why[ $key ] ) ) {
						$why[ $key ] = 'ข่าว: ' . $reason;
					}
				}
			}
		}
		// ครบรอบตรวจเต็ม: เก่าสุดก่อน.
		$full = max( 1, (int) $s['full_days'] ) * DAY_IN_SECONDS;
		$old  = array();
		foreach ( $rows as $key => $row ) {
			$t = isset( $st['brands'][ $key ]['t'] ) ? (int) $st['brands'][ $key ]['t'] : 0;
			if ( $t && time() - $t >= $full - 6 * HOUR_IN_SECONDS ) {
				$old[ $key ] = $t;
			}
		}
		asort( $old );
		foreach ( $old as $key => $t ) {
			if ( ! isset( $why[ $key ] ) ) {
				$why[ $key ] = 'ครบรอบตรวจเต็ม';
			}
		}
		$max = max( 1, (int) $s['max_per_day'] );
		$why = array_slice( $why, 0, $max, true );
		if ( ! $why ) {
			self::log( 'ตรวจรายวัน: ไม่มียี่ห้อที่ต้องอัปเดต (ไม่ได้เรียก AI ค้นเว็บ)' );
			return;
		}
		self::start_run( array_keys( $why ), 'รายวัน', $why );
	}

	/** ชุดตัวเลขที่หน้าตาเป็นราคา (6-8 หลักมีจุลภาค) ในหน้าเว็บ แปลงเป็น hash ('' = อ่านไม่ได้). */
	public static function price_page_hash( $url ) {
		$r = wp_safe_remote_get( $url, array( 'timeout' => 20, 'limit_response_size' => 4 * MB_IN_BYTES, 'user-agent' => 'Mozilla/5.0 (compatible; MZThailandCarCompare/1.0; +' . home_url( '/' ) . ')' ) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return '';
		}
		return self::prices_hash( wp_remote_retrieve_body( $r ) );
	}

	public static function prices_hash( $html ) {
		$text = wp_strip_all_tags( preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', (string) $html ) );
		if ( ! preg_match_all( '/(?<![\d,.])\d{1,2},\d{3},\d{3}(?![\d,])|(?<![\d,.])\d{3},\d{3}(?![\d,])/', $text, $m ) ) {
			return '';
		}
		$nums = array_unique( array_map( 'intval', str_replace( ',', '', $m[0] ) ) );
		$nums = array_filter(
			$nums,
			function ( $n ) {
				return $n >= 150000 && $n <= 90000000;
			}
		);
		if ( count( $nums ) < 2 ) {
			return '';
		}
		sort( $nums );
		return md5( implode( ',', $nums ) );
	}

	/** หัวข่าว RSS ภายใน 2 วัน (ไม่ใช้ AI). */
	public static function collect_headlines() {
		$items = array();
		$cut   = time() - 2 * DAY_IN_SECONDS;
		foreach ( self::feed_list() as $f ) {
			$r = wp_safe_remote_get( $f['url'], array( 'timeout' => 15, 'limit_response_size' => 3 * MB_IN_BYTES ) );
			if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
				continue;
			}
			$prev = libxml_use_internal_errors( true );
			$xml  = simplexml_load_string( wp_remote_retrieve_body( $r ), 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
			if ( ! $xml ) {
				continue;
			}
			$entries = isset( $xml->channel->item ) ? $xml->channel->item : ( isset( $xml->entry ) ? $xml->entry : array() );
			$n       = 0;
			foreach ( $entries as $e ) {
				$title = trim( html_entity_decode( wp_strip_all_tags( (string) $e->title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$date  = (string) ( $e->pubDate ? $e->pubDate : ( $e->published ? $e->published : $e->updated ) );
				$ts    = $date ? strtotime( $date ) : 0;
				if ( '' === $title || ( $ts && $ts < $cut ) || $n >= 30 ) {
					continue;
				}
				$items[ md5( $title ) ] = mb_substr( $title, 0, 160 );
				++$n;
			}
		}
		return array_values( $items );
	}

	/**
	 * ให้ Claude Haiku อ่านหัวข่าว (ไม่ค้นเว็บ) แล้วบอกว่ายี่ห้อไหนมีรุ่นใหม่เปิดตัวหรือเลิกขายในไทย.
	 * คืน key => เหตุผล หรือ WP_Error.
	 */
	public static function scan_news( $rows ) {
		$heads = self::collect_headlines();
		if ( ! $heads ) {
			return array();
		}
		$key = self::api_key();
		if ( ! $key ) {
			return new WP_Error( 'mzcc', 'ยังไม่มี API key' );
		}
		$names = array();
		foreach ( $rows as $k => $row ) {
			$names[] = $k . ' = ' . $row['line'];
		}
		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'brands' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'key'    => array( 'type' => 'string', 'enum' => array_keys( $rows ) ),
							'reason' => array( 'type' => 'string' ),
						),
						'required'             => array( 'key', 'reason' ),
					),
				),
			),
			'required'             => array( 'brands' ),
		);
		$body   = array(
			'model'         => 'claude-haiku-5-5',
			'max_tokens'    => 4000,
			'system'        => 'คุณคัดหัวข่าวรถยนต์ไทย เลือกเฉพาะยี่ห้อที่ข่าวบอกว่ามีรุ่นใหม่เปิดตัวขายในไทย หรือเลิกจำหน่ายรุ่นใดในไทย ข่าวปรับราคา ข่าวต่างประเทศ ข่าวยอดขาย โปรโมชันส่วนลด และข่าวทั่วไปไม่นับ reason เป็นภาษาไทยสั้น ๆ ไม่เกิน 60 ตัวอักษร ถ้าไม่มีให้ส่ง brands ว่าง',
			'messages'      => array(
				array(
					'role'    => 'user',
					'content' => "ยี่ห้อ (key = ชื่อ):\n" . implode( "\n", $names ) . "\n\nหัวข่าว:\n- " . implode( "\n- ", array_slice( $heads, 0, 120 ) ),
				),
			),
			'output_config' => array(
				'effort' => 'low',
				'format' => array( 'type' => 'json_schema', 'schema' => $schema ),
			),
		);
		$j      = self::post(
			$body,
			array(
				'x-api-key'         => $key,
				'anthropic-version' => self::API_VER,
				'content-type'      => 'application/json',
			)
		);
		if ( is_wp_error( $j ) ) {
			return $j;
		}
		self::add_spend( 'claude-haiku-5-5', isset( $j['usage'] ) ? $j['usage'] : array() );
		$text = '';
		foreach ( (array) ( isset( $j['content'] ) ? $j['content'] : array() ) as $b ) {
			if ( isset( $b['type'] ) && 'text' === $b['type'] ) {
				$text .= $b['text'];
			}
		}
		$a   = json_decode( $text, true );
		$out = array();
		foreach ( (array) ( isset( $a['brands'] ) ? $a['brands'] : array() ) as $b ) {
			if ( isset( $b['key'], $rows[ $b['key'] ] ) ) {
				$out[ $b['key'] ] = mb_substr( sanitize_text_field( isset( $b['reason'] ) ? $b['reason'] : '' ), 0, 80 );
			}
		}
		self::log( 'อ่านหัวข่าว ' . count( $heads ) . ' ข่าว: ' . ( $out ? 'มีเรื่องของ ' . implode( ', ', array_keys( $out ) ) : 'ไม่มีเรื่องที่ต้องอัปเดต' ) );
		return $out;
	}

	public static function start_run( $keys, $why, $hints = array() ) {
		$keys = array_values( array_intersect( (array) $keys, array_keys( self::brand_list() ) ) );
		if ( ! $keys ) {
			return 0;
		}
		$st            = self::state();
		$st['queue']   = array_values( array_unique( array_merge( $st['queue'], $keys ) ) );
		$st['running'] = 1;
		$st['started'] = $st['started'] && $st['running'] ? $st['started'] : time();
		$st['note']    = $why;
		$st['hints']   = array_merge( isset( $st['hints'] ) ? (array) $st['hints'] : array(), (array) $hints );
		self::save_state( $st );
		$detail = array();
		foreach ( $keys as $k ) {
			$detail[] = $k . ( isset( $hints[ $k ] ) ? ' (' . $hints[ $k ] . ')' : '' );
		}
		self::log( 'เริ่มอัปเดต (' . $why . ') ' . count( $keys ) . ' ยี่ห้อ: ' . implode( ', ', $detail ) );
		self::queue_step( 0 );
		return count( $keys );
	}

	private static function queue_step( $delay ) {
		if ( ! wp_next_scheduled( self::STEP ) ) {
			wp_schedule_single_event( time() + $delay, self::STEP );
		}
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/** ทำ 1 ยี่ห้อต่อครั้ง (กัน PHP หมดเวลา) แล้วตั้งรอบถัดไป. */
	public static function cron_step() {
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		$st = self::state();
		if ( 'off' === self::mode() || ! $st['queue'] ) {
			self::finish_run( $st );
			return;
		}
		if ( self::over_budget() ) {
			self::log( 'หยุด: ค่าใช้จ่ายเดือนนี้ถึงเพดานงบแล้ว (ปรับได้ในหน้าตั้งค่า)' );
			$st['queue'] = array();
			self::finish_run( $st );
			return;
		}
		set_transient( self::LOCK, 1, 15 * MINUTE_IN_SECONDS );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		ignore_user_abort( true );
		$key    = array_shift( $st['queue'] );
		$rows   = self::brand_rows();
		$hint   = isset( $st['hints'][ $key ] ) ? $st['hints'][ $key ] : '';
		unset( $st['hints'][ $key ] );
		self::save_state( $st );
		if ( isset( $rows[ $key ] ) ) {
			self::refresh_brand( $key, $rows[ $key ]['line'], $hint, $rows[ $key ]['url'] );
		}
		delete_transient( self::LOCK );
		$st = self::state();
		if ( $st['queue'] ) {
			self::queue_step( 5 );
		} else {
			self::finish_run( $st );
		}
	}

	private static function finish_run( $st ) {
		if ( $st['running'] ) {
			$st['running']   = 0;
			$st['last_done'] = time();
			self::save_state( $st );
			self::log( 'อัปเดตเสร็จ' );
			do_action( 'litespeed_purge_all' );
		}
	}

	/* ------------------------------------------------------------ Claude */

	private static function api_key() {
		if ( defined( 'MZ_AI_ANTHROPIC_KEY' ) && MZ_AI_ANTHROPIC_KEY ) {
			return MZ_AI_ANTHROPIC_KEY;
		}
		if ( class_exists( 'MZ_AI_Writer' ) && is_callable( array( 'MZ_AI_Writer', 'settings' ) ) ) {
			$s = MZ_AI_Writer::settings();
			return isset( $s['anthropic_key'] ) ? (string) $s['anthropic_key'] : '';
		}
		return '';
	}

	/** schema ของ tool ที่ให้ Claude ส่งรายการรุ่นกลับมา (strict). */
	private static function lineup_tool() {
		$item = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'id'      => array( 'type' => 'string', 'description' => 'id เดิมจากรายการที่ให้ไปถ้าเป็นรุ่นเดียวกัน ถ้าเป็นรุ่นใหม่ให้ใส่ ""' ),
				'name'    => array( 'type' => 'string', 'description' => 'ชื่อรุ่นเต็มตามที่ขายในไทย ไม่ต้องใส่รุ่นย่อย เช่น "Toyota Yaris Ativ HEV"' ),
				'short'   => array( 'type' => 'string', 'description' => 'ชื่อสั้นไม่เกิน 18 ตัวอักษร เช่น "Yaris Ativ HEV"' ),
				'body'    => array( 'type' => 'string', 'enum' => array_keys( self::bodies() ) ),
				'url'     => array( 'type' => 'string', 'description' => 'URL หน้ารุ่นนี้บนเว็บทางการของแบรนด์ในไทย (ใช้ดึงรายละเอียดเมื่อมีคนเลือกรุ่นนี้) ถ้าไม่พบใส่ ""' ),
				'sources' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'URL ที่ยืนยันว่ายังขายอยู่ 1-2 ลิงก์ (เว็บทางการของแบรนด์ในไทยก่อน)' ),
			),
			'required'             => array( 'id', 'name', 'short', 'body', 'url', 'sources' ),
		);
		return array(
			'name'         => 'submit_lineup',
			'description'  => 'ส่งรายชื่อรถยนต์นั่ง/กระบะ/รถตู้ใหม่ทุกรุ่นของยี่ห้อนี้ที่ยังวางขายอย่างเป็นทางการในประเทศไทย ณ วันนี้ (ชื่อรุ่นเท่านั้น ไม่ต้องมีราคาหรือสเปก) เรียกครั้งเดียวตอนจบ',
			'strict'       => true,
			'input_schema' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'models'    => array( 'type' => 'array', 'items' => $item ),
					'confident' => array( 'type' => 'boolean', 'description' => 'true ถ้ายืนยันรายการรุ่นจากเว็บทางการหรือแหล่งข่าวรถในไทยที่เชื่อถือได้ได้ครบ' ),
					'remark'    => array( 'type' => 'string', 'description' => 'หมายเหตุสั้น ๆ ภาษาไทยสำหรับผู้ดูแลเว็บ เช่น รุ่นที่ยกเลิกขาย รุ่นใหม่ หรือข้อมูลที่หาไม่เจอ' ),
				),
				'required'             => array( 'models', 'confident', 'remark' ),
			),
		);
	}

	private static function system_prompt() {
		return "คุณคือผู้ช่วยฝ่ายข้อมูลของเว็บข่าวรถยนต์ไทย หน้าที่: ตรวจรายชื่อรุ่นรถใหม่ของยี่ห้อที่กำหนดที่ยังวางขายอย่างเป็นทางการในประเทศไทยวันนี้ พร้อมประเภทตัวถังและลิงก์หน้ารุ่นบนเว็บทางการ แล้วส่งผลด้วย tool submit_lineup\n"
			. "ไม่ต้องหาราคา เครื่องยนต์ หรือมิติตัวถัง ระบบจะดึงรายละเอียดเองเมื่อมีผู้ชมเลือกรุ่นนั้น\n"
			. "กติกา:\n"
			. "- ใช้เว็บทางการของแบรนด์ในไทย (.co.th / ตัวแทนจำหน่ายอย่างเป็นทางการ) ก่อน แล้วค่อยเว็บข่าวรถไทยที่น่าเชื่อถือ\n"
			. "- นับเฉพาะรถใหม่ที่ขายในไทยตอนนี้: รถเก๋ง แฮทช์แบ็ก SUV PPV กระบะ MPV รถตู้ แวกอน สปอร์ต ไม่รวมรถบรรทุก/รถเพื่อการพาณิชย์ขนาดใหญ่ ไม่รวมรุ่นที่ยกเลิกขายแล้วหรือยังไม่เปิดตัว\n"
			. "- หนึ่งรุ่น = หนึ่งรายการ ไม่แยกรุ่นย่อย แยกรายการเมื่อตัวถังหรือขุมพลังต่างกันชัดเจน (เช่น กระบะตอนเดียว/แค็บ/4 ประตู, รุ่นน้ำมันกับไฮบริด/EV)\n"
			. "- ถ้ารุ่นในรายการเดิมยังขายอยู่ ให้ใช้ id เดิม ถ้ายกเลิกขายแล้วไม่ต้องส่ง\n"
			. "- ค้นให้น้อยที่สุด หน้ารวมรุ่นของแบรนด์มักมีทุกรุ่นอยู่แล้ว เสร็จแล้วเรียก submit_lineup ครั้งเดียว";
	}

	/**
	 * ให้ Claude ตรวจรุ่นของยี่ห้อหนึ่ง คืน array('models'=>..., 'confident'=>..., 'remark'=>...) หรือ WP_Error.
	 */
	public static function ask_claude( $brand_line, $existing, $hint = '', $url = '' ) {
		$key = self::api_key();
		if ( ! $key ) {
			return new WP_Error( 'mzcc', 'ยังไม่มี API key ของ Claude (ตั้งที่ AI เขียนบทความ > ตั้งค่า)' );
		}
		$s     = self::settings();
		$model = isset( self::models_ai()[ $s['ai_model'] ] ) ? $s['ai_model'] : 'claude-haiku-5-5';
		$rows  = array();
		foreach ( $existing as $id => $r ) {
			$rows[] = array(
				'id'   => $id,
				'name' => $r['name'],
				'url'  => isset( $r['url'] ) ? $r['url'] : '',
			);
		}
		$user  = 'วันนี้ ' . wp_date( 'j F Y' ) . "\nยี่ห้อ: " . $brand_line
			. "\nรายการเดิมในเว็บของเรา (อาจไม่ครบหรือล้าสมัย):\n" . ( $rows ? wp_json_encode( $rows, JSON_UNESCAPED_UNICODE ) : '(ยังไม่มี)' )
			. ( $hint ? "\nเหตุที่ตรวจรอบนี้: " . $hint : '' )
			. ( $url ? "\nหน้ารวมรุ่น/ราคาทางการ: " . $url . ' (เปิดด้วย web_fetch ก่อน)' : '' )
			. "\n\nตรวจรายชื่อรุ่นที่ขายในไทยวันนี้ทั้งหมดของยี่ห้อนี้ แล้วส่งด้วย submit_lineup";
		$body  = array(
			'model'         => $model,
			'max_tokens'    => 12000,
			'system'        => self::system_prompt(),
			'messages'      => array( array( 'role' => 'user', 'content' => $user ) ),
			'output_config' => array( 'effort' => 'low' ),
			'tools'         => array(
				array(
					'type'          => 'web_search_20260318',
					'name'          => 'web_search',
					'max_uses' => max( 1, min( 15, (int) $s['max_search'] ) ),
				) + ( self::blocked_domains() ? array( 'blocked_domains' => self::blocked_domains() ) : array() ),
				array(
					'type'               => 'web_fetch_20260318',
					'name'               => 'web_fetch',
					'max_uses'           => 3,
					'max_content_tokens' => 30000,
				) + ( self::blocked_domains() ? array( 'blocked_domains' => self::blocked_domains() ) : array() ),
				self::lineup_tool(),
			),
			'tool_choice'   => array( 'type' => 'auto' ),
		);
		return self::tool_loop( $body, $key, 'submit_lineup', 'models' );
	}

	/**
	 * ส่งคำขอที่มี web search/fetch + tool ส่งผล แล้ววนจนได้ tool_use ชื่อ $tool (จัดการ pause_turn, เตือน 1 ครั้ง, fallback).
	 * คืน input ของ tool นั้น หรือ WP_Error.
	 */
	private static function tool_loop( $body, $key, $tool, $must ) {
		$model   = $body['model'];
		$headers = array(
			'x-api-key'         => $key,
			'anthropic-version' => self::API_VER,
			'content-type'      => 'application/json',
		);
		if ( 'claude-haiku-5-5' !== $model ) {
			$body['fallbacks']         = 'default';
			$headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
		}
		$nudged = false;
		for ( $i = 0; $i < 6; $i++ ) {
			$j = self::post( $body, $headers );
			if ( is_wp_error( $j ) && 'mzcc_fallback' === $j->get_error_code() && isset( $body['fallbacks'] ) ) {
				unset( $body['fallbacks'], $headers['anthropic-beta'] );
				$j = self::post( $body, $headers );
			}
			if ( is_wp_error( $j ) ) {
				return $j;
			}
			self::add_spend( isset( $j['model'] ) ? $j['model'] : $model, isset( $j['usage'] ) ? $j['usage'] : array() );
			$content = isset( $j['content'] ) && is_array( $j['content'] ) ? $j['content'] : array();
			foreach ( $content as $b ) {
				if ( isset( $b['type'], $b['name'] ) && 'tool_use' === $b['type'] && $tool === $b['name'] && isset( $b['input'][ $must ] ) ) {
					return $b['input'];
				}
			}
			$stop = isset( $j['stop_reason'] ) ? $j['stop_reason'] : '';
			if ( 'refusal' === $stop ) {
				return new WP_Error( 'mzcc', 'AI ปฏิเสธคำขอนี้' );
			}
			if ( 'max_tokens' === $stop ) {
				return new WP_Error( 'mzcc', 'ผลลัพธ์ยาวเกินจนถูกตัด' );
			}
			if ( isset( $j['container']['id'] ) ) {
				$body['container'] = $j['container']['id'];
			}
			$body['messages'][] = array( 'role' => 'assistant', 'content' => $content );
			if ( 'pause_turn' === $stop ) {
				continue; // ค้นเว็บยังไม่จบ ส่งต่อให้ทำต่อ.
			}
			if ( $nudged ) {
				break;
			}
			$nudged             = true;
			$body['messages'][] = array( 'role' => 'user', 'content' => 'ส่งผลด้วย tool ' . $tool . ' ตอนนี้เลย' );
		}
		return new WP_Error( 'mzcc', 'AI ไม่ได้ส่งผลกลับมา' );
	}

	/* ------------------------------------------------------------ สเปกรายรุ่น (ดึงจากเว็บผู้ผลิต เก็บไว้) */

	private static function specs_tool() {
		$n = function ( $t = 'integer' ) {
			return array( 'type' => array( $t, 'null' ) );
		};
		return array(
			'name'         => 'submit_specs',
			'description'  => 'ส่งรายละเอียดและสเปกตัวถังของรุ่นนี้ตามที่ขายในไทย เรียกครั้งเดียวตอนจบ',
			'strict'       => true,
			'input_schema' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'found'           => array( 'type' => 'boolean', 'description' => 'true ถ้าพบ ยาว กว้าง สูง จากแหล่งที่เชื่อถือได้' ),
					'segmentLabel'    => array( 'type' => 'string', 'description' => 'กลุ่มรถภาษาไทยสั้น ๆ เช่น "Eco Car", "B-SUV", "กระบะ 4 ประตู", "Luxury EV MPV"' ),
					'powerType'       => array( 'type' => 'string', 'enum' => array_keys( self::powers() ) ),
					'powerDetail'     => array( 'type' => 'string', 'description' => 'เครื่องยนต์/มอเตอร์ หลัก เช่น "เบนซิน 1.2L CVT" หรือ "EV 60 kWh (480 กม. NEDC)" หรือ ""' ),
					'priceMin'        => $n(),
					'priceMax'        => $n(),
					'note'            => array( 'type' => 'string', 'description' => 'จุดเด่นภาษาไทย 1 ประโยค ไม่เกิน 100 ตัวอักษร หรือ ""' ),
					'length'          => $n(),
					'width'           => $n(),
					'height'          => $n(),
					'wheelbase'       => $n(),
					'groundClearance' => $n(),
					'turningRadius'   => $n( 'number' ),
					'seats'           => array( 'type' => 'string', 'description' => 'เช่น "5 ที่นั่ง" หรือ ""' ),
					'doors'           => array( 'type' => 'string', 'description' => 'เช่น "4 ประตู", "สไลด์ไฟฟ้า 2 ฝั่ง" หรือ ""' ),
					'sources'         => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'URL หน้าที่มีตัวเลขเหล่านี้ 1-3 ลิงก์ เว็บทางการก่อน' ),
				),
				'required'             => array( 'found', 'segmentLabel', 'powerType', 'powerDetail', 'priceMin', 'priceMax', 'note', 'length', 'width', 'height', 'wheelbase', 'groundClearance', 'turningRadius', 'seats', 'doors', 'sources' ),
			),
		);
	}

	/** ให้ Claude อ่านเว็บผู้ผลิต (หรือแหล่งข่าวรถไทยถ้าเว็บทางการไม่มีตัวเลข) แล้วคืนสเปกของรุ่นนี้. */
	public static function ask_specs( $r ) {
		$key = self::api_key();
		if ( ! $key ) {
			return new WP_Error( 'mzcc', 'ยังไม่มี API key ของ Claude' );
		}
		$s     = self::settings();
		$model = isset( self::models_ai()[ $s['ai_model'] ] ) ? $s['ai_model'] : 'claude-haiku-5-5';
		$block = self::blocked_domains() ? array( 'blocked_domains' => self::blocked_domains() ) : array();
		$only  = 'official' === $s['spec_source'];
		if ( $only ) {
			$hosts = self::official_hosts( $r );
			if ( ! $hosts ) {
				return array( 'found' => false ); // ไม่รู้เว็บผู้ผลิต ไม่เรียก API.
			}
			$block = array( 'allowed_domains' => $hosts ); // ใช้คู่กับ blocked_domains ไม่ได้ และเว็บที่ห้ามไม่อยู่ในรายการนี้อยู่แล้ว.
		}
		$user  = 'รุ่น: ' . $r['name'] . ' (ยี่ห้อ ' . $r['brand'] . ', ' . ( isset( self::bodies()[ $r['body'] ] ) ? self::bodies()[ $r['body'] ] : $r['body'] ) . ")\n"
			. ( ! empty( $r['url'] ) ? 'หน้ารุ่นบนเว็บทางการ: ' . $r['url'] . " (เปิดด้วย web_fetch ก่อน หน้าสเปก/โบรชัวร์มักลิงก์จากหน้านี้)\n" : '' )
			. "หาราคา ขุมพลัง และสเปกตัวถังตามรุ่นที่ขายในไทย แล้วส่งด้วย submit_specs";
		$body  = array(
			'model'         => $model,
			'max_tokens'    => 8000,
			'system'        => ( $only
					? "หารายละเอียดรถรุ่นที่กำหนดตามที่ขายในประเทศไทย จากเว็บทางการของผู้ผลิต/ตัวแทนจำหน่ายอย่างเป็นทางการเท่านั้น (หน้ารุ่น หน้าราคา หน้าสเปก โบรชัวร์ รวมไฟล์ PDF) เครื่องมือถูกจำกัดโดเมนไว้แล้ว ถ้าเว็บทางการไม่มีตัวเลขไหน ให้ใส่ null ห้ามหาจากแหล่งอื่น\n"
					: "หารายละเอียดรถรุ่นที่กำหนดตามที่ขายในประเทศไทย จากเว็บทางการของแบรนด์ในไทยก่อน (หน้ารุ่น หน้าราคา หน้าสเปก โบรชัวร์) ถ้าไม่มีตัวเลขจึงใช้เว็บข่าวรถไทยที่น่าเชื่อถือ\n" )
				. "- ราคา priceMin-priceMax เป็นบาท ราคาขายปลีกแนะนำของรุ่นย่อยถูกสุด-แพงสุด ไม่รวมส่วนลด\n"
				. ( $only ? '' : "- เว็บทางการบางแห่งโหลดสเปกด้วย JavaScript ถ้า web_fetch ไม่เจอตัวเลข ให้ค้นด้วย web_search หา 'สเปก <ชื่อรุ่น> ยาว กว้าง สูง' จากเว็บข่าวรถไทยที่น่าเชื่อถือ (เช่น autospinn, headlightmag, carsome, one2car, motortrivia, tnnautonews) แล้วใส่ URL ไว้ใน sources\n" )
				. "- มิติเป็นมิลลิเมตร (ยาว กว้าง สูง ฐานล้อ ระยะต่ำสุดจากพื้น) รัศมีวงเลี้ยวเป็นเมตร ถ้ารุ่นย่อยต่างกันใช้รุ่นที่ขายหลัก\n"
				. "- หาไม่พบให้ใส่ null ห้ามประมาณหรือเดา ถ้าไม่พบ ยาว กว้าง สูง ให้ found=false\n"
				. "- ใส่ URL ที่มีตัวเลขจริงใน sources ใช้ไม่เกินที่จำเป็น เสร็จแล้วเรียก submit_specs ครั้งเดียว",
			'messages'      => array( array( 'role' => 'user', 'content' => $user ) ),
			'output_config' => array( 'effort' => 'low' ),
			'tools'         => array(
				array(
					'type'               => 'web_fetch_20260318',
					'name'               => 'web_fetch',
					'max_uses'           => 3,
					'max_content_tokens' => 25000,
				) + $block,
				array(
					'type'          => 'web_search_20260318',
					'name'          => 'web_search',
					'max_uses'      => 4,
				) + $block,
				self::specs_tool(),
			),
			'tool_choice'   => array( 'type' => 'auto' ),
		);
		self::$deadline = time() + 170; // ไม่ให้เกิน ~3 นาที ผู้ชมรอและ PHP ถูกจำกัดเวลา.
		$res            = self::tool_loop( $body, $key, 'submit_specs', 'found' );
		self::$deadline = 0;
		return $res;
	}

	/** โดเมนเว็บผู้ผลิตของรุ่นนี้: จากลิงก์หน้ารุ่น และลิงก์หน้ารวมรุ่นของยี่ห้อในตั้งค่า (ตัด www). */
	public static function official_hosts( $r ) {
		$urls = array();
		if ( ! empty( $r['url'] ) ) {
			$urls[] = $r['url'];
		}
		$rows = self::brand_rows();
		$bk   = self::brand_key( isset( $r['brand'] ) ? $r['brand'] : '' );
		foreach ( $rows as $k => $row ) {
			if ( ( $k === $bk || sanitize_title( self::brand_name( $row['line'] ) ) === sanitize_title( isset( $r['brand'] ) ? $r['brand'] : '' ) ) && ! empty( $row['url'] ) ) {
				$urls[] = $row['url'];
			}
		}
		$out = array();
		foreach ( $urls as $u ) {
			$h = strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( $u, PHP_URL_HOST ) ) );
			if ( $h && ! in_array( $h, self::blocked_domains(), true ) && ! in_array( $h, $out, true ) ) {
				$out[] = $h;
			}
		}
		return $out;
	}

	/** รุ่นที่ยังไม่มีรายละเอียดและควรลองดึง (ไม่เคยลอง หรือลองไม่สำเร็จเกิน 7 วันแล้ว). */
	public static function spec_due( $r ) {
		if ( ! empty( $r['spec'] ) || ! empty( $r['hidden'] ) ) {
			return false;
		}
		$tried = isset( $r['spec_tried'] ) ? (int) $r['spec_tried'] : 0;
		// ระบบ/API ขัดข้องลองใหม่ได้ใน 10 นาที ส่วนหาข้อมูลไม่พบจริงรอ 7 วัน.
		$wait = ! empty( $r['spec_err'] ) ? 10 * MINUTE_IN_SECONDS : 7 * DAY_IN_SECONDS;
		return time() - $tried >= $wait;
	}

	/** มีรายละเอียดแล้วแต่เก่ากว่า detail_days วัน: ดึงใหม่เมื่อมีคนเลือกรุ่นนี้ (ระหว่างนั้นแสดงค่าเดิม). */
	public static function spec_stale( $r ) {
		if ( empty( $r['spec'] ) || ! empty( $r['hidden'] ) || ! empty( $r['locked'] ) ) {
			return false;
		}
		$days    = max( 7, (int) self::settings()['detail_days'] );
		$checked = ! empty( $r['spec_checked'] ) ? strtotime( $r['spec_checked'] ) : 0;
		$tried   = isset( $r['spec_tried'] ) ? (int) $r['spec_tried'] : 0;
		return time() - max( (int) $checked, $tried ) >= $days * DAY_IN_SECONDS;
	}

	public static function spec_queue() {
		$q = get_option( self::SPECQ, array() );
		return is_array( $q ) ? array_values( $q ) : array();
	}

	/** ใส่รุ่นในคิวดึงสเปก ($front = ผู้ชมรออยู่ ทำก่อน). */
	public static function queue_spec( $id, $front = false ) {
		$q = array_values( array_diff( self::spec_queue(), array( $id ) ) );
		if ( $front ) {
			array_unshift( $q, $id );
		} else {
			$q[] = $id;
		}
		update_option( self::SPECQ, array_slice( $q, 0, 500 ), false );
		if ( ! wp_next_scheduled( self::SPEC_STEP ) ) {
			wp_schedule_single_event( time(), self::SPEC_STEP );
		}
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/** จำนวนครั้งที่ดึงสเปกวันนี้ (รวมทุกทาง). */
	public static function spec_today( $add = 0 ) {
		$d = get_option( self::SPECDAY, array() );
		$t = wp_date( 'Y-m-d' );
		$n = is_array( $d ) && isset( $d['d'] ) && $d['d'] === $t ? (int) $d['n'] : 0;
		if ( $add ) {
			$n += $add;
			update_option( self::SPECDAY, array( 'd' => $t, 'n' => $n ), false );
		}
		return $n;
	}

	/** wp-cron: ดึงสเปกทีละรุ่นจากคิว. */
	public static function cron_spec_step() {
		if ( get_transient( self::SPEC_LOCK ) || 'off' === self::mode() ) {
			return;
		}
		$q = self::spec_queue();
		if ( ! $q ) {
			return;
		}
		if ( self::over_budget() || self::spec_today() >= (int) self::settings()['spec_daily_max'] ) {
			update_option( self::SPECQ, array(), false );
			self::log( 'หยุดคิวสเปก: ' . ( self::over_budget() ? 'ถึงเพดานงบเดือนนี้' : 'ครบจำนวนต่อวัน' ) );
			return;
		}
		set_transient( self::SPEC_LOCK, 1, 6 * MINUTE_IN_SECONDS );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		ignore_user_abort( true );
		$id = array_shift( $q );
		update_option( self::SPECQ, $q, false );
		self::fetch_specs( $id );
		delete_transient( self::SPEC_LOCK );
		if ( self::spec_queue() ) {
			wp_schedule_single_event( time() + 2, self::SPEC_STEP );
			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
		}
	}

	/** ค่าราคา/ขุมพลัง/กลุ่มรถ ที่ใช้ได้จากผลของ AI (ค่าว่างไม่ทับของเดิม). */
	public static function clean_info( $res, $r ) {
		if ( ! is_array( $res ) ) {
			return array();
		}
		$m = self::clean_model( array_merge( $res, array( 'name' => $r['name'], 'body' => $r['body'] ) ), $r['brand'] );
		$out = array();
		foreach ( self::INFO_KEYS as $k ) {
			if ( $m && null !== $m[ $k ] && '' !== $m[ $k ] ) {
				$out[ $k ] = $m[ $k ];
			}
		}
		return $out;
	}

	/** ดึงรายละเอียด (ราคา ขุมพลัง สเปกตัวถัง) ของรุ่นหนึ่งแล้วบันทึก คืน true/false/WP_Error. */
	public static function fetch_specs( $id ) {
		$all = self::models();
		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}
		self::spec_today( 1 );
		$all[ $id ]['spec_tried'] = time();
		$all[ $id ]['spec_busy']  = time(); // กำลังดึง: ผู้ชมที่ถามระหว่างนี้ต้องได้ "รอ" ไม่ใช่ "ไม่พบ".
		self::save_models( $all );
		$res = self::ask_specs( $all[ $id ] );
		$all = self::models();
		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}
		$info = is_wp_error( $res ) ? array() : self::clean_info( $res, $all[ $id ] );
		foreach ( $info as $k => $v ) {
			$all[ $id ][ $k ] = $v;
		}
		if ( $info ) {
			$all[ $id ]['info_checked'] = wp_date( 'Y-m-d' );
		}
		$c = is_wp_error( $res ) || empty( $res['found'] ) ? null : self::clean_specs( $res );
		if ( ! $c ) {
			$all[ $id ]['spec_fail'] = ( isset( $all[ $id ]['spec_fail'] ) ? (int) $all[ $id ]['spec_fail'] : 0 ) + 1;
			unset( $all[ $id ]['spec_busy'] );
			$all[ $id ]['spec_err']  = is_wp_error( $res ) ? mb_substr( sanitize_text_field( $res->get_error_message() ), 0, 200 ) : '';
			self::save_models( $all );
			self::log( 'หาสเปกไม่พบ: ' . $all[ $id ]['name'] . ( is_wp_error( $res ) ? ' (' . $res->get_error_message() . ')' : '' ), $all[ $id ]['brand'] );
			return is_wp_error( $res ) ? $res : false;
		}
		foreach ( $c as $k => $v ) {
			if ( ( 'seats' === $k || 'doors' === $k ) && '' === $v && ! empty( $all[ $id ][ $k ] ) ) {
				continue;
			}
			$all[ $id ][ $k ] = $v;
		}
		$all[ $id ]['spec']         = true;
		$all[ $id ]['spec_checked'] = wp_date( 'Y-m-d' );
		$all[ $id ]['spec_sources'] = self::clean_urls( isset( $res['sources'] ) ? $res['sources'] : array(), 3 );
		unset( $all[ $id ]['spec_fail'], $all[ $id ]['spec_err'], $all[ $id ]['spec_busy'] );
		self::save_models( $all );
		self::log( 'ได้สเปก: ' . $all[ $id ]['name'] . ' (' . $c['length'] . ' × ' . $c['width'] . ' × ' . $c['height'] . ')', $all[ $id ]['brand'] );
		$pid = self::page_id();
		if ( $pid ) {
			do_action( 'litespeed_purge_post', $pid ); // ล้างแคชเฉพาะหน้าเปรียบเทียบ.
		}
		return true;
	}

	/** ข้อมูลรุ่นที่ส่งให้หน้าเว็บ (เฉพาะค่าที่ต้องแสดง). */
	public static function front_model( $id, $r ) {
		$row = array( 'id' => $id );
		foreach ( array( 'name', 'short', 'brand', 'body', 'segmentLabel', 'powerType', 'powerDetail', 'length', 'width', 'height', 'wheelbase', 'groundClearance', 'turningRadius', 'seats', 'doors', 'priceMin', 'priceMax', 'note', 'checked', 'spec_checked' ) as $k ) {
			$row[ $k ] = isset( $r[ $k ] ) ? $r[ $k ] : null;
		}
		$row['spec']    = ! empty( $r['spec'] );
		$row['info']    = $row['spec'] || ! empty( $r['info_checked'] ) || ! empty( $r['priceMin'] ) || ! empty( $r['powerType'] );
		$row['sources'] = array_values( array_unique( array_merge( isset( $r['spec_sources'] ) ? (array) $r['spec_sources'] : array(), isset( $r['sources'] ) ? (array) $r['sources'] : array() ) ) );
		$busy           = ! empty( $r['spec_busy'] ) && time() - (int) $r['spec_busy'] < 10 * MINUTE_IN_SECONDS;
		$row['failed']  = ! $busy && ! $row['spec'] && ! empty( $r['spec_fail'] ) && ! self::spec_due( $r ) ? ( ! empty( $r['spec_err'] ) ? 'error' : 'notfound' ) : false;
		return $row;
	}

	/** ip ของผู้ชม (hash ไม่เก็บ ip จริง). */
	private static function visitor_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return 'mzcc_ip_' . substr( md5( $ip . wp_salt( 'nonce' ) ), 0, 16 );
	}

	/**
	 * AJAX (ผู้ชมทั่วไป): op=get ดูสถานะ/สเปกของรุ่น, op=req ขอให้ดึงสเปก.
	 * กันยิง: รุ่นต้องอยู่ในรายการ, ไม่ซ้ำคิว, จำกัดต่อ IP ต่อชั่วโมง, จำกัดรวมต่อวัน, เพดานงบ.
	 */
	public static function ajax_spec() {
		nocache_headers();
		$id  = isset( $_REQUEST['id'] ) ? sanitize_title( wp_unslash( $_REQUEST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$op  = isset( $_REQUEST['op'] ) ? sanitize_key( wp_unslash( $_REQUEST['op'] ) ) : 'get'; // phpcs:ignore WordPress.Security.NonceVerification
		$all = self::models();
		if ( 'off' === self::mode() || ! isset( $all[ $id ] ) || ! empty( $all[ $id ]['hidden'] ) ) {
			wp_send_json( array( 'status' => 'none' ) );
		}
		$r = $all[ $id ];
		$q = self::spec_queue();
		if ( ! empty( $r['spec'] ) ) {
			// ข้อมูลเก่า: แสดงค่าเดิมทันที แล้วดึงใหม่เบื้องหลังเฉพาะตอนมีคนเลือกรุ่นนี้.
			if ( 'req' === $op && self::spec_stale( $r ) && ! in_array( $id, $q, true ) && self::spec_allowed( count( $q ) ) ) {
				self::queue_spec( $id, false );
			}
			wp_send_json( array( 'status' => 'ready', 'model' => self::front_model( $id, $r ) ) );
		}
		if ( ! empty( $r['spec_busy'] ) && time() - (int) $r['spec_busy'] >= 8 * MINUTE_IN_SECONDS ) {
			// ค้างนานเกินไป (งานถูกตัดกลางคัน): ปิดงานนี้เป็น "ขัดข้อง" ลองใหม่ได้ใน 10 นาที.
			$all[ $id ]['spec_fail'] = ( isset( $r['spec_fail'] ) ? (int) $r['spec_fail'] : 0 ) + 1;
			$all[ $id ]['spec_err']  = 'หมดเวลา (งานดึงข้อมูลไม่จบ)';
			$all[ $id ]['spec_tried'] = time();
			unset( $all[ $id ]['spec_busy'] );
			self::save_models( $all );
			self::log( 'ดึงสเปกค้างเกินเวลา: ' . $r['name'], $r['brand'] );
			$r = $all[ $id ];
		}
		$pos = array_search( $id, $q, true );
		if ( false !== $pos ) {
			self::reply( array( 'status' => 'queued', 'pos' => (int) $pos ), true );
		}
		if ( ! empty( $r['spec_busy'] ) && time() - (int) $r['spec_busy'] < 10 * MINUTE_IN_SECONDS ) {
			self::reply( array( 'status' => 'queued', 'pos' => 0 ), true );
		}
		if ( ! self::spec_due( $r ) ) {
			wp_send_json( array( 'status' => 'failed', 'kind' => ! empty( $r['spec_err'] ) ? 'error' : 'notfound' ) );
		}
		if ( 'req' !== $op ) {
			wp_send_json( array( 'status' => 'missing' ) );
		}
		$why = self::spec_allowed( count( $q ) );
		if ( true !== $why ) {
			wp_send_json( array( 'status' => 'limited', 'why' => $why ) );
		}
		self::queue_spec( $id, true );
		self::reply( array( 'status' => 'queued', 'pos' => 0 ), true );
	}

	/**
	 * ตอบ JSON แล้วถ้ามีงานค้างในคิว ทำต่อหลังปิดการเชื่อมต่อ (ไม่พึ่ง wp-cron ที่บางโฮสต์ไม่ทำงานตามเวลา)
	 * ทำเฉพาะเมื่อเซิร์ฟเวอร์ปิดการเชื่อมต่อให้ได้ ไม่งั้นผู้ชมจะค้างรอ.
	 */
	private static function reply( $data, $work = false ) {
		$can = $work && ( function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' ) );
		if ( ! $can ) {
			wp_send_json( $data );
		}
		ignore_user_abort( true );
		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Connection: close' );
		echo wp_json_encode( $data ); // phpcs:ignore WordPress.Security.EscapeOutput
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			litespeed_finish_request();
		}
		if ( ! get_transient( self::SPEC_LOCK ) ) {
			self::cron_spec_step();
		}
		exit;
	}

	/** ผู้ชมคนนี้ขอดึงได้อีกไหม: true หรือเหตุผล 'day'/'ip' (นับโควตา IP เมื่อผ่าน). */
	private static function spec_allowed( $queued ) {
		$s = self::settings();
		if ( self::over_budget() || self::spec_today() + $queued >= (int) $s['spec_daily_max'] ) {
			return 'day';
		}
		$vk = self::visitor_key();
		$n  = (int) get_transient( $vk );
		if ( $n >= (int) $s['spec_per_ip'] ) {
			return 'ip';
		}
		set_transient( $vk, $n + 1, HOUR_IN_SECONDS );
		return true;
	}

	/** เวลาสิ้นสุด (timestamp) ของงานที่มีกำหนด เช่น ดึงสเปก 0 = ไม่กำหนด. */
	private static $deadline = 0;

	private static function post( $body, $headers ) {
		$left = self::$deadline ? self::$deadline - time() : 300;
		if ( $left < 5 ) {
			return new WP_Error( 'mzcc', 'หมดเวลาดึงข้อมูล' );
		}
		$r = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			array(
				'timeout' => min( 300, $left ),
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'mzcc', 'เชื่อมต่อ Claude ไม่ได้: ' . $r->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $r );
		$j    = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== $code ) {
			$msg = isset( $j['error']['message'] ) ? $j['error']['message'] : 'HTTP ' . $code;
			if ( 400 === $code && false !== stripos( $msg, 'fallback' ) ) {
				return new WP_Error( 'mzcc_fallback', $msg );
			}
			return new WP_Error( 'mzcc', 'Claude แจ้งข้อผิดพลาด (HTTP ' . $code . '): ' . mb_substr( sanitize_text_field( $msg ), 0, 200 ) );
		}
		return is_array( $j ) ? $j : new WP_Error( 'mzcc', 'อ่านผลจาก Claude ไม่ได้' );
	}

	/* ------------------------------------------------------------ รวมผลเข้าข้อมูล */

	/** รุ่นของยี่ห้อนี้ในข้อมูลปัจจุบัน. */
	private static function brand_models( $brand_line ) {
		$want = sanitize_title( self::brand_name( $brand_line ) );
		return array_filter(
			self::models(),
			function ( $r ) use ( $want ) {
				return sanitize_title( $r['brand'] ) === $want;
			}
		);
	}

	public static function refresh_brand( $key, $brand_line, $hint = '', $url = '' ) {
		$existing = self::brand_models( $brand_line );
		$res      = self::ask_claude( $brand_line, $existing, $hint, $url );
		$st       = self::state();
		if ( is_wp_error( $res ) ) {
			self::log( 'ไม่สำเร็จ: ' . $res->get_error_message(), self::brand_name( $brand_line ) );
			$st['brands'][ $key ] = array( 't' => time(), 'ok' => 0, 'n' => count( $existing ) );
			self::save_state( $st );
			return $res;
		}
		$summary              = self::merge_brand( $brand_line, $existing, $res );
		$st                   = self::state();
		$st['brands'][ $key ] = array( 't' => time(), 'ok' => 1, 'n' => $summary['count'] );
		self::save_state( $st );
		self::log( $summary['text'], self::brand_name( $brand_line ) );
		return $summary;
	}

	/**
	 * รวมผลจาก AI กับข้อมูลเดิมของยี่ห้อ แยกเป็น "ขึ้นเว็บเลย" กับ "รอตรวจ".
	 * ทดสอบได้โดยไม่ต้องเรียก API (ส่ง $res เอง).
	 */
	public static function merge_brand( $brand_line, $existing, $res ) {
		$mode    = self::mode();
		$all     = self::models();
		$brand   = self::brand_name( $brand_line );
		$seen    = array();
		$apply   = array(); // id => record ใหม่.
		$pending = array();
		$skipped = 0;
		$conf    = ! empty( $res['confident'] );
		foreach ( (array) $res['models'] as $raw ) {
			$c = self::clean_model( $raw, $brand );
			if ( ! $c ) {
				++$skipped;
				continue;
			}
			$id = isset( $raw['id'] ) ? sanitize_title( $raw['id'] ) : '';
			if ( '' === $id || ! isset( $existing[ $id ] ) ) {
				$id = '';
				foreach ( $existing as $eid => $er ) { // จับคู่ด้วยชื่อ ถ้า AI ไม่ได้ใส่ id เดิม.
					if ( sanitize_title( $er['name'] ) === sanitize_title( $c['name'] ) ) {
						$id = $eid;
						break;
					}
				}
			}
			if ( '' === $id ) {
				$base = sanitize_title( ( 0 === stripos( $c['name'], $brand ) ? '' : $brand . ' ' ) . $c['name'] );
				$id   = $base;
				for ( $n = 2; isset( $all[ $id ] ) || isset( $apply[ $id ] ); $n++ ) {
					$id = $base . '-' . $n;
				}
			}
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ]  = 1;
			$c['checked'] = wp_date( 'Y-m-d' );
			$c['missing'] = 0;
			$old          = isset( $existing[ $id ] ) ? $existing[ $id ] : null;
			if ( $old ) {
				$c['hidden'] = ! empty( $old['hidden'] );
				if ( ! empty( $old['locked'] ) ) {
					$old['checked']  = $c['checked'];
					$old['missing']  = 0;
					$apply[ $id ]    = $old; // ล็อกไว้: ไม่แก้ค่า แค่บันทึกว่ายังขายอยู่.
					continue;
				}
				$why = array();
				// รอบรายวันแก้เฉพาะชื่อรุ่น/ตัวถัง/ลิงก์ รายละเอียดที่ผู้ชมเคยเปิดดึงไว้แล้วคงเดิม.
				$upd = $old;
				foreach ( self::LINEUP_KEYS as $k ) {
					if ( 'url' !== $k || '' !== $c[ $k ] ) {
						$upd[ $k ] = $c[ $k ];
					}
				}
				$upd['sources'] = $c['sources'] ? $c['sources'] : ( isset( $old['sources'] ) ? $old['sources'] : array() );
				$upd['checked'] = $c['checked'];
				$upd['missing'] = 0;
				$c              = $upd;
				if ( ! self::changed( $old, $c ) ) {
					$old['checked'] = $c['checked'];
					$old['missing'] = 0;
					$apply[ $id ]   = $old;
					continue;
				}
				if ( 'review' === $mode || $why ) {
					$pending[]      = array( 'type' => 'update', 'id' => $id, 'before' => $old, 'after' => $c, 'why' => $why ? $why : array( 'โหมดรอตรวจ' ) );
					$old['checked'] = $c['checked'];
					$old['missing'] = 0;
					$apply[ $id ]   = $old;
					continue;
				}
				$apply[ $id ] = $c;
			} else {
				$c['hidden'] = false;
				if ( 'review' === $mode || ! $conf ) {
					$pending[] = array( 'type' => 'new', 'id' => $id, 'before' => null, 'after' => $c, 'why' => array( 'review' === $mode ? 'โหมดรอตรวจ' : 'AI ไม่มั่นใจในรายการ' ) );
					continue;
				}
				$apply[ $id ] = $c;
			}
		}
		// รุ่นเดิมที่ไม่พบรอบนี้: นับครั้ง ครบ 3 รอบจึงเอาออก (หรือรอตรวจ).
		$missing = array_diff_key( $existing, $seen );
		$mass    = count( $existing ) >= 4 && count( $missing ) > count( $existing ) * 0.4;
		$removed = 0;
		foreach ( $missing as $id => $old ) {
			if ( ! empty( $old['locked'] ) ) {
				continue;
			}
			$old['missing'] = ( isset( $old['missing'] ) ? (int) $old['missing'] : 0 ) + 1;
			if ( $old['missing'] >= 3 ) {
				if ( 'review' === $mode || $mass ) {
					$pending[] = array( 'type' => 'remove', 'id' => $id, 'before' => $old, 'after' => null, 'why' => array( $mass ? 'รุ่นหายพร้อมกันหลายรุ่น' : 'ไม่พบ 3 รอบติด' ) );
					$apply[ $id ] = $old;
				} else {
					$apply[ $id ] = null;
					++$removed;
				}
			} else {
				$apply[ $id ] = $old;
			}
		}
		$all     = self::models();
		$added   = 0;
		$updated = 0;
		foreach ( $apply as $id => $rec ) {
			if ( null === $rec ) {
				unset( $all[ $id ] );
				continue;
			}
			if ( ! isset( $all[ $id ] ) ) {
				++$added;
			} elseif ( self::changed( $all[ $id ], $rec ) ) {
				++$updated;
			}
			$rec['id']   = $id;
			$all[ $id ]  = $rec;
		}
		self::save_models( $all );
		$pend = get_option( self::PENDING, array() );
		$pend = is_array( $pend ) ? $pend : array();
		$bkey = sanitize_title( $brand );
		if ( $pending ) {
			$pend[ $bkey ] = array( 't' => time(), 'brand' => $brand, 'remark' => isset( $res['remark'] ) ? sanitize_text_field( $res['remark'] ) : '', 'items' => $pending );
		} else {
			unset( $pend[ $bkey ] );
		}
		update_option( self::PENDING, $pend, false );
		$count = count( array_filter( $apply ) );
		$text  = sprintf( 'พบ %d รุ่น · เพิ่ม %d · แก้ %d · นำออก %d · รอตรวจ %d', count( $seen ), $added, $updated, $removed, count( $pending ) );
		if ( $skipped ) {
			$text .= ' · ข้ามเพราะไม่มีชื่อ ' . $skipped;
		}
		if ( ! empty( $res['remark'] ) ) {
			$text .= ' — ' . mb_substr( sanitize_text_field( $res['remark'] ), 0, 200 );
		}
		return array( 'count' => $count, 'pending' => count( $pending ), 'text' => $text );
	}

	/** ค่าที่แสดงบนหน้าเว็บต่างกันไหม (ไม่นับ checked/missing). */
	private static function changed( $a, $b ) {
		foreach ( array_merge( self::LINEUP_KEYS, self::INFO_KEYS, self::SPEC_KEYS ) as $k ) {
			$x = isset( $a[ $k ] ) ? $a[ $k ] : null;
			$y = isset( $b[ $k ] ) ? $b[ $k ] : null;
			if ( (string) $x !== (string) $y ) {
				return true;
			}
		}
		return false;
	}

	public static function pending_count() {
		$n = 0;
		foreach ( (array) get_option( self::PENDING, array() ) as $p ) {
			$n += isset( $p['items'] ) ? count( $p['items'] ) : 0;
		}
		return $n;
	}

	/** อนุมัติหรือปฏิเสธรายการรอตรวจของยี่ห้อหนึ่ง ('' = ทุกยี่ห้อ). */
	public static function resolve_pending( $bkey, $approve ) {
		$pend = get_option( self::PENDING, array() );
		$pend = is_array( $pend ) ? $pend : array();
		$all  = self::models();
		$n    = 0;
		foreach ( $pend as $k => $p ) {
			if ( '' !== $bkey && $k !== $bkey ) {
				continue;
			}
			if ( $approve ) {
				foreach ( $p['items'] as $it ) {
					if ( 'remove' === $it['type'] ) {
						unset( $all[ $it['id'] ] );
					} elseif ( 'update' === $it['type'] && isset( $all[ $it['id'] ] ) ) {
						foreach ( array_merge( self::LINEUP_KEYS, array( 'sources' ) ) as $f ) {
							$all[ $it['id'] ][ $f ] = isset( $it['after'][ $f ] ) ? $it['after'][ $f ] : null; // รายละเอียดที่ดึงมาระหว่างรอตรวจไม่ถูกทับ.
						}
					} else {
						$rec              = $it['after'];
						$rec['id']        = $it['id'];
						$all[ $it['id'] ] = $rec;
					}
					++$n;
				}
			}
			unset( $pend[ $k ] );
		}
		self::save_models( $all );
		update_option( self::PENDING, $pend, false );
		do_action( 'litespeed_purge_all' );
		return $n;
	}

	/* ------------------------------------------------------------ หน้าเว็บ */

	public static function page_id() {
		$id = (int) self::settings()['page_id'];
		return $id && get_post( $id ) ? $id : 0;
	}

	/** สร้างหน้า "เปรียบเทียบรถ" และเพิ่มในเมนูหลัก (ครั้งเดียว). */
	public static function maybe_create_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s = self::settings();
		if ( ! self::page_id() ) {
			$found = get_page_by_path( self::PAGE_SLUG );
			$id    = $found ? $found->ID : wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => 'เปรียบเทียบรถ',
					'post_name'    => self::PAGE_SLUG,
					'post_content' => '<!-- wp:shortcode -->[mz_car_compare]<!-- /wp:shortcode -->',
				)
			);
			if ( ! $id || is_wp_error( $id ) ) {
				return;
			}
			$s['page_id'] = (int) $id;
			self::save_settings( $s );
		}
		if ( empty( $s['menu_done'] ) ) {
			$s['menu_done'] = self::add_menu_item( (int) $s['page_id'] ) ? 1 : 0;
			if ( $s['menu_done'] ) {
				self::save_settings( $s );
				do_action( 'litespeed_purge_all' );
			}
		}
	}

	/** เพิ่มลิงก์ในเมนูหลัก ก่อนรายการ "เกี่ยวกับเรา" (ถ้าไม่มีให้ต่อท้าย). */
	private static function add_menu_item( $page_id ) {
		$locs = get_nav_menu_locations();
		$menu = 0;
		foreach ( array( 'primary', 'menu-primary', 'main' ) as $loc ) {
			if ( ! empty( $locs[ $loc ] ) ) {
				$menu = (int) $locs[ $loc ];
				break;
			}
		}
		if ( ! $menu ) {
			return false;
		}
		$items = (array) wp_get_nav_menu_items( $menu );
		foreach ( $items as $it ) {
			if ( 'page' === $it->object && (int) $it->object_id === $page_id ) {
				return true; // มีอยู่แล้ว.
			}
		}
		$pos = 0;
		foreach ( $items as $it ) {
			if ( 0 === (int) $it->menu_item_parent && false !== mb_strpos( $it->title, 'เกี่ยวกับ' ) ) {
				$pos = (int) $it->menu_order;
				break;
			}
		}
		if ( $pos ) {
			foreach ( $items as $it ) {
				if ( (int) $it->menu_order >= $pos ) {
					wp_update_post( array( 'ID' => $it->ID, 'menu_order' => (int) $it->menu_order + 1 ) );
				}
			}
		}
		$r = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-title'     => 'เปรียบเทียบรถ',
				'menu-item-object'    => 'page',
				'menu-item-object-id' => $page_id,
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
				'menu-item-position'  => $pos ? $pos : count( $items ) + 1,
			)
		);
		return $r && ! is_wp_error( $r );
	}

	/** โหมดปิด: ซ่อนลิงก์เมนูของหน้านี้. */
	public static function hide_menu_item( $items ) {
		if ( 'off' !== self::mode() ) {
			return $items;
		}
		$pid = (int) self::settings()['page_id'];
		return array_filter(
			$items,
			function ( $it ) use ( $pid ) {
				return ! ( 'page' === $it->object && (int) $it->object_id === $pid );
			}
		);
	}

	/** ข้อมูลที่ส่งให้หน้าเว็บ (เฉพาะค่าที่ต้องแสดง). */
	public static function front_payload() {
		$out = array();
		foreach ( self::active_models() as $id => $r ) {
			$out[] = self::front_model( $id, $r );
		}
		usort(
			$out,
			function ( $a, $b ) {
				return strcmp( $a['brand'] . $a['name'], $b['brand'] . $b['name'] );
			}
		);
		$st      = self::state();
		$updated = $st['last_done'] ? $st['last_done'] : 0;
		$ids     = array_values( array_filter( array_map( 'sanitize_title', explode( ',', (string) self::settings()['default_ids'] ) ) ) );
		return array(
			'models'   => $out,
			'bodies'   => self::bodies(),
			'powers'   => self::powers(),
			'updated'  => $updated ? wp_date( 'j M Y', $updated ) : '',
			'defaults' => $ids,
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'refresh'  => max( 7, (int) self::settings()['detail_days'] ),
		);
	}

	public static function shortcode() {
		if ( 'off' === self::mode() ) {
			return '<p>หน้าเปรียบเทียบรถปิดปรับปรุงชั่วคราว</p>';
		}
		$base = trailingslashit( defined( 'WPMU_PLUGIN_URL' ) ? WPMU_PLUGIN_URL : content_url( 'mu-plugins' ) ) . 'mz-car-compare/';
		wp_enqueue_style( 'mz-car-compare', $base . 'app.css', array(), self::VERSION );
		wp_enqueue_script( 'mz-car-compare', $base . 'app.js', array(), self::VERSION, true );
		$json = wp_json_encode( self::front_payload(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
		return '<div id="mzcc" class="mzcc" data-loading="1"><p class="mzcc-loading">กำลังโหลดข้อมูลรถ…</p></div>'
			. '<script type="application/json" id="mzcc-data">' . $json . '</script>'
			. '<noscript><p>หน้านี้ต้องเปิด JavaScript</p></noscript>';
	}

	/* ------------------------------------------------------------ หลังบ้าน */

	public static function menu() {
		$pend = self::pending_count();
		$lab  = 'เปรียบเทียบรถ' . ( $pend ? ' <span class="awaiting-mod">' . (int) $pend . '</span>' : '' );
		add_menu_page( 'เปรียบเทียบรถ', $lab, self::CAP, self::SLUG, array( __CLASS__, 'render' ), 'dashicons-car', 5 );
	}

	private static function guard( $nonce ) {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( $nonce ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
	}

	private static function back( $msg, $tab = '' ) {
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'mzcc' => rawurlencode( $msg ), 'tab' => $tab ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function action_save() {
		self::guard( 'mz_cc_save' );
		$s = self::settings();
		$p = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$mode = isset( $p['mode'] ) ? sanitize_key( $p['mode'] ) : '';
		if ( isset( self::modes()[ $mode ] ) ) {
			$s['mode'] = $mode;
		}
		$m = isset( $p['ai_model'] ) ? sanitize_text_field( $p['ai_model'] ) : '';
		if ( isset( self::models_ai()[ $m ] ) ) {
			$s['ai_model'] = $m;
		}
		$s['full_days']   = max( 1, min( 180, (int) ( isset( $p['full_days'] ) ? $p['full_days'] : 30 ) ) );
		$s['max_per_day'] = max( 1, min( 100, (int) ( isset( $p['max_per_day'] ) ? $p['max_per_day'] : 10 ) ) );
		$s['news_scan']   = empty( $p['news_scan'] ) ? 0 : 1;
		$feeds            = array();
		foreach ( preg_split( '/\r\n|\r|\n/', isset( $p['feeds'] ) ? (string) $p['feeds'] : '' ) as $l ) {
			$l = trim( sanitize_text_field( $l ) );
			if ( '' !== $l ) {
				$feeds[] = $l;
			}
		}
		$s['feeds']       = $feeds ? implode( "\n", array_slice( $feeds, 0, 10 ) ) : self::default_feeds();
		$s['run_hour']    = max( 0, min( 23, (int) ( isset( $p['run_hour'] ) ? $p['run_hour'] : 3 ) ) );
		$s['budget_usd']  = max( 0, min( 5000, (float) ( isset( $p['budget_usd'] ) ? $p['budget_usd'] : 0 ) ) );
		$s['max_search']  = max( 1, min( 15, (int) ( isset( $p['max_search'] ) ? $p['max_search'] : 6 ) ) );
		$s['spec_daily_max'] = max( 0, min( 1000, (int) ( isset( $p['spec_daily_max'] ) ? $p['spec_daily_max'] : 80 ) ) );
		$s['spec_per_ip']    = max( 1, min( 100, (int) ( isset( $p['spec_per_ip'] ) ? $p['spec_per_ip'] : 6 ) ) );
		$s['spec_source']    = isset( $p['spec_source'] ) && 'official' === $p['spec_source'] ? 'official' : 'news';
		$s['detail_days']    = max( 7, min( 365, (int) ( isset( $p['detail_days'] ) ? $p['detail_days'] : 30 ) ) );
		$lines            = array();
		foreach ( preg_split( '/\r\n|\r|\n/', isset( $p['brands'] ) ? (string) $p['brands'] : '' ) as $l ) {
			$l = trim( wp_strip_all_tags( $l ) );
			if ( '' !== $l ) {
				$lines[] = mb_substr( $l, 0, 300 );
			}
		}
		$s['brands']      = $lines ? implode( "\n", array_slice( array_unique( $lines ), 0, 120 ) ) : self::default_brands();
		$s['blocked']     = implode( ', ', array_slice( array_filter( array_map( 'trim', preg_split( '/[\s,]+/', strtolower( sanitize_text_field( isset( $p['blocked'] ) ? $p['blocked'] : '' ) ) ) ) ), 0, 30 ) );
		$s['default_ids'] = implode( ',', array_slice( array_filter( array_map( 'sanitize_title', explode( ',', isset( $p['default_ids'] ) ? (string) $p['default_ids'] : '' ) ) ), 0, 4 ) );
		self::save_settings( $s );
		self::schedule();
		do_action( 'litespeed_purge_all' );
		self::back( 'saved', 'settings' );
	}

	public static function action_run() {
		self::guard( 'mz_cc_run' );
		if ( 'off' === self::mode() ) {
			self::back( 'off' );
		}
		$brand = isset( $_POST['brand'] ) ? sanitize_title( wp_unslash( $_POST['brand'] ) ) : '';
		if ( isset( $_POST['stop'] ) ) {
			$st          = self::state();
			$st['queue'] = array();
			self::save_state( $st );
			self::finish_run( $st );
			self::log( 'ผู้ดูแลกดหยุด' );
			self::back( 'stopped' );
		}
		$keys = 'all' === $brand ? array_keys( self::brand_list() ) : array( $brand );
		$n    = self::start_run( $keys, 'กดเอง' );
		self::back( $n ? 'queued' : 'bad' );
	}

	public static function action_review() {
		self::guard( 'mz_cc_review' );
		$bkey    = isset( $_POST['brand'] ) ? sanitize_title( wp_unslash( $_POST['brand'] ) ) : '';
		$approve = isset( $_POST['approve'] );
		$n       = self::resolve_pending( $bkey, $approve );
		self::log( ( $approve ? 'อนุมัติ ' : 'ปฏิเสธ ' ) . ( $approve ? $n . ' รายการ' : '' ), $bkey );
		self::back( $approve ? 'approved' : 'rejected', 'review' );
	}

	public static function action_model() {
		self::guard( 'mz_cc_model' );
		$id  = isset( $_POST['id'] ) ? sanitize_title( wp_unslash( $_POST['id'] ) ) : '';
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$all = self::models();
		if ( ! isset( $all[ $id ] ) ) {
			self::back( 'bad', 'models' );
		}
		if ( 'hide' === $do || 'show' === $do ) {
			$all[ $id ]['hidden'] = 'hide' === $do;
		} elseif ( 'lock' === $do || 'unlock' === $do ) {
			$all[ $id ]['locked'] = 'lock' === $do;
		} elseif ( 'delete' === $do ) {
			unset( $all[ $id ] );
		} elseif ( 'spec' === $do ) {
			unset( $all[ $id ]['spec_tried'], $all[ $id ]['spec_fail'] );
			self::save_models( $all );
			self::queue_spec( $id, true );
			self::back( 'specq', 'models' );
		} else {
			self::back( 'bad', 'models' );
		}
		self::save_models( $all );
		do_action( 'litespeed_purge_all' );
		self::back( 'model', 'models' );
	}

	/** นำเข้า JSON (แก้ไขทีละหลายรุ่นเอง): array ของรุ่น ใส่ id เดิมเพื่อแก้ ใส่ id ใหม่เพื่อเพิ่ม. */
	public static function action_import() {
		self::guard( 'mz_cc_import' );
		$raw  = isset( $_POST['json'] ) ? wp_unslash( $_POST['json'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$rows = json_decode( (string) $raw, true );
		if ( ! is_array( $rows ) ) {
			self::back( 'badjson', 'import' );
		}
		$all = self::models();
		$n   = 0;
		foreach ( $rows as $r ) {
			$c  = self::clean_model( $r, isset( $r['brand'] ) ? (string) $r['brand'] : '' );
			$id = isset( $r['id'] ) ? sanitize_title( $r['id'] ) : '';
			if ( ! $c || '' === $id ) {
				continue;
			}
			$c['id']      = $id;
			$c['checked'] = wp_date( 'Y-m-d' );
			$c['hidden']  = ! empty( $r['hidden'] );
			$c['locked']  = ! empty( $r['locked'] );
			if ( $c['spec'] ) {
				$c['spec_checked'] = $c['checked'];
				$c['spec_sources'] = self::clean_urls( isset( $r['spec_sources'] ) ? $r['spec_sources'] : array() );
			}
			$all[ $id ]   = $c;
			++$n;
		}
		self::save_models( $all );
		self::log( 'นำเข้า JSON ' . $n . ' รุ่น' );
		do_action( 'litespeed_purge_all' );
		self::back( 'imported:' . $n, 'import' );
	}

	private static function notice() {
		$m = isset( $_GET['mzcc'] ) ? sanitize_text_field( wp_unslash( $_GET['mzcc'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$t = array(
			'saved'    => 'บันทึกการตั้งค่าแล้ว',
			'queued'   => 'เริ่มอัปเดตแล้ว ทำทีละยี่ห้อเบื้องหลัง (ยี่ห้อละประมาณ 1-3 นาที) รีเฟรชหน้านี้เพื่อดูความคืบหน้า',
			'stopped'  => 'หยุดคิวอัปเดตแล้ว',
			'approved' => 'อนุมัติแล้ว ขึ้นหน้าเว็บแล้ว',
			'rejected' => 'ปฏิเสธแล้ว (ไม่เปลี่ยนข้อมูล)',
			'model'    => 'บันทึกแล้ว',
			'specq'    => 'ใส่ในคิวดึงสเปกแล้ว (ประมาณ 1 นาที) รีเฟรชเพื่อดูผล',
			'off'      => 'ระบบปิดอยู่ เปิดก่อนแล้วค่อยกดอัปเดต',
			'bad'      => 'ทำรายการไม่ได้',
			'badjson'  => 'JSON ไม่ถูกต้อง',
		);
		if ( 0 === strpos( $m, 'imported:' ) ) {
			$msg = 'นำเข้าแล้ว ' . (int) substr( $m, 9 ) . ' รุ่น';
		} else {
			$msg = isset( $t[ $m ] ) ? $t[ $m ] : '';
		}
		if ( $msg ) {
			echo '<div class="notice notice-' . ( in_array( $m, array( 'bad', 'badjson', 'off' ), true ) ? 'error' : 'success' ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}

	private static function form_open( $action ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mzcc-inline">';
		echo '<input type="hidden" name="action" value="mz_cc_' . esc_attr( $action ) . '">';
		wp_nonce_field( 'mz_cc_' . $action );
	}

	private static function price_txt( $r ) {
		if ( empty( $r['priceMin'] ) ) {
			return '-';
		}
		$a = number_format_i18n( $r['priceMin'] );
		return $r['priceMax'] && $r['priceMax'] !== $r['priceMin'] ? $a . ' - ' . number_format_i18n( $r['priceMax'] ) : $a;
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s    = self::settings();
		$st   = self::state();
		$sp   = self::spend();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'status'; // phpcs:ignore WordPress.Security.NonceVerification
		$tabs = array(
			'status'   => 'สถานะ',
			'review'   => 'รอตรวจ (' . self::pending_count() . ')',
			'models'   => 'รุ่นรถทั้งหมด (' . count( self::models() ) . ')',
			'settings' => 'ตั้งค่า',
			'import'   => 'นำเข้า / ส่งออก',
		);
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'status';
		echo '<div class="wrap mzcc-admin"><h1>เปรียบเทียบรถ</h1>';
		self::notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $k => $label ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => $k ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		call_user_func( array( __CLASS__, 'tab_' . $tab ), $s, $st, $sp );
		echo '</div><style>.mzcc-admin .card{max-width:1100px}.mzcc-inline{display:inline-block;margin:0 6px 6px 0}.mzcc-admin table td,.mzcc-admin table th{vertical-align:top}.mzcc-diff del{color:#b32d2e}.mzcc-diff ins{color:#008a20;text-decoration:none;font-weight:600}.mzcc-kpi{display:flex;gap:24px;flex-wrap:wrap}.mzcc-kpi div{min-width:150px}.mzcc-kpi b{display:block;font-size:22px}</style>';
	}

	private static function tab_status( $s, $st, $sp ) {
		$pid  = self::page_id();
		$next = wp_next_scheduled( self::CRON );
		$key  = self::api_key();
		echo '<div class="card"><div class="mzcc-kpi">';
		echo '<div><b>' . esc_html( number_format_i18n( count( self::active_models() ) ) ) . '</b>รุ่นบนหน้าเว็บ</div>';
		echo '<div><b>' . esc_html( count( self::brand_list() ) ) . '</b>ยี่ห้อที่ติดตาม</div>';
		$withspec = count( array_filter( self::active_models(), function ( $r ) { return ! empty( $r['spec'] ); } ) );
		echo '<div><b>' . esc_html( number_format_i18n( $withspec ) ) . '</b>รุ่นที่มีสเปกแล้ว<br><small>วันนี้ดึง ' . esc_html( self::spec_today() ) . '/' . esc_html( $s['spec_daily_max'] ) . ' · รอในคิว ' . esc_html( count( self::spec_queue() ) ) . '</small></div>';
		echo '<div><b>' . esc_html( self::pending_count() ) . '</b>รายการรอตรวจ</div>';
		echo '<div><b>$' . esc_html( number_format( $sp['usd'], 2 ) ) . '</b>ค่าใช้จ่ายเดือนนี้ (ประมาณ) ' . ( (float) $s['budget_usd'] > 0 ? 'จากเพดาน $' . esc_html( $s['budget_usd'] ) : 'ไม่จำกัด' ) . '<br><small>' . esc_html( $sp['calls'] ) . ' ครั้ง · ค้นเว็บ ' . esc_html( $sp['searches'] ) . ' ครั้ง</small></div>';
		echo '</div>';
		echo '<p>โหมด: <strong>' . esc_html( self::modes()[ self::mode() ][0] ) . '</strong> · โมเดล: ' . esc_html( $s['ai_model'] ) . ' · ตรวจรายชื่อรุ่นด้วย AI เฉพาะยี่ห้อที่มีข่าว/หน้ารวมรุ่นเปลี่ยน วันละไม่เกิน ' . esc_html( $s['max_per_day'] ) . ' ยี่ห้อ · ตรวจเต็มทุก ' . esc_html( $s['full_days'] ) . ' วัน';
		echo '<br>รอบถัดไป: ' . ( $next ? esc_html( wp_date( 'j M Y H:i', $next ) ) : '-' ) . ' · เสร็จล่าสุด: ' . ( $st['last_done'] ? esc_html( wp_date( 'j M Y H:i', $st['last_done'] ) ) : 'ยังไม่เคย' );
		if ( $st['running'] ) {
			echo '<br><strong>กำลังอัปเดต: เหลือ ' . esc_html( count( $st['queue'] ) ) . ' ยี่ห้อ</strong>';
		}
		echo '<br>หน้าเว็บ: ' . ( $pid ? '<a href="' . esc_url( get_permalink( $pid ) ) . '" target="_blank">' . esc_html( get_permalink( $pid ) ) . '</a>' . ( empty( $s['menu_done'] ) ? ' (ยังไม่ได้เพิ่มในเมนู เพิ่มเองที่ รูปลักษณ์ > เมนู)' : '' ) : 'ยังไม่ได้สร้าง' ) . '</p>';
		if ( ! $key ) {
			echo '<p class="notice notice-error inline" style="padding:8px">ยังไม่มี API key ของ Claude ตั้งได้ที่ AI เขียนบทความ > ตั้งค่า (ใช้ key เดียวกัน)</p>';
		}
		self::form_open( 'run' );
		echo '<input type="hidden" name="brand" value="all"><button class="button button-primary">อัปเดตทุกยี่ห้อตอนนี้</button></form>';
		self::form_open( 'run' );
		echo '<select name="brand">';
		foreach ( self::brand_list() as $k => $line ) {
			$b = isset( $st['brands'][ $k ] ) ? $st['brands'][ $k ] : null;
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( self::brand_name( $line ) . ( $b ? ' (' . wp_date( 'j M', $b['t'] ) . ( $b['ok'] ? '' : ' ไม่สำเร็จ' ) . ')' : ' (ยังไม่เคย)' ) ) . '</option>';
		}
		echo '</select> <button class="button">อัปเดตยี่ห้อนี้</button></form>';
		if ( $st['running'] ) {
			self::form_open( 'run' );
			echo '<button class="button" name="stop" value="1">หยุดคิว</button></form>';
		}
		echo '<p class="description">ยี่ห้อละประมาณ 1-3 นาที ทำเบื้องหลังผ่าน wp-cron (ต้องมีคนเข้าเว็บ หรือมี cron ของเซิร์ฟเวอร์เรียก wp-cron.php)</p></div>';
		$log = array_reverse( (array) get_option( self::LOG, array() ) );
		echo '<h2>ประวัติล่าสุด</h2><table class="widefat striped" style="max-width:1100px"><thead><tr><th style="width:130px">เวลา</th><th style="width:140px">ยี่ห้อ</th><th>ผล</th></tr></thead><tbody>';
		foreach ( array_slice( $log, 0, 40 ) as $l ) {
			echo '<tr><td>' . esc_html( wp_date( 'j M H:i', $l['t'] ) ) . '</td><td>' . esc_html( $l['brand'] ) . '</td><td>' . esc_html( $l['msg'] ) . '</td></tr>';
		}
		if ( ! $log ) {
			echo '<tr><td colspan="3">ยังไม่มี</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function diff_cell( $before, $after ) {
		$keys = array( 'name' => 'ชื่อ', 'priceMin' => 'ราคาเริ่ม', 'priceMax' => 'ราคาสูงสุด', 'length' => 'ยาว', 'width' => 'กว้าง', 'height' => 'สูง', 'wheelbase' => 'ฐานล้อ', 'groundClearance' => 'ใต้ท้อง', 'turningRadius' => 'วงเลี้ยว', 'powerDetail' => 'ขุมพลัง', 'seats' => 'ที่นั่ง', 'body' => 'ประเภท', 'note' => 'หมายเหตุ' );
		$out  = array();
		foreach ( $keys as $k => $label ) {
			$a = $before && isset( $before[ $k ] ) ? (string) $before[ $k ] : '';
			$b = $after && isset( $after[ $k ] ) ? (string) $after[ $k ] : '';
			if ( $before && $after && $a === $b ) {
				continue;
			}
			if ( ! $before ) {
				if ( in_array( $k, array( 'name', 'priceMin', 'priceMax', 'length', 'width', 'height', 'powerDetail', 'body' ), true ) ) {
					$out[] = esc_html( $label ) . ': <ins>' . esc_html( $b ) . '</ins>';
				}
				continue;
			}
			$out[] = esc_html( $label ) . ': <del>' . esc_html( $a ) . '</del> → <ins>' . esc_html( $b ) . '</ins>';
		}
		if ( $after && ! empty( $after['sources'] ) ) {
			$links = array();
			foreach ( $after['sources'] as $u ) {
				$links[] = '<a href="' . esc_url( $u ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( wp_parse_url( $u, PHP_URL_HOST ) ) . '</a>';
			}
			$out[] = 'ที่มา: ' . implode( ', ', $links );
		}
		return implode( '<br>', $out );
	}

	private static function tab_review( $s, $st, $sp ) {
		$pend = (array) get_option( self::PENDING, array() );
		if ( ! $pend ) {
			echo '<p>ไม่มีรายการรอตรวจ</p>';
			return;
		}
		echo '<p>รายการที่ระบบไม่ขึ้นเว็บเอง (ค่าเปลี่ยนมากผิดปกติ รุ่นใหม่ที่ AI ไม่มั่นใจ หรือโหมดรอตรวจ) ตรวจกับลิงก์ที่มาแล้วกดอนุมัติ</p>';
		self::form_open( 'review' );
		echo '<input type="hidden" name="brand" value=""><button class="button button-primary" name="approve" value="1">อนุมัติทั้งหมด</button></form>';
		self::form_open( 'review' );
		echo '<input type="hidden" name="brand" value=""><button class="button">ปฏิเสธทั้งหมด</button></form>';
		$types = array( 'new' => 'รุ่นใหม่', 'update' => 'แก้ข้อมูล', 'remove' => 'นำออก' );
		foreach ( $pend as $bkey => $p ) {
			echo '<div class="card"><h2>' . esc_html( $p['brand'] ) . ' <small>(' . esc_html( wp_date( 'j M H:i', $p['t'] ) ) . ')</small></h2>';
			if ( ! empty( $p['remark'] ) ) {
				echo '<p><em>หมายเหตุจาก AI: ' . esc_html( $p['remark'] ) . '</em></p>';
			}
			echo '<table class="widefat striped mzcc-diff"><thead><tr><th style="width:90px">ประเภท</th><th style="width:220px">รุ่น</th><th>รายละเอียด</th><th style="width:160px">เหตุผล</th></tr></thead><tbody>';
			foreach ( $p['items'] as $it ) {
				$name = $it['after'] ? $it['after']['name'] : $it['before']['name'];
				echo '<tr><td>' . esc_html( $types[ $it['type'] ] ) . '</td><td>' . esc_html( $name ) . '<br><code>' . esc_html( $it['id'] ) . '</code></td><td>' . self::diff_cell( $it['before'], $it['after'] ) . '</td><td>' . esc_html( implode( ', ', $it['why'] ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table><p>';
			self::form_open( 'review' );
			echo '<input type="hidden" name="brand" value="' . esc_attr( $bkey ) . '"><button class="button button-primary" name="approve" value="1">อนุมัติ ' . esc_html( $p['brand'] ) . '</button></form>';
			self::form_open( 'review' );
			echo '<input type="hidden" name="brand" value="' . esc_attr( $bkey ) . '"><button class="button">ปฏิเสธ</button></form></p></div>';
		}
	}

	private static function tab_models( $s, $st, $sp ) {
		$all = self::models();
		uasort(
			$all,
			function ( $a, $b ) {
				return strcmp( $a['brand'] . $a['name'], $b['brand'] . $b['name'] );
			}
		);
		echo '<p><input type="search" id="mzcc-q" placeholder="ค้นหารุ่น / ยี่ห้อ" class="regular-text"> <span class="description">ซ่อน = ไม่แสดงบนเว็บ · ล็อก = AI ไม่แก้ค่าของรุ่นนี้ (แก้เองผ่านนำเข้า JSON)</span></p>';
		echo '<table class="widefat striped" id="mzcc-models"><thead><tr><th>ยี่ห้อ</th><th>รุ่น</th><th>ประเภท</th><th>ขุมพลัง</th><th>ราคา (บาท)</th><th>ย × ก × ส (มม.)</th><th>ตรวจรายชื่อ / สเปก</th><th>จัดการ</th></tr></thead><tbody>';
		foreach ( $all as $id => $r ) {
			echo '<tr data-q="' . esc_attr( strtolower( $r['brand'] . ' ' . $r['name'] . ' ' . $id ) ) . '"' . ( ! empty( $r['hidden'] ) ? ' style="opacity:.55"' : '' ) . '>';
			echo '<td>' . esc_html( $r['brand'] ) . '</td><td><strong>' . esc_html( $r['name'] ) . '</strong>' . ( ! empty( $r['locked'] ) ? ' 🔒' : '' ) . ( ! empty( $r['missing'] ) ? ' <span title="ไม่พบในรอบล่าสุด">⚠ ' . (int) $r['missing'] . '</span>' : '' ) . '<br><code>' . esc_html( $id ) . '</code></td>';
			echo '<td>' . esc_html( isset( self::bodies()[ $r['body'] ] ) ? self::bodies()[ $r['body'] ] : $r['body'] ) . '</td><td>' . esc_html( $r['powerType'] ) . '</td>';
			echo '<td>' . esc_html( self::price_txt( $r ) ) . '</td><td>' . ( ! empty( $r['spec'] ) ? esc_html( $r['length'] . ' × ' . $r['width'] . ' × ' . $r['height'] ) : '<em>' . ( ! empty( $r['spec_fail'] ) ? ( ! empty( $r['spec_err'] ) ? 'ผิดพลาด ' : 'หาไม่พบ ' ) . (int) $r['spec_fail'] . ' ครั้ง' . ( ! empty( $r['spec_err'] ) ? ' (' . esc_html( $r['spec_err'] ) . ')' : '' ) : 'ยังไม่มี (ดึงเมื่อมีคนค้นหา)' ) . '</em>' ) . '</td><td>' . esc_html( ( isset( $r['checked'] ) ? $r['checked'] : '' ) . ' / ' . ( ! empty( $r['spec_checked'] ) ? $r['spec_checked'] : '-' ) ) . '</td><td>';
			foreach ( array( 'spec', empty( $r['hidden'] ) ? 'hide' : 'show', empty( $r['locked'] ) ? 'lock' : 'unlock', 'delete' ) as $do ) {
				$lab = array( 'spec' => empty( $r['spec'] ) ? 'ดึงสเปก' : 'ดึงสเปกใหม่', 'hide' => 'ซ่อน', 'show' => 'แสดง', 'lock' => 'ล็อก', 'unlock' => 'ปลดล็อก', 'delete' => 'ลบ' );
				self::form_open( 'model' );
				echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '"><button class="button button-small" name="do" value="' . esc_attr( $do ) . '"' . ( 'delete' === $do ? ' onclick="return confirm(\'ลบรุ่นนี้? (รอบอัปเดตถัดไปอาจเพิ่มกลับมาถ้ายังขายอยู่)\')"' : '' ) . '>' . esc_html( $lab[ $do ] ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table><script>(function(){var q=document.getElementById("mzcc-q");q&&q.addEventListener("input",function(){var v=q.value.toLowerCase();document.querySelectorAll("#mzcc-models tbody tr").forEach(function(tr){tr.style.display=!v||tr.getAttribute("data-q").indexOf(v)>-1?"":"none";});});})();</script>';
	}

	private static function tab_settings( $s, $st, $sp ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mz_cc_save">';
		wp_nonce_field( 'mz_cc_save' );
		echo '<table class="form-table"><tr><th>โหมด</th><td>';
		foreach ( self::modes() as $k => $m ) {
			echo '<label><input type="radio" name="mode" value="' . esc_attr( $k ) . '" ' . checked( self::mode(), $k, false ) . '> <strong>' . esc_html( $m[0] ) . '</strong> — ' . esc_html( $m[1] ) . '</label><br>';
		}
		echo '<p class="description">เปลี่ยนจาก Package Control ได้เหมือนกัน</p></td></tr>';
		echo '<tr><th>โมเดล AI</th><td><select name="ai_model">';
		foreach ( self::models_ai() as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $s['ai_model'], $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><p class="description">ใช้ API key เดียวกับ AI เขียนบทความ ค่าใช้จ่ายเป็นค่าประมาณ ดูยอดจริงได้ที่ platform.claude.com</p></td></tr>';
		echo '<tr><th>ตรวจรายวัน</th><td><label><input type="checkbox" name="news_scan" value="1" ' . checked( ! empty( $s['news_scan'] ), true, false ) . '> ให้ Claude Haiku อ่านหัวข่าว RSS วันละครั้ง หายี่ห้อที่มีรุ่นใหม่/เลิกขาย (ไม่ถึง 1 บาทต่อวัน)</label>';
		echo '<p class="description">ยี่ห้อที่ใส่ลิงก์หน้ารวมรุ่น/ราคาไว้ (ด้านล่าง) ระบบเทียบหน้านั้นทุกวันโดยไม่ใช้ AI เปลี่ยนเมื่อไรจึงให้ AI ตรวจรายชื่อรุ่น</p></td></tr>';
		echo '<tr><th>ตรวจเต็มทุกยี่ห้อทุก</th><td><input type="number" min="1" max="180" name="full_days" value="' . esc_attr( $s['full_days'] ) . '" class="small-text"> วัน <span class="description">(กันตกหล่น แม้ไม่มีข่าว)</span></td></tr>';
		echo '<tr><th>ตรวจด้วย AI สูงสุด</th><td><input type="number" min="1" max="100" name="max_per_day" value="' . esc_attr( $s['max_per_day'] ) . '" class="small-text"> ยี่ห้อต่อวัน <span class="description">(ไม่นับที่กดเอง)</span></td></tr>';
		echo '<tr><th>เริ่มงานรายวันเวลา</th><td><input type="number" min="0" max="23" name="run_hour" value="' . esc_attr( $s['run_hour'] ) . '" class="small-text"> :00 น.</td></tr>';
		echo '<tr><th>เพดานค่าใช้จ่ายต่อเดือน</th><td>$ <input type="number" min="0" step="1" name="budget_usd" value="' . esc_attr( $s['budget_usd'] ) . '" class="small-text"> <span class="description">ถึงแล้วหยุดอัปเดตจนต้นเดือนหน้า (0 = ไม่จำกัด)</span></td></tr>';
		echo '<tr><th>ดึงสเปกเมื่อมีคนค้นหา</th><td>รวมไม่เกิน <input type="number" min="0" max="1000" name="spec_daily_max" value="' . esc_attr( $s['spec_daily_max'] ) . '" class="small-text"> รุ่นต่อวัน · ผู้ชม 1 คนขอได้ <input type="number" min="1" max="100" name="spec_per_ip" value="' . esc_attr( $s['spec_per_ip'] ) . '" class="small-text"> รุ่นต่อชั่วโมง · ข้อมูลเก่ากว่า <input type="number" min="7" max="365" name="detail_days" value="' . esc_attr( $s['detail_days'] ) . '" class="small-text"> วัน ดึงใหม่เมื่อมีคนเลือก<p><label>แหล่งข้อมูลรายละเอียด: <select name="spec_source"><option value="news"' . selected( $s['spec_source'], 'news', false ) . '>เว็บผู้ผลิตก่อน ถ้าไม่มีค่อยใช้เว็บข่าวรถไทยที่เชื่อถือได้ (หาได้มากกว่า)</option><option value="official"' . selected( $s['spec_source'], 'official', false ) . '>เว็บผู้ผลิตอย่างเดียว (จำกัดโดเมนของแบรนด์ ถ้าไม่มีข้อมูลจะขึ้น "ไม่พบ")</option></select></label></p><p class="description">งานรายวันเก็บแค่ชื่อรุ่น รายละเอียด (ราคา ขุมพลัง มิติตัวถัง) ดึงจากเว็บผู้ผลิตเฉพาะเมื่อมีคนเลือกรุ่นนั้น แล้วเก็บไว้ ระบบไม่ดึงเองเบื้องหลัง (ประมาณ 1 บาทต่อรุ่น)</p></td></tr>';
		echo '<tr><th>ค้นเว็บสูงสุดต่อยี่ห้อ</th><td><input type="number" min="1" max="15" name="max_search" value="' . esc_attr( $s['max_search'] ) . '" class="small-text"> ครั้ง <span class="description">(ครั้งละ $0.01)</span></td></tr>';
		echo '<tr><th>ยี่ห้อที่ติดตาม</th><td><textarea name="brands" rows="12" class="large-text code">' . esc_textarea( $s['brands'] ) . '</textarea><p class="description">บรรทัดละยี่ห้อ ใส่แบรนด์ย่อยในวงเล็บได้ เช่น <code>GWM (Haval, ORA, Tank, WEY)</code> รุ่นของแบรนด์ย่อยจะอยู่ใต้ชื่อหลัก<br>ใส่ลิงก์หน้ารวมรุ่น/ราคาทางการต่อท้ายด้วย <code>|</code> ได้ เช่น <code>Toyota | https://www.toyota.co.th/...</code> ระบบจะเทียบหน้านั้นทุกวันฟรี</p></td></tr>';
		echo '<tr><th>เว็บที่ห้ามดึงข้อมูล</th><td><input type="text" name="blocked" value="' . esc_attr( $s['blocked'] ) . '" class="large-text code"><p class="description">AI จะไม่ค้นหรือเปิดเว็บเหล่านี้ (เช่น เว็บที่ข้อตกลงการใช้งานห้ามดึงข้อมูลอัตโนมัติ) คั่นด้วยจุลภาค</p></td></tr>';
		echo '<tr><th>แหล่งข่าว (RSS)</th><td><textarea name="feeds" rows="5" class="large-text code">' . esc_textarea( $s['feeds'] ) . '</textarea><p class="description">บรรทัดละ <code>ชื่อ | URL</code> สูงสุด 10 แหล่ง</p></td></tr>';
		echo '<tr><th>รุ่นที่เลือกไว้ตอนเปิดหน้า</th><td><input type="text" name="default_ids" value="' . esc_attr( $s['default_ids'] ) . '" class="large-text code"><p class="description">id สูงสุด 4 รุ่น คั่นด้วยจุลภาค (ดู id ได้ในแท็บรุ่นรถทั้งหมด) ว่างไว้ = ไม่เลือกอะไร</p></td></tr>';
		echo '</table>';
		submit_button( 'บันทึก' );
		echo '</form>';
	}

	private static function tab_import( $s, $st, $sp ) {
		echo '<div class="card"><h2>ส่งออก</h2><p>ข้อมูลรุ่นทั้งหมดเป็น JSON (คัดลอกเก็บไว้สำรอง หรือแก้แล้วนำเข้าด้านล่าง)</p><textarea readonly rows="10" class="large-text code" onclick="this.select()">' . esc_textarea( wp_json_encode( array_values( self::models() ), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ) . '</textarea></div>';
		echo '<div class="card"><h2>นำเข้า / แก้ทีละหลายรุ่น</h2><p>วาง JSON array ของรุ่น ต้องมี <code>id</code> <code>brand</code> <code>name</code> (ใส่ <code>length</code> <code>width</code> <code>height</code> ด้วยถ้ามีสเปก) id ที่มีอยู่แล้วจะถูกแทนที่ทั้งรายการ ใส่ <code>"locked": true</code> เพื่อไม่ให้ AI แก้ทับ</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mz_cc_import">';
		wp_nonce_field( 'mz_cc_import' );
		echo '<textarea name="json" rows="10" class="large-text code"></textarea>';
		submit_button( 'นำเข้า' );
		echo '</form></div>';
	}
}

MZ_Car_Compare::init();
