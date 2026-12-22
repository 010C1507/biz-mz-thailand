<?php
/**
 * Plugin Name: MZ Quotation (หน้าคิดค่าบริการ / ใบเสนอราคา)
 * Description: หน้าคิดค่าบริการและพิมพ์ใบเสนอราคาใน wp-admin เมนู "ใบเสนอราคา" (เฉพาะ Administrator)
 * Version: 1.0.0
 *
 * วางไว้ใน wp-content/mu-plugins/ พร้อมโฟลเดอร์ mz-quotation/ (ไฟล์ quotation.html)
 * หน้าเครื่องมือเป็น HTML เดี่ยว แสดงใน iframe เพื่อไม่ให้ CSS ชนกับ wp-admin
 * ค่าที่กรอกเก็บในเบราว์เซอร์ (localStorage) ไม่ส่งขึ้นเซิร์ฟเวอร์ ไม่มี option ใน DB
 * ถอนการติดตั้ง: ลบไฟล์นี้และโฟลเดอร์ mz-quotation/
 */

defined( 'ABSPATH' ) || exit;

final class MZ_Quotation {

	const SLUG   = 'mz-quotation';
	const CAP    = 'manage_options';
	const ACTION = 'mz_quotation_view';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'serve' ) );
	}

	public static function menu() {
		add_menu_page( 'ใบเสนอราคา', 'ใบเสนอราคา', self::CAP, self::SLUG, array( __CLASS__, 'render' ), 'dashicons-calculator', 6 );
	}

	private static function file() {
		return __DIR__ . '/mz-quotation/quotation.html';
	}

	private static function url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'ไม่มีสิทธิ์เข้าหน้านี้' );
		}
		if ( ! is_readable( self::file() ) ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>ไม่พบไฟล์ mu-plugins/mz-quotation/quotation.html</p></div></div>';
			return;
		}
		$url = esc_url( self::url() );
		echo '<div class="wrap" style="margin:0"><p style="margin:10px 0">'
			. '<a class="button" href="' . $url . '" target="_blank" rel="noopener">เปิดเต็มหน้าจอในแท็บใหม่</a></p>'
			. '<iframe title="ใบเสนอราคา" src="' . $url . '" style="width:100%;height:calc(100vh - 120px);min-height:640px;border:1px solid #dcdcde;border-radius:6px;background:#fff"></iframe></div>';
	}

	public static function serve() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'ไม่มีสิทธิ์', '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		if ( ! is_readable( self::file() ) ) {
			wp_die( 'ไม่พบไฟล์ใบเสนอราคา', '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		readfile( self::file() );
		exit;
	}
}

MZ_Quotation::init();
