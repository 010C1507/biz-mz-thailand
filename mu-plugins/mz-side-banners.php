<?php
/**
 * Plugin Name: MZ แบนเนอร์ลอยข้างจอ (ซ้าย/ขวา)
 * Description: แบนเนอร์ลอยที่ขอบซ้ายและขวาของหน้าเว็บ (ช่องว่างข้างเนื้อหา) ผู้ชมกดปิดได้ และระบบจำการปิดไว้ตามเวลาที่ตั้ง จัดการรูป/ลิงก์/วันหมดอายุได้ที่เมนู แบนเนอร์ > แบนเนอร์ลอยข้างจอ เปิด/ปิดได้ใน Package Control
 * Version: 1.1.0
 *
 * วางไว้ใน wp-content/mu-plugins/ (ทำงานอัตโนมัติ)
 * ค่าทั้งหมดเก็บใน option mz_side_banners (ไม่ใช้ Advanced Ads)
 * ค่าเริ่มต้น = ปิด หน้าเว็บจึงไม่เปลี่ยนจนกว่าจะใส่รูปและเปิดใช้
 * แสดงเฉพาะเมื่อจอกว้างพอให้มีที่ว่างข้างเนื้อหา (ประมาณ 1440 px ขึ้นไป) จอเล็กกว่านั้นและมือถือจะไม่แสดง จึงไม่บังเนื้อหา
 * การกดปิดจำไว้ในเบราว์เซอร์ของผู้ชม (localStorage หรือ sessionStorage) ไม่ใช้คุกกี้ ไม่ส่งข้อมูลไปที่ใด
 * สถิติ: ถ้าเปิด สถิติแบนเนอร์ (mz-banner-stats.php 1.3.0+) จะนับยอดเห็น/คลิกด้วย แยกตามรูป
 *   รหัสในตารางสถิติ = 9000000000 + id รูป (ซ้าย) / 9100000000 + id รูป (ขวา) ไม่ชนกับ id ของ Advanced Ads
 * ถอนการติดตั้ง: ลบไฟล์นี้ แบนเนอร์ลอยหายไป แล้วลบ option mz_side_banners ได้ถ้าต้องการ
 */

defined( 'ABSPATH' ) || exit;

final class MZ_Side_Banners {

	const VERSION = '1.1.0';
	const OPT     = 'mz_side_banners';
	const SLUG    = 'mz-side-banners';
	const PARENT  = 'mz-banners'; // เมนู "แบนเนอร์" ของ mz-banners.php.

	/** ฐานของรหัสในตารางสถิติ: รหัส = ฐาน + id รูป (เปลี่ยนรูป = นับแยกเป็นอีกแบนเนอร์). */
	const STAT_BASE = array(
		'left'  => 9000000000,
		'right' => 9100000000,
	);
	const STAT_SPAN = 100000000;

	/** โหมดการแสดง (ใช้ร่วมกับ Package Control). */
	public static function modes() {
		return array(
			'all'  => array( 'ทุกหน้า', 'แสดงทุกหน้าของเว็บ' ),
			'home' => array( 'เฉพาะหน้าแรก', 'แสดงแค่หน้าแรก' ),
			'off'  => array( 'ปิด', 'ไม่แสดง รูปและลิงก์ยังเก็บไว้' ),
		);
	}

	/** ซ่อนนานเท่าไรหลังผู้ชมกดปิด (ชั่วโมง => ข้อความ). 0 = จนกว่าจะปิดแท็บ/เบราว์เซอร์. */
	public static function hide_choices() {
		return array(
			0   => 'จนกว่าจะปิดแท็บ (เปิดเว็บใหม่จะเห็นอีก)',
			24  => '1 วัน',
			72  => '3 วัน',
			168 => '7 วัน',
			720 => '30 วัน',
		);
	}

	public static function sides() {
		return array(
			'left'  => 'แบนเนอร์ลอยซ้าย',
			'right' => 'แบนเนอร์ลอยขวา',
		);
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_mz_side_banners_save', array( __CLASS__, 'save' ) );
		add_action( 'mz_banners_after_help', array( __CLASS__, 'manager_link' ), 20 );
		add_action( 'wp_footer', array( __CLASS__, 'render_front' ), 30 );
		add_filter( 'mzb_valid_ids', array( __CLASS__, 'stats_valid_ids' ), 10, 2 );
		add_filter( 'mzb_extra_ads', array( __CLASS__, 'stats_extra_ads' ) );
		add_filter( 'mzb_ad_info', array( __CLASS__, 'stats_ad_info' ), 10, 3 );
	}

	/* ------------------------------------------------------------ สถิติ (mz-banner-stats.php) */

	/** นับสถิติอยู่ไหม. */
	public static function stats_on() {
		return class_exists( 'MZ_Banner_Stats' ) && is_callable( array( 'MZ_Banner_Stats', 'tracking' ) ) && MZ_Banner_Stats::tracking();
	}

	public static function stat_id( $side, $image_id ) {
		return isset( self::STAT_BASE[ $side ] ) && $image_id ? self::STAT_BASE[ $side ] + (int) $image_id : 0;
	}

	/** แยกรหัสสถิติกลับเป็น [ด้าน, id รูป] หรือ null ถ้าไม่ใช่ของแบนเนอร์ลอย. */
	public static function parse_stat_id( $id ) {
		$id = (int) $id;
		foreach ( self::STAT_BASE as $side => $base ) {
			if ( $id > $base && $id < $base + self::STAT_SPAN ) {
				return array( $side, $id - $base );
			}
		}
		return null;
	}

	/** ให้ระบบสถิติรับรหัสของแบนเนอร์ลอย (รูปต้องมีอยู่จริงในคลังสื่อ). */
	public static function stats_valid_ids( $valid, $ids ) {
		foreach ( (array) $ids as $id ) {
			$p = self::parse_stat_id( $id );
			if ( $p && wp_attachment_is_image( $p[1] ) ) {
				$valid[] = (int) $id;
			}
		}
		return $valid;
	}

	/** แบนเนอร์ลอยที่ตั้งไว้ตอนนี้ แสดงในตารางของหน้าสถิติแม้ยังไม่มียอด. */
	public static function stats_extra_ads( $ads ) {
		if ( 'off' === self::mode() ) {
			return $ads;
		}
		$s = self::settings();
		foreach ( array_keys( self::sides() ) as $side ) {
			if ( self::side_active( $s[ $side ] ) ) {
				$ads[ self::stat_id( $side, $s[ $side ]['image_id'] ) ] = -1;
			}
		}
		return $ads;
	}

	/** ชื่อ ตำแหน่ง รูป ลิงก์ ของแบนเนอร์ลอยในหน้าสถิติและ CSV. */
	public static function stats_ad_info( $info, $id, $gid ) {
		$p = self::parse_stat_id( $id );
		if ( ! $p ) {
			return $info;
		}
		list( $side, $image_id ) = $p;
		$b    = self::settings()[ $side ];
		$same = (int) $b['image_id'] === $image_id;
		$live = $same && 'off' !== self::mode() && self::side_active( $b );
		$name = get_the_title( $image_id );
		return array(
			'title'    => self::sides()[ $side ] . ( $name ? ' – ' . $name : '' ),
			'position' => $live ? self::sides()[ $side ] . ' (ข้างจอ)' : 'ไม่ได้แสดงแล้ว',
			'thumb'    => (string) wp_get_attachment_image_url( $image_id, 'medium' ),
			'url'      => $same ? (string) $b['url'] : '-',
			'status'   => $live ? 'publish' : 'draft',
		);
	}


	/* ------------------------------------------------------------ ค่า */

	private static function side_defaults() {
		return array(
			'image_id' => 0,
			'url'      => '',
			'new_tab'  => 1,
			'expiry'   => 0,
			'alt'      => '',
		);
	}

	public static function defaults() {
		return array(
			'mode'       => 'off',
			'hide_hours' => 24,
			'rev'        => 1,
			'left'       => self::side_defaults(),
			'right'      => self::side_defaults(),
		);
	}

	public static function settings() {
		$s = get_option( self::OPT, array() );
		$s = is_array( $s ) ? $s : array();
		$d = self::defaults();
		$s = array_merge( $d, $s );
		foreach ( array_keys( self::sides() ) as $side ) {
			$s[ $side ] = array_merge( self::side_defaults(), is_array( $s[ $side ] ) ? $s[ $side ] : array() );
		}
		return $s;
	}

	public static function mode() {
		$m = (string) self::settings()['mode'];
		return isset( self::modes()[ $m ] ) ? $m : 'off';
	}

	/** ใช้โดย Package Control และหน้าตั้งค่านี้. */
	public static function set_mode( $mode ) {
		if ( ! isset( self::modes()[ $mode ] ) ) {
			return false;
		}
		$s         = self::settings();
		$s['mode'] = $mode;
		update_option( self::OPT, $s, true );
		do_action( 'litespeed_purge_all' ); // หน้าที่แคชไว้ต้องสร้างใหม่ให้มี/ไม่มีแบนเนอร์.
		return true;
	}

	/** สิทธิ์จัดการ: ใช้สิทธิ์เดียวกับหน้าจัดการแบนเนอร์ (ผู้ดูแล บรรณาธิการ และผู้ใช้ mz-thailand). */
	public static function cap() {
		return class_exists( 'MZ_Banner_Manager' ) ? MZ_Banner_Manager::CAP : 'edit_others_posts';
	}

	/** ด้านนี้พร้อมแสดงไหม: มีรูปและยังไม่หมดอายุ. */
	private static function side_active( $b ) {
		if ( empty( $b['image_id'] ) || ! wp_attachment_is_image( (int) $b['image_id'] ) ) {
			return false;
		}
		return empty( $b['expiry'] ) || (int) $b['expiry'] > time();
	}

	/** สรุปสั้น ๆ สำหรับการ์ดใน Package Control. */
	public static function summary() {
		$s     = self::settings();
		$parts = array();
		foreach ( self::sides() as $side => $label ) {
			$b = $s[ $side ];
			if ( empty( $b['image_id'] ) ) {
				$state = 'ยังไม่มีรูป';
			} elseif ( ! self::side_active( $b ) ) {
				$state = 'หมดอายุ';
			} else {
				$state = 'มีรูป';
			}
			$parts[] = ( 'left' === $side ? 'ซ้าย: ' : 'ขวา: ' ) . $state;
		}
		$hours = (int) $s['hide_hours'];
		$parts[] = 'กดปิดแล้วซ่อน ' . ( isset( self::hide_choices()[ $hours ] ) ? self::hide_choices()[ $hours ] : $hours . ' ชม.' );
		return implode( ' · ', $parts );
	}

	/* ------------------------------------------------------------ หน้าเว็บ */

	public static function render_front() {
		if ( is_admin() || is_feed() || is_embed() ) {
			return;
		}
		$mode = self::mode();
		if ( 'off' === $mode || ( 'home' === $mode && ! ( is_front_page() || is_home() ) ) ) {
			return;
		}
		$s     = self::settings();
		$items = '';
		$track = self::stats_on();
		foreach ( array_keys( self::sides() ) as $side ) {
			$b = $s[ $side ];
			if ( ! self::side_active( $b ) ) {
				continue;
			}
			$img = wp_get_attachment_image_src( (int) $b['image_id'], 'full' );
			if ( ! $img ) {
				continue;
			}
			list( $src, $w, $h ) = $img;
			$w   = max( 1, (int) $w );
			$h   = max( 1, (int) $h );
			$alt = '' !== $b['alt'] ? $b['alt'] : 'แบนเนอร์โฆษณา';
			// key เปลี่ยนเมื่อเปลี่ยนรูป/ลิงก์ หรือกด "ให้คนที่เคยปิดเห็นอีกครั้ง" ผู้ชมที่เคยปิดจะเห็นแบนเนอร์ใหม่.
			$key   = $side . '-' . substr( md5( $b['image_id'] . '|' . $b['url'] . '|' . (int) $s['rev'] ), 0, 10 );
			$image = '<img src="' . esc_url( $src ) . '" width="' . $w . '" height="' . $h . '" alt="' . esc_attr( $alt ) . '" decoding="async">';
			if ( $b['url'] ) {
				$image = '<a href="' . esc_url( $b['url'] ) . '"' . ( $b['new_tab'] ? ' target="_blank"' : '' ) . ' rel="sponsored noopener">' . $image . '</a>';
			}
			$stat   = $track ? ' data-mzb="' . self::stat_id( $side, (int) $b['image_id'] ) . '"' : '';
			$items .= '<aside class="mzsb mzsb--' . esc_attr( $side ) . '"' . $stat . ' data-key="' . esc_attr( $key ) . '" data-w="' . $w . '" data-h="' . $h . '" data-exp="' . (int) $b['expiry'] . '" aria-label="' . esc_attr( self::sides()[ $side ] ) . '" hidden>'
				. $image
				. '<button type="button" class="mzsb-x" aria-label="ปิดแบนเนอร์" title="ปิดแบนเนอร์"><svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"/></svg></button>'
				. '</aside>';
		}
		if ( '' === $items ) {
			return;
		}
		echo "\n<!-- MZ side banners " . esc_html( self::VERSION ) . " -->\n";
		self::front_css();
		echo '<div class="mzsb-wrap" data-hide="' . (int) $s['hide_hours'] . '">' . $items . '</div>'; // phpcs:ignore -- escaped above.
		self::front_js();
	}

	private static function front_css() {
		?>
<style id="mzsb-css">
.mzsb[hidden]{display:none!important}
.mzsb{position:fixed;top:0;z-index:990;width:160px;margin:0;padding:0;border-radius:12px;background:var(--mz-surface,#fff);
	box-shadow:var(--mz-shadow,0 1px 2px rgba(15,23,42,.06),0 8px 24px -8px rgba(15,23,42,.18));outline:1px solid var(--mz-border,rgba(15,23,42,.08));
	opacity:0;transition:opacity .35s ease,transform .35s ease}
.mzsb--left{transform:translateX(-12px)}.mzsb--right{transform:translateX(12px)}
.mzsb.is-in{opacity:1;transform:none}
.mzsb a,.mzsb img{display:block}
.mzsb img{width:100%;height:auto;border-radius:12px}
.mzsb .mzsb-x{position:absolute;top:-10px;right:-10px;width:28px;height:28px;min-width:0;padding:0!important;margin:0;border:1px solid var(--mz-border,rgba(15,23,42,.12))!important;border-radius:50%!important;
	display:flex;align-items:center;justify-content:center;cursor:pointer;line-height:1;
	background:var(--mz-surface,#fff)!important;color:var(--mz-text,#1f2430)!important;box-shadow:0 2px 8px rgba(15,23,42,.25);transition:background .2s,color .2s,transform .2s}
.mzsb--left .mzsb-x{right:auto;left:-10px}
.mzsb .mzsb-x:hover{background:var(--mz-accent,#e11d48)!important;color:#fff!important;border-color:transparent!important;transform:scale(1.08)}
.mzsb .mzsb-x:focus-visible{outline:2px solid var(--mz-accent,#e11d48);outline-offset:2px}
html[data-theme="dark"] .mzsb .mzsb-x{box-shadow:0 2px 10px rgba(0,0,0,.6)}
@media (prefers-reduced-motion:reduce){.mzsb,.mzsb-x{transition:none}}
@media print{.mzsb-wrap{display:none!important}}
</style>
		<?php
	}

	private static function front_js() {
		?>
<script id="mzsb-js">
(function(){
	var wrap=document.querySelector('.mzsb-wrap');if(!wrap)return;
	var hours=+wrap.getAttribute('data-hide')||0,GAP=16,MAXW=200,MINW=100,P='mzsb:';
	var store=(function(){try{var s=hours>0?localStorage:sessionStorage,t='mzsb-t';s.setItem(t,1);s.removeItem(t);return s;}catch(e){return null;}})();
	var ads=[].slice.call(wrap.querySelectorAll('.mzsb')).filter(function(el){
		var exp=+el.getAttribute('data-exp');if(exp&&Date.now()/1000>exp)return false;
		if(!store)return true;
		var t=+store.getItem(P+el.getAttribute('data-key'));
		return !(t&&(hours===0||Date.now()-t<hours*36e5));
	});
	if(!ads.length)return;
	function box(){
		var c=document.querySelector('#cm-content .cm-container')||document.querySelector('#cm-content')||document.querySelector('#page');
		return c?c.getBoundingClientRect():null;
	}
	function place(){
		var r=box(),vw=document.documentElement.clientWidth,vh=window.innerHeight;
		var nav=document.querySelector('#cm-primary-nav')||document.querySelector('#cm-masthead');
		var top0=nav?Math.max(0,nav.getBoundingClientRect().bottom):0;
		var foot=document.querySelector('#cm-footer')||document.querySelector('footer');
		var footTop=foot?foot.getBoundingClientRect().top:vh;
		ads.forEach(function(el){
			if(!r){el.hidden=true;return;}
			var left=el.classList.contains('mzsb--left');
			var room=left?r.left:vw-r.right;
			var ratio=(+el.getAttribute('data-h'))/(+el.getAttribute('data-w'));
			var w=Math.min(+el.getAttribute('data-w'),MAXW,room-GAP*2);
			var maxH=vh-Math.max(top0,0)-GAP*2;
			if(w*ratio>maxH)w=maxH/ratio;
			w=Math.floor(w);
			if(w<MINW){el.hidden=true;el.classList.remove('is-in');return;}
			var h=w*ratio;
			var top=Math.max(top0+GAP,(vh-h)/2);
			if(top+h>footTop-GAP)top=footTop-GAP-h; // ไม่ทับ footer: เลื่อนขึ้นตามเมื่อเลื่อนถึงท้ายหน้า.
			el.style.width=w+'px';el.style.top=Math.round(top)+'px';
			el.style.left=left?Math.round(r.left-GAP-w)+'px':'';
			el.style.right=left?'':Math.round(vw-r.right-GAP-w)+'px';
			if(el.hidden){el.hidden=false;requestAnimationFrame(function(){el.classList.add('is-in');});}
		});
	}
	var tick=0;function sched(){if(!tick){tick=requestAnimationFrame(function(){tick=0;place();});}}
	ads.forEach(function(el){
		el.querySelector('.mzsb-x').addEventListener('click',function(){
			if(store){try{store.setItem(P+el.getAttribute('data-key'),Date.now());}catch(e){}}
			el.classList.remove('is-in');setTimeout(function(){el.hidden=true;},300);
			ads=ads.filter(function(a){return a!==el;});
		});
		var img=el.querySelector('img');if(img&&!img.complete)img.addEventListener('load',sched);
	});
	window.addEventListener('resize',sched);window.addEventListener('scroll',sched,{passive:true});
	if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',place);else place();
	window.addEventListener('load',sched);
})();
</script>
		<?php
	}

	/* ------------------------------------------------------------ หลังบ้าน */

	public static function menu() {
		$cap = self::cap();
		global $admin_page_hooks;
		if ( isset( $admin_page_hooks[ self::PARENT ] ) ) {
			$hook = add_submenu_page( self::PARENT, 'แบนเนอร์ลอยข้างจอ', 'แบนเนอร์ลอยข้างจอ', $cap, self::SLUG, array( __CLASS__, 'render' ) );
		} else {
			$hook = add_menu_page( 'แบนเนอร์ลอยข้างจอ', 'แบนเนอร์ลอย', $cap, self::SLUG, array( __CLASS__, 'render' ), 'dashicons-align-pull-left', 4 );
		}
		if ( $hook ) {
			add_action( 'load-' . $hook, function () {
				add_action( 'admin_enqueue_scripts', 'wp_enqueue_media' );
			} );
		}
	}

	/** ปุ่มลัดในหน้าจัดการแบนเนอร์. */
	public static function manager_link() {
		if ( ! current_user_can( self::cap() ) ) {
			return;
		}
		$on = 'off' !== self::mode();
		echo '<p class="mzsb-link" style="margin:-8px 0 18px"><a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">↔ แบนเนอร์ลอยข้างจอ (ซ้าย/ขวา)</a> '
			. '<span style="color:' . ( $on ? '#1e7e34' : '#646970' ) . ';margin-left:6px">' . esc_html( $on ? 'กำลังแสดง: ' . self::modes()[ self::mode() ][0] : 'ปิดอยู่' ) . '</span></p>';
	}

	public static function save() {
		if ( ! current_user_can( self::cap() ) || ! check_admin_referer( 'mz_side_banners_save' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$in = wp_unslash( $_POST );
		$s  = self::settings();

		$mode = sanitize_key( $in['mode'] ?? '' );
		if ( isset( self::modes()[ $mode ] ) ) {
			$s['mode'] = $mode;
		}
		$hours = (int) ( $in['hide_hours'] ?? 24 );
		if ( isset( self::hide_choices()[ $hours ] ) ) {
			$s['hide_hours'] = $hours;
		}
		if ( ! empty( $in['reshow'] ) ) {
			$s['rev'] = (int) $s['rev'] + 1;
		}

		foreach ( array_keys( self::sides() ) as $side ) {
			$row      = isset( $in[ $side ] ) && is_array( $in[ $side ] ) ? $in[ $side ] : array();
			$image_id = absint( $row['image_id'] ?? 0 );
			if ( $image_id && ! wp_attachment_is_image( $image_id ) ) {
				$image_id = 0;
			}
			$expiry = 0;
			$date   = sanitize_text_field( $row['expiry'] ?? '' );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				try {
					$expiry = ( new DateTime( $date . ' 23:59:59', wp_timezone() ) )->getTimestamp();
				} catch ( Exception $e ) {
					$expiry = 0;
				}
			}
			$s[ $side ] = array(
				'image_id' => $image_id,
				'url'      => esc_url_raw( trim( (string) ( $row['url'] ?? '' ) ) ),
				'new_tab'  => empty( $row['new_tab'] ) ? 0 : 1,
				'expiry'   => $expiry,
				'alt'      => sanitize_text_field( $row['alt'] ?? '' ),
			);
		}

		update_option( self::OPT, $s, true );
		do_action( 'litespeed_purge_all' );
		wp_safe_redirect( add_query_arg( 'mzsb', 'saved', admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	public static function render() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( 'ไม่มีสิทธิ์เข้าหน้านี้' );
		}
		$s = self::settings();
		self::admin_css();
		echo '<div class="wrap mzsb-admin"><h1 class="mzsb-h1"><span class="dashicons dashicons-align-pull-left"></span> แบนเนอร์ลอยข้างจอ (ซ้าย/ขวา)</h1>';
		if ( isset( $_GET['mzsb'] ) && 'saved' === $_GET['mzsb'] ) {
			echo '<div class="notice notice-success is-dismissible"><p><strong>บันทึกแล้ว</strong> หน้าเว็บอัปเดตเรียบร้อย <a href="' . esc_url( home_url( '/' ) ) . '" target="_blank">เปิดดูหน้าเว็บ ↗</a></p></div>';
		}
		echo '<div class="mzsb-help"><strong>แสดงอย่างไร:</strong> แบนเนอร์ลอยอยู่ในที่ว่างข้างเนื้อหา ซ้ายและขวา เลื่อนหน้าแล้วยังอยู่กลางจอ ผู้ชมกดปุ่ม <b>×</b> เพื่อปิดได้ และจะไม่เห็นอีกตามเวลาที่ตั้งด้านล่าง '
			. 'แสดงเฉพาะจอคอมที่กว้างพอ (ประมาณ 1440 px ขึ้นไป) <b>มือถือ แท็บเล็ต และจอโน้ตบุ๊กเล็กจะไม่แสดง</b> เพื่อไม่ให้บังเนื้อหา<br>'
			. '<strong>ขนาดรูปที่แนะนำ:</strong> 160 × 600 px (แนวตั้ง) ระบบย่อรูปให้พอดีช่องว่างเอง กว้างสุด 200 px</div>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mzsb-form">';
		echo '<input type="hidden" name="action" value="mz_side_banners_save">';
		wp_nonce_field( 'mz_side_banners_save' );

		echo '<section class="mzsb-card"><h2>การแสดงผล</h2><div class="mzsb-modes">';
		foreach ( self::modes() as $k => $m ) {
			echo '<label class="mzsb-mode"><input type="radio" name="mode" value="' . esc_attr( $k ) . '"' . checked( self::mode(), $k, false ) . '><span><b>' . esc_html( $m[0] ) . '</b><small>' . esc_html( $m[1] ) . '</small></span></label>';
		}
		echo '</div>';
		echo '<label class="mzsb-field">เมื่อผู้ชมกดปิด ซ่อนไว้นาน <select name="hide_hours">';
		foreach ( self::hide_choices() as $h => $label ) {
			echo '<option value="' . (int) $h . '"' . selected( (int) $s['hide_hours'], $h, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<label class="mzsb-check"><input type="checkbox" name="reshow" value="1"> ให้คนที่เคยกดปิดเห็นอีกครั้ง (เช่น เริ่มแคมเปญใหม่) <small>เปลี่ยนรูปหรือลิงก์ก็จะแสดงใหม่ให้ทุกคนเองอยู่แล้ว</small></label>';
		if ( class_exists( 'MZ_Control_Panel' ) && current_user_can( 'manage_options' ) ) {
			echo '<p class="description">เปิด/ปิดแบบเร็วได้ที่ <a href="' . esc_url( admin_url( 'admin.php?page=mz-control#mzc-side_banners' ) ) . '">Package Control</a> ด้วย</p>';
		}
		echo '</section>';

		echo '<div class="mzsb-sides">';
		foreach ( self::sides() as $side => $label ) {
			$b     = $s[ $side ];
			$thumb = $b['image_id'] ? wp_get_attachment_image_url( (int) $b['image_id'], 'medium_large' ) : '';
			$date  = $b['expiry'] ? wp_date( 'Y-m-d', (int) $b['expiry'] ) : '';
			$n     = esc_attr( $side );
			if ( ! $b['image_id'] ) {
				$badge = '<span class="mzsb-badge is-new">ยังไม่มีรูป</span>';
			} elseif ( ! self::side_active( $b ) ) {
				$badge = '<span class="mzsb-badge is-off">หมดอายุแล้ว (ไม่แสดง)</span>';
			} elseif ( 'off' === self::mode() ) {
				$badge = '<span class="mzsb-badge is-off">พร้อม แต่ปิดการแสดงอยู่</span>';
			} elseif ( $b['expiry'] ) {
				$badge = '<span class="mzsb-badge is-warn">กำลังแสดง · เหลืออีก ' . (int) ceil( ( $b['expiry'] - time() ) / DAY_IN_SECONDS ) . ' วัน</span>';
			} else {
				$badge = '<span class="mzsb-badge is-on">กำลังแสดง</span>';
			}
			$sid = self::stat_id( $side, (int) $b['image_id'] );
			if ( $sid && class_exists( 'MZ_Banner_Stats' ) && is_callable( array( 'MZ_Banner_Stats', 'totals' ) ) ) {
				$tot = MZ_Banner_Stats::totals( array( $sid ) );
				if ( is_array( $tot ) ) {
					list( $v, $c ) = $tot[ $sid ];
					$badge .= ' <a class="mzsb-badge is-info" style="text-decoration:none" href="' . esc_url( MZ_Banner_Stats::detail_url( $sid ) ) . '" title="ยอด 30 วันล่าสุดของรูปนี้ กดเพื่อดูรายละเอียด">📊 เห็น ' . number_format_i18n( $v ) . ' · คลิก ' . number_format_i18n( $c ) . '</a>';
				}
			}
			echo '<section class="mzsb-card mzsb-side" data-side="' . $n . '"><div class="mzsb-side__head"><h2>' . ( 'left' === $side ? '◧ ' : '◨ ' ) . esc_html( $label ) . '</h2><div class="mzsb-badges">' . $badge . '</div></div>'; // phpcs:ignore

			echo '<input type="hidden" class="mzsb-img-id" name="' . $n . '[image_id]" value="' . (int) $b['image_id'] . '">'; // phpcs:ignore
			echo '<div class="mzsb-body"><div class="mzsb-thumb' . ( $thumb ? '' : ' is-empty' ) . '">' . ( $thumb ? '<img src="' . esc_url( $thumb ) . '" alt="">' : '<span>ยังไม่มีรูป<br>160 × 600</span>' ) . '</div>';
			echo '<div class="mzsb-fields">';
			echo '<div class="mzsb-btns"><button type="button" class="button mzsb-pick">🖼️ ' . ( $thumb ? 'เปลี่ยนรูป' : 'เลือกรูป' ) . '</button> <button type="button" class="button-link mzsb-remove"' . ( $thumb ? '' : ' hidden' ) . '>เอารูปออก</button></div>';
			echo '<label>ลิงก์เมื่อกดแบนเนอร์<input type="url" name="' . $n . '[url]" value="' . esc_attr( $b['url'] ) . '" placeholder="https://..."></label>'; // phpcs:ignore
			echo '<label class="mzsb-check"><input type="checkbox" name="' . $n . '[new_tab]" value="1"' . checked( ! empty( $b['new_tab'] ), true, false ) . '> เปิดลิงก์ในแท็บใหม่</label>'; // phpcs:ignore
			echo '<label>ข้อความแทนรูป <small>(สำหรับผู้พิการทางสายตา/SEO เช่น ชื่อสินค้า)</small><input type="text" name="' . $n . '[alt]" value="' . esc_attr( $b['alt'] ) . '" placeholder="แบนเนอร์โฆษณา"></label>'; // phpcs:ignore
			echo '<label>วันหมดอายุ <small>(เว้นว่าง = แสดงตลอด)</small><span class="mzsb-date"><input type="date" name="' . $n . '[expiry]" value="' . esc_attr( $date ) . '"> <button type="button" class="button-link mzsb-clear-date">ล้างวันที่</button></span></label>'; // phpcs:ignore
			echo '</div></div></section>';
		}
		echo '</div>';
		echo '<p class="mzsb-foot"><button type="submit" class="button button-primary button-hero">บันทึก</button></p>';
		echo '</form></div>';
		self::admin_js();
	}

	private static function admin_css() {
		?>
<style>
.mzsb-admin{max-width:1000px}
.mzsb-h1{display:flex;align-items:center;gap:8px;font-size:26px!important}
.mzsb-h1 .dashicons{font-size:30px;width:30px;height:30px;color:#c8102e}
.mzsb-help{background:#fff8e5;border:1px solid #f0d58a;border-radius:10px;padding:12px 16px;margin:14px 0 20px;line-height:1.9;font-size:14px}
.mzsb-card{background:#fff;border:1px solid #dcdcde;border-radius:14px;padding:18px 20px;margin:0 0 18px;box-shadow:0 1px 2px rgba(0,0,0,.04)}
.mzsb-card h2{margin:0 0 12px;font-size:18px}
.mzsb-modes{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:14px}
.mzsb-mode{display:flex;gap:8px;align-items:flex-start;border:1px solid #c3c4c7;border-radius:8px;padding:10px 12px;cursor:pointer}
.mzsb-mode:has(input:checked){border-color:#2271b1;box-shadow:inset 0 0 0 1px #2271b1;background:#f0f6fc}
.mzsb-mode span{display:flex;flex-direction:column;gap:2px}.mzsb-mode small{color:#646970}
.mzsb-field{display:block;font-weight:600;margin:0 0 10px}.mzsb-field select{margin-left:6px}
.mzsb-check{display:block;margin:6px 0}.mzsb-check small{color:#646970;display:block;margin-left:24px}
.mzsb-sides{display:grid;grid-template-columns:1fr 1fr;gap:18px}
.mzsb-side__head{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px}.mzsb-side__head h2{margin:0}
.mzsb-body{display:grid;grid-template-columns:120px 1fr;gap:16px;align-items:start}
.mzsb-thumb{width:120px;aspect-ratio:160/600;border-radius:8px;overflow:hidden;background:#f6f7f7;border:1px dashed #c3c4c7;display:flex;align-items:center;justify-content:center;cursor:pointer;text-align:center}
.mzsb-thumb img{width:100%;height:100%;object-fit:contain;background:#111}
.mzsb-thumb.is-empty span{color:#8c8f94;font-size:12px}
.mzsb-fields{display:flex;flex-direction:column;gap:10px}
.mzsb-fields>label:not(.mzsb-check){display:flex;flex-direction:column;gap:3px;font-weight:600;font-size:13px}
.mzsb-fields input[type=url],.mzsb-fields input[type=text]{width:100%}
.mzsb-date{display:flex;gap:10px;align-items:center}
.mzsb-btns{display:flex;gap:10px;align-items:center}
.mzsb-remove{color:#b32d2e!important}
.mzsb-badge{display:inline-block;border-radius:999px;padding:2px 10px;font-size:12px;font-weight:600;white-space:nowrap}
.mzsb-badge.is-on{background:#e6f4ea;color:#1e7e34}.mzsb-badge.is-warn{background:#fff4e5;color:#9a5b00}
.mzsb-badge.is-off{background:#fbeaea;color:#b32d2e}.mzsb-badge.is-new{background:#e5f0ff;color:#0a4b78}.mzsb-badge.is-info{background:#f0f0f1;color:#50575e}
.mzsb-badges{display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end}
.mzsb-foot{text-align:right}
@media (max-width:900px){.mzsb-sides{grid-template-columns:1fr}.mzsb-modes{grid-template-columns:1fr}}
@media (max-width:600px){.mzsb-body{grid-template-columns:90px 1fr}.mzsb-thumb{width:90px}.mzsb-foot .button{width:100%}}
</style>
		<?php
	}

	private static function admin_js() {
		?>
<script>
(function($){
	var dirty=false;
	function pick($c){
		if(!window.wp||!wp.media){alert('โหลดคลังสื่อไม่สำเร็จ ลองรีเฟรชหน้า');return;}
		var f=wp.media({title:'เลือกรูปแบนเนอร์ลอย (แนะนำ 160 × 600 px)',button:{text:'ใช้รูปนี้'},library:{type:'image'},multiple:false});
		f.on('select',function(){
			var a=f.state().get('selection').first().toJSON();
			var src=(a.sizes&&(a.sizes.medium_large||a.sizes.large||a.sizes.full)||a).url;
			$c.find('.mzsb-img-id').val(a.id);
			$c.find('.mzsb-thumb').removeClass('is-empty').html('<img src="'+src+'" alt="">');
			$c.find('.mzsb-pick').text('🖼️ เปลี่ยนรูป');$c.find('.mzsb-remove').prop('hidden',false);dirty=true;
		});
		f.open();
	}
	$(document).on('click','.mzsb-pick,.mzsb-thumb',function(){pick($(this).closest('.mzsb-side'));});
	$(document).on('click','.mzsb-remove',function(){
		var $c=$(this).closest('.mzsb-side');$c.find('.mzsb-img-id').val(0);
		$c.find('.mzsb-thumb').addClass('is-empty').html('<span>ยังไม่มีรูป<br>160 × 600</span>');
		$c.find('.mzsb-pick').text('🖼️ เลือกรูป');$(this).prop('hidden',true);dirty=true;
	});
	$(document).on('click','.mzsb-clear-date',function(){$(this).siblings('input').val('');dirty=true;});
	$(document).on('change input','.mzsb-form :input',function(){dirty=true;});
	$(document).on('submit','.mzsb-form',function(){dirty=false;$(this).find('[type=submit]').prop('disabled',true).text('กำลังบันทึก…');});
	$(window).on('beforeunload',function(){if(dirty)return 'ยังไม่ได้บันทึก';});
})(jQuery);
</script>
		<?php
	}
}

MZ_Side_Banners::init();
