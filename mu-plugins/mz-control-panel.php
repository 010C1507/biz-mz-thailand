<?php
/**
 * Plugin Name: MZ Package Control (All-in-one)
 * Description: หน้าเดียวสำหรับผู้ดูแลเว็บ เปิด/ปิดแพ็กเกจที่ใช้บนเว็บ: ส่วน YouTube, ส่วน Facebook, AI เขียนบทความ (และใครใช้ได้) ข่าวต่างประเทศ เทรนด์วันนี้, SEO, สถิติแบนเนอร์ (และใครดูได้) พร้อมดูสถานะล็อกเว็บ
 * Version: 1.6.0
 *
 * วางไว้ใน wp-content/mu-plugins/ เมนู: wp-admin > "Package Control" (เฉพาะ Administrator)
 * ไม่ได้เก็บค่าซ้ำ แต่ละสวิตช์อ่าน/เขียนค่าเดิมของปลั๊กอินนั้น จึงตรงกับหน้าตั้งค่าเดิมเสมอ:
 *   YouTube / Facebook  -> option mz_home_sections (เหมือนเมนู "ส่วนหน้าแรก")
 *   สถิติแบนเนอร์        -> option mzb_stats_enabled ผ่าน MZ_Banner_Stats::set_mode() (เหมือนหน้า แบนเนอร์ > สถิติ)
 *   LINE OA              -> option mz_line_oa['mode'] ผ่าน MZ_Line_OA::set_mode() (เหมือนหน้า Package Control > LINE OA)
 *   คุกกี้ PDPA          -> option mz_cookie['mode'] ผ่าน MZ_Cookie_Consent::set_mode() (เหมือนหน้า Package Control > คุกกี้ PDPA)
					break;
 *   SEO                  -> option mz_seo['mode'] ผ่าน MZ_SEO::set_mode() (หน้า Package Control > SEO)
 *   แบนเนอร์ลอยข้างจอ    -> option mz_side_banners['mode'] ผ่าน MZ_Side_Banners::set_mode() (เหมือนหน้า แบนเนอร์ > แบนเนอร์ลอยข้างจอ)
 *   AI เขียนบทความ       -> option mz_control_ai ของไฟล์นี้: 'all' (ทุกคนที่เขียนบทความได้) / 'admin' (เฉพาะผู้ดูแลเว็บ) / 'off'
 *   AI ข่าวต่างประเทศ / เทรนด์วันนี้ -> option mz_ai_writer['foreign_news'] / ['trends'] ผ่าน MZ_AI_Writer::set_feature() (เหมือนหน้าตั้งค่า AI)
 *     ผู้ที่ไม่มีสิทธิ์จะไม่เห็นเมนู เปิด URL ตรงไม่ได้ และเรียก AJAX ไม่ได้ (บทความ/รูปที่สร้างไปแล้วยังอยู่ครบ)
 * ประวัติการเปลี่ยน 20 ครั้งล่าสุด: option mz_control_log
 * ถอนการติดตั้ง: ลบไฟล์นี้ ทุกแพ็กเกจทำงานตามค่าล่าสุด ยกเว้น AI เขียนบทความกลับเป็นแบบเดิม (ทุกคนที่เขียนบทความได้)
 *   แล้วลบ option mz_control_ai และ mz_control_log ได้ถ้าต้องการ
 */

defined( 'ABSPATH' ) || exit;

final class MZ_Control_Panel {

	const SLUG   = 'mz-control';
	const CAP    = 'manage_options';
	const AI_OPT = 'mz_control_ai';
	const LOG    = 'mz_control_log';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'gate_ai_writer' ), 1 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 5 );
		add_action( 'admin_post_mz_control_save', array( __CLASS__, 'save' ) );
	}

	/* ------------------------------------------------------------ แพ็กเกจ */

	/**
	 * แพ็กเกจที่ควบคุมได้: key => title, icon, desc, choices (ค่า => array(ชื่อ, คำอธิบาย)), ready (ปลั๊กอินนั้นติดตั้งอยู่ไหม).
	 */
	public static function packages() {
		return array(
			'youtube'      => array(
				'title'   => 'YouTube บนหน้าแรก',
				'icon'    => 'dashicons-video-alt3',
				'desc'    => 'ส่วน "วิดีโอล่าสุดจาก YouTube" ท้ายหน้าแรก',
				'choices' => array(
					'1' => array( 'เปิด', 'แสดงคลิปล่าสุดจากช่อง' ),
					'0' => array( 'ปิด', 'ซ่อนส่วนนี้ (ตั้งค่าเดิมยังอยู่)' ),
				),
				'ready'   => class_exists( 'MZ_Home_Sections' ),
				'manage'  => 'admin.php?page=mz-home-sections',
				'manage_label' => 'เปลี่ยนช่อง YouTube',
			),
			'facebook'     => array(
				'title'   => 'Facebook บนหน้าแรก',
				'icon'    => 'dashicons-facebook',
				'desc'    => 'ส่วน "โพสต์ล่าสุดจาก Facebook" ท้ายหน้าแรก',
				'choices' => array(
					'1' => array( 'เปิด', 'แสดงโพสต์ล่าสุดจากเพจ' ),
					'0' => array( 'ปิด', 'ซ่อนส่วนนี้ (ตั้งค่าเดิมยังอยู่)' ),
				),
				'ready'   => class_exists( 'MZ_Home_Sections' ),
				'manage'  => 'admin.php?page=mz-home-sections',
				'manage_label' => 'เปลี่ยนเพจ Facebook',
			),
			'ai_writer'    => array(
				'title'   => 'AI เขียนบทความ',
				'icon'    => 'dashicons-edit-large',
				'desc'    => 'ให้ Claude เรียบเรียงบทความพร้อมภาพประกอบ (มีค่าใช้จ่าย API ต่อบทความ)',
				'choices' => array(
					'all'   => array( 'ทุกคนที่เขียนได้', 'ผู้ดูแล บรรณาธิการ ผู้เขียน ใช้ได้' ),
					'admin' => array( 'เฉพาะผู้ดูแลเว็บ', 'คนอื่นไม่เห็นเมนูนี้' ),
					'off'   => array( 'ปิด', 'ไม่มีใครใช้ได้ บทความเดิมยังอยู่' ),
				),
				'ready'   => class_exists( 'MZ_AI_Writer' ),
				'manage'  => 'admin.php?page=mz-ai-writer-settings',
				'manage_label' => 'ตั้งค่า AI / API key',
			),
			'ai_foreign'   => array(
				'title'   => 'AI: ข่าวต่างประเทศเป็นไทย',
				'icon'    => 'dashicons-translation',
				'desc'    => 'วางลิงก์ข่าวรถจากเว็บต่างประเทศ ให้ AI เรียบเรียงเป็นบทความไทยพร้อมที่มา (นับเครดิตเหมือนบทความปกติ)',
				'choices' => array(
					'1' => array( 'เปิด', 'มีโหมด "ข่าวจากลิงก์" ในหน้า AI เขียนบทความ' ),
					'0' => array( 'ปิด', 'ซ่อนโหมดนี้' ),
				),
				'ready'   => class_exists( 'MZ_AI_Writer' ) && method_exists( 'MZ_AI_Writer', 'set_feature' ),
				'manage'  => 'admin.php?page=mz-ai-writer',
				'manage_label' => 'เปิดหน้า AI เขียนบทความ',
			),
			'ai_trends'    => array(
				'title'   => 'AI: เทรนด์วันนี้',
				'icon'    => 'dashicons-chart-line',
				'desc'    => 'สรุปเรื่องรถที่คนสนใจจาก Google Trends, Google News และเว็บข่าวรถ แล้วเสนอหัวข้อที่ควรเขียน (ไม่นับเครดิตบทความ)',
				'choices' => array(
					'auto'   => array( 'อัตโนมัติทุกเช้า', 'อัปเดตเอง 06:00 วันละครั้ง' ),
					'manual' => array( 'กดดึงเอง', 'กดปุ่มได้วันละ 1 ครั้ง' ),
					'off'    => array( 'ปิด', 'ซ่อนกล่องเทรนด์' ),
				),
				'ready'   => class_exists( 'MZ_AI_Writer' ) && method_exists( 'MZ_AI_Writer', 'set_feature' ),
				'manage'  => 'admin.php?page=mz-ai-writer-settings',
				'manage_label' => 'ตั้งค่าโมเดล / แหล่งเทรนด์',
			),
			'seo'          => array(
				'title'   => 'SEO',
				'icon'    => 'dashicons-search',
				'desc'    => 'meta description, ภาพและสรุปตอนแชร์ Facebook / LINE, schema บทความข่าว และ sitemap ให้ AI Writer เขียนคำอธิบายให้บทความที่ยังไม่มี',
				'choices' => array(
					'auto'   => array( 'เปิด + AI อัตโนมัติ', 'บทความใหม่ที่ไม่มีคำอธิบาย AI เขียนให้หลังเผยแพร่' ),
					'manual' => array( 'เปิด', 'AI เขียนเมื่อกดปุ่มเท่านั้น' ),
					'off'    => array( 'ปิด', 'ไม่ใส่แท็ก SEO คำอธิบายที่เขียนไว้ยังอยู่' ),
				),
				'ready'   => class_exists( 'MZ_SEO' ),
				'manage'  => 'admin.php?page=mz-seo',
				'manage_label' => 'เติมคำอธิบายย้อนหลัง / ตั้งค่า',
			),
			'side_banners' => array(
				'title'   => 'แบนเนอร์ลอยข้างจอ',
				'icon'    => 'dashicons-align-pull-left',
				'desc'    => 'แบนเนอร์ลอยที่ขอบซ้าย/ขวาของจอคอม ผู้ชมกดปิดได้ (มือถือไม่แสดง)',
				'choices' => array(
					'all'  => array( 'ทุกหน้า', 'แสดงทุกหน้าของเว็บ' ),
					'home' => array( 'เฉพาะหน้าแรก', 'แสดงแค่หน้าแรก' ),
					'off'  => array( 'ปิด', 'ไม่แสดง รูปและลิงก์ยังอยู่' ),
				),
				'ready'   => class_exists( 'MZ_Side_Banners' ),
				'manage'  => 'admin.php?page=mz-side-banners',
				'manage_label' => 'เปลี่ยนรูป / ลิงก์',
			),
			'banner_stats' => array(
				'title'   => 'สถิติแบนเนอร์',
				'icon'    => 'dashicons-chart-bar',
				'desc'    => 'นับยอดเห็นและยอดคลิกแบนเนอร์ และกำหนดว่าใครดูรายงานได้',
				'choices' => array(
					'1'      => array( 'ลูกค้าดูได้', 'นับยอด ผู้จัดการแบนเนอร์เห็นรายงาน' ),
					'hidden' => array( 'เฉพาะผู้ดูแลเว็บ', 'นับยอด แต่ซ่อนจากลูกค้า' ),
					'0'      => array( 'ปิด', 'หยุดนับ ข้อมูลเดิมยังเก็บไว้' ),
				),
				'ready'   => class_exists( 'MZ_Banner_Stats' ) && method_exists( 'MZ_Banner_Stats', 'set_mode' ),
				'manage'  => 'admin.php?page=mz-banner-stats',
				'manage_label' => 'ดูรายงานสถิติ',
			),
			'line_oa'      => array(
				'title'   => 'แจ้งเตือนบทความใหม่ทาง LINE OA',
				'icon'    => 'dashicons-megaphone',
				'desc'    => 'ส่งบทความใหม่ให้ผู้ติดตาม LINE OA ของเว็บเป็นการ์ดพร้อมภาพปก (ค่าข้อความตามแพ็กเกจ LINE OA)',
				'choices' => array(
					'auto'   => array( 'อัตโนมัติ', 'เผยแพร่แล้วส่งเองภายในไม่กี่นาที' ),
					'manual' => array( 'กดส่งเอง', 'มีปุ่มส่งในหน้าแก้ไขบทความ' ),
					'off'    => array( 'ปิด', 'ไม่ส่ง ตั้งค่า LINE ยังอยู่' ),
				),
				'ready'   => class_exists( 'MZ_Line_OA' ),
				'manage'  => 'admin.php?page=mz-line-oa',
				'manage_label' => 'ตั้งค่า LINE OA / ส่งทดสอบ',
			),
			'car_compare'  => array(
				'title'   => 'เปรียบเทียบรถ',
				'icon'    => 'dashicons-car',
				'desc'    => 'หน้า "เปรียบเทียบรถ" ในเมนูหลัก รถใหม่ทุกรุ่นที่ขายในไทย อัปเดตทุกวัน (เรียก AI ค้นเว็บเฉพาะยี่ห้อที่มีข่าวหรือหน้าราคาเปลี่ยน)',
				'choices' => array(
					'auto'   => array( 'อัปเดตอัตโนมัติ', 'ทุกวัน ค่าที่ผิดปกติรอตรวจก่อน' ),
					'review' => array( 'รอตรวจทุกครั้ง', 'ทุกวัน ขึ้นเว็บเมื่อกดอนุมัติ' ),
					'off'    => array( 'ปิด', 'ซ่อนเมนู/หน้า และหยุดอัปเดต' ),
				),
				'ready'   => class_exists( 'MZ_Car_Compare' ),
				'manage'  => 'admin.php?page=mz-car-compare',
				'manage_label' => 'รุ่นรถ / รอตรวจ / ตั้งค่า',
			),
			'cookie'       => array(
				'title'   => 'แบนเนอร์คุกกี้ PDPA',
				'icon'    => 'dashicons-shield',
				'desc'    => 'ขอความยินยอมก่อนโหลด YouTube, Facebook และสถิติแบนเนอร์ พร้อมหน้านโยบายความเป็นส่วนตัว',
				'choices' => array(
					'on'  => array( 'เปิด', 'แสดงแบนเนอร์ บล็อกจนกว่าจะยินยอม' ),
					'off' => array( 'ปิด', 'โหลดทุกอย่างทันทีแบบเดิม' ),
				),
				'ready'   => class_exists( 'MZ_Cookie_Consent' ),
				'manage'  => 'admin.php?page=mz-cookie',
				'manage_label' => 'ข้อความ / หน้านโยบาย / ยอดยินยอม',
			),
		);
	}

	/** ค่าปัจจุบันของแพ็กเกจ (string ตรงกับ key ใน choices) หรือ null ถ้าไม่ได้ติดตั้ง. */
	public static function value( $key ) {
		switch ( $key ) {
			case 'youtube':
			case 'facebook':
				return class_exists( 'MZ_Home_Sections' ) ? ( MZ_Home_Sections::is_on( $key ) ? '1' : '0' ) : null;
			case 'ai_writer':
				return self::ai_level();
			case 'ai_foreign':
				return class_exists( 'MZ_AI_Writer' ) && method_exists( 'MZ_AI_Writer', 'feature' ) ? MZ_AI_Writer::feature( 'foreign_news' ) : null;
			case 'ai_trends':
				return class_exists( 'MZ_AI_Writer' ) && method_exists( 'MZ_AI_Writer', 'feature' ) ? MZ_AI_Writer::feature( 'trends' ) : null;
			case 'side_banners':
				return class_exists( 'MZ_Side_Banners' ) ? MZ_Side_Banners::mode() : null;
			case 'banner_stats':
				return class_exists( 'MZ_Banner_Stats' ) ? MZ_Banner_Stats::mode() : null;
			case 'line_oa':
				return class_exists( 'MZ_Line_OA' ) ? MZ_Line_OA::mode() : null;
			case 'cookie':
				return class_exists( 'MZ_Cookie_Consent' ) ? MZ_Cookie_Consent::mode() : null;
			case 'seo':
				return class_exists( 'MZ_SEO' ) ? MZ_SEO::mode() : null;
			case 'car_compare':
				return class_exists( 'MZ_Car_Compare' ) ? MZ_Car_Compare::mode() : null;
		}
		return null;
	}

	/** ระดับ AI เขียนบทความ: 'all' (ค่าเริ่มต้น = แบบเดิม), 'admin', 'off'. */
	public static function ai_level() {
		$v = (string) get_option( self::AI_OPT, 'all' );
		return in_array( $v, array( 'all', 'admin', 'off' ), true ) ? $v : 'all';
	}

	/** ผู้ใช้คนนี้ใช้ AI เขียนบทความได้ไหม. */
	public static function ai_allowed( $user_id = 0 ) {
		$level = self::ai_level();
		if ( 'off' === $level ) {
			return false;
		}
		if ( 'admin' === $level ) {
			return $user_id ? user_can( $user_id, self::CAP ) : current_user_can( self::CAP );
		}
		return true; // 'all': ปลั๊กอินเช็ก edit_posts เองอยู่แล้ว.
	}

	/**
	 * ถอด hook หลังบ้านของ AI เขียนบทความ สำหรับผู้ที่ไม่มีสิทธิ์ (ทำงานที่ init ก่อน admin_menu / admin-post / AJAX).
	 * คงไว้: meta description ของบทความที่ AI เขียนไปแล้ว (wp_head) และกล่องเตือนในหน้าแก้ไขบทความ.
	 */
	public static function gate_ai_writer() {
		if ( ! class_exists( 'MZ_AI_Writer' ) || self::ai_allowed() ) {
			return;
		}
		$c = 'MZ_AI_Writer';
		remove_action( 'admin_menu', array( $c, 'menu' ) );
		foreach ( array( 'mz_ai_settings' => 'save_settings', 'mz_ai_reset_usage' => 'reset_usage' ) as $action => $fn ) {
			remove_action( 'admin_post_' . $action, array( $c, $fn ) );
		}
		foreach ( array( 'mz_ai_write' => 'ajax_write', 'mz_ai_image' => 'ajax_image', 'mz_ai_create' => 'ajax_create', 'mz_ai_test' => 'ajax_test', 'mz_ai_fetch' => 'ajax_fetch', 'mz_ai_trends' => 'ajax_trends' ) as $action => $fn ) {
			remove_action( 'wp_ajax_' . $action, array( $c, $fn ) );
			add_action( 'wp_ajax_' . $action, array( __CLASS__, 'ai_denied' ) );
		}
	}

	public static function ai_denied() {
		wp_send_json_error( array( 'message' => 'AI เขียนบทความถูกปิดหรือจำกัดสิทธิ์โดยผู้ดูแลเว็บ (เมนู Package Control)' ), 403 );
	}

	/* ------------------------------------------------------------ บันทึก */

	public static function save() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'mz_control_save' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$key  = isset( $_POST['package'] ) ? sanitize_key( wp_unslash( $_POST['package'] ) ) : '';
		$val  = isset( $_POST['value'] ) ? sanitize_key( wp_unslash( $_POST['value'] ) ) : '';
		$pkgs = self::packages();
		if ( ! isset( $pkgs[ $key ] ) || ! $pkgs[ $key ]['ready'] || ! isset( $pkgs[ $key ]['choices'][ $val ] ) ) {
			self::back( array( 'mzc' => 'bad' ) );
		}
		$was = self::value( $key );
		if ( $was !== $val ) {
			switch ( $key ) {
				case 'youtube':
				case 'facebook':
					$states         = MZ_Home_Sections::states();
					$states[ $key ] = '1' === $val;
					update_option( MZ_Home_Sections::OPT, array_map( 'intval', $states ), true );
					do_action( 'litespeed_purge_all' ); // หน้าแรกที่แคชไว้ต้องสร้างใหม่.
					break;
				case 'ai_writer':
					update_option( self::AI_OPT, $val, true );
					break;
				case 'ai_foreign':
					MZ_AI_Writer::set_feature( 'foreign_news', $val );
					break;
				case 'ai_trends':
					MZ_AI_Writer::set_feature( 'trends', $val );
					break;
				case 'side_banners':
					MZ_Side_Banners::set_mode( $val ); // ล้างแคชหน้าเว็บเอง.
					break;
				case 'banner_stats':
					MZ_Banner_Stats::set_mode( $val ); // สร้างตาราง + ล้างแคชเองเมื่อจำเป็น.
					break;
				case 'line_oa':
					MZ_Line_OA::set_mode( $val );
					break;
				case 'cookie':
					MZ_Cookie_Consent::set_mode( $val );
					break;
				case 'seo':
					MZ_SEO::set_mode( $val ); // ล้างแคชหน้าเว็บเอง.
					break;
				case 'car_compare':
					MZ_Car_Compare::set_mode( $val ); // ตั้ง/ยกเลิก cron และล้างแคชเอง.
					break;
			}
			self::log( $key, $was, $val );
		}
		self::back( array( 'mzc' => $key ) );
	}

	private static function log( $key, $from, $to ) {
		$log   = get_option( self::LOG, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array( 't' => time(), 'user' => get_current_user_id(), 'key' => $key, 'from' => (string) $from, 'to' => (string) $to );
		update_option( self::LOG, array_slice( $log, -20 ), false );
	}

	private static function back( $args ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	/* ------------------------------------------------------------ หน้า Package Control */

	public static function menu() {
		add_menu_page( 'Package Control', 'Package Control', self::CAP, self::SLUG, array( __CLASS__, 'render' ), 'dashicons-screenoptions', 2 );
	}

	private static function choice_label( $key, $val ) {
		$p = self::packages();
		return isset( $p[ $key ]['choices'][ $val ] ) ? $p[ $key ]['choices'][ $val ][0] : (string) $val;
	}

	/** สีของสถานะ: on / limited / off. */
	private static function tone( $key, $val ) {
		if ( in_array( $val, array( '0', 'off' ), true ) ) {
			return 'off';
		}
		if ( in_array( $val, array( 'admin', 'hidden', 'manual', 'review' ), true ) ) {
			return 'limited';
		}
		return 'on';
	}

	/** ข้อมูลเสริมใต้การ์ด (ไม่มีข้อมูลลับ). */
	private static function extra( $key ) {
		if ( 'ai_writer' === $key && class_exists( 'MZ_AI_Writer' ) && is_callable( array( 'MZ_AI_Writer', 'usage' ) ) ) {
			$u = MZ_AI_Writer::usage();
			return 'เดือนนี้ใช้ไป ' . number_format_i18n( $u['used'] ) . ( $u['limit'] > 0 ? ' / ' . number_format_i18n( $u['limit'] ) . ' บทความ' : ' บทความ (ไม่จำกัด)' );
		}
		if ( 'cookie' === $key && class_exists( 'MZ_Cookie_Consent' ) ) {
			return MZ_Cookie_Consent::summary();
		}
		if ( 'side_banners' === $key && class_exists( 'MZ_Side_Banners' ) ) {
			return MZ_Side_Banners::summary();
		}
		if ( 'seo' === $key && class_exists( 'MZ_SEO' ) ) {
			return MZ_SEO::summary();
		}
		if ( 'car_compare' === $key && class_exists( 'MZ_Car_Compare' ) ) {
			return MZ_Car_Compare::summary();
		}
		if ( 'line_oa' === $key && class_exists( 'MZ_Line_OA' ) ) {
			return MZ_Line_OA::summary();
		}
		if ( 'facebook' === $key && class_exists( 'MZ_Home_Sections' ) && is_callable( array( 'MZ_Home_Sections', 'fb_mode' ) ) ) {
			return 'แหล่งโพสต์: ' . ( 'embed' === MZ_Home_Sections::fb_mode() ? 'กล่องโพสต์ของ Facebook (ไม่ต้องเชื่อมบัญชี)' : 'ปลั๊กอิน Facebook Feed' );
		}
		return '';
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'ไม่มีสิทธิ์เข้าหน้านี้' );
		}
		$pkgs = self::packages();
		$done = isset( $_GET['mzc'] ) ? sanitize_key( wp_unslash( $_GET['mzc'] ) ) : '';
		self::styles();
		echo '<div class="wrap mzc"><h1>Package Control</h1>';
		echo '<p class="mzc-lead">เปิด/ปิดแพ็กเกจของเว็บ และกำหนดว่าใครใช้ได้ ในหน้าเดียว กดตัวเลือกแล้วบันทึกทันที หน้าเว็บอัปเดตภายในไม่กี่วินาที</p>';
		if ( 'bad' === $done ) {
			echo '<div class="notice notice-error is-dismissible"><p>บันทึกไม่สำเร็จ: ตัวเลือกไม่ถูกต้อง หรือปลั๊กอินนั้นไม่ได้ติดตั้ง</p></div>';
		} elseif ( isset( $pkgs[ $done ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>บันทึกแล้ว: ' . esc_html( $pkgs[ $done ]['title'] ) . ' = <strong>' . esc_html( self::choice_label( $done, self::value( $done ) ) ) . '</strong></p></div>';
		}

		echo '<div class="mzc-grid">';
		foreach ( $pkgs as $key => $p ) {
			$val  = self::value( $key );
			$tone = $p['ready'] ? self::tone( $key, $val ) : 'missing';
			echo '<section class="mzc-card is-' . esc_attr( $tone ) . '" id="mzc-' . esc_attr( $key ) . '">';
			echo '<header class="mzc-head"><span class="mzc-icon dashicons ' . esc_attr( $p['icon'] ) . '" aria-hidden="true"></span>';
			echo '<div class="mzc-name"><h2>' . esc_html( $p['title'] ) . '</h2><p>' . esc_html( $p['desc'] ) . '</p></div>';
			echo '<span class="mzc-pill">' . esc_html( $p['ready'] ? self::choice_label( $key, $val ) : 'ไม่ได้ติดตั้ง' ) . '</span></header>';
			if ( ! $p['ready'] ) {
				echo '<p class="mzc-warn">ไม่พบปลั๊กอินของแพ็กเกจนี้ใน wp-content/mu-plugins/ (หรือเป็นเวอร์ชันเก่า) จึงควบคุมจากหน้านี้ไม่ได้</p></section>';
				continue;
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'mz_control_save' );
			echo '<input type="hidden" name="action" value="mz_control_save"><input type="hidden" name="package" value="' . esc_attr( $key ) . '">';
			echo '<div class="mzc-choices" role="group" aria-label="' . esc_attr( $p['title'] ) . '">';
			foreach ( $p['choices'] as $cv => $c ) {
				$active = (string) $cv === $val;
				echo '<button type="submit" name="value" value="' . esc_attr( $cv ) . '" class="mzc-choice is-' . esc_attr( self::tone( $key, (string) $cv ) ) . ( $active ? ' is-active' : '' ) . '" aria-pressed="' . ( $active ? 'true' : 'false' ) . '">';
				echo '<b>' . esc_html( $c[0] ) . '</b><small>' . esc_html( $c[1] ) . '</small></button>';
			}
			echo '</div></form>';
			$extra = self::extra( $key );
			echo '<footer class="mzc-foot">' . ( $extra ? '<span>' . esc_html( $extra ) . '</span>' : '<span></span>' );
			echo '<a href="' . esc_url( admin_url( $p['manage'] ) ) . '">' . esc_html( $p['manage_label'] ) . ' &rarr;</a></footer>';
			echo '</section>';
		}
		echo '</div>';

		self::render_tools();
		self::render_log();
		echo '</div>';
	}

	/** เครื่องมืออื่นที่มีหน้าของตัวเองอยู่แล้ว: แสดงสถานะ + ลิงก์. */
	private static function render_tools() {
		$rows = array();
		if ( class_exists( 'MZ_Site_Lock' ) && is_callable( array( 'MZ_Site_Lock', 'is_locked' ) ) ) {
			$locked = MZ_Site_Lock::is_locked();
			$rows[] = array( 'dashicons-lock', 'ล็อกเว็บด้วยรหัสผ่าน', $locked ? 'ล็อกอยู่: คนทั่วไปเข้าเว็บไม่ได้' : 'เปิดอยู่: ทุกคนเข้าเว็บได้', 'tools.php?page=mz-site-lock', $locked ? 'limited' : 'on' );
		}
		if ( class_exists( 'MZ_Banner_Manager' ) ) {
			$rows[] = array( 'dashicons-format-gallery', 'จัดการแบนเนอร์', 'เปลี่ยนรูป ลิงก์ วันหมดอายุ (ผู้ดูแล บรรณาธิการ และผู้ใช้ mz-thailand)', 'admin.php?page=mz-banners', 'on' );
		}
		if ( class_exists( 'MZ_Home_Sections' ) ) {
			$rows[] = array( 'dashicons-admin-home', 'ส่วนหน้าแรก', 'เปลี่ยนลิงก์ช่อง YouTube / เพจ Facebook และแหล่งโพสต์ Facebook', 'admin.php?page=mz-home-sections', 'on' );
		}
		if ( ! $rows ) {
			return;
		}
		echo '<h2 class="mzc-sub">เครื่องมืออื่น</h2><div class="mzc-tools">';
		foreach ( $rows as $r ) {
			echo '<a class="mzc-tool is-' . esc_attr( $r[4] ) . '" href="' . esc_url( admin_url( $r[3] ) ) . '"><span class="dashicons ' . esc_attr( $r[0] ) . '" aria-hidden="true"></span><span><b>' . esc_html( $r[1] ) . '</b><small>' . esc_html( $r[2] ) . '</small></span></a>';
		}
		echo '</div>';
	}

	private static function render_log() {
		$log = get_option( self::LOG, array() );
		if ( ! is_array( $log ) || ! $log ) {
			return;
		}
		$pkgs = self::packages();
		echo '<h2 class="mzc-sub">เปลี่ยนล่าสุด</h2><table class="widefat striped mzc-log"><thead><tr><th>เวลา</th><th>แพ็กเกจ</th><th>จาก</th><th>เป็น</th><th>โดย</th></tr></thead><tbody>';
		foreach ( array_reverse( array_slice( $log, -10 ) ) as $e ) {
			$u    = get_userdata( (int) $e['user'] );
			$name = isset( $pkgs[ $e['key'] ] ) ? $pkgs[ $e['key'] ]['title'] : $e['key'];
			echo '<tr><td>' . esc_html( wp_date( 'j M Y H:i', (int) $e['t'] ) ) . '</td><td>' . esc_html( $name ) . '</td><td>' . esc_html( self::choice_label( $e['key'], $e['from'] ) ) . '</td><td><strong>' . esc_html( self::choice_label( $e['key'], $e['to'] ) ) . '</strong></td><td>' . esc_html( $u ? $u->display_name : '-' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function styles() {
		?>
		<style>
			.mzc{max-width:1180px}
			.mzc-lead{font-size:14px;color:#50575e;margin:4px 0 18px}
			.mzc-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(340px,1fr));gap:16px}
			.mzc-card{background:#fff;border:1px solid #dcdcde;border-left:4px solid #8c8f94;border-radius:8px;padding:16px;display:flex;flex-direction:column;gap:14px}
			.mzc-card.is-on{border-left-color:#00a32a}.mzc-card.is-limited{border-left-color:#dba617}.mzc-card.is-off{border-left-color:#8c8f94}.mzc-card.is-missing{border-left-color:#d63638;opacity:.85}
			.mzc-head{display:flex;align-items:flex-start;gap:12px}
			.mzc-icon{flex:none;width:40px;height:40px;font-size:24px;line-height:40px;text-align:center;border-radius:8px;background:#f0f0f1;color:#1d2327}
			.mzc-name{flex:1;min-width:0}.mzc-name h2{margin:0 0 2px;font-size:16px}.mzc-name p{margin:0;color:#50575e}
			.mzc-pill{flex:none;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600;background:#f0f0f1;color:#50575e;white-space:nowrap}
			.is-on>.mzc-head .mzc-pill{background:#edfaef;color:#007017}.is-limited>.mzc-head .mzc-pill{background:#fcf9e8;color:#8a6d00}.is-missing>.mzc-head .mzc-pill{background:#fcf0f1;color:#b32d2e}
			.mzc-choices{display:grid;grid-template-columns:repeat(auto-fit,minmax(96px,1fr));gap:8px}
			.mzc-choice{display:flex;flex-direction:column;gap:3px;text-align:left;padding:10px 12px;border:1px solid #c3c4c7;border-radius:6px;background:#fff;cursor:pointer;color:#1d2327}
			.mzc-choice small{color:#646970;font-size:12px;line-height:1.35}
			.mzc-choice:hover{border-color:#2271b1}
			.mzc-choice:focus-visible{outline:2px solid #2271b1;outline-offset:1px}
			.mzc-choice.is-active{border-color:#2271b1;box-shadow:inset 0 0 0 1px #2271b1;background:#f0f6fc}
			.mzc-choice.is-active.is-on{border-color:#00a32a;box-shadow:inset 0 0 0 1px #00a32a;background:#edfaef}
			.mzc-choice.is-active.is-limited{border-color:#dba617;box-shadow:inset 0 0 0 1px #dba617;background:#fcf9e8}
			.mzc-choice.is-active.is-off{border-color:#8c8f94;box-shadow:inset 0 0 0 1px #8c8f94;background:#f6f7f7}
			.mzc-foot{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-top:auto;padding-top:10px;border-top:1px solid #f0f0f1;color:#50575e}
			.mzc-foot a{text-decoration:none;font-weight:600}
			.mzc-warn{margin:0;color:#b32d2e}
			.mzc-sub{margin:28px 0 10px;font-size:15px}
			.mzc-tools{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:10px}
			.mzc-tool{display:flex;gap:10px;align-items:flex-start;padding:12px;background:#fff;border:1px solid #dcdcde;border-radius:8px;text-decoration:none;color:#1d2327}
			.mzc-tool:hover{border-color:#2271b1}
			.mzc-tool .dashicons{color:#2271b1;margin-top:2px}.mzc-tool.is-limited .dashicons{color:#b32d2e}
			.mzc-tool b{display:block}.mzc-tool small{color:#50575e}
			.mzc-log{max-width:820px}
			@media (max-width:600px){.mzc-grid,.mzc-tools{grid-template-columns:1fr}}
		</style>
		<?php
	}
}

MZ_Control_Panel::init();
