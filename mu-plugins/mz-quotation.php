<?php
/**
 * Plugin Name: MZ Quotation (หน้าคิดค่าบริการ / ใบเสนอราคา)
 * Description: หน้าคิดค่าบริการและพิมพ์ใบเสนอราคาใน wp-admin เมนู "ใบเสนอราคา" (เฉพาะ Administrator)
 * Version: 1.1.0
 *
 * วางไว้ใน wp-content/mu-plugins/ พร้อมโฟลเดอร์ mz-quotation/ (ไฟล์ quotation.html)
 * หน้าเครื่องมือเป็น HTML เดี่ยว แสดงใน iframe เพื่อไม่ให้ CSS ชนกับ wp-admin
 * ค่าที่กรอกเก็บในเบราว์เซอร์ (localStorage) ไม่ส่งขึ้นเซิร์ฟเวอร์ ไม่มี option ใน DB
 * ราคาตั้งต้น: ปุ่ม "บันทึกเป็นราคาตั้งต้น" ในหน้า (เฉพาะแอดมิน) เก็บใน option mz_quotation_defaults
 *   ใบเสนอราคาใหม่ทุกเครื่องเริ่มจากค่านี้ ("คืนค่าระบบ" ลบ option กลับเป็นค่าในไฟล์ quotation.html)
 * ถอนการติดตั้ง: ลบไฟล์นี้และโฟลเดอร์ mz-quotation/ แล้วลบ option mz_quotation_defaults ได้ถ้าต้องการ
 */

defined( 'ABSPATH' ) || exit;

final class MZ_Quotation {

	const SLUG   = 'mz-quotation';
	const CAP    = 'manage_options';
	const ACTION = 'mz_quotation_view';
	const SAVE   = 'mz_quotation_save';
	const OPT    = 'mz_quotation_defaults';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'serve' ) );
		add_action( 'wp_ajax_' . self::SAVE, array( __CLASS__, 'save' ) );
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
		$html = (string) file_get_contents( self::file() );
		$opt  = get_option( self::OPT );
		$cfg  = array(
			'ajax'   => admin_url( 'admin-ajax.php' ),
			'action' => self::SAVE,
			'nonce'  => wp_create_nonce( self::SAVE ),
			'v'      => is_array( $opt ) ? (int) ( $opt['v'] ?? 0 ) : 0,
			'groups' => is_array( $opt ) ? ( $opt['groups'] ?? array() ) : array(),
			'fields' => is_array( $opt ) ? ( $opt['fields'] ?? new stdClass() ) : new stdClass(),
		);
		$tag  = '<script>window.MZQ=' . wp_json_encode( $cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . ';</script>';
		echo str_replace( '</head>', $tag . '</head>', $html ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	private static function num( $v, $min, $max ) {
		return max( $min, min( $max, round( (float) $v, 2 ) ) );
	}

	/** รับค่าตั้งต้นจากแอดมิน ตรวจโครงสร้างและขนาดทุกช่องก่อนเก็บ */
	public static function save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::SAVE, '_wpnonce' );
		$raw = json_decode( wp_unslash( (string) ( $_POST['data'] ?? '' ) ), true ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! is_array( $raw ) ) {
			wp_send_json_error( null, 400 );
		}
		$groups = array();
		foreach ( array_slice( (array) ( $raw['groups'] ?? array() ), 0, 20 ) as $g ) {
			if ( ! is_array( $g ) ) {
				continue;
			}
			$items = array();
			foreach ( array_slice( (array) ( $g['items'] ?? array() ), 0, 60 ) as $it ) {
				if ( ! is_array( $it ) ) {
					continue;
				}
				$row = array(
					'id'    => substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $it['id'] ?? '' ) ), 0, 40 ),
					'name'  => mb_substr( sanitize_text_field( (string) ( $it['name'] ?? '' ) ), 0, 150 ),
					'price' => self::num( $it['price'] ?? 0, 0, 10000000 ),
					'on'    => ! empty( $it['on'] ),
				);
				if ( ! empty( $it['fixed'] ) ) {
					$row['fixed'] = true;
				}
				if ( ! empty( $it['tiers'] ) && is_array( $it['tiers'] ) ) {
					$row['tiers'] = array();
					foreach ( array_slice( $it['tiers'], 0, 10 ) as $t ) {
						$row['tiers'][] = array(
							'label' => mb_substr( sanitize_text_field( (string) ( $t['label'] ?? '' ) ), 0, 80 ),
							'price' => self::num( $t['price'] ?? 0, 0, 10000000 ),
						);
					}
					$row['tier'] = (int) max( 0, min( count( $row['tiers'] ) - 1, (int) ( $it['tier'] ?? 0 ) ) );
				}
				$items[] = $row;
			}
			$group = array(
				'id'    => substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $g['id'] ?? '' ) ), 0, 40 ),
				'title' => mb_substr( sanitize_text_field( (string) ( $g['title'] ?? '' ) ), 0, 100 ),
				'items' => $items,
			);
			if ( ! empty( $g['addable'] ) ) {
				$group['addable'] = true;
			}
			$groups[] = $group;
		}
		if ( ! $groups ) { // ส่งว่าง = คืนค่าระบบ
			delete_option( self::OPT );
			wp_send_json_success();
		}
		$f      = (array) ( $raw['fields'] ?? array() );
		$fields = array(
			'qvalid'   => (string) (int) self::num( $f['qvalid'] ?? 30, 1, 3650 ),
			'discount' => (string) self::num( $f['discount'] ?? 0, 0, 100 ),
			'vat'      => ! empty( $f['vat'] ),
			'yearFree' => (string) (int) self::num( $f['yearFree'] ?? 0, 0, 11 ),
			'notes'    => mb_substr( sanitize_textarea_field( (string) ( $f['notes'] ?? '' ) ), 0, 2000 ),
		);
		update_option( self::OPT, array( 'v' => time(), 'groups' => $groups, 'fields' => $fields ), false );
		wp_send_json_success();
	}
}

MZ_Quotation::init();
