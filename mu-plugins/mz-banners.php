<?php
/**
 * Plugin Name: MZ จัดการแบนเนอร์ (แบบง่าย)
 * Description: หน้าจัดการแบนเนอร์แบบง่ายสำหรับลูกค้า เปลี่ยนรูป ลิงก์ วันหมดอายุ เพิ่ม/ลบสไลด์ โดยใช้ข้อมูลของ Advanced Ads เดิม
 * Version: 1.1.0
 *
 * วางไว้ใน wp-content/mu-plugins/ (ทำงานอัตโนมัติ ปิดไม่ได้จากหน้าปลั๊กอิน)
 * ลบไฟล์นี้ได้ทุกเมื่อ แบนเนอร์บนหน้าเว็บยังทำงานตามเดิม เพราะข้อมูลอยู่ใน Advanced Ads
 */

defined( 'ABSPATH' ) || exit;

final class MZ_Banner_Manager {

	const SLUG       = 'mz-banners';
	const CAP        = 'mz_manage_banners'; // ผู้ดูแล บรรณาธิการ และผู้ใช้ใน USERS.
	const MAX_SLIDES = 10;

	/** ผู้ใช้เพิ่มเติม (username) ที่ให้จัดการแบนเนอร์ได้ แม้เป็นผู้เขียน. */
	const USERS = array( 'mz-thailand' );

	/** ให้สิทธิ์ mz_manage_banners กับผู้ดูแล/บรรณาธิการ และผู้ใช้ใน USERS. */
	public static function grant_cap( $allcaps, $caps, $args, $user ) {
		if ( in_array( self::CAP, (array) $caps, true ) ) {
			if ( ! empty( $allcaps['edit_others_posts'] ) || ( $user instanceof WP_User && in_array( $user->user_login, self::USERS, true ) && ! empty( $allcaps['upload_files'] ) ) ) {
				$allcaps[ self::CAP ] = true;
			}
		}
		return $allcaps;
	}

	/**
	 * ตำแหน่งที่รู้จัก (group id ของ Advanced Ads => รายละเอียดที่ลูกค้าเข้าใจ).
	 * กลุ่มอื่นที่สร้างเพิ่มใน Advanced Ads จะแสดงต่อท้ายอัตโนมัติ.
	 */
	public static function positions() {
		return array(
			2  => array(
				'title' => 'แบนเนอร์ใหญ่ใต้เมนู (สไลด์)',
				'where' => 'หน้าแรก ใต้แถบเมนูด้านบนสุด เลื่อนเปลี่ยนรูปเองทุก 5 วินาที',
				'size'  => '1600 × 270 px',
			),
			15 => array(
				'title' => 'แบนเนอร์ใต้สไลด์ (ภาพนิ่ง)',
				'where' => 'หน้าแรก ต่อจากแบนเนอร์สไลด์ด้านบน แสดงรูปเต็มความกว้าง ไม่เลื่อน',
				'size'  => '1600 × 540 px (รูปสัดส่วนอื่นจะถูกครอปตรงกลางให้พอดี)',
			),
			9  => array(
				'title' => 'แบนเนอร์กลางหน้าแรก',
				'where' => 'หน้าแรก ระหว่างหมวด "รถใหม่ไฮไลต์" กับ "โปรโมชั่น"',
				'size'  => '1600 × 270 px',
			),
			11 => array(
				'title' => 'แบนเนอร์ข้าง (Sidebar)',
				'where' => 'คอลัมน์ขวาของทุกหน้า ใต้กล่อง "ติดตามเรา" (บนมือถือจะอยู่ท้ายเนื้อหา)',
				'size'  => '300 × 250 px',
			),
			10 => array(
				'title' => 'แบนเนอร์ล่างก่อน Footer',
				'where' => 'ท้ายทุกหน้า เหนือส่วน Footer',
				'size'  => '1600 × 270 px',
			),
		);
	}

	public static function init() {
		add_filter( 'user_has_cap', array( __CLASS__, 'grant_cap' ), 10, 4 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_mz_banners_save', array( __CLASS__, 'save' ) );
	}

	private static function ready() {
		return function_exists( 'wp_advads_get_group' ) && function_exists( 'wp_advads_get_ad' ) && function_exists( 'wp_advads_create_new_ad' );
	}

	public static function menu() {
		$hook = add_menu_page( 'จัดการแบนเนอร์', 'แบนเนอร์', self::CAP, self::SLUG, array( __CLASS__, 'render' ), 'dashicons-format-gallery', 3 );
		add_action( 'load-' . $hook, array( __CLASS__, 'assets' ) );
	}

	public static function assets() {
		add_action( 'admin_enqueue_scripts', function () {
			wp_enqueue_media();
		} );
	}

	/** รายการกลุ่มตามลำดับที่จะแสดง. */
	private static function group_ids() {
		$ids = array_keys( self::positions() );
		$terms = get_terms( array( 'taxonomy' => 'advanced_ads_groups', 'hide_empty' => false, 'fields' => 'ids' ) );
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $tid ) {
				if ( ! in_array( (int) $tid, $ids, true ) ) {
					$ids[] = (int) $tid;
				}
			}
		}
		return $ids;
	}

	/** id ของแบนเนอร์ในกลุ่ม เรียงตามลำดับที่แสดง. */
	private static function group_ad_ids( $group ) {
		$weights = (array) $group->get_ad_weights( 'edit' );
		arsort( $weights );
		return array_map( 'intval', array_keys( $weights ) );
	}

	private static function ad_groups( $ad_id ) {
		$terms = wp_get_object_terms( $ad_id, 'advanced_ads_groups', array( 'fields' => 'ids' ) );
		return is_wp_error( $terms ) ? array() : array_map( 'intval', $terms );
	}

	/* ---------------------------------------------------------------- หน้าจอ */

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		echo '<div class="wrap mzb">';
		self::styles();
		echo '<h1 class="mzb-h1"><span class="dashicons dashicons-format-gallery"></span> จัดการแบนเนอร์</h1>';

		if ( ! self::ready() ) {
			echo '<div class="notice notice-error"><p>ต้องเปิดใช้ปลั๊กอิน Advanced Ads ก่อน หน้านี้จึงจะใช้งานได้</p></div></div>';
			return;
		}

		$msg = isset( $_GET['mzb'] ) ? sanitize_key( $_GET['mzb'] ) : '';
		if ( 'saved' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p><strong>บันทึกแล้ว</strong> หน้าเว็บอัปเดตเรียบร้อย <a href="' . esc_url( home_url( '/' ) ) . '" target="_blank">เปิดดูหน้าเว็บ ↗</a></p></div>';
		} elseif ( 'error' === $msg ) {
			echo '<div class="notice notice-error"><p>บันทึกไม่สำเร็จ ลองอีกครั้ง</p></div>';
		}

		echo '<div class="mzb-help"><strong>วิธีใช้:</strong> '
			. '1) กด <b>เปลี่ยนรูป</b> เพื่อเลือกรูปจากคลังสื่อหรืออัปโหลดใหม่ '
			. '2) ใส่ <b>ลิงก์</b> ที่จะไปเมื่อคนกดแบนเนอร์ '
			. '3) ใส่ <b>วันหมดอายุ</b> ถ้าต้องการให้แบนเนอร์หายไปเอง (เว้นว่าง = แสดงตลอด) '
			. '4) กด <b>บันทึก</b> ของตำแหน่งนั้น</div>';
		do_action( 'mz_banners_after_help' ); // ปุ่มสถิติ (mz-banner-stats.php).

		$positions = self::positions();
		foreach ( self::group_ids() as $gid ) {
			$group = wp_advads_get_group( $gid );
			if ( ! $group ) {
				continue;
			}
			$info   = isset( $positions[ $gid ] ) ? $positions[ $gid ] : array( 'title' => $group->get_name(), 'where' => 'ตำแหน่งเพิ่มเติม (ตั้งค่าใน Advanced Ads)', 'size' => '' );
			$slider = $group->is_type( 'ordered' ) || $group->is_type( 'slider' );
			$ads    = self::group_ad_ids( $group );

			echo '<form class="mzb-card" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="mz_banners_save"><input type="hidden" name="group_id" value="' . (int) $gid . '">';
			wp_nonce_field( 'mz_banners_save_' . $gid );
			echo '<div class="mzb-card__head"><div><h2>' . esc_html( $info['title'] ) . '</h2>';
			echo '<p class="mzb-where">📍 ' . esc_html( $info['where'] ) . '</p></div>';
			echo '<div class="mzb-meta">';
			if ( $info['size'] ) {
				echo '<span class="mzb-pill">ขนาดรูปที่แนะนำ ' . esc_html( $info['size'] ) . '</span>';
			}
			echo '<span class="mzb-pill">' . ( $slider ? 'หลายรูป = เลื่อนเป็นสไลด์ ตามลำดับ' : 'หลายรูป = สุ่มแสดงทีละรูป' ) . '</span>';
			echo '</div></div>';

			echo '<ol class="mzb-list" data-slider="' . ( $slider ? 1 : 0 ) . '">';
			$i = 0;
			foreach ( $ads as $ad_id ) {
				$ad = wp_advads_get_ad( $ad_id );
				if ( ! $ad || 'trash' === get_post_status( $ad_id ) ) {
					continue;
				}
				self::row( $i++, $ad, $gid );
			}
			echo '</ol>';
			if ( 0 === $i ) {
				echo '<p class="mzb-empty">ยังไม่มีแบนเนอร์ในตำแหน่งนี้ กด "เพิ่มรูป" ด้านล่าง</p>';
			}
			echo '<div class="mzb-foot">';
			echo '<button type="button" class="button mzb-add">＋ เพิ่ม' . ( $slider ? 'สไลด์' : 'รูป' ) . '</button>';
			echo '<button type="submit" class="button button-primary button-hero mzb-save">บันทึก</button>';
			echo '</div>';
			echo '<template class="mzb-tpl">';
			self::row( '__i__', null, $gid );
			echo '</template>';
			echo '</form>';
		}

		echo '<p class="mzb-adv">ต้องการตั้งค่าขั้นสูง (เงื่อนไขการแสดง ฯลฯ) ใช้ได้ที่เมนู <a href="' . esc_url( admin_url( 'admin.php?page=advanced-ads' ) ) . '">Advanced Ads</a> ตามเดิม</p>';
		echo '</div>';
		self::script();
	}

	private static function row( $i, $ad, $gid ) {
		$id       = $ad ? $ad->get_id() : 0;
		$is_image = ! $ad || $ad->is_type( 'image' );
		$image_id = ( $ad && $is_image ) ? (int) $ad->get_image_id( 'edit' ) : 0;
		$url      = $ad ? $ad->get_url( 'edit' ) : '';
		$expiry   = $ad ? (int) $ad->get_expiry_date( 'edit' ) : 0;
		$thumb    = $image_id ? wp_get_attachment_image_url( $image_id, 'medium_large' ) : '';
		$date     = $expiry > 0 ? wp_date( 'Y-m-d', $expiry ) : '';
		$name     = 'slides[' . $i . ']';

		$badge = '<span class="mzb-badge is-new">ใหม่</span>';
		if ( $ad ) {
			$status = get_post_status( $id );
			if ( ! $is_image ) {
				$badge = '<span class="mzb-badge is-off">แบนเนอร์ชนิดอื่น</span>';
			} elseif ( $expiry > 0 && $expiry <= time() ) {
				$badge = '<span class="mzb-badge is-off">หมดอายุแล้ว (ไม่แสดง)</span>';
			} elseif ( 'publish' !== $status ) {
				$badge = '<span class="mzb-badge is-off">ปิดอยู่</span>';
			} elseif ( $expiry > 0 ) {
				$days  = (int) ceil( ( $expiry - time() ) / DAY_IN_SECONDS );
				$badge = '<span class="mzb-badge is-warn">กำลังแสดง · เหลืออีก ' . $days . ' วัน</span>';
			} else {
				$badge = '<span class="mzb-badge is-on">กำลังแสดง</span>';
			}
			$badge = apply_filters( 'mz_banners_row_badge', $badge, $id ); // ยอด 30 วัน (mz-banner-stats.php).
			$others = array_diff( self::ad_groups( $id ), array( (int) $gid ) );
			if ( $others ) {
				$badge .= ' <span class="mzb-badge is-info" title="รูปนี้ถูกใช้ในตำแหน่งอื่นด้วย เมื่อแก้แล้วกดบันทึก ระบบจะแยกเป็นของตำแหน่งนี้ ไม่กระทบตำแหน่งอื่น">ใช้ร่วมกับตำแหน่งอื่น</span>';
			}
		}

		echo '<li class="mzb-row">';
		echo '<input type="hidden" name="' . esc_attr( $name ) . '[ad_id]" value="' . (int) $id . '">';
		echo '<input type="hidden" class="mzb-img-id" name="' . esc_attr( $name ) . '[image_id]" value="' . (int) $image_id . '">';
		echo '<div class="mzb-num"></div>';
		echo '<div class="mzb-thumb' . ( $thumb ? '' : ' is-empty' ) . '">';
		echo $thumb ? '<img src="' . esc_url( $thumb ) . '" alt="">' : '<span>ยังไม่มีรูป</span>';
		echo '</div>';
		echo '<div class="mzb-fields">';
		echo '<div class="mzb-badges">' . $badge . '</div>'; // phpcs:ignore -- built above with escaped parts.
		if ( $is_image ) {
			echo '<button type="button" class="button mzb-pick">🖼️ ' . ( $thumb ? 'เปลี่ยนรูป' : 'เลือกรูป' ) . '</button>';
		} else {
			echo '<p class="description">แบนเนอร์นี้ไม่ใช่รูปภาพ แก้ได้ใน Advanced Ads เท่านั้น (จะคงไว้ตามเดิม)</p>';
			echo '<input type="hidden" name="' . esc_attr( $name ) . '[keep]" value="1">';
		}
		echo '<label>ลิงก์เมื่อกดแบนเนอร์<input type="url" class="regular-text" name="' . esc_attr( $name ) . '[url]" value="' . esc_attr( $url ) . '" placeholder="https://..." ' . ( $is_image ? '' : 'readonly' ) . '></label>';
		echo '<label>วันหมดอายุ <small>(เว้นว่าง = แสดงตลอด)</small><span class="mzb-date"><input type="date" name="' . esc_attr( $name ) . '[expiry]" value="' . esc_attr( $date ) . '" ' . ( $is_image ? '' : 'readonly' ) . '>';
		echo '<button type="button" class="button-link mzb-clear-date">ล้างวันที่</button></span></label>';
		echo '</div>';
		echo '<div class="mzb-actions">';
		echo '<button type="button" class="button mzb-up" title="เลื่อนขึ้น">▲</button>';
		echo '<button type="button" class="button mzb-down" title="เลื่อนลง">▼</button>';
		echo '<button type="button" class="button mzb-del" title="ลบรูปนี้ออกจากตำแหน่งนี้">ลบ</button>';
		echo '</div>';
		echo '</li>';
	}

	/* ---------------------------------------------------------------- บันทึก */

	public static function save() {
		$gid = isset( $_POST['group_id'] ) ? absint( $_POST['group_id'] ) : 0;
		if ( ! current_user_can( self::CAP ) || ! $gid || ! check_admin_referer( 'mz_banners_save_' . $gid ) || ! self::ready() ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$back  = admin_url( 'admin.php?page=' . self::SLUG );
		$group = wp_advads_get_group( $gid );
		if ( ! $group ) {
			wp_safe_redirect( add_query_arg( 'mzb', 'error', $back ) );
			exit;
		}

		$old_ids = self::group_ad_ids( $group );
		$rows    = isset( $_POST['slides'] ) && is_array( $_POST['slides'] ) ? wp_unslash( $_POST['slides'] ) : array();
		$rows    = array_slice( array_values( $rows ), 0, self::MAX_SLIDES );
		$slider  = $group->is_type( 'ordered' ) || $group->is_type( 'slider' );
		$title   = $group->get_name();
		$new_ids = array();

		foreach ( $rows as $row ) {
			$ad_id    = absint( $row['ad_id'] ?? 0 );
			$image_id = absint( $row['image_id'] ?? 0 );

			// แบนเนอร์ชนิดอื่น (ไม่ใช่รูป) เก็บไว้ตามเดิม.
			if ( ! empty( $row['keep'] ) && $ad_id && in_array( $ad_id, $old_ids, true ) ) {
				$new_ids[] = $ad_id;
				continue;
			}
			if ( ! $image_id || ! wp_attachment_is_image( $image_id ) ) {
				continue; // ไม่มีรูป = ไม่บันทึก.
			}

			$url = esc_url_raw( trim( (string) ( $row['url'] ?? '' ) ) );
			if ( '' === $url && $slider ) {
				$url = home_url( '/' ); // สไลด์ต้องมีลิงก์จึงจะเลื่อนได้.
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

			$ad = ( $ad_id && in_array( $ad_id, $old_ids, true ) ) ? wp_advads_get_ad( $ad_id ) : null;
			if ( $ad && ! $ad->is_type( 'image' ) ) {
				$ad = null;
			}
			// ถ้ารูปนี้ใช้ร่วมกับตำแหน่งอื่น ให้แยกเป็นแบนเนอร์ใหม่ เพื่อไม่ให้ตำแหน่งอื่นเปลี่ยนตาม.
			if ( $ad && array_diff( self::ad_groups( $ad->get_id() ), array( $gid ) ) ) {
				$src = $ad;
				$ad  = null;
			} else {
				$src = null;
			}
			if ( ! $ad ) {
				$ad = wp_advads_create_new_ad( 'image' );
				if ( ! $ad ) {
					continue;
				}
				$ad->set_title( $title . ' – ' . wp_date( 'j M Y H:i' ) );
				$ad->set_position( $src ? $src->get_prop( 'position', 'edit' ) : 'center_nofloat' );
				if ( $src ) {
					$ad->set_margin( (array) $src->get_prop( 'margin', 'edit' ) );
				}
			}

			$meta = wp_get_attachment_metadata( $image_id );
			$ad->set_image_id( $image_id );
			if ( ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
				$ad->set_width( (int) $meta['width'] );
				$ad->set_height( (int) $meta['height'] );
			}
			$ad->set_url( $url );
			$ad->set_expiry_date( $expiry );
			$ad->set_status( ( $expiry > 0 && $expiry <= time() ) ? 'advanced_ads_expired' : 'publish' );
			$saved = $ad->save();
			if ( $saved ) {
				$new_ids[] = (int) $saved;
			}
		}

		// ลำดับ: สไลด์เรียงตามที่จัดไว้ / ตำแหน่งสุ่มให้น้ำหนักเท่ากัน.
		$weights = array();
		$n       = 0;
		foreach ( $new_ids as $id ) {
			$weights[ $id ] = $slider ? max( 1, 10 - $n ) : 10;
			++$n;
		}
		$group->set_ad_weights( $weights );
		$group->save();

		// รูปที่ถูกลบออกและไม่ได้ใช้ที่ไหนแล้ว ย้ายไปถังขยะ (กู้คืนได้ใน Advanced Ads > ถังขยะ).
		foreach ( array_diff( $old_ids, $new_ids ) as $removed ) {
			if ( ! self::ad_groups( $removed ) ) {
				wp_trash_post( $removed );
			}
		}

		do_action( 'litespeed_purge_all' );
		wp_safe_redirect( add_query_arg( 'mzb', 'saved', $back ) . '#mzb-g' . $gid );
		exit;
	}

	/* ---------------------------------------------------------------- CSS / JS */

	private static function styles() {
		?>
<style>
.mzb{max-width:1100px}
.mzb-h1{display:flex;align-items:center;gap:8px;font-size:26px!important}
.mzb-h1 .dashicons{font-size:30px;width:30px;height:30px;color:#c8102e}
.mzb-help{background:#fff8e5;border:1px solid #f0d58a;border-radius:10px;padding:12px 16px;margin:14px 0 20px;line-height:1.9;font-size:14px}
.mzb-card{background:#fff;border:1px solid #dcdcde;border-radius:14px;padding:20px 22px;margin:0 0 22px;box-shadow:0 1px 2px rgba(0,0,0,.04)}
.mzb-card__head{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;border-bottom:1px solid #f0f0f1;padding-bottom:12px;margin-bottom:12px}
.mzb-card h2{margin:0 0 4px;font-size:19px}
.mzb-where{margin:0;color:#50575e;font-size:13px}
.mzb-meta{display:flex;flex-direction:column;gap:6px;align-items:flex-end}
.mzb-pill{background:#f0f6fc;color:#0a4b78;border-radius:999px;padding:3px 10px;font-size:12px;white-space:nowrap}
.mzb-list{list-style:none;margin:0;padding:0;counter-reset:mzb}
.mzb-row{display:grid;grid-template-columns:34px 260px 1fr auto;gap:16px;align-items:center;padding:14px 0;border-bottom:1px dashed #e0e0e0;counter-increment:mzb}
.mzb-row:last-child{border-bottom:0}
.mzb-num:before{content:counter(mzb);display:inline-flex;width:30px;height:30px;border-radius:50%;background:#1d2327;color:#fff;font-weight:700;align-items:center;justify-content:center}
.mzb-list[data-slider="0"] .mzb-num:before{background:#8c8f94}
.mzb-thumb{width:260px;aspect-ratio:16/5;border-radius:8px;overflow:hidden;background:#f6f7f7;border:1px solid #e0e0e0;display:flex;align-items:center;justify-content:center;cursor:pointer}
.mzb-thumb img{width:100%;height:100%;object-fit:contain;background:#111}
.mzb-thumb.is-empty span{color:#8c8f94}
.mzb-fields{display:flex;flex-direction:column;gap:8px}
.mzb-fields label{display:flex;flex-direction:column;gap:3px;font-weight:600;font-size:13px}
.mzb-fields input[type=url]{width:100%;max-width:480px}
.mzb-date{display:flex;gap:10px;align-items:center}
.mzb-pick{align-self:flex-start}
.mzb-actions{display:flex;flex-direction:column;gap:6px}
.mzb-del{color:#b32d2e!important;border-color:#e3a5a5!important}
.mzb-badge{display:inline-block;border-radius:999px;padding:2px 10px;font-size:12px;font-weight:600}
.mzb-badge.is-on{background:#e6f4ea;color:#1e7e34}.mzb-badge.is-warn{background:#fff4e5;color:#9a5b00}
.mzb-badge.is-off{background:#fbeaea;color:#b32d2e}.mzb-badge.is-new{background:#e5f0ff;color:#0a4b78}.mzb-badge.is-info{background:#f0f0f1;color:#50575e}
.mzb-foot{display:flex;justify-content:space-between;align-items:center;margin-top:14px;gap:10px}
.mzb-empty{color:#8c8f94;font-style:italic}
.mzb-adv{color:#646970}
@media (max-width:782px){
 .mzb-card{padding:14px}
 .mzb-meta{align-items:flex-start}
 .mzb-row{grid-template-columns:30px 1fr;gap:10px}
 .mzb-thumb{width:100%;grid-column:2}
 .mzb-fields{grid-column:1/-1}
 .mzb-actions{grid-column:1/-1;flex-direction:row}
 .mzb-actions .button{flex:1}
 .mzb-foot{flex-direction:column-reverse;align-items:stretch}
 .mzb-foot .button{width:100%;text-align:center}
}
</style>
		<?php
	}

	private static function script() {
		?>
<script>
(function($){
	function renumber($list){
		$list.children('.mzb-row').each(function(i){
			$(this).find('[name^="slides["]').each(function(){
				this.name=this.name.replace(/^slides\[[^\]]*\]/,'slides['+i+']');
			});
		});
	}
	function pick($row){
		var frame=wp.media({title:'เลือกรูปแบนเนอร์',button:{text:'ใช้รูปนี้'},library:{type:'image'},multiple:false});
		frame.on('select',function(){
			var a=frame.state().get('selection').first().toJSON();
			var src=(a.sizes&&(a.sizes.medium_large||a.sizes.large||a.sizes.full)||a).url;
			$row.find('.mzb-img-id').val(a.id);
			$row.find('.mzb-thumb').removeClass('is-empty').html('<img src="'+src+'" alt="">');
			$row.find('.mzb-pick').text('🖼️ เปลี่ยนรูป');
			$row.closest('form').addClass('is-dirty');
		});
		frame.open();
	}
	$(document).on('click','.mzb-pick,.mzb-thumb',function(){var $r=$(this).closest('.mzb-row');if($r.find('.mzb-pick').length)pick($r);});
	$(document).on('click','.mzb-add',function(){
		var $f=$(this).closest('form'),$list=$f.find('.mzb-list');
		if($list.children().length>=<?php echo (int) self::MAX_SLIDES; ?>){alert('ใส่ได้สูงสุด <?php echo (int) self::MAX_SLIDES; ?> รูปต่อตำแหน่ง');return;}
		var $row=$($f.find('template.mzb-tpl').html());
		$list.append($row);$f.find('.mzb-empty').remove();renumber($list);pick($row);
	});
	$(document).on('click','.mzb-del',function(){
		if(!confirm('ลบรูปนี้ออกจากตำแหน่งนี้? (มีผลเมื่อกดบันทึก)'))return;
		var $list=$(this).closest('.mzb-list');$(this).closest('.mzb-row').remove();renumber($list);
		$list.closest('form').addClass('is-dirty');
	});
	$(document).on('click','.mzb-up,.mzb-down',function(){
		var $r=$(this).closest('.mzb-row');
		if($(this).hasClass('mzb-up'))$r.prev().before($r);else $r.next().after($r);
		renumber($r.parent());$r.closest('form').addClass('is-dirty');
	});
	$(document).on('click','.mzb-clear-date',function(){$(this).siblings('input').val('');$(this).closest('form').addClass('is-dirty');});
	$(document).on('change input','.mzb-card input',function(){$(this).closest('form').addClass('is-dirty');});
	$(document).on('submit','.mzb-card',function(){$(this).removeClass('is-dirty');$(this).find('.mzb-save').prop('disabled',true).text('กำลังบันทึก…');});
	$(window).on('beforeunload',function(){if($('.mzb-card.is-dirty').length)return 'ยังไม่ได้บันทึก';});
	$('.mzb-card').each(function(){this.id='mzb-g'+$(this).find('[name=group_id]').val();});
})(jQuery);
</script>
		<?php
	}
}

MZ_Banner_Manager::init();
