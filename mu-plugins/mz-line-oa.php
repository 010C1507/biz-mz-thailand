<?php
/**
 * Plugin Name: MZ LINE OA (แจ้งเตือนบทความใหม่)
 * Description: ส่งบทความใหม่ให้ผู้ติดตาม LINE Official Account เป็นการ์ด Flex Message (ภาพปก หัวข้อ สรุปสั้น ปุ่ม "อ่านต่อ") อัตโนมัติเมื่อเผยแพร่ หรือกดส่งเอง
 * Version: 1.0.0
 *
 * วางไว้ใน wp-content/mu-plugins/ เมนู: wp-admin > Package Control > LINE OA (เฉพาะ Administrator)
 * ลูกค้าแต่ละเว็บใช้ LINE OA ของตัวเอง: วาง Channel access token (long-lived) จาก LINE Developers > Messaging API
 *   หรือกำหนดใน wp-config.php: define( 'MZ_LINE_TOKEN', '...' ); (ค่านี้ชนะค่าในหน้าตั้งค่า และไม่ถูกเก็บในฐานข้อมูล)
 * โหมด (option mz_line_oa['mode'], เปลี่ยนได้จาก Package Control ด้วย):
 *   auto   = เผยแพร่บทความแล้วรอ N นาที (รวมบทความที่ออกช่วงเดียวกันเป็น carousel ข้อความเดียว) แล้วส่ง
 *   manual = ไม่ส่งเอง มีปุ่ม "ส่ง LINE ตอนนี้" ในหน้าแก้ไขบทความ
 *   off    = ปิด (ค่าเริ่มต้น)
 * ผู้รับ: all = ทุกคนที่ติดตาม (broadcast, นับโควตาตามจำนวนผู้ติดตาม) / test = เฉพาะ User ID ที่ใส่ไว้ (ค่าเริ่มต้น ใช้ลองก่อน)
 * บทความที่ส่งแล้วมี post meta _mz_line_sent (เวลา) จึงไม่ส่งซ้ำ ติ๊ก "ไม่ต้องส่ง LINE" ในบทความ = meta _mz_line_skip
 * คิว: option mz_line_queue, ประวัติ 30 ครั้งล่าสุด: option mz_line_log, cron hook mz_line_send_queue
 * ถอนการติดตั้ง: ลบไฟล์นี้ แล้วลบ option mz_line_oa, mz_line_queue, mz_line_log ได้ถ้าต้องการ
 */

defined( 'ABSPATH' ) || exit;

final class MZ_Line_OA {

	const VERSION = '1.0.0';
	const OPT     = 'mz_line_oa';
	const QUEUE   = 'mz_line_queue';
	const LOG     = 'mz_line_log';
	const HOOK    = 'mz_line_send_queue';
	const CAP     = 'manage_options';
	const SLUG    = 'mz-line-oa';
	const API     = 'https://api.line.me';
	const COLOR   = '#e30613'; // --mz-accent ของเว็บ.
	const MAX_BUBBLES = 10;    // carousel รับได้ 12 เผื่อไว้.

	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_publish' ), 10, 3 );
		add_action( self::HOOK, array( __CLASS__, 'process_queue' ) );
		add_action( 'add_meta_boxes_post', array( __CLASS__, 'add_box' ) );
		add_action( 'save_post_post', array( __CLASS__, 'save_box' ), 10, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_mz_line_save', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_mz_line_test', array( __CLASS__, 'send_test' ) );
		add_action( 'admin_post_mz_line_check', array( __CLASS__, 'check_token' ) );
		add_action( 'admin_post_mz_line_send_now', array( __CLASS__, 'send_now' ) );
	}

	/* ------------------------------------------------------------ ตั้งค่า */

	public static function defaults() {
		return array(
			'mode'     => 'off',
			'audience' => 'test',
			'test_ids' => array(),
			'token'    => '',
			'delay'    => 5,
			'label'    => 'อ่านต่อ',
			'utm'      => 1,
			'fallback' => '',
		);
	}

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return array_merge( self::defaults(), is_array( $s ) ? $s : array() );
	}

	public static function mode() {
		$m = self::settings()['mode'];
		return in_array( $m, array( 'auto', 'manual', 'off' ), true ) ? $m : 'off';
	}

	/** ใช้โดย Package Control. */
	public static function set_mode( $mode ) {
		if ( ! in_array( $mode, array( 'auto', 'manual', 'off' ), true ) ) {
			return false;
		}
		$s         = self::settings();
		$s['mode'] = $mode;
		update_option( self::OPT, $s, false );
		if ( 'off' === $mode ) {
			wp_clear_scheduled_hook( self::HOOK );
		} elseif ( 'auto' === $mode && self::queue() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::HOOK );
		}
		return true;
	}

	public static function token() {
		if ( defined( 'MZ_LINE_TOKEN' ) && MZ_LINE_TOKEN ) {
			return (string) MZ_LINE_TOKEN;
		}
		return (string) self::settings()['token'];
	}

	/** ข้อความสั้นสำหรับ Package Control (ไม่มีข้อมูลลับ). */
	public static function summary() {
		$s = self::settings();
		if ( '' === self::token() ) {
			return 'ยังไม่ได้ใส่ Channel access token';
		}
		return 'ผู้รับ: ' . ( 'all' === $s['audience'] ? 'ทุกคนที่ติดตาม' : 'เฉพาะผู้ทดสอบ (' . count( $s['test_ids'] ) . ' คน)' );
	}

	/* ------------------------------------------------------------ คิว */

	public static function queue() {
		$q = get_option( self::QUEUE, array() );
		return is_array( $q ) ? array_values( array_unique( array_map( 'intval', $q ) ) ) : array();
	}

	private static function set_queue( $q ) {
		update_option( self::QUEUE, array_values( array_unique( array_map( 'intval', $q ) ) ), false );
	}

	public static function on_publish( $new, $old, $post ) {
		if ( 'publish' !== $new || 'publish' === $old || 'post' !== $post->post_type || 'auto' !== self::mode() ) {
			return;
		}
		if ( get_post_meta( $post->ID, '_mz_line_sent', true ) || post_password_required( $post ) ) {
			return;
		}
		$q   = self::queue();
		$q[] = (int) $post->ID;
		self::set_queue( $q );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			$delay = max( 1, (int) self::settings()['delay'] );
			wp_schedule_single_event( time() + $delay * MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	/** บทความที่ยังควรส่ง: เผยแพร่อยู่ ไม่ได้ติ๊กข้าม ไม่เคยส่ง ไม่ติดรหัสผ่าน. */
	private static function sendable( $ids, $ignore_sent = false ) {
		$out = array();
		foreach ( $ids as $id ) {
			$p = get_post( $id );
			if ( ! $p || 'post' !== $p->post_type || 'publish' !== $p->post_status || '' !== (string) $p->post_password ) {
				continue;
			}
			if ( ! $ignore_sent && ( get_post_meta( $id, '_mz_line_skip', true ) || get_post_meta( $id, '_mz_line_sent', true ) ) ) {
				continue;
			}
			$out[] = (int) $id;
		}
		return $out;
	}

	public static function process_queue() {
		if ( get_transient( 'mz_line_lock' ) ) {
			return;
		}
		set_transient( 'mz_line_lock', 1, 5 * MINUTE_IN_SECONDS );
		$ids = self::queue();
		self::set_queue( array() );
		if ( 'auto' === self::mode() ) {
			$ids = self::sendable( $ids );
			foreach ( array_chunk( $ids, self::MAX_BUBBLES ) as $chunk ) {
				$r = self::send( $chunk, null, 'auto' );
				if ( ! $r['ok'] && $r['retry'] ) {
					// ส่งไม่ผ่านชั่วคราว (เครือข่าย/LINE ล่ม): คืนเข้าคิว ลองใหม่ใน 15 นาที.
					self::set_queue( array_merge( self::queue(), $chunk ) );
					wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::HOOK );
				}
			}
		}
		delete_transient( 'mz_line_lock' );
	}

	/* ------------------------------------------------------------ ข้อความ LINE */

	/** URL บทความ (+UTM) ที่ไม่ยาวเกิน 1000 ตัวอักษร (ลิงก์ภาษาไทยถูก encode ยาวมาก). */
	public static function link( $id ) {
		$url = get_permalink( $id );
		if ( strlen( $url ) > 900 ) {
			$url = home_url( '/?p=' . (int) $id );
		}
		if ( self::settings()['utm'] ) {
			$url = add_query_arg( array( 'utm_source' => 'line', 'utm_medium' => 'oa', 'utm_campaign' => 'new_post' ), $url );
		}
		return set_url_scheme( $url, 'https' );
	}

	/** ภาพปก JPEG/PNG แบบ https (LINE ไม่รับ WebP) หรือ '' ถ้าไม่มี. */
	public static function image( $id ) {
		$thumb = get_post_thumbnail_id( $id );
		if ( $thumb && in_array( get_post_mime_type( $thumb ), array( 'image/jpeg', 'image/png' ), true ) ) {
			$url = wp_get_attachment_image_url( $thumb, 'large' );
			if ( $url ) {
				return set_url_scheme( $url, 'https' );
			}
		}
		$fb = (string) self::settings()['fallback'];
		return preg_match( '#^https://\S+\.(jpe?g|png)(\?\S*)?$#i', $fb ) ? $fb : '';
	}

	private static function cut( $text, $len ) {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) ) ) );
		return mb_strlen( $text ) > $len ? rtrim( mb_substr( $text, 0, $len - 1 ) ) . '…' : $text;
	}

	public static function bubble( $id ) {
		$p       = get_post( $id );
		$title   = self::cut( get_the_title( $p ), 120 );
		$excerpt = self::cut( has_excerpt( $p ) ? $p->post_excerpt : strip_shortcodes( $p->post_content ), 110 );
		$cats    = get_the_category( $id );
		$cat     = $cats ? self::cut( $cats[0]->name, 40 ) : self::cut( get_bloginfo( 'name' ), 40 );
		$link    = self::link( $id );
		$img     = self::image( $id );
		$label   = self::cut( self::settings()['label'], 20 );

		$body = array(
			array( 'type' => 'text', 'text' => $cat ? $cat : 'บทความใหม่', 'size' => 'xs', 'weight' => 'bold', 'color' => self::COLOR ),
			array( 'type' => 'text', 'text' => $title ? $title : '(ไม่มีหัวข้อ)', 'size' => 'lg', 'weight' => 'bold', 'wrap' => true, 'maxLines' => 3, 'color' => '#1f2430' ),
		);
		if ( '' !== $excerpt ) {
			$body[] = array( 'type' => 'text', 'text' => $excerpt, 'size' => 'sm', 'wrap' => true, 'maxLines' => 3, 'color' => '#6b7280' );
		}
		$bubble = array(
			'type'   => 'bubble',
			'size'   => 'mega',
			'body'   => array( 'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'paddingAll' => '16px', 'contents' => $body, 'action' => array( 'type' => 'uri', 'label' => 'open', 'uri' => $link ) ),
			'footer' => array(
				'type'       => 'box',
				'layout'     => 'vertical',
				'paddingAll' => '12px',
				'contents'   => array(
					array( 'type' => 'button', 'style' => 'primary', 'color' => self::COLOR, 'height' => 'sm', 'action' => array( 'type' => 'uri', 'label' => $label ? $label : 'อ่านต่อ', 'uri' => $link ) ),
				),
			),
		);
		if ( $img ) {
			$bubble = array( 'type' => 'bubble', 'size' => 'mega', 'hero' => array( 'type' => 'image', 'url' => $img, 'size' => 'full', 'aspectRatio' => '20:13', 'aspectMode' => 'cover', 'action' => array( 'type' => 'uri', 'label' => 'open', 'uri' => $link ) ) ) + $bubble;
		}
		return $bubble;
	}

	/** ข้อความ Flex 1 ข้อความ: บทความเดียว = bubble, หลายบทความ = carousel. */
	public static function message( $ids ) {
		$ids     = array_slice( array_values( $ids ), 0, self::MAX_BUBBLES );
		$bubbles = array_map( array( __CLASS__, 'bubble' ), $ids );
		$alt     = 1 === count( $ids )
			? 'บทความใหม่: ' . self::cut( get_the_title( $ids[0] ), 200 )
			: count( $ids ) . ' บทความใหม่จาก ' . self::cut( get_bloginfo( 'name' ), 100 );
		return array(
			'type'     => 'flex',
			'altText'  => self::cut( $alt, 400 ),
			'contents' => 1 === count( $bubbles ) ? $bubbles[0] : array( 'type' => 'carousel', 'contents' => $bubbles ),
		);
	}

	/**
	 * ส่งบทความ $ids. $audience: null = ตามตั้งค่า, 'test' = เฉพาะผู้ทดสอบ.
	 * คืน array( ok, msg, retry ). บันทึกประวัติ และ mark _mz_line_sent เมื่อส่งถึงผู้ติดตามทั้งหมด.
	 */
	public static function send( $ids, $audience = null, $by = '' ) {
		$s        = self::settings();
		$audience = $audience ? $audience : $s['audience'];
		$ids      = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		$result   = array( 'ok' => false, 'msg' => '', 'retry' => false );
		if ( ! $ids ) {
			$result['msg'] = 'ไม่มีบทความที่ส่งได้';
		} elseif ( '' === self::token() ) {
			$result['msg'] = 'ยังไม่ได้ใส่ Channel access token';
		} elseif ( 'all' !== $audience && ! $s['test_ids'] ) {
			$result['msg'] = 'ยังไม่ได้ใส่ User ID ผู้ทดสอบ';
		} else {
			$msg = array( self::message( $ids ) );
			if ( 'all' === $audience ) {
				$r = self::api( 'POST', '/v2/bot/message/broadcast', array( 'messages' => $msg ) );
			} elseif ( 1 === count( $s['test_ids'] ) ) {
				$r = self::api( 'POST', '/v2/bot/message/push', array( 'to' => $s['test_ids'][0], 'messages' => $msg ) );
			} else {
				$r = self::api( 'POST', '/v2/bot/message/multicast', array( 'to' => $s['test_ids'], 'messages' => $msg ) );
			}
			$result = array( 'ok' => $r['ok'], 'msg' => $r['ok'] ? 'ส่งแล้ว' : $r['error'], 'retry' => $r['retry'] );
			if ( $r['ok'] && 'all' === $audience ) {
				foreach ( $ids as $id ) {
					update_post_meta( $id, '_mz_line_sent', time() );
				}
			}
		}
		self::log( $ids, $audience, $result, $by );
		return $result;
	}

	/** เรียก LINE API. คืน array( ok, code, data, error, retry ). */
	public static function api( $method, $path, $body = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array( 'Authorization' => 'Bearer ' . self::token() ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type']    = 'application/json';
			$args['headers']['X-Line-Retry-Key'] = wp_generate_uuid4(); // กันส่งซ้ำถ้า LINE ได้รับแล้วแต่ตอบช้า.
			$args['body']                        = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		$res = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'code' => 0, 'data' => null, 'error' => 'เชื่อมต่อ LINE ไม่ได้: ' . $res->get_error_message(), 'retry' => true );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 200 && $code < 300 ) {
			return array( 'ok' => true, 'code' => $code, 'data' => $data, 'error' => '', 'retry' => false );
		}
		$err = is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : 'HTTP ' . $code;
		if ( is_array( $data ) && ! empty( $data['details'] ) ) {
			$d    = $data['details'][0];
			$err .= ' (' . ( isset( $d['property'] ) ? $d['property'] . ': ' : '' ) . ( isset( $d['message'] ) ? $d['message'] : '' ) . ')';
		}
		$hint = array(
			401 => 'Token ไม่ถูกต้องหรือหมดอายุ',
			403 => 'บัญชีนี้ไม่มีสิทธิ์ใช้คำสั่งนี้',
			429 => 'ส่งเกินโควตาข้อความของเดือนนี้ หรือส่งถี่เกินไป',
		);
		if ( isset( $hint[ $code ] ) ) {
			$err = $hint[ $code ] . ': ' . $err;
		}
		return array( 'ok' => false, 'code' => $code, 'data' => $data, 'error' => $err, 'retry' => $code >= 500 );
	}

	private static function log( $ids, $audience, $result, $by ) {
		$log   = get_option( self::LOG, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			't'   => time(),
			'ids' => array_values( $ids ),
			'to'  => $audience,
			'ok'  => (bool) $result['ok'],
			'msg' => (string) $result['msg'],
			'by'  => $by ? $by : (string) get_current_user_id(),
		);
		update_option( self::LOG, array_slice( $log, -30 ), false );
	}

	/** ข้อมูลบัญชี/โควตา (แคช 10 นาที). */
	public static function account( $fresh = false ) {
		if ( '' === self::token() ) {
			return null;
		}
		$cached = get_transient( 'mz_line_account' );
		if ( ! $fresh && is_array( $cached ) ) {
			return $cached;
		}
		$info  = self::api( 'GET', '/v2/bot/info' );
		$out   = array( 'ok' => $info['ok'], 'error' => $info['error'], 'name' => '', 'basic_id' => '', 'quota' => null, 'used' => null, 'followers' => null );
		if ( $info['ok'] ) {
			$out['name']     = isset( $info['data']['displayName'] ) ? (string) $info['data']['displayName'] : '';
			$out['basic_id'] = isset( $info['data']['basicId'] ) ? (string) $info['data']['basicId'] : '';
			$q = self::api( 'GET', '/v2/bot/message/quota' );
			if ( $q['ok'] && isset( $q['data']['type'] ) ) {
				$out['quota'] = 'limited' === $q['data']['type'] ? (int) $q['data']['value'] : -1; // -1 = ไม่จำกัด.
			}
			$c = self::api( 'GET', '/v2/bot/message/quota/consumption' );
			if ( $c['ok'] && isset( $c['data']['totalUsage'] ) ) {
				$out['used'] = (int) $c['data']['totalUsage'];
			}
			$day = wp_date( 'Ymd', time() - DAY_IN_SECONDS );
			$f   = self::api( 'GET', '/v2/bot/insight/followers?date=' . $day );
			if ( $f['ok'] && isset( $f['data']['status'] ) && 'ready' === $f['data']['status'] ) {
				$out['followers'] = isset( $f['data']['targetedReaches'] ) ? (int) $f['data']['targetedReaches'] : (int) $f['data']['followers'];
			}
		}
		set_transient( 'mz_line_account', $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	/* ------------------------------------------------------------ กล่องในหน้าแก้ไขบทความ */

	public static function add_box() {
		if ( 'off' === self::mode() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		add_meta_box( 'mz-line-oa', 'LINE OA', array( __CLASS__, 'render_box' ), 'post', 'side', 'default' );
	}

	public static function render_box( $post ) {
		wp_nonce_field( 'mz_line_box', 'mz_line_box_nonce' );
		$sent = (int) get_post_meta( $post->ID, '_mz_line_sent', true );
		$skip = (bool) get_post_meta( $post->ID, '_mz_line_skip', true );
		if ( $sent ) {
			echo '<p>✅ ส่งให้ผู้ติดตามแล้ว ' . esc_html( wp_date( 'j M Y H:i', $sent ) ) . '</p>';
		} elseif ( in_array( (int) $post->ID, self::queue(), true ) ) {
			echo '<p>⏳ อยู่ในคิว จะส่งภายในไม่กี่นาที</p>';
		} elseif ( 'auto' === self::mode() && 'publish' !== $post->post_status ) {
			echo '<p>จะส่งให้ผู้ติดตาม LINE อัตโนมัติประมาณ ' . (int) self::settings()['delay'] . ' นาทีหลังเผยแพร่</p>';
		}
		if ( ! $sent ) {
			echo '<label><input type="checkbox" name="mz_line_skip" value="1"' . checked( $skip, true, false ) . '> ไม่ต้องส่ง LINE สำหรับบทความนี้</label>';
		}
		if ( 'publish' === $post->post_status && current_user_can( self::CAP ) ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=mz_line_send_now&post=' . (int) $post->ID ), 'mz_line_send_now_' . $post->ID );
			$aud = 'all' === self::settings()['audience'] ? 'ผู้ติดตามทั้งหมด' : 'ผู้ทดสอบ';
			echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html( ( $sent ? 'ส่งซ้ำ' : 'ส่ง LINE ตอนนี้' ) . ' (' . $aud . ')' ) . '</a></p>';
		}
	}

	public static function save_box( $post_id, $post ) {
		if ( ! isset( $_POST['mz_line_box_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['mz_line_box_nonce'] ) ), 'mz_line_box' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! empty( $_POST['mz_line_skip'] ) ) {
			update_post_meta( $post_id, '_mz_line_skip', 1 );
			self::set_queue( array_diff( self::queue(), array( (int) $post_id ) ) );
		} else {
			delete_post_meta( $post_id, '_mz_line_skip' );
		}
	}

	public static function send_now() {
		$id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'mz_line_send_now_' . $id ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$ok = self::sendable( array( $id ), true );
		$r  = $ok ? self::send( $ok ) : array( 'ok' => false, 'msg' => 'บทความยังไม่เผยแพร่ หรือติดรหัสผ่าน' );
		set_transient( 'mz_line_notice_' . get_current_user_id(), $r, 60 );
		wp_safe_redirect( add_query_arg( 'mzline', $r['ok'] ? 'sent' : 'fail', get_edit_post_link( $id, 'url' ) ) );
		exit;
	}

	/* ------------------------------------------------------------ หน้าตั้งค่า */

	public static function menu() {
		$parent = class_exists( 'MZ_Control_Panel' ) ? MZ_Control_Panel::SLUG : 'options-general.php';
		add_submenu_page( $parent, 'LINE OA', 'LINE OA', self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
		add_action( 'admin_notices', array( __CLASS__, 'edit_notice' ) );
	}

	public static function edit_notice() {
		if ( empty( $_GET['mzline'] ) ) {
			return;
		}
		$r = get_transient( 'mz_line_notice_' . get_current_user_id() );
		if ( ! is_array( $r ) ) {
			return;
		}
		delete_transient( 'mz_line_notice_' . get_current_user_id() );
		echo '<div class="notice notice-' . ( $r['ok'] ? 'success' : 'error' ) . ' is-dismissible"><p>LINE OA: ' . esc_html( $r['ok'] ? 'ส่งบทความแล้ว' : 'ส่งไม่สำเร็จ: ' . $r['msg'] ) . '</p></div>';
	}

	private static function back( $code ) {
		wp_safe_redirect( add_query_arg( 'mzl', $code, admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	public static function save_settings() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'mz_line_save' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$s   = self::settings();
		$in  = wp_unslash( $_POST );
		$bad = array();

		$mode = isset( $in['mode'] ) ? sanitize_key( $in['mode'] ) : $s['mode'];
		$s['audience'] = isset( $in['audience'] ) && 'all' === $in['audience'] ? 'all' : 'test';
		$s['delay']    = isset( $in['delay'] ) && in_array( (int) $in['delay'], array( 1, 5, 15, 30, 60 ), true ) ? (int) $in['delay'] : 5;
		$s['label']    = isset( $in['label'] ) && '' !== trim( $in['label'] ) ? self::cut( sanitize_text_field( $in['label'] ), 20 ) : 'อ่านต่อ';
		$s['utm']      = empty( $in['utm'] ) ? 0 : 1;
		$fb            = isset( $in['fallback'] ) ? esc_url_raw( trim( $in['fallback'] ) ) : '';
		if ( '' !== $fb && ! preg_match( '#^https://\S+\.(jpe?g|png)(\?\S*)?$#i', $fb ) ) {
			$bad[] = 'fallback';
			$fb    = $s['fallback'];
		}
		$s['fallback'] = $fb;

		$ids = array();
		foreach ( preg_split( '/[\s,]+/', isset( $in['test_ids'] ) ? (string) $in['test_ids'] : '', -1, PREG_SPLIT_NO_EMPTY ) as $uid ) {
			if ( preg_match( '/^U[0-9a-f]{32}$/', $uid ) ) {
				$ids[] = $uid;
			} else {
				$bad[] = 'ids';
			}
		}
		$s['test_ids'] = array_slice( array_values( array_unique( $ids ) ), 0, 20 );

		if ( ! empty( $in['token_clear'] ) ) {
			$s['token'] = '';
		} elseif ( isset( $in['token'] ) && '' !== trim( $in['token'] ) ) {
			$tok = preg_replace( '/\s+/', '', $in['token'] );
			if ( preg_match( '#^[A-Za-z0-9+/=._-]{20,}$#', $tok ) ) {
				$s['token'] = $tok;
			} else {
				$bad[] = 'token';
			}
		}
		update_option( self::OPT, $s, false );
		self::set_mode( $mode );
		delete_transient( 'mz_line_account' );
		self::back( $bad ? 'bad-' . implode( '-', array_unique( $bad ) ) : 'saved' );
	}

	public static function check_token() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'mz_line_check' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$a = self::account( true );
		self::back( $a && $a['ok'] ? 'token-ok' : 'token-fail' );
	}

	public static function send_test() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'mz_line_test' ) ) {
			wp_die( 'ไม่มีสิทธิ์ทำรายการนี้' );
		}
		$n   = isset( $_POST['count'] ) && 3 === (int) $_POST['count'] ? 3 : 1;
		$ids = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => $n, 'fields' => 'ids', 'has_password' => false ) );
		$r   = self::send( $ids, 'test' );
		set_transient( 'mz_line_notice_' . get_current_user_id(), $r, 60 );
		self::back( $r['ok'] ? 'test-ok' : 'test-fail' );
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'ไม่มีสิทธิ์เข้าหน้านี้' );
		}
		$s     = self::settings();
		$code  = isset( $_GET['mzl'] ) ? sanitize_key( wp_unslash( $_GET['mzl'] ) ) : '';
		$const = defined( 'MZ_LINE_TOKEN' ) && MZ_LINE_TOKEN;
		$tok   = self::token();
		$acc   = $tok ? self::account() : null;
		$post  = admin_url( 'admin-post.php' );
		self::styles();

		echo '<div class="wrap mzl"><h1>LINE OA: แจ้งเตือนบทความใหม่</h1>';
		echo '<p class="mzl-lead">ส่งบทความใหม่ให้ผู้ติดตาม LINE Official Account ของเว็บเป็นการ์ด (ภาพปก หัวข้อ สรุปสั้น ปุ่ม "' . esc_html( $s['label'] ) . '") ค่าข้อความคิดตามแพ็กเกจ LINE OA ของบัญชีนี้</p>';

		$msgs = array(
			'saved'      => array( 'success', 'บันทึกแล้ว' ),
			'token-ok'   => array( 'success', 'Token ใช้ได้ เชื่อมกับ LINE OA แล้ว' ),
			'token-fail' => array( 'error', 'Token ใช้ไม่ได้: ' . ( $acc ? $acc['error'] : '' ) ),
		);
		if ( isset( $msgs[ $code ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $msgs[ $code ][0] ) . ' is-dismissible"><p>' . esc_html( $msgs[ $code ][1] ) . '</p></div>';
		} elseif ( 0 === strpos( $code, 'test-' ) ) {
			$r = get_transient( 'mz_line_notice_' . get_current_user_id() );
			delete_transient( 'mz_line_notice_' . get_current_user_id() );
			$ok = 'test-ok' === $code;
			echo '<div class="notice notice-' . ( $ok ? 'success' : 'error' ) . ' is-dismissible"><p>' . esc_html( $ok ? 'ส่งทดสอบแล้ว เปิด LINE ดูได้เลย' : 'ส่งทดสอบไม่สำเร็จ: ' . ( is_array( $r ) ? $r['msg'] : '' ) ) . '</p></div>';
		} elseif ( 0 === strpos( $code, 'bad-' ) ) {
			$what = array( 'ids' => 'User ID ต้องขึ้นต้นด้วย U ตามด้วย 32 ตัวอักษร', 'token' => 'รูปแบบ token ไม่ถูกต้อง (ไม่ได้บันทึก token)', 'fallback' => 'ภาพสำรองต้องเป็นลิงก์ https ของไฟล์ .jpg หรือ .png' );
			$list = array();
			foreach ( explode( '-', substr( $code, 4 ) ) as $k ) {
				if ( isset( $what[ $k ] ) ) {
					$list[] = $what[ $k ];
				}
			}
			echo '<div class="notice notice-warning is-dismissible"><p>บันทึกค่าอื่นแล้ว แต่: ' . esc_html( implode( ' / ', $list ) ) . '</p></div>';
		}
		if ( class_exists( 'MZ_Site_Lock' ) && is_callable( array( 'MZ_Site_Lock', 'is_locked' ) ) && MZ_Site_Lock::is_locked() ) {
			echo '<div class="notice notice-warning"><p>เว็บล็อกด้วยรหัสผ่านอยู่: LINE โหลดภาพปกไม่ได้ และผู้ติดตามกดอ่านต่อแล้วจะเจอหน้าใส่รหัส ควรปลดล็อกก่อนส่งถึงผู้ติดตามจริง</p></div>';
		}

		echo '<div class="mzl-grid"><div>';

		// สถานะบัญชี.
		echo '<section class="mzl-card"><h2>บัญชี LINE OA</h2>';
		if ( ! $tok ) {
			echo '<p>ยังไม่ได้เชื่อม ใส่ Channel access token ด้านล่าง (วิธีหาอยู่ท้ายหน้า)</p>';
		} elseif ( ! $acc || ! $acc['ok'] ) {
			echo '<p class="mzl-bad">เชื่อมไม่ได้: ' . esc_html( $acc ? $acc['error'] : '' ) . '</p>';
		} else {
			echo '<table class="mzl-kv">';
			echo '<tr><th>บัญชี</th><td><b>' . esc_html( $acc['name'] ) . '</b> ' . esc_html( $acc['basic_id'] ) . '</td></tr>';
			echo '<tr><th>ผู้ติดตาม (ส่งถึงได้)</th><td>' . ( null === $acc['followers'] ? 'ยังไม่มีข้อมูล (LINE อัปเดตวันละครั้ง)' : esc_html( number_format_i18n( $acc['followers'] ) ) . ' คน' ) . '</td></tr>';
			$q = $acc['quota'];
			$quota = null === $q ? '-' : ( -1 === $q ? 'ไม่จำกัด' : number_format_i18n( $q ) );
			echo '<tr><th>ข้อความเดือนนี้</th><td>ใช้ไป ' . esc_html( null === $acc['used'] ? '-' : number_format_i18n( $acc['used'] ) ) . ' / ' . esc_html( $quota ) . '</td></tr>';
			echo '</table>';
			if ( null !== $q && $q > 0 && null !== $acc['used'] && null !== $acc['followers'] && 'all' === $s['audience'] ) {
				$left = max( 0, $q - $acc['used'] );
				$runs = $acc['followers'] > 0 ? (int) floor( $left / $acc['followers'] ) : 0;
				echo '<p class="' . ( $runs < 3 ? 'mzl-bad' : 'mzl-muted' ) . '">ส่งถึงทุกคนได้อีกประมาณ ' . esc_html( number_format_i18n( $runs ) ) . ' ครั้งในเดือนนี้ (1 ครั้ง = 1 ข้อความต่อผู้ติดตาม 1 คน ไม่ว่าจะมีกี่บทความในการ์ด)</p>';
			}
		}
		if ( $tok ) {
			echo '<form method="post" action="' . esc_url( $post ) . '">';
			wp_nonce_field( 'mz_line_check' );
			echo '<input type="hidden" name="action" value="mz_line_check"><button class="button">ตรวจการเชื่อมต่ออีกครั้ง</button></form>';
		}
		echo '</section>';

		// ตั้งค่า.
		echo '<section class="mzl-card"><h2>ตั้งค่า</h2><form method="post" action="' . esc_url( $post ) . '">';
		wp_nonce_field( 'mz_line_save' );
		echo '<input type="hidden" name="action" value="mz_line_save"><table class="form-table" role="presentation">';

		echo '<tr><th>การส่ง</th><td><fieldset>';
		foreach ( array( 'auto' => 'ส่งอัตโนมัติเมื่อเผยแพร่บทความ', 'manual' => 'กดส่งเองในหน้าแก้ไขบทความ', 'off' => 'ปิด' ) as $k => $l ) {
			echo '<label><input type="radio" name="mode" value="' . esc_attr( $k ) . '"' . checked( self::mode(), $k, false ) . '> ' . esc_html( $l ) . '</label><br>';
		}
		echo '</fieldset></td></tr>';

		echo '<tr><th>ส่งถึง</th><td><fieldset>';
		echo '<label><input type="radio" name="audience" value="test"' . checked( $s['audience'], 'test', false ) . '> เฉพาะผู้ทดสอบ (ไม่เสียโควตามาก ใช้ลองก่อน)</label><br>';
		echo '<label><input type="radio" name="audience" value="all"' . checked( $s['audience'], 'all', false ) . '> ทุกคนที่ติดตาม LINE OA</label>';
		echo '</fieldset></td></tr>';

		echo '<tr><th><label for="mzl-ids">User ID ผู้ทดสอบ</label></th><td><textarea id="mzl-ids" name="test_ids" rows="2" class="large-text code" placeholder="U0123456789abcdef0123456789abcdef">' . esc_textarea( implode( "\n", $s['test_ids'] ) ) . '</textarea>';
		echo '<p class="description">บรรทัดละคน ต้องเป็นเพื่อนกับ LINE OA แล้ว User ID ของคุณเองดูได้ที่ LINE Developers > channel > Basic settings > Your user ID</p></td></tr>';

		echo '<tr><th><label for="mzl-token">Channel access token</label></th><td>';
		if ( $const ) {
			echo '<p>ใช้ค่าจาก wp-config.php (MZ_LINE_TOKEN) แก้ที่ไฟล์นั้น</p>';
		} else {
			echo '<input id="mzl-token" type="password" name="token" class="large-text code" autocomplete="off" placeholder="' . esc_attr( $s['token'] ? 'บันทึกแล้ว ••••' . substr( $s['token'], -4 ) . ' (เว้นว่างไว้ = ใช้ค่าเดิม)' : 'วาง token ยาว (long-lived) ที่นี่' ) . '">';
			if ( $s['token'] ) {
				echo '<br><label><input type="checkbox" name="token_clear" value="1"> ลบ token (ตัดการเชื่อม)</label>';
			}
		}
		echo '</td></tr>';

		echo '<tr><th><label for="mzl-delay">รอก่อนส่ง</label></th><td><select id="mzl-delay" name="delay">';
		foreach ( array( 1, 5, 15, 30, 60 ) as $d ) {
			echo '<option value="' . (int) $d . '"' . selected( (int) $s['delay'], $d, false ) . '>' . (int) $d . ' นาที</option>';
		}
		echo '</select><p class="description">บทความที่เผยแพร่ในช่วงนี้จะรวมเป็นการ์ดเลื่อนซ้าย-ขวาในข้อความเดียว ประหยัดโควตา และมีเวลาแก้คำผิดหรือติ๊ก "ไม่ต้องส่ง"</p></td></tr>';

		echo '<tr><th><label for="mzl-label">ข้อความบนปุ่ม</label></th><td><input id="mzl-label" name="label" maxlength="20" value="' . esc_attr( $s['label'] ) . '"></td></tr>';
		echo '<tr><th><label for="mzl-fb">ภาพสำรอง</label></th><td><input id="mzl-fb" name="fallback" class="large-text" value="' . esc_attr( $s['fallback'] ) . '" placeholder="https://.../cover.jpg">';
		echo '<p class="description">ใช้เมื่อบทความไม่มีภาพปก หรือภาพปกเป็น WebP (LINE รับแค่ JPG/PNG) เว้นว่าง = การ์ดไม่มีภาพ</p></td></tr>';
		echo '<tr><th>ติดตามยอดคลิก</th><td><label><input type="checkbox" name="utm" value="1"' . checked( (bool) $s['utm'], true, false ) . '> ใส่ utm_source=line ในลิงก์ (ดูยอดคนเข้าจาก LINE ใน Google Analytics ได้)</label></td></tr>';
		echo '</table><p><button class="button button-primary">บันทึก</button></p></form></section>';

		// ทดสอบ.
		echo '<section class="mzl-card"><h2>ส่งทดสอบ</h2><p>ส่งบทความล่าสุดไปที่ผู้ทดสอบเท่านั้น (ไม่ส่งถึงผู้ติดตาม และไม่นับว่าบทความนั้น "ส่งแล้ว")</p>';
		echo '<form method="post" action="' . esc_url( $post ) . '">';
		wp_nonce_field( 'mz_line_test' );
		echo '<input type="hidden" name="action" value="mz_line_test">';
		$dis = ( ! $tok || ! $s['test_ids'] ) ? ' disabled' : '';
		echo '<button class="button" name="count" value="1"' . $dis . '>ส่ง 1 บทความ</button> <button class="button" name="count" value="3"' . $dis . '>ส่ง 3 บทความ (แบบเลื่อน)</button>';
		if ( $dis ) {
			echo '<p class="mzl-muted">ใส่ token และ User ID ผู้ทดสอบก่อน</p>';
		}
		echo '</form></section>';

		self::render_log();
		echo '</div><aside>';
		self::render_preview();
		self::render_help();
		echo '</aside></div></div>';
	}

	/** ตัวอย่างการ์ดของบทความล่าสุด (HTML จำลองหน้าตาใน LINE). */
	private static function render_preview() {
		$ids = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'has_password' => false ) );
		echo '<section class="mzl-card"><h2>ตัวอย่างใน LINE</h2>';
		if ( ! $ids ) {
			echo '<p>ยังไม่มีบทความ</p></section>';
			return;
		}
		$b   = self::bubble( $ids[0] );
		$txt = $b['body']['contents'];
		echo '<div class="mzl-phone"><div class="mzl-bubble">';
		if ( isset( $b['hero'] ) ) {
			echo '<img src="' . esc_url( $b['hero']['url'] ) . '" alt="">';
		} else {
			echo '<div class="mzl-noimg">ไม่มีภาพปก (หรือเป็น WebP)</div>';
		}
		echo '<div class="mzl-body"><small>' . esc_html( $txt[0]['text'] ) . '</small><b>' . esc_html( $txt[1]['text'] ) . '</b>';
		if ( isset( $txt[2] ) ) {
			echo '<p>' . esc_html( $txt[2]['text'] ) . '</p>';
		}
		echo '</div><div class="mzl-btn">' . esc_html( $b['footer']['contents'][0]['action']['label'] ) . '</div></div></div>';
		echo '<p class="mzl-muted">บทความล่าสุด หน้าตาจริงใกล้เคียงนี้ ถ้าส่งหลายบทความพร้อมกันจะเลื่อนซ้าย-ขวาได้</p></section>';
	}

	private static function render_log() {
		$log = get_option( self::LOG, array() );
		if ( ! is_array( $log ) || ! $log ) {
			return;
		}
		echo '<section class="mzl-card"><h2>ประวัติการส่ง</h2><table class="widefat striped"><thead><tr><th>เวลา</th><th>บทความ</th><th>ถึง</th><th>ผล</th><th>โดย</th></tr></thead><tbody>';
		foreach ( array_reverse( array_slice( $log, -15 ) ) as $e ) {
			$titles = array();
			foreach ( (array) $e['ids'] as $id ) {
				$titles[] = get_the_title( $id );
			}
			$by = 'auto' === $e['by'] ? 'อัตโนมัติ' : ( get_userdata( (int) $e['by'] ) ? get_userdata( (int) $e['by'] )->display_name : '-' );
			echo '<tr><td>' . esc_html( wp_date( 'j M H:i', (int) $e['t'] ) ) . '</td><td>' . esc_html( self::cut( implode( ', ', $titles ), 80 ) ) . '</td><td>' . esc_html( 'all' === $e['to'] ? 'ผู้ติดตาม' : 'ผู้ทดสอบ' ) . '</td>';
			echo '<td class="' . ( $e['ok'] ? 'mzl-ok' : 'mzl-bad' ) . '">' . esc_html( $e['ok'] ? 'สำเร็จ' : $e['msg'] ) . '</td><td>' . esc_html( $by ) . '</td></tr>';
		}
		echo '</tbody></table></section>';
	}

	private static function render_help() {
		echo '<section class="mzl-card mzl-help"><h2>เชื่อม LINE OA (ครั้งเดียว)</h2><ol>';
		echo '<li>สร้าง LINE Official Account ที่ manager.line.biz (แพ็กฟรีส่งได้ 300 ข้อความ/เดือน)</li>';
		echo '<li>ใน LINE OA Manager: ตั้งค่า > Messaging API > เปิดใช้ แล้วเลือก/สร้าง Provider</li>';
		echo '<li>ไปที่ developers.line.biz > channel ของบัญชีนี้ > แท็บ Messaging API > Channel access token (long-lived) > Issue แล้วคัดลอกมาวาง</li>';
		echo '<li>แท็บ Basic settings > Your user ID: ใส่ในช่องผู้ทดสอบ (แอดเพื่อน LINE OA ก่อน) แล้วกด "ส่งทดสอบ"</li>';
		echo '<li>หน้าตาถูกใจแล้วเปลี่ยน "ส่งถึง" เป็นทุกคนที่ติดตาม</li></ol>';
		echo '<p class="mzl-muted">ส่ง 1 ครั้ง = นับ 1 ข้อความต่อผู้ติดตาม 1 คน (ผู้ติดตาม 500 คน = 500 ข้อความ) ถ้าโควตาไม่พอ LINE จะไม่ส่งและขึ้นในประวัติ</p></section>';
	}

	private static function styles() {
		?>
		<style>
			.mzl{max-width:1180px}.mzl-lead{font-size:14px;color:#50575e;margin:4px 0 18px}
			.mzl-grid{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:16px;align-items:start}
			.mzl-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px 18px;margin-bottom:16px}
			.mzl-card h2{margin:0 0 10px;font-size:16px}.mzl-card .form-table th{width:170px;padding-left:0}
			.mzl-kv th{text-align:left;font-weight:400;color:#50575e;padding:3px 16px 3px 0}.mzl-kv td{padding:3px 0}
			.mzl-muted{color:#646970}.mzl-bad{color:#b32d2e}.mzl-ok{color:#007017}
			.mzl-phone{background:#8cabd9;border-radius:12px;padding:18px 14px}
			.mzl-bubble{background:#fff;border-radius:14px;overflow:hidden;max-width:300px;margin:0 auto;box-shadow:0 1px 3px rgba(0,0,0,.15)}
			.mzl-bubble img{display:block;width:100%;aspect-ratio:20/13;object-fit:cover}
			.mzl-noimg{aspect-ratio:20/13;display:grid;place-items:center;background:#f0f0f1;color:#8c8f94;font-size:12px}
			.mzl-body{padding:14px 16px 4px;display:flex;flex-direction:column;gap:6px}
			.mzl-body small{color:#e30613;font-weight:700;font-size:11px}.mzl-body b{font-size:16px;line-height:1.35;color:#1f2430}
			.mzl-body p{margin:0;color:#6b7280;font-size:13px;line-height:1.45}
			.mzl-btn{margin:10px 12px 12px;background:#e30613;color:#fff;text-align:center;border-radius:6px;padding:8px;font-weight:600}
			.mzl-help ol{margin:0 0 10px 18px}.mzl-help li{margin-bottom:6px}
			@media (max-width:960px){.mzl-grid{grid-template-columns:1fr}}
		</style>
		<?php
	}
}

MZ_Line_OA::init();
