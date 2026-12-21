<?php
/**
 * Plugin Name: MZ สถิติแบนเนอร์ (option เสริม)
 * Description: นับยอดเห็นและยอดคลิกของแบนเนอร์ Advanced Ads รายวัน คิด CTR ดูกราฟ/ตาราง เลือกช่วงวันที่ และ Export CSV ได้ เปิด/ปิดได้โดยผู้ดูแลเว็บ
 * Version: 1.3.0
 *
 * วางไว้ใน wp-content/mu-plugins/ ทำงานคู่กับ mz-banners.php (เมนู แบนเนอร์ > สถิติ)
 * เปิด/ปิด: แบนเนอร์ > สถิติ (เฉพาะผู้ดูแลเว็บ) 3 โหมด: ปิด / เก็บข้อมูลแต่ซ่อนจากลูกค้า / เปิดให้ลูกค้าเห็น
 * เมื่อปิด ระบบหยุดนับ ลูกค้าไม่เห็นเมนู แต่ข้อมูลเดิมยังเก็บไว้
 * ปลั๊กอินอื่นนับแบนเนอร์ของตัวเองได้ (เช่น แบนเนอร์ลอยข้างจอ): ใส่ data-mzb="ID" ที่กรอบแบนเนอร์ แล้วใช้ filter
 *   mzb_valid_ids (รับ id ที่ไม่ใช่ Advanced Ads), mzb_extra_ads (แสดงในตาราง), mzb_ad_info (ชื่อ/ตำแหน่ง/รูป) และ MZ_Banner_Stats::totals()
 * ถอนการติดตั้ง: ลบไฟล์นี้ (ตาราง wp_mzb_stats ยังอยู่ ลบเองได้ถ้าไม่ต้องการข้อมูลแล้ว)
 */

defined( 'ABSPATH' ) || exit;

final class MZ_Banner_Stats {

	const OPT       = 'mzb_stats_enabled';
	const DB_OPT    = 'mzb_stats_db';
	const DB_VER    = '1';
	const SLUG      = 'mz-banner-stats';
	const PARENT    = 'mz-banners';
	const VIEW_CAP  = 'mz_manage_banners'; // ผู้ที่จัดการแบนเนอร์ได้ ดูสถิติได้ (เมื่อเปิดใช้).
	const ADMIN_CAP = 'manage_options';    // เปิด/ปิด option นี้ได้เฉพาะผู้ดูแลเว็บ.
	const MAX_DAYS  = 366;
	const BOTS      = '/bot|crawl|spider|slurp|facebookexternalhit|embedly|preview|headless|lighthouse|pagespeed|pingdom|uptime|monitor|curl|wget|python|java\/|go-http|okhttp|axios|scrapy/i';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_mzb_stats_toggle', array( __CLASS__, 'toggle' ) );
		add_action( 'admin_post_mzb_stats_csv', array( __CLASS__, 'csv' ) );
		add_filter( 'mz_banners_row_badge', array( __CLASS__, 'row_badge' ), 10, 2 );
		add_action( 'mz_banners_after_help', array( __CLASS__, 'manager_link' ) );
		if ( self::tracking() ) {
			add_filter( 'advanced-ads-wrapper-attributes-ad', array( __CLASS__, 'mark' ), 10, 2 );
			add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
			add_action( 'wp_footer', array( __CLASS__, 'tracker' ), 99 );
		}
	}

	/** โหมด: '0' ปิด, 'hidden' เก็บข้อมูลแต่ซ่อนจากลูกค้า (ผู้ดูแลเว็บเห็นคนเดียว), '1' เปิดให้ลูกค้าเห็น. */
	public static function mode() {
		$m = (string) get_option( self::OPT, '0' );
		return in_array( $m, array( '0', 'hidden', '1' ), true ) ? $m : '0';
	}

	/** ลูกค้า (ผู้จัดการแบนเนอร์) เห็นสถิติ. */
	public static function on() {
		return '1' === self::mode();
	}

	/** กำลังนับยอด (ทั้งโหมดซ่อนและโหมดเปิด). */
	public static function tracking() {
		return '0' !== self::mode();
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mzb_stats';
	}

	private static function view_cap() {
		return self::on() ? self::VIEW_CAP : self::ADMIN_CAP;
	}

	private static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
  day date NOT NULL,
  ad_id bigint(20) unsigned NOT NULL,
  views int(10) unsigned NOT NULL DEFAULT 0,
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,ad_id),
  KEY ad_id (ad_id)
) $charset;"
		);
		update_option( self::DB_OPT, self::DB_VER, false );
	}

	/* ---------------------------------------------------------------- หน้าเว็บ: ติดป้ายและนับ */

	/** ใส่ data-mzb="ID" ที่กรอบของแบนเนอร์แต่ละอัน เพื่อให้สคริปต์นับรู้ว่าเป็นแบนเนอร์ไหน. */
	public static function mark( $attrs, $ad ) {
		if ( ! is_admin() && is_object( $ad ) && method_exists( $ad, 'get_id' ) && $ad->get_id() ) {
			$attrs['data-mzb'] = (int) $ad->get_id();
		}
		return $attrs;
	}

	public static function routes() {
		register_rest_route(
			'mzb/v1',
			'/t',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'hit' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/** รับยอด: {"v":[id,...]} = เห็น, {"c":id} = คลิก. */
	public static function hit( WP_REST_Request $req ) {
		$done = new WP_REST_Response( null, 204 );
		$ua   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		if ( '' === $ua || preg_match( self::BOTS, $ua ) || get_option( self::DB_OPT ) !== self::DB_VER ) {
			return $done;
		}
		$data = json_decode( (string) $req->get_body(), true );
		if ( ! is_array( $data ) ) {
			return $done;
		}
		$views = array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) ( $data['v'] ?? array() ) ) ) ) ), 0, 30 );
		$click = absint( $data['c'] ?? 0 );
		$ids   = array_values( array_unique( array_filter( array_merge( $views, array( $click ) ) ) ) );
		if ( ! $ids ) {
			return $done;
		}

		global $wpdb;
		$valid = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'advanced_ads' AND ID IN (" . implode( ',', $ids ) . ')' ) ); // ids are absint.
		$valid = array_map( 'intval', (array) apply_filters( 'mzb_valid_ids', $valid, $ids ) ); // แบนเนอร์จากปลั๊กอินอื่น (เช่น แบนเนอร์ลอยข้างจอ).
		$day   = wp_date( 'Y-m-d' );
		$t     = self::table();
		foreach ( $views as $id ) {
			if ( in_array( $id, $valid, true ) ) {
				$wpdb->query( $wpdb->prepare( "INSERT INTO $t (day, ad_id, views, clicks) VALUES (%s, %d, 1, 0) ON DUPLICATE KEY UPDATE views = views + 1", $day, $id ) );
			}
		}
		if ( $click && in_array( $click, $valid, true ) ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO $t (day, ad_id, views, clicks) VALUES (%s, %d, 0, 1) ON DUPLICATE KEY UPDATE clicks = clicks + 1", $day, $click ) );
		}
		return $done;
	}

	/**
	 * สคริปต์นับบนหน้าเว็บ.
	 * ยอดเห็น = แบนเนอร์โผล่บนจอจริงอย่างน้อยครึ่งหนึ่ง นับ 1 ครั้งต่อแบนเนอร์ต่อการเปิดหน้า (สไลด์ที่ยังไม่เลื่อนมาถึงไม่นับ).
	 * ยอดคลิก = กดลิงก์ในแบนเนอร์. ไม่นับคนที่ล็อกอินอยู่ (ทีมงาน) และบอท.
	 */
	public static function tracker() {
		if ( is_user_logged_in() || is_admin() ) {
			return;
		}
		$url = esc_url_raw( rest_url( 'mzb/v1/t' ) );
		?>
<script id="mzb-stats">
(function(){
	/* PDPA: ถ้ามีแบนเนอร์คุกกี้ (mz-cookie-consent) รอให้ผู้ใช้ยินยอมหมวด "สถิติ" ก่อนจึงเริ่มนับ */
	if(window.MZConsent){window.MZConsent.when('analytics',start);}else{start();}
	function start(){
	var U=<?php echo wp_json_encode( $url ); ?>,seen={},q=[],tm,io;
	if(document.body&&document.body.classList.contains('logged-in'))return;
	if(/bot|crawl|spider|headless|lighthouse/i.test(navigator.userAgent||''))return;
	function send(d){var b=JSON.stringify(d);try{if(navigator.sendBeacon&&navigator.sendBeacon(U,new Blob([b],{type:'text/plain'})))return;}catch(e){}
		try{fetch(U,{method:'POST',body:b,keepalive:true,credentials:'same-origin',headers:{'Content-Type':'text/plain'}});}catch(e){}}
	function flush(){clearTimeout(tm);if(q.length){send({v:q});q=[];}}
	function view(el){var id=+el.getAttribute('data-mzb');if(!id||seen[id])return;seen[id]=1;q.push(id);clearTimeout(tm);tm=setTimeout(flush,1200);}
	if('IntersectionObserver' in window){
		io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting&&e.intersectionRatio>=0.5){view(e.target);}});},{threshold:[0.5]});
	}
	function scan(){var els=document.querySelectorAll('[data-mzb]');for(var i=0;i<els.length;i++){var el=els[i];if(el.__mzb)continue;el.__mzb=1;if(io)io.observe(el);else view(el);}}
	function clk(ev){var a=ev.target&&ev.target.closest&&ev.target.closest('a[href]');if(!a)return;var w=a.closest('[data-mzb]');if(!w)return;
		if(ev.type==='auxclick'&&ev.button!==1)return;flush();send({c:+w.getAttribute('data-mzb')});}
	document.addEventListener('click',clk,true);document.addEventListener('auxclick',clk,true);
	document.addEventListener('visibilitychange',function(){if(document.visibilityState==='hidden')flush();});
	window.addEventListener('pagehide',flush);
	scan();if(document.readyState==='complete'){setTimeout(scan,2500);}else{window.addEventListener('load',function(){scan();setTimeout(scan,2500);});}
	}
})();
</script>
		<?php
	}

	/* ---------------------------------------------------------------- เชื่อมกับหน้าจัดการแบนเนอร์ */

	/**
	 * ยอดรวม N วันล่าสุดของแบนเนอร์ตาม id: [id => [views, clicks]] (ใช้โดยปลั๊กอินอื่น).
	 * คืน null ถ้าไม่ได้นับอยู่ หรือผู้ใช้คนนี้ไม่มีสิทธิ์ดูสถิติ.
	 */
	public static function totals( array $ids, $days = 30 ) {
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! self::tracking() || ! current_user_can( self::view_cap() ) || get_option( self::DB_OPT ) !== self::DB_VER ) {
			return null;
		}
		$out = array_fill_keys( $ids, array( 0, 0 ) );
		if ( ! $ids ) {
			return $out;
		}
		global $wpdb;
		$t    = self::table();
		$from = wp_date( 'Y-m-d', time() - ( max( 1, (int) $days ) - 1 ) * DAY_IN_SECONDS );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ad_id, SUM(views) v, SUM(clicks) c FROM $t WHERE day >= %s AND ad_id IN (" . implode( ',', $ids ) . ') GROUP BY ad_id', $from ) ); // ids are absint.
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r->ad_id ] = array( (int) $r->v, (int) $r->c );
		}
		return $out;
	}

	/** ลิงก์ไปหน้ารายละเอียดของแบนเนอร์หนึ่งอัน (ใช้โดยปลั๊กอินอื่น). */
	public static function detail_url( $id ) {
		return admin_url( 'admin.php?page=' . self::SLUG . '&ad=' . absint( $id ) );
	}

	/** ยอด 30 วันล่าสุดของแบนเนอร์ในแต่ละแถวของหน้าจัดการแบนเนอร์. */
	public static function row_badge( $html, $ad_id ) {
		static $sum = null;
		if ( ! self::tracking() || ! $ad_id || ! current_user_can( self::view_cap() ) ) {
			return $html;
		}
		if ( null === $sum ) {
			$sum = array();
			global $wpdb;
			$from = wp_date( 'Y-m-d', time() - 29 * DAY_IN_SECONDS );
			$t    = self::table();
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ad_id, SUM(views) v, SUM(clicks) c FROM $t WHERE day >= %s GROUP BY ad_id", $from ) );
			foreach ( (array) $rows as $r ) {
				$sum[ (int) $r->ad_id ] = array( (int) $r->v, (int) $r->c );
			}
		}
		list( $v, $c ) = $sum[ (int) $ad_id ] ?? array( 0, 0 );
		$link = admin_url( 'admin.php?page=' . self::SLUG . '&ad=' . (int) $ad_id );
		return $html . ' <a class="mzb-badge is-info" style="text-decoration:none" href="' . esc_url( $link ) . '" title="ยอด 30 วันล่าสุด กดเพื่อดูรายละเอียด">📊 เห็น ' . number_format_i18n( $v ) . ' · คลิก ' . number_format_i18n( $c ) . ' · ' . esc_html( self::ctr( $v, $c ) ) . '</a>';
	}

	public static function manager_link() {
		if ( current_user_can( self::view_cap() ) ) {
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">📊 ดูสถิติแบนเนอร์</a>' . ( self::on() ? '' : ' <span class="description">(ลูกค้ายังไม่เห็นปุ่มนี้ เห็นเฉพาะผู้ดูแลเว็บ)</span>' ) . '</p>';
		}
	}

	/* ---------------------------------------------------------------- หลังบ้าน */

	public static function menu() {
		add_submenu_page( self::PARENT, 'สถิติแบนเนอร์', 'สถิติ', self::view_cap(), self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function toggle() {
		if ( ! current_user_can( self::ADMIN_CAP ) || ! check_admin_referer( 'mzb_stats_toggle' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$mode = self::set_mode( isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '0' );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&mzs=' . ( '0' === $mode ? 'off' : ( 'hidden' === $mode ? 'hidden' : 'on' ) ) ) );
		exit;
	}

	/**
	 * ตั้งโหมด ('0' / 'hidden' / '1') สร้างตารางถ้ายังไม่มี และล้างแคชเมื่อเริ่ม/หยุดนับ.
	 * ใช้ทั้งปุ่มในหน้าสถิติและแผงควบคุม (mz-control-panel.php). ผู้เรียกต้องเช็กสิทธิ์เอง. คืนค่าโหมดที่ตั้ง.
	 */
	public static function set_mode( $mode ) {
		$mode = in_array( (string) $mode, array( '0', 'hidden', '1' ), true ) ? (string) $mode : '0';
		if ( '0' !== $mode && get_option( self::DB_OPT ) !== self::DB_VER ) {
			self::install();
		}
		$was = self::tracking();
		update_option( self::OPT, $mode, true );
		if ( $was !== ( '0' !== $mode ) ) {
			do_action( 'litespeed_purge_all' ); // หน้าเว็บที่แคชไว้ต้องสร้างใหม่ ให้มี/ไม่มีสคริปต์นับ.
		}
		return $mode;
	}

	/** ช่วงวันที่จาก ?from=&to= (ค่าเริ่มต้น 30 วันล่าสุด). */
	private static function range() {
		$tz    = wp_timezone();
		$today = new DateTimeImmutable( 'today', $tz );
		$parse = function ( $k ) use ( $tz ) {
			$v = isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : '';
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ) {
				return null;
			}
			$d = DateTimeImmutable::createFromFormat( '!Y-m-d', $v, $tz );
			return $d ?: null;
		};
		$to   = $parse( 'to' ) ?: $today;
		$from = $parse( 'from' ) ?: $to->modify( '-29 days' );
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		if ( $from->diff( $to )->days >= self::MAX_DAYS ) {
			$from = $to->modify( '-' . ( self::MAX_DAYS - 1 ) . ' days' );
		}
		return array( $from, $to );
	}

	private static function ctr( $views, $clicks ) {
		return $views > 0 ? number_format_i18n( $clicks * 100 / $views, 2 ) . '%' : '—';
	}

	/** ชื่อ/ตำแหน่งที่ลูกค้าเข้าใจ (จาก mz-banners.php ถ้ามี). */
	private static function position_titles() {
		$out = array();
		if ( class_exists( 'MZ_Banner_Manager' ) && is_callable( array( 'MZ_Banner_Manager', 'positions' ) ) ) {
			foreach ( MZ_Banner_Manager::positions() as $gid => $p ) {
				$out[ (int) $gid ] = $p['title'];
			}
		}
		return $out;
	}

	/** แบนเนอร์ที่อยู่ในตำแหน่งต่างๆ ตอนนี้ เรียงตามตำแหน่ง => [ad_id => group_id]. */
	private static function current_ads() {
		$order = array_keys( self::position_titles() );
		$terms = get_terms( array( 'taxonomy' => 'advanced_ads_groups', 'hide_empty' => false, 'fields' => 'ids' ) );
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $tid ) {
				if ( ! in_array( (int) $tid, $order, true ) ) {
					$order[] = (int) $tid;
				}
			}
		}
		$ads = array();
		if ( function_exists( 'wp_advads_get_group' ) ) {
			foreach ( $order as $gid ) {
				$g = wp_advads_get_group( $gid );
				if ( ! $g ) {
					continue;
				}
				$w = (array) $g->get_ad_weights( 'edit' );
				arsort( $w );
				foreach ( array_keys( $w ) as $id ) {
					if ( ! isset( $ads[ (int) $id ] ) && 'trash' !== get_post_status( (int) $id ) ) {
						$ads[ (int) $id ] = (int) $gid;
					}
				}
			}
		}
		// แบนเนอร์จากปลั๊กอินอื่นที่กำลังแสดง: [id => ค่าใดก็ได้ที่ไม่ใช่ 0].
		foreach ( (array) apply_filters( 'mzb_extra_ads', array() ) as $id => $g ) {
			if ( ! isset( $ads[ (int) $id ] ) ) {
				$ads[ (int) $id ] = (int) $g ? (int) $g : -1;
			}
		}
		return $ads;
	}

	private static function ad_info( $id, $gid ) {
		$ext = apply_filters( 'mzb_ad_info', null, (int) $id, (int) $gid ); // แบนเนอร์จากปลั๊กอินอื่น.
		if ( is_array( $ext ) ) {
			return array_merge( array( 'id' => (int) $id, 'title' => 'แบนเนอร์ #' . (int) $id, 'position' => '', 'thumb' => '', 'url' => '', 'status' => 'publish' ), $ext );
		}
		$titles = self::position_titles();
		$info   = array(
			'id'       => (int) $id,
			'title'    => get_the_title( $id ) ?: ( 'แบนเนอร์ #' . (int) $id ),
			'position' => '',
			'thumb'    => '',
			'url'      => '',
			'status'   => get_post_status( $id ),
		);
		if ( $gid ) {
			if ( isset( $titles[ $gid ] ) ) {
				$info['position'] = $titles[ $gid ];
			} else {
				$term             = get_term( $gid, 'advanced_ads_groups' );
				$info['position'] = ( $term && ! is_wp_error( $term ) ) ? $term->name : '';
			}
		} else {
			$info['position'] = 'ไม่ได้แสดงแล้ว';
		}
		if ( function_exists( 'wp_advads_get_ad' ) ) {
			$ad = wp_advads_get_ad( $id );
			if ( $ad ) {
				$info['url'] = (string) $ad->get_url( 'edit' );
				if ( $ad->is_type( 'image' ) && $ad->get_image_id( 'edit' ) ) {
					$info['thumb'] = (string) wp_get_attachment_image_url( (int) $ad->get_image_id( 'edit' ), 'medium' );
				}
			}
		}
		return $info;
	}

	/** ดึงข้อมูลในช่วงวันที่: [by_day => [Y-m-d => [v,c]], by_ad => [id => [v,c]]]. */
	private static function query( $from, $to, $ad_id = 0 ) {
		global $wpdb;
		$t   = self::table();
		$sql = $wpdb->prepare( "SELECT day, ad_id, views, clicks FROM $t WHERE day BETWEEN %s AND %s", $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ) );
		if ( $ad_id ) {
			$sql .= $wpdb->prepare( ' AND ad_id = %d', $ad_id );
		}
		$rows   = get_option( self::DB_OPT ) === self::DB_VER ? (array) $wpdb->get_results( $sql ) : array();
		$by_day = array();
		for ( $d = $from; $d <= $to; $d = $d->modify( '+1 day' ) ) {
			$by_day[ $d->format( 'Y-m-d' ) ] = array( 0, 0 );
		}
		$by_ad = array();
		foreach ( $rows as $r ) {
			$by_day[ $r->day ][0] += (int) $r->views;
			$by_day[ $r->day ][1] += (int) $r->clicks;
			if ( ! isset( $by_ad[ (int) $r->ad_id ] ) ) {
				$by_ad[ (int) $r->ad_id ] = array( 0, 0 );
			}
			$by_ad[ (int) $r->ad_id ][0] += (int) $r->views;
			$by_ad[ (int) $r->ad_id ][1] += (int) $r->clicks;
		}
		return array( $by_day, $by_ad, $rows );
	}

	public static function render() {
		if ( ! current_user_can( self::view_cap() ) ) {
			return;
		}
		list( $from, $to ) = self::range();
		$ad_id   = isset( $_GET['ad'] ) ? absint( $_GET['ad'] ) : 0;
		$current = self::current_ads();
		list( $by_day, $by_ad ) = self::query( $from, $to, $ad_id );
		$tv = array_sum( array_column( $by_day, 0 ) );
		$tc = array_sum( array_column( $by_day, 1 ) );
		$nd = count( $by_day );
		$base = admin_url( 'admin.php?page=' . self::SLUG . ( $ad_id ? '&ad=' . $ad_id : '' ) );
		$fmt  = function ( $d ) {
			return wp_date( 'j M Y', $d->getTimestamp() );
		};

		echo '<div class="wrap mzs">';
		self::styles();
		echo '<h1 class="mzs-h1"><span class="dashicons dashicons-chart-bar"></span> สถิติแบนเนอร์</h1>';

		$msg = isset( $_GET['mzs'] ) ? sanitize_key( $_GET['mzs'] ) : '';
		if ( 'on' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p><strong>เปิดให้ลูกค้าเห็นสถิติแล้ว</strong> ผู้จัดการแบนเนอร์จะเห็นเมนู "สถิติ"</p></div>';
		} elseif ( 'hidden' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p><strong>เริ่มเก็บสถิติแล้ว (ซ่อนจากลูกค้า)</strong> นับตั้งแต่ตอนนี้ เห็นเฉพาะผู้ดูแลเว็บ</p></div>';
		} elseif ( 'off' === $msg ) {
			echo '<div class="notice notice-warning is-dismissible"><p><strong>ปิดสถิติแล้ว</strong> หยุดนับ และลูกค้าไม่เห็นเมนูนี้ ข้อมูลเดิมยังเก็บไว้</p></div>';
		}

		if ( current_user_can( self::ADMIN_CAP ) ) {
			$mode  = self::mode();
			$modes = array(
				'0'      => array( 'ปิด', 'ไม่นับยอด ลูกค้าไม่เห็นเมนูนี้ (ข้อมูลเก่ายังเก็บไว้)' ),
				'hidden' => array( 'เก็บข้อมูล แต่ซ่อนจากลูกค้า', 'นับยอดไว้ดูเองคนเดียว ลูกค้ายังไม่เห็นเมนู/ตัวเลข' ),
				'1'      => array( 'เปิดให้ลูกค้าเห็น', 'ลูกค้า (ผู้จัดการแบนเนอร์) เห็นเมนู "สถิติ" และยอดในหน้าจัดการแบนเนอร์' ),
			);
			echo '<form class="mzs-switch mzs-noprint is-' . esc_attr( $mode ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="mzb_stats_toggle">';
			wp_nonce_field( 'mzb_stats_toggle' );
			echo '<div><strong>Option เสริม: สถิติแบนเนอร์</strong> <span class="description">(ส่วนนี้เห็นเฉพาะผู้ดูแลเว็บ)</span><div class="mzs-modes">';
			foreach ( $modes as $k => $m ) {
				echo '<button type="submit" name="mode" value="' . esc_attr( $k ) . '" class="mzs-mode' . ( (string) $k === $mode ? ' is-active' : '' ) . '"' . ( (string) $k === $mode ? ' aria-pressed="true"' : '' ) . '><b>' . esc_html( $m[0] ) . '</b><small>' . esc_html( $m[1] ) . '</small></button>';
			}
			echo '</div></div></form>';
		}

		// ตัวกรองช่วงวันที่.
		$today   = new DateTimeImmutable( 'today', wp_timezone() );
		$presets = array(
			'7 วัน'       => array( $today->modify( '-6 days' ), $today ),
			'30 วัน'      => array( $today->modify( '-29 days' ), $today ),
			'90 วัน'      => array( $today->modify( '-89 days' ), $today ),
			'เดือนนี้'     => array( $today->modify( 'first day of this month' ), $today ),
			'เดือนก่อน'    => array( $today->modify( 'first day of last month' ), $today->modify( 'last day of last month' ) ),
		);
		echo '<form class="mzs-filter mzs-noprint" method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		if ( $ad_id ) {
			echo '<input type="hidden" name="ad" value="' . (int) $ad_id . '">';
		}
		echo '<div class="mzs-presets">';
		foreach ( $presets as $label => $r ) {
			$active = $r[0]->format( 'Y-m-d' ) === $from->format( 'Y-m-d' ) && $r[1]->format( 'Y-m-d' ) === $to->format( 'Y-m-d' );
			echo '<a class="button' . ( $active ? ' button-primary' : '' ) . '" href="' . esc_url( add_query_arg( array( 'from' => $r[0]->format( 'Y-m-d' ), 'to' => $r[1]->format( 'Y-m-d' ) ), $base ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</div><label>ตั้งแต่ <input type="date" name="from" value="' . esc_attr( $from->format( 'Y-m-d' ) ) . '"></label>';
		echo '<label>ถึง <input type="date" name="to" value="' . esc_attr( $to->format( 'Y-m-d' ) ) . '"></label>';
		echo '<button class="button">ดู</button></form>';

		$csv = wp_nonce_url( add_query_arg( array( 'action' => 'mzb_stats_csv', 'from' => $from->format( 'Y-m-d' ), 'to' => $to->format( 'Y-m-d' ), 'ad' => $ad_id ), admin_url( 'admin-post.php' ) ), 'mzb_stats_csv' );

		if ( $ad_id ) {
			$info = self::ad_info( $ad_id, $current[ $ad_id ] ?? 0 );
			echo '<p class="mzs-noprint"><a href="' . esc_url( add_query_arg( array( 'from' => $from->format( 'Y-m-d' ), 'to' => $to->format( 'Y-m-d' ) ), admin_url( 'admin.php?page=' . self::SLUG ) ) ) . '">← แบนเนอร์ทั้งหมด</a></p>';
			echo '<div class="mzs-adhead">';
			if ( $info['thumb'] ) {
				echo '<img src="' . esc_url( $info['thumb'] ) . '" alt="">';
			}
			echo '<div><h2>' . esc_html( $info['position'] ) . '</h2><p>' . esc_html( $info['title'] ) . ' · #' . (int) $ad_id . '</p>';
			echo '<p class="mzs-range">' . esc_html( $fmt( $from ) . ' – ' . $fmt( $to ) ) . ' (' . (int) $nd . ' วัน)</p></div></div>';
		} else {
			echo '<p class="mzs-range">ทุกแบนเนอร์ · ' . esc_html( $fmt( $from ) . ' – ' . $fmt( $to ) ) . ' (' . (int) $nd . ' วัน)</p>';
		}

		// ตัวเลขสรุป.
		echo '<div class="mzs-tiles">';
		echo '<div class="mzs-tile"><span>ยอดเห็น</span><b>' . number_format_i18n( $tv ) . '</b><small>เฉลี่ย ' . number_format_i18n( $nd ? $tv / $nd : 0 ) . ' / วัน</small></div>';
		echo '<div class="mzs-tile"><span>ยอดคลิก</span><b>' . number_format_i18n( $tc ) . '</b><small>เฉลี่ย ' . number_format_i18n( $nd ? $tc / $nd : 0, 1 ) . ' / วัน</small></div>';
		echo '<div class="mzs-tile"><span>อัตราคลิก (CTR)</span><b>' . esc_html( self::ctr( $tv, $tc ) ) . '</b><small>คลิก ÷ ยอดเห็น</small></div>';
		echo '</div>';

		echo '<div class="mzs-charts">';
		self::chart( 'ยอดเห็นรายวัน', $by_day, 0, '#2563eb' );
		self::chart( 'ยอดคลิกรายวัน', $by_day, 1, '#0d9488' );
		echo '</div>';

		echo '<div class="mzs-actions mzs-noprint"><a class="button" href="' . esc_url( $csv ) . '">⬇ Export CSV (Excel)</a> <button type="button" class="button" onclick="window.print()">🖨 พิมพ์ / บันทึกเป็น PDF</button></div>';

		if ( ! $ad_id ) {
			// ตารางแต่ละแบนเนอร์: แบนเนอร์ที่แสดงอยู่ + แบนเนอร์เก่าที่มียอดในช่วงนี้.
			$list = $current;
			foreach ( array_keys( $by_ad ) as $id ) {
				if ( ! isset( $list[ $id ] ) ) {
					$list[ $id ] = 0;
				}
			}
			echo '<h2 class="mzs-h2">แยกตามแบนเนอร์</h2><table class="widefat striped mzs-table"><thead><tr><th>แบนเนอร์</th><th>ตำแหน่ง</th><th class="num">ยอดเห็น</th><th class="num">ยอดคลิก</th><th class="num">CTR</th><th class="mzs-noprint"></th></tr></thead><tbody>';
			if ( ! $list ) {
				echo '<tr><td colspan="6">ยังไม่มีแบนเนอร์</td></tr>';
			}
			foreach ( $list as $id => $gid ) {
				$info = self::ad_info( $id, $gid );
				list( $v, $c ) = $by_ad[ $id ] ?? array( 0, 0 );
				$link = add_query_arg( array( 'ad' => $id, 'from' => $from->format( 'Y-m-d' ), 'to' => $to->format( 'Y-m-d' ) ), admin_url( 'admin.php?page=' . self::SLUG ) );
				echo '<tr' . ( $gid ? '' : ' class="is-old"' ) . '><td><div class="mzs-ad">' . ( $info['thumb'] ? '<img src="' . esc_url( $info['thumb'] ) . '" alt="">' : '' ) . '<span>' . esc_html( $info['title'] ) . '<small>#' . (int) $id . ( $info['url'] ? '' : ' · ไม่มีลิงก์ (กดไม่ได้)' ) . '</small></span></div></td>';
				echo '<td>' . esc_html( $info['position'] ) . '</td><td class="num">' . number_format_i18n( $v ) . '</td><td class="num">' . ( $info['url'] || $c ? number_format_i18n( $c ) : '—' ) . '</td><td class="num">' . esc_html( $info['url'] || $c ? self::ctr( $v, $c ) : '—' ) . '</td>';
				echo '<td class="mzs-noprint"><a href="' . esc_url( $link ) . '">ดูรายละเอียด</a></td></tr>';
			}
			echo '</tbody></table>';
		}

		// ตารางรายวัน (ใช้แทนการอ่านกราฟ).
		echo '<details class="mzs-days"' . ( $ad_id ? ' open' : '' ) . '><summary>ตารางรายวัน</summary><table class="widefat striped mzs-table"><thead><tr><th>วันที่</th><th class="num">ยอดเห็น</th><th class="num">ยอดคลิก</th><th class="num">CTR</th></tr></thead><tbody>';
		foreach ( array_reverse( $by_day, true ) as $day => $vc ) {
			echo '<tr><td>' . esc_html( wp_date( 'D j M Y', strtotime( $day . ' 12:00:00' ) ) ) . '</td><td class="num">' . number_format_i18n( $vc[0] ) . '</td><td class="num">' . number_format_i18n( $vc[1] ) . '</td><td class="num">' . esc_html( self::ctr( $vc[0], $vc[1] ) ) . '</td></tr>';
		}
		echo '</tbody></table></details>';

		echo '<p class="mzs-note">วิธีนับ: <b>ยอดเห็น</b> = แบนเนอร์ขึ้นบนจอของผู้ชมอย่างน้อยครึ่งหนึ่ง นับ 1 ครั้งต่อแบนเนอร์ต่อการเปิดหน้า (สไลด์ที่ยังเลื่อนมาไม่ถึง หรือแบนเนอร์ท้ายหน้าที่คนเลื่อนไปไม่ถึง จะไม่นับ) · <b>ยอดคลิก</b> = กดแบนเนอร์ · ไม่นับทีมงานที่ล็อกอินอยู่และบอท · วันตัดตามเวลาไทย · โดยทั่วไปแบนเนอร์บนเว็บมี CTR ราว 0.1–0.5%</p>';
		echo '</div>';
		self::script();
	}

	/** กราฟแท่งรายวัน (SVG ในหน้า ไม่ใช้ไลบรารีภายนอก) ชี้ที่แท่งเพื่อดูตัวเลข. */
	private static function chart( $title, $by_day, $idx, $color ) {
		$vals = array();
		foreach ( $by_day as $d => $vc ) {
			$vals[ $d ] = (int) $vc[ $idx ];
		}
		$n    = max( 1, count( $vals ) );
		$max  = max( 1, max( $vals ?: array( 0 ) ) );
		$step = pow( 10, floor( log10( $max ) ) );
		foreach ( array( 1, 2, 2.5, 5, 10 ) as $m ) {
			if ( $max <= $m * $step * 4 ) {
				$tick = $m * $step;
				break;
			}
		}
		$tick = max( 1, $tick ?? $step * 10 );
		$top  = $tick * ceil( $max / $tick );
		$w    = 760;
		$h    = 170;
		$l    = 44;
		$b    = 22;
		$pw   = $w - $l - 6;
		$ph   = $h - $b - 8;
		$bw   = $pw / $n;
		$gap  = $bw > 6 ? 2 : ( $bw > 3 ? 1 : 0 );

		echo '<figure class="mzs-chart"><figcaption>' . esc_html( $title ) . '</figcaption>';
		echo '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . esc_attr( $title ) . '">';
		for ( $y = 0; $y <= $top; $y += $tick ) {
			$py = 8 + $ph - ( $y / $top ) * $ph;
			echo '<line x1="' . $l . '" x2="' . ( $w - 6 ) . '" y1="' . round( $py, 1 ) . '" y2="' . round( $py, 1 ) . '" class="g' . ( 0 === $y ? ' z' : '' ) . '"/>';
			echo '<text x="' . ( $l - 6 ) . '" y="' . round( $py + 4, 1 ) . '" text-anchor="end">' . esc_html( number_format_i18n( $y ) ) . '</text>';
		}
		$i    = 0;
		$keys = array_keys( $vals );
		foreach ( $vals as $d => $v ) {
			$x  = $l + $i * $bw;
			$bh = $v > 0 ? max( 2, ( $v / $top ) * $ph ) : 0;
			$tip = wp_date( 'D j M', strtotime( $d . ' 12:00:00' ) ) . ' · ' . number_format_i18n( $v );
			echo '<g class="b" data-tip="' . esc_attr( $tip ) . '"><rect class="hit" x="' . round( $x, 2 ) . '" y="8" width="' . round( $bw, 2 ) . '" height="' . $ph . '"/>';
			if ( $bh ) {
				echo '<rect x="' . round( $x + $gap / 2, 2 ) . '" y="' . round( 8 + $ph - $bh, 2 ) . '" width="' . round( max( 1, $bw - $gap ), 2 ) . '" height="' . round( $bh, 2 ) . '" rx="' . ( $bw > 8 ? 2 : 0 ) . '" fill="' . esc_attr( $color ) . '"/>';
			}
			echo '</g>';
			++$i;
		}
		// ป้ายวันที่: ต้น กลาง ท้าย.
		$marks = array_unique( array( 0, (int) floor( ( $n - 1 ) / 2 ), $n - 1 ) );
		foreach ( $marks as $mi ) {
			$x      = $l + ( $mi + 0.5 ) * $bw;
			$anchor = 0 === $mi && $n > 1 ? 'start' : ( $mi === $n - 1 && $n > 1 ? 'end' : 'middle' );
			if ( 'start' === $anchor ) {
				$x = $l;
			} elseif ( 'end' === $anchor ) {
				$x = $w - 6;
			}
			echo '<text x="' . round( $x, 1 ) . '" y="' . ( $h - 5 ) . '" text-anchor="' . $anchor . '">' . esc_html( wp_date( 'j M', strtotime( $keys[ $mi ] . ' 12:00:00' ) ) ) . '</text>';
		}
		echo '</svg></figure>';
	}

	public static function csv() {
		if ( ! current_user_can( self::view_cap() ) || ! check_admin_referer( 'mzb_stats_csv' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		list( $from, $to ) = self::range();
		$ad_id   = isset( $_GET['ad'] ) ? absint( $_GET['ad'] ) : 0;
		$current = self::current_ads();
		list( , , $rows ) = self::query( $from, $to, $ad_id );
		usort(
			$rows,
			function ( $a, $b ) {
				return strcmp( $a->day, $b->day ) ?: ( (int) $a->ad_id - (int) $b->ad_id );
			}
		);
		$name = 'banner-stats-' . $from->format( 'Ymd' ) . '-' . $to->format( 'Ymd' ) . ( $ad_id ? '-ad' . $ad_id : '' ) . '.csv';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // ให้ Excel อ่านภาษาไทยถูก.
		fputcsv( $out, array( 'วันที่', 'รหัสแบนเนอร์', 'ชื่อแบนเนอร์', 'ตำแหน่ง', 'ยอดเห็น', 'ยอดคลิก', 'CTR (%)' ) );
		$cache = array();
		foreach ( $rows as $r ) {
			$id = (int) $r->ad_id;
			if ( ! isset( $cache[ $id ] ) ) {
				$cache[ $id ] = self::ad_info( $id, $current[ $id ] ?? 0 );
			}
			$v = (int) $r->views;
			$c = (int) $r->clicks;
			fputcsv( $out, array( $r->day, $id, $cache[ $id ]['title'], $cache[ $id ]['position'], $v, $c, $v ? round( $c * 100 / $v, 2 ) : '' ) );
		}
		fclose( $out );
		exit;
	}

	/* ---------------------------------------------------------------- CSS / JS */

	private static function styles() {
		?>
<style>
.mzs{max-width:1100px}
.mzs-h1{display:flex;align-items:center;gap:8px;font-size:26px!important}
.mzs-h1 .dashicons{font-size:30px;width:30px;height:30px;color:#c8102e}
.mzs-switch{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;background:#fff;border:1px solid #dcdcde;border-left:4px solid #8c8f94;border-radius:10px;padding:12px 16px;margin:14px 0}
.mzs-switch.is-1{border-left-color:#1e7e34}.mzs-switch.is-hidden{border-left-color:#2563eb}
.mzs-switch>div{flex:1}
.mzs-modes{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:8px}
.mzs-mode{display:flex;flex-direction:column;gap:2px;text-align:left;background:#f6f7f7;border:1px solid #dcdcde;border-radius:8px;padding:8px 12px;cursor:pointer;font:inherit}
.mzs-mode:hover{border-color:#8c8f94}
.mzs-mode small{color:#646970;font-size:12px}
.mzs-mode.is-active{background:#f0f6fc;border-color:#2271b1;box-shadow:0 0 0 1px #2271b1}
.mzs-mode.is-active b:before{content:"● ";color:#2271b1}
.mzs-filter{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:16px 0 8px}
.mzs-presets{display:flex;gap:6px;flex-wrap:wrap}
.mzs-range{color:#50575e;margin:6px 0 12px}
.mzs-tiles{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin:8px 0 16px}
.mzs-tile{background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:14px 16px;display:flex;flex-direction:column;gap:2px}
.mzs-tile span{color:#50575e;font-size:13px}.mzs-tile b{font-size:30px;line-height:1.2;color:#1d2327}.mzs-tile small{color:#646970}
.mzs-charts{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.mzs-chart{margin:0;background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:12px 14px 6px;position:relative}
.mzs-chart figcaption{font-weight:600;margin-bottom:4px}
.mzs-chart svg{width:100%;height:auto;display:block;overflow:visible}
.mzs-chart text{font-size:11px;fill:#646970}
.mzs-chart .g{stroke:#f0f0f1;stroke-width:1}.mzs-chart .g.z{stroke:#c3c4c7}
.mzs-chart .hit{fill:transparent}.mzs-chart .b:hover .hit{fill:rgba(0,0,0,.04)}
.mzs-tip{position:absolute;pointer-events:none;background:#1d2327;color:#fff;font-size:12px;padding:4px 8px;border-radius:6px;white-space:nowrap;transform:translate(-50%,-110%);display:none;z-index:5}
.mzs-actions{margin:14px 0;display:flex;gap:8px;flex-wrap:wrap}
.mzs-h2{margin-top:22px}
.mzs-table .num{text-align:right;white-space:nowrap}
.mzs-table tr.is-old td{color:#8c8f94}
.mzs-ad{display:flex;gap:10px;align-items:center}
.mzs-ad img{width:96px;height:40px;object-fit:cover;border-radius:4px;background:#111}
.mzs-ad small{display:block;color:#8c8f94}
.mzs-adhead{display:flex;gap:16px;align-items:center;background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:12px 16px;margin-bottom:10px}
.mzs-adhead img{width:240px;max-height:90px;object-fit:contain;background:#111;border-radius:6px}
.mzs-adhead h2{margin:0 0 4px}.mzs-adhead p{margin:0 0 2px}
.mzs-days{margin:16px 0}.mzs-days summary{cursor:pointer;font-weight:600;margin-bottom:8px}
.mzs-note{color:#646970;font-size:12px;line-height:1.8;margin-top:16px}
@media (max-width:782px){
 .mzs-tiles{grid-template-columns:1fr}
 .mzs-charts{grid-template-columns:1fr}
 .mzs-modes{grid-template-columns:1fr}
 .mzs-adhead{flex-direction:column;align-items:flex-start}
 .mzs-adhead img{width:100%}
 .mzs-table th:nth-child(2),.mzs-table td:nth-child(2){display:none}
}
@media print{
 #adminmenumain,#wpadminbar,#wpfooter,.mzs-noprint,.notice,.update-nag{display:none!important}
 #wpcontent,#wpbody-content{margin:0!important;padding:0!important}
 .mzs-days{display:block}.mzs-days>*{display:revert}
 .mzs-chart,.mzs-tile{break-inside:avoid}
}
</style>
		<?php
	}

	private static function script() {
		?>
<script>
(function(){
	document.querySelectorAll('.mzs-chart').forEach(function(f){
		var tip=document.createElement('div');tip.className='mzs-tip';f.appendChild(tip);
		f.querySelectorAll('.b').forEach(function(g){
			g.addEventListener('mouseenter',function(){var r=g.querySelector('.hit').getBoundingClientRect(),fr=f.getBoundingClientRect();
				tip.textContent=g.getAttribute('data-tip');tip.style.left=(r.left-fr.left+r.width/2)+'px';tip.style.top=(r.top-fr.top+20)+'px';tip.style.display='block';});
			g.addEventListener('mouseleave',function(){tip.style.display='none';});
		});
	});
})();
</script>
		<?php
	}
}

MZ_Banner_Stats::init();
