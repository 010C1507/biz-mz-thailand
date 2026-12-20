<?php
/**
 * Plugin Name: MZ Site Lock
 * Description: ล็อกทั้งเว็บด้วยรหัสผ่าน (HTTP Basic Auth ใน .htaccess) พร้อมปุ่มเปิด/ปิดบนแถบผู้ดูแลและหน้า เครื่องมือ > ล็อกเว็บ
 */
if (!defined('ABSPATH')) exit;

final class MZ_Site_Lock {
	const MARKER   = 'MZ SITE LOCK';
	const PASSFILE = '/home/u593285637/domains/grey-penguin-791157.hostingersite.com/.htpasswd';

	static function init() {
		add_action('admin_bar_menu', [__CLASS__, 'bar'], 100);
		add_action('admin_post_mz_site_lock', [__CLASS__, 'toggle']);
		add_action('admin_menu', [__CLASS__, 'menu']);
	}

	static function htaccess() { return ABSPATH . '.htaccess'; }

	static function rules() {
		return [
			'AuthType Basic',
			'AuthName "MZ Thailand - private"',
			'AuthUserFile ' . self::PASSFILE,
			'Require valid-user',
			'<Files "wp-cron.php">',
			'Satisfy Any',
			'Allow from all',
			'</Files>',
		];
	}

	static function is_locked() {
		$c = @file_get_contents(self::htaccess());
		return $c && preg_match('/# BEGIN ' . self::MARKER . '\s*\n\s*AuthType Basic/', $c);
	}

	static function set($on) {
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$ok = insert_with_markers(self::htaccess(), self::MARKER, $on ? self::rules() : []);
		do_action('litespeed_purge_all');
		return $ok;
	}

	static function url() {
		return wp_nonce_url(admin_url('admin-post.php?action=mz_site_lock'), 'mz_site_lock');
	}

	static function bar($bar) {
		if (!current_user_can('manage_options')) return;
		$on = self::is_locked();
		$bar->add_node([
			'id'    => 'mz-site-lock',
			'title' => $on ? '🔒 เว็บล็อกอยู่ (กดเพื่อเปิดให้ทุกคน)' : '🔓 เว็บเปิดอยู่ (กดเพื่อล็อก)',
			'href'  => self::url(),
		]);
	}

	static function toggle() {
		if (!current_user_can('manage_options')) wp_die('ไม่มีสิทธิ์');
		check_admin_referer('mz_site_lock');
		self::set(!self::is_locked());
		wp_safe_redirect(wp_get_referer() ?: admin_url('tools.php?page=mz-site-lock'));
		exit;
	}

	static function menu() {
		add_management_page('ล็อกเว็บ', 'ล็อกเว็บ', 'manage_options', 'mz-site-lock', [__CLASS__, 'page']);
	}

	static function page() {
		$on = self::is_locked();
		echo '<div class="wrap"><h1>ล็อกเว็บด้วยรหัสผ่าน</h1>';
		echo '<p style="font-size:16px">สถานะ: <strong>' . ($on ? '🔒 ล็อกอยู่ คนที่ไม่มีรหัสเข้าเว็บไม่ได้' : '🔓 เปิดอยู่ ทุกคนเข้าเว็บได้') . '</strong></p>';
		echo '<p><a class="button button-primary button-hero" href="' . esc_url(self::url()) . '">' . ($on ? 'ปลดล็อก เปิดเว็บให้ทุกคน' : 'ล็อกเว็บ') . '</a></p>';
		echo '<p>ตอนล็อก ทุกหน้าจะถามชื่อผู้ใช้ <code>mz</code> และรหัสผ่านก่อนเข้า (รวมถึงหน้า wp-admin)</p></div>';
	}
}
MZ_Site_Lock::init();
