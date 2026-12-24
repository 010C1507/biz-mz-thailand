<?php
/**
 * Plugin Name: MZ AI Usage Monitor (ติดตามการใช้ AI)
 * Description: หน้าแดชบอร์ดดูการใช้ AI ของเว็บ: จำนวนครั้งที่เรียก, โทเคน, ค่าใช้จ่ายโดยประมาณ แยกตามวัน/โมเดล/ฟีเจอร์ พร้อมประวัติล่าสุดและ CSV
 * Version: 1.0.0
 *
 * วางไว้ใน wp-content/mu-plugins/ เมนู: wp-admin > AI เขียนบทความ > AI Usage Monitor (เฉพาะผู้ดูแล manage_options)
 *
 * วิธีทำงาน: ดักผลของทุกคำขอ HTTP ที่ WordPress ส่งออก (action http_api_debug) เฉพาะโฮสต์ AI
 *   api.anthropic.com (Claude), generativelanguage.googleapis.com (Gemini), api.unsplash.com (Unsplash)
 *   แล้วอ่านตัวเลข usage จากผลตอบกลับ จึงไม่ต้องแก้ mz-ai-writer.php / mz-seo.php และใช้ได้กับทุกฟีเจอร์ที่เรียก AI
 *   ไม่เก็บ prompt, เนื้อบทความ หรือ API key (เก็บเฉพาะ เวลา ผู้ใช้ โมเดล ฟีเจอร์ จำนวนโทเคน ค่าใช้จ่าย สถานะ)
 * เก็บข้อมูล: option mz_ai_usage_log (ไม่ autoload) = สรุปรายวัน 400 วันล่าสุด + ประวัติ 200 ครั้งล่าสุด
 * ตั้งค่า: option mz_ai_usage_cfg = ราคาต่อโมเดล (USD ต่อ 1 ล้านโทเคน), ราคาต่อภาพ Gemini, อัตราแลก USD→THB
 *   ค่าใช้จ่ายคำนวณตอนบันทึกด้วยราคาที่ตั้งไว้ในขณะนั้น (เปลี่ยนราคาทีหลังไม่ย้อนแก้ยอดเก่า) เป็นตัวเลขประมาณการ
 *   ไม่ใช่ใบแจ้งหนี้จริง ยอดจริงดูที่คอนโซลของผู้ให้บริการ
 * ถอนการติดตั้ง: ลบไฟล์นี้ แล้วลบ option mz_ai_usage_log และ mz_ai_usage_cfg ได้ถ้าต้องการ
 */

defined( 'ABSPATH' ) || exit;

final class MZ_AI_Usage {

	const VERSION  = '1.0.0';
	const LOG      = 'mz_ai_usage_log';
	const CFG      = 'mz_ai_usage_cfg';
	const CAP      = 'manage_options';
	const SLUG     = 'mz-ai-usage';
	const KEEP_DAYS = 400;
	const KEEP_LOG  = 200;

	public static function init() {
		add_action( 'http_api_debug', array( __CLASS__, 'capture' ), 10, 5 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_post_mz_ai_usage_cfg', array( __CLASS__, 'save_cfg' ) );
		add_action( 'admin_post_mz_ai_usage_clear', array( __CLASS__, 'clear' ) );
		add_action( 'admin_post_mz_ai_usage_csv', array( __CLASS__, 'csv' ) );
	}

	/* ------------------------------------------------------------------ */
	/* ตั้งค่าราคา                                                          */
	/* ------------------------------------------------------------------ */

	/** ราคาเริ่มต้น USD ต่อ 1 ล้านโทเคน (in, out) แก้ได้ในหน้า monitor: เป็นค่าประมาณ ตรวจกับหน้าราคาของผู้ให้บริการ. */
	public static function default_prices() {
		return array(
			'claude-opus-5-5'   => array( 5.0, 25.0 ),
			'claude-sonnet-5-5' => array( 3.0, 15.0 ),
			'claude-haiku-5-5'  => array( 1.0, 5.0 ),
		);
	}

	public static function cfg() {
		$c = get_option( self::CFG, array() );
		$c = is_array( $c ) ? $c : array();
		return array(
			'prices'    => isset( $c['prices'] ) && is_array( $c['prices'] ) ? $c['prices'] + self::default_prices() : self::default_prices(),
			'img_usd'   => isset( $c['img_usd'] ) ? (float) $c['img_usd'] : 0.04,
			'thb'       => isset( $c['thb'] ) ? (float) $c['thb'] : 35.0,
			'budget_thb' => isset( $c['budget_thb'] ) ? (float) $c['budget_thb'] : 0.0,
		);
	}

	/* ------------------------------------------------------------------ */
	/* ดักคำขอ HTTP                                                         */
	/* ------------------------------------------------------------------ */

	private static function provider( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( 'api.anthropic.com' === $host ) {
			return 'claude';
		}
		if ( 'generativelanguage.googleapis.com' === $host ) {
			return 'gemini';
		}
		if ( 'api.unsplash.com' === $host ) {
			return 'unsplash';
		}
		return '';
	}

	/** เดาว่าเรียกมาจากฟีเจอร์ไหน จาก AJAX action / cron hook ที่กำลังทำงาน. */
	private static function feature() {
		$map = array(
			'mz_ai_write'     => 'เขียนบทความ',
			'mz_ai_image'     => 'สร้าง/หาภาพ',
			'mz_ai_trends'    => 'เทรนด์วันนี้',
			'mz_ai_test'      => 'ทดสอบ key',
			'mz_seo_ai'       => 'SEO meta description',
			'mz_seo_backfill' => 'SEO เติมย้อนหลัง',
		);
		if ( doing_action( 'mz_ai_trends_daily' ) ) {
			return 'เทรนด์วันนี้ (อัตโนมัติ)';
		}
		if ( doing_action( 'mz_seo_generate' ) ) {
			return 'SEO meta description';
		}
		$a = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $a && isset( $map[ $a ] ) ) {
			return $map[ $a ];
		}
		return wp_doing_cron() ? 'งานอัตโนมัติ (cron)' : 'อื่น ๆ';
	}

	/** action http_api_debug: ( $response, 'response', $class, $args, $url ). */
	public static function capture( $response, $context, $class, $args, $url ) {
		if ( 'response' !== $context ) {
			return;
		}
		$prov = self::provider( $url );
		if ( '' === $prov ) {
			return;
		}
		$rec = array(
			'prov'  => $prov,
			'model' => '',
			'in'    => 0,
			'out'   => 0,
			'cr'    => 0, // cache read.
			'cw'    => 0, // cache write.
			'img'   => 0,
			'ok'    => 0,
			'code'  => 0,
		);
		if ( is_wp_error( $response ) ) {
			$rec['code'] = -1;
		} else {
			$rec['code'] = (int) wp_remote_retrieve_response_code( $response );
			$rec['ok']   = ( $rec['code'] >= 200 && $rec['code'] < 300 ) ? 1 : 0;
			$j           = json_decode( wp_remote_retrieve_body( $response ), true );
			$j           = is_array( $j ) ? $j : array();
			if ( 'claude' === $prov ) {
				$u            = isset( $j['usage'] ) && is_array( $j['usage'] ) ? $j['usage'] : array();
				$rec['in']    = (int) ( isset( $u['input_tokens'] ) ? $u['input_tokens'] : 0 );
				$rec['out']   = (int) ( isset( $u['output_tokens'] ) ? $u['output_tokens'] : 0 );
				$rec['cr']    = (int) ( isset( $u['cache_read_input_tokens'] ) ? $u['cache_read_input_tokens'] : 0 );
				$rec['cw']    = (int) ( isset( $u['cache_creation_input_tokens'] ) ? $u['cache_creation_input_tokens'] : 0 );
				$rec['model'] = isset( $j['model'] ) ? (string) $j['model'] : '';
				if ( '' === $rec['model'] && isset( $args['body'] ) && is_string( $args['body'] ) ) {
					$b            = json_decode( $args['body'], true );
					$rec['model'] = is_array( $b ) && isset( $b['model'] ) ? (string) $b['model'] : '';
				}
			} elseif ( 'gemini' === $prov ) {
				if ( preg_match( '#/models/([^/:?]+)#', (string) $url, $m ) ) {
					$rec['model'] = $m[1];
				}
				$u          = isset( $j['usageMetadata'] ) && is_array( $j['usageMetadata'] ) ? $j['usageMetadata'] : array();
				$rec['in']  = (int) ( isset( $u['promptTokenCount'] ) ? $u['promptTokenCount'] : 0 );
				$rec['out'] = (int) ( isset( $u['candidatesTokenCount'] ) ? $u['candidatesTokenCount'] : 0 );
				if ( $rec['ok'] && ! empty( $j['candidates'] ) ) {
					foreach ( (array) $j['candidates'] as $cand ) {
						foreach ( (array) ( isset( $cand['content']['parts'] ) ? $cand['content']['parts'] : array() ) as $part ) {
							if ( isset( $part['inlineData'] ) || isset( $part['inline_data'] ) ) {
								$rec['img']++;
							}
						}
					}
				}
			} else {
				$rec['model'] = 'search';
			}
		}
		if ( '' === $rec['model'] ) {
			$rec['model'] = 'unknown';
		}
		self::record( $rec );
	}

	private static function cost_usd( $rec ) {
		$c = self::cfg();
		if ( 'claude' === $rec['prov'] ) {
			$p = isset( $c['prices'][ $rec['model'] ] ) ? $c['prices'][ $rec['model'] ] : null;
			if ( ! $p ) {
				return 0.0; // โมเดลที่ยังไม่ได้ตั้งราคา: ไม่เดา.
			}
			// cache อ่าน = 0.1 เท่าของราคา input, cache เขียน = 1.25 เท่า (ราคามาตรฐานของ prompt caching).
			return ( $rec['in'] * $p[0] + $rec['cr'] * $p[0] * 0.1 + $rec['cw'] * $p[0] * 1.25 + $rec['out'] * $p[1] ) / 1000000;
		}
		if ( 'gemini' === $rec['prov'] ) {
			return $rec['img'] * $c['img_usd'];
		}
		return 0.0;
	}

	private static function record( $rec ) {
		$rec['usd'] = self::cost_usd( $rec );
		$feature    = self::feature();
		$d          = get_option( self::LOG, array() );
		$d          = is_array( $d ) ? $d : array();
		$d          = $d + array( 'days' => array(), 'log' => array() );

		$day = wp_date( 'Y-m-d' );
		$key = $rec['prov'] . '|' . $rec['model'] . '|' . $feature;
		if ( ! isset( $d['days'][ $day ][ $key ] ) ) {
			$d['days'][ $day ][ $key ] = array( 'n' => 0, 'err' => 0, 'in' => 0, 'out' => 0, 'cr' => 0, 'cw' => 0, 'img' => 0, 'usd' => 0.0 );
		}
		$row         = &$d['days'][ $day ][ $key ];
		$row['n']   += 1;
		$row['err'] += $rec['ok'] ? 0 : 1;
		$row['in']  += $rec['in'];
		$row['out'] += $rec['out'];
		$row['cr']  += $rec['cr'];
		$row['cw']  += $rec['cw'];
		$row['img'] += $rec['img'];
		$row['usd'] += $rec['usd'];
		unset( $row );

		if ( count( $d['days'] ) > self::KEEP_DAYS ) {
			ksort( $d['days'] );
			$d['days'] = array_slice( $d['days'], -self::KEEP_DAYS, null, true );
		}
		$d['log'][] = array(
			't'     => time(),
			'user'  => get_current_user_id(),
			'prov'  => $rec['prov'],
			'model' => $rec['model'],
			'feat'  => $feature,
			'in'    => $rec['in'] + $rec['cr'] + $rec['cw'],
			'out'   => $rec['out'],
			'img'   => $rec['img'],
			'usd'   => $rec['usd'],
			'code'  => $rec['code'],
		);
		$d['log']   = array_slice( $d['log'], -self::KEEP_LOG );
		update_option( self::LOG, $d, false );
	}

	/* ------------------------------------------------------------------ */
	/* ข้อมูลสำหรับแสดงผล                                                    */
	/* ------------------------------------------------------------------ */

	private static function data() {
		$d = get_option( self::LOG, array() );
		$d = is_array( $d ) ? $d : array();
		return $d + array( 'days' => array(), 'log' => array() );
	}

	/** รวมยอดของวันที่ขึ้นต้นด้วย $prefix ('Y-m' = ทั้งเดือน). */
	private static function summarize( $days, $prefix ) {
		$tot = array( 'n' => 0, 'err' => 0, 'in' => 0, 'out' => 0, 'img' => 0, 'usd' => 0.0 );
		$by_model = array();
		$by_feat  = array();
		$by_day   = array();
		foreach ( $days as $day => $rows ) {
			if ( 0 !== strpos( $day, $prefix ) ) {
				continue;
			}
			$by_day[ $day ] = 0.0;
			foreach ( $rows as $key => $r ) {
				list( $prov, $model, $feat ) = array_pad( explode( '|', $key, 3 ), 3, '' );
				$in                          = $r['in'] + $r['cr'] + $r['cw'];
				foreach ( array( 'n', 'err', 'out', 'img', 'usd' ) as $f ) {
					$tot[ $f ] += $r[ $f ];
				}
				$tot['in']        += $in;
				$by_day[ $day ]   += $r['usd'];
				$mk                = $prov . '|' . $model;
				$by_model[ $mk ]   = isset( $by_model[ $mk ] ) ? $by_model[ $mk ] : array( 'n' => 0, 'in' => 0, 'out' => 0, 'img' => 0, 'usd' => 0.0 );
				$by_feat[ $feat ]  = isset( $by_feat[ $feat ] ) ? $by_feat[ $feat ] : array( 'n' => 0, 'in' => 0, 'out' => 0, 'img' => 0, 'usd' => 0.0 );
				foreach ( array( 'n', 'out', 'img', 'usd' ) as $f ) {
					$by_model[ $mk ][ $f ]  += $r[ $f ];
					$by_feat[ $feat ][ $f ] += $r[ $f ];
				}
				$by_model[ $mk ]['in']  += $in;
				$by_feat[ $feat ]['in'] += $in;
			}
		}
		uasort( $by_model, function ( $a, $b ) { return $b['usd'] <=> $a['usd'] ?: $b['n'] <=> $a['n']; } );
		uasort( $by_feat, function ( $a, $b ) { return $b['usd'] <=> $a['usd'] ?: $b['n'] <=> $a['n']; } );
		return array( 'tot' => $tot, 'model' => $by_model, 'feat' => $by_feat, 'day' => $by_day );
	}

	private static function months( $days ) {
		$m = array( wp_date( 'Y-m' ) => true );
		foreach ( array_keys( $days ) as $d ) {
			$m[ substr( $d, 0, 7 ) ] = true;
		}
		krsort( $m );
		return array_keys( $m );
	}

	private static function thai_month( $ym ) {
		$names = array( '', 'มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม' );
		return $names[ (int) substr( $ym, 5, 2 ) ] . ' ' . ( (int) substr( $ym, 0, 4 ) + 543 );
	}

	private static function nf( $n ) {
		return number_format_i18n( (float) $n );
	}

	private static function thb( $usd ) {
		$c = self::cfg();
		return '฿' . number_format_i18n( $usd * $c['thb'], $usd * $c['thb'] < 100 ? 2 : 0 );
	}

	private static function prov_label( $p ) {
		$l = array( 'claude' => 'Claude', 'gemini' => 'Gemini', 'unsplash' => 'Unsplash' );
		return isset( $l[ $p ] ) ? $l[ $p ] : $p;
	}

	/* ------------------------------------------------------------------ */
	/* หน้าแอดมิน                                                           */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		$parent = class_exists( 'MZ_AI_Writer' ) ? 'mz-ai-writer' : null;
		if ( $parent ) {
			add_submenu_page( $parent, 'AI Usage Monitor', 'AI Usage Monitor', self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
		} else {
			add_menu_page( 'AI Usage Monitor', 'AI Usage Monitor', self::CAP, self::SLUG, array( __CLASS__, 'render' ), 'dashicons-chart-area', 4 );
		}
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'ไม่มีสิทธิ์เข้าหน้านี้' );
		}
		$d      = self::data();
		$cfg    = self::cfg();
		$months = self::months( $d['days'] );
		$ym     = isset( $_GET['m'] ) ? sanitize_text_field( wp_unslash( $_GET['m'] ) ) : $months[0]; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $ym ) ) {
			$ym = $months[0];
		}
		$s    = self::summarize( $d['days'], $ym );
		$t    = $s['tot'];
		$days_in = (int) wp_date( 't', strtotime( $ym . '-01' ) );
		$max  = max( 0.0001, $s['day'] ? max( $s['day'] ) : 0 );
		$bud  = $cfg['budget_thb'];
		$used_thb = $t['usd'] * $cfg['thb'];
		$msg  = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$quota = class_exists( 'MZ_AI_Writer' ) ? MZ_AI_Writer::usage() : null;
		?>
		<div class="wrap mzu">
			<h1>AI Usage Monitor <small>ติดตามการใช้ AI ของเว็บ</small></h1>
			<?php if ( 'saved' === $msg ) : ?><div class="notice notice-success is-dismissible"><p>บันทึกการตั้งค่าแล้ว</p></div><?php endif; ?>
			<?php if ( 'cleared' === $msg ) : ?><div class="notice notice-success is-dismissible"><p>ล้างข้อมูลการใช้งานแล้ว</p></div><?php endif; ?>

			<form method="get" class="mzu-bar">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label for="mzu-m">เดือน</label>
				<select name="m" id="mzu-m" onchange="this.form.submit()">
					<?php foreach ( $months as $m ) : ?>
						<option value="<?php echo esc_attr( $m ); ?>" <?php selected( $m, $ym ); ?>><?php echo esc_html( self::thai_month( $m ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mz_ai_usage_csv&m=' . $ym ), 'mz_ai_usage_csv' ) ); ?>">ดาวน์โหลด CSV</a>
			</form>

			<div class="mzu-cards">
				<div class="mzu-card mzu-card--hero">
					<span>ค่าใช้จ่ายโดยประมาณ</span>
					<strong><?php echo esc_html( self::thb( $t['usd'] ) ); ?></strong>
					<em>≈ $<?php echo esc_html( number_format_i18n( $t['usd'], 2 ) ); ?> (฿<?php echo esc_html( $cfg['thb'] ); ?>/USD)</em>
					<?php if ( $bud > 0 ) : $pc = min( 100, round( 100 * $used_thb / $bud ) ); ?>
						<div class="mzu-meter<?php echo $pc >= 100 ? ' is-over' : ( $pc >= 80 ? ' is-warn' : '' ); ?>"><i style="width:<?php echo (int) $pc; ?>%"></i></div>
						<em>งบ ฿<?php echo esc_html( self::nf( $bud ) ); ?>/เดือน ใช้ไป <?php echo (int) $pc; ?>%</em>
					<?php endif; ?>
				</div>
				<div class="mzu-card"><span>จำนวนครั้งที่เรียก AI</span><strong><?php echo esc_html( self::nf( $t['n'] ) ); ?></strong><em>ล้มเหลว <?php echo esc_html( self::nf( $t['err'] ) ); ?> ครั้ง</em></div>
				<div class="mzu-card"><span>โทเคนเข้า</span><strong><?php echo esc_html( self::nf( $t['in'] ) ); ?></strong><em>รวม cache</em></div>
				<div class="mzu-card"><span>โทเคนออก</span><strong><?php echo esc_html( self::nf( $t['out'] ) ); ?></strong><em>ภาพ Gemini <?php echo esc_html( self::nf( $t['img'] ) ); ?> ภาพ</em></div>
				<?php if ( $quota && $ym === wp_date( 'Y-m' ) ) : ?>
					<div class="mzu-card"><span>โควตาบทความเดือนนี้</span><strong><?php echo (int) $quota['used']; ?><?php echo $quota['limit'] ? ' / ' . (int) $quota['limit'] : ''; ?></strong><em><?php echo $quota['limit'] ? 'เหลือ ' . (int) $quota['left'] . ' บทความ' : 'ไม่จำกัด'; ?></em></div>
				<?php endif; ?>
			</div>

			<div class="mzu-panel">
				<h2>ค่าใช้จ่ายรายวัน — <?php echo esc_html( self::thai_month( $ym ) ); ?></h2>
				<div class="mzu-chart" role="img" aria-label="กราฟค่าใช้จ่ายรายวัน">
					<?php for ( $i = 1; $i <= $days_in; $i++ ) :
						$dk = sprintf( '%s-%02d', $ym, $i );
						$v  = isset( $s['day'][ $dk ] ) ? $s['day'][ $dk ] : 0;
						$h  = $v > 0 ? max( 3, round( 100 * $v / $max ) ) : 0;
						?>
						<div class="mzu-col" title="<?php echo esc_attr( $i . ' — ' . self::thb( $v ) ); ?>">
							<i style="height:<?php echo (int) $h; ?>%"></i><b><?php echo (int) $i; ?></b>
						</div>
					<?php endfor; ?>
				</div>
				<?php if ( ! $t['n'] ) : ?><p class="mzu-empty">เดือนนี้ยังไม่มีการเรียก AI (ระบบเริ่มนับตั้งแต่ติดตั้งปลั๊กอินนี้)</p><?php endif; ?>
			</div>

			<div class="mzu-grid">
				<div class="mzu-panel">
					<h2>แยกตามโมเดล</h2>
					<?php self::table_rows( $s['model'], true ); ?>
				</div>
				<div class="mzu-panel">
					<h2>แยกตามฟีเจอร์</h2>
					<?php self::table_rows( $s['feat'], false ); ?>
				</div>
			</div>

			<div class="mzu-panel">
				<h2>การเรียกล่าสุด (200 ครั้ง)</h2>
				<table class="widefat striped mzu-table">
					<thead><tr><th>เวลา</th><th>ผู้ใช้</th><th>ฟีเจอร์</th><th>โมเดล</th><th class="n">เข้า</th><th class="n">ออก</th><th class="n">ค่าใช้จ่าย</th><th>สถานะ</th></tr></thead>
					<tbody>
					<?php foreach ( array_reverse( array_slice( $d['log'], -50 ) ) as $r ) :
						$u = $r['user'] ? get_userdata( $r['user'] ) : false;
						?>
						<tr>
							<td><?php echo esc_html( wp_date( 'j M H:i', $r['t'] ) ); ?></td>
							<td><?php echo esc_html( $u ? $u->display_name : ( $r['user'] ? '#' . $r['user'] : 'ระบบ' ) ); ?></td>
							<td><?php echo esc_html( $r['feat'] ); ?></td>
							<td><?php echo esc_html( self::prov_label( $r['prov'] ) . ' · ' . $r['model'] ); ?></td>
							<td class="n"><?php echo esc_html( self::nf( $r['in'] ) ); ?></td>
							<td class="n"><?php echo esc_html( $r['img'] ? self::nf( $r['out'] ) . ' (+' . $r['img'] . ' ภาพ)' : self::nf( $r['out'] ) ); ?></td>
							<td class="n"><?php echo esc_html( self::thb( $r['usd'] ) ); ?></td>
							<td><?php echo ( $r['code'] >= 200 && $r['code'] < 300 ) ? '<span class="mzu-ok">สำเร็จ</span>' : '<span class="mzu-bad">ผิดพลาด ' . esc_html( $r['code'] > 0 ? $r['code'] : 'เชื่อมต่อไม่ได้' ) . '</span>'; ?></td>
						</tr>
					<?php endforeach; ?>
					<?php if ( ! $d['log'] ) : ?><tr><td colspan="8">ยังไม่มีข้อมูล</td></tr><?php endif; ?>
					</tbody>
				</table>
			</div>

			<div class="mzu-panel">
				<h2>ตั้งค่าราคา</h2>
				<p class="description">ค่าใช้จ่ายเป็นตัวเลขประมาณการจากโทเคนที่ผู้ให้บริการแจ้งกลับมา × ราคาด้านล่าง (ไม่ใช่ใบแจ้งหนี้จริง) ตรวจราคาล่าสุดที่หน้าราคาของผู้ให้บริการแล้วแก้ให้ตรง ราคาใหม่มีผลกับการเรียกครั้งถัดไปเท่านั้น</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="mz_ai_usage_cfg">
					<?php wp_nonce_field( 'mz_ai_usage_cfg', '_mzucfg' ); ?>
					<table class="widefat mzu-table mzu-price">
						<thead><tr><th>โมเดล Claude</th><th class="n">ราคา input ($/ล้านโทเคน)</th><th class="n">ราคา output ($/ล้านโทเคน)</th></tr></thead>
						<tbody>
						<?php foreach ( $cfg['prices'] as $model => $p ) : ?>
							<tr>
								<td><code><?php echo esc_html( $model ); ?></code></td>
								<td class="n"><input type="number" step="0.01" min="0" name="p_in[<?php echo esc_attr( $model ); ?>]" value="<?php echo esc_attr( $p[0] ); ?>"></td>
								<td class="n"><input type="number" step="0.01" min="0" name="p_out[<?php echo esc_attr( $model ); ?>]" value="<?php echo esc_attr( $p[1] ); ?>"></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p>
						<label>ราคาภาพ Gemini ($/ภาพ) <input type="number" step="0.001" min="0" name="img_usd" value="<?php echo esc_attr( $cfg['img_usd'] ); ?>" class="small-text"></label>
						&nbsp; <label>USD → THB <input type="number" step="0.01" min="1" name="thb" value="<?php echo esc_attr( $cfg['thb'] ); ?>" class="small-text"></label>
						&nbsp; <label>งบต่อเดือน (บาท, 0 = ไม่ตั้ง) <input type="number" step="1" min="0" name="budget_thb" value="<?php echo esc_attr( $cfg['budget_thb'] ); ?>" class="small-text"></label>
					</p>
					<?php submit_button( 'บันทึกการตั้งค่า', 'primary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('ล้างข้อมูลการใช้งาน AI ทั้งหมด? ย้อนกลับไม่ได้');" style="margin-top:14px">
					<input type="hidden" name="action" value="mz_ai_usage_clear">
					<?php wp_nonce_field( 'mz_ai_usage_clear', '_mzuclear' ); ?>
					<button class="button button-link-delete">ล้างข้อมูลทั้งหมด</button>
				</form>
			</div>
		</div>
		<style>
			.mzu h1 small{font-size:13px;font-weight:400;color:#646970;margin-left:8px}
			.mzu-bar{display:flex;gap:8px;align-items:center;margin:12px 0}
			.mzu-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:16px}
			.mzu-card{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:14px 16px;display:flex;flex-direction:column;gap:2px}
			.mzu-card span{color:#646970;font-size:12px}
			.mzu-card strong{font-size:26px;line-height:1.2}
			.mzu-card em{font-style:normal;color:#8c8f94;font-size:12px}
			.mzu-card--hero{background:#1d2327;border-color:#1d2327}
			.mzu-card--hero span,.mzu-card--hero em{color:#c3c4c7}.mzu-card--hero strong{color:#fff}
			.mzu-meter{height:6px;border-radius:3px;background:#3c434a;margin:6px 0 2px;overflow:hidden}
			.mzu-meter i{display:block;height:100%;background:#72aee6}.mzu-meter.is-warn i{background:#dba617}.mzu-meter.is-over i{background:#d63638}
			.mzu-panel{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:14px 16px;margin-bottom:16px}
			.mzu-panel h2{margin:0 0 10px;font-size:15px}
			.mzu-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:16px}
			.mzu-chart{display:flex;align-items:flex-end;gap:3px;height:150px;padding-bottom:18px}
			.mzu-col{flex:1;height:100%;position:relative;display:flex;align-items:flex-end;min-width:0}
			.mzu-col i{display:block;width:100%;background:#2271b1;border-radius:3px 3px 0 0;min-height:0}
			.mzu-col b{position:absolute;bottom:-17px;left:0;right:0;text-align:center;font-size:9px;font-weight:400;color:#8c8f94}
			.mzu-table .n{text-align:right;white-space:nowrap}
			.mzu-price input{width:110px}
			.mzu-ok{color:#00a32a}.mzu-bad{color:#d63638}
			.mzu-empty{color:#646970;margin:8px 0 0}
			@media(max-width:600px){.mzu-col b{display:none}.mzu-chart{padding-bottom:0}}
		</style>
		<?php
	}

	private static function table_rows( $rows, $is_model ) {
		?>
		<table class="widefat striped mzu-table">
			<thead><tr><th><?php echo $is_model ? 'โมเดล' : 'ฟีเจอร์'; ?></th><th class="n">ครั้ง</th><th class="n">เข้า</th><th class="n">ออก</th><th class="n">ค่าใช้จ่าย</th></tr></thead>
			<tbody>
			<?php foreach ( $rows as $k => $r ) :
				if ( $is_model ) {
					list( $p, $m ) = array_pad( explode( '|', $k, 2 ), 2, '' );
					$label         = self::prov_label( $p ) . ' · ' . $m;
				} else {
					$label = $k;
				}
				?>
				<tr>
					<td><?php echo esc_html( $label ); ?></td>
					<td class="n"><?php echo esc_html( self::nf( $r['n'] ) ); ?></td>
					<td class="n"><?php echo esc_html( self::nf( $r['in'] ) ); ?></td>
					<td class="n"><?php echo esc_html( $r['img'] ? self::nf( $r['out'] ) . ' (+' . $r['img'] . ' ภาพ)' : self::nf( $r['out'] ) ); ?></td>
					<td class="n"><?php echo esc_html( self::thb( $r['usd'] ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( ! $rows ) : ?><tr><td colspan="5">ยังไม่มีข้อมูล</td></tr><?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* admin-post: บันทึกตั้งค่า / ล้าง / CSV                                  */
	/* ------------------------------------------------------------------ */

	public static function save_cfg() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'ไม่มีสิทธิ์', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mz_ai_usage_cfg', '_mzucfg' );
		$prices = array();
		$in     = isset( $_POST['p_in'] ) && is_array( $_POST['p_in'] ) ? wp_unslash( $_POST['p_in'] ) : array();
		$out    = isset( $_POST['p_out'] ) && is_array( $_POST['p_out'] ) ? wp_unslash( $_POST['p_out'] ) : array();
		foreach ( $in as $model => $v ) {
			$model = preg_replace( '/[^a-z0-9._-]/i', '', (string) $model );
			if ( '' === $model ) {
				continue;
			}
			$prices[ $model ] = array( max( 0.0, (float) $v ), max( 0.0, (float) ( isset( $out[ $model ] ) ? $out[ $model ] : 0 ) ) );
		}
		update_option(
			self::CFG,
			array(
				'prices'     => $prices,
				'img_usd'    => isset( $_POST['img_usd'] ) ? max( 0.0, (float) $_POST['img_usd'] ) : 0.04,
				'thb'        => isset( $_POST['thb'] ) ? max( 1.0, (float) $_POST['thb'] ) : 35.0,
				'budget_thb' => isset( $_POST['budget_thb'] ) ? max( 0.0, (float) $_POST['budget_thb'] ) : 0.0,
			),
			false
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&msg=saved' ) );
		exit;
	}

	public static function clear() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'ไม่มีสิทธิ์', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mz_ai_usage_clear', '_mzuclear' );
		delete_option( self::LOG );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&msg=cleared' ) );
		exit;
	}

	public static function csv() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'ไม่มีสิทธิ์', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mz_ai_usage_csv' );
		$ym = isset( $_GET['m'] ) ? sanitize_text_field( wp_unslash( $_GET['m'] ) ) : '';
		$ym = preg_match( '/^\d{4}-\d{2}$/', $ym ) ? $ym : wp_date( 'Y-m' );
		$d  = self::data();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="ai-usage-' . $ym . '.csv"' );
		$o = fopen( 'php://output', 'w' );
		fwrite( $o, "\xEF\xBB\xBF" ); // BOM ให้ Excel อ่านไทยถูก.
		fputcsv( $o, array( 'date', 'provider', 'model', 'feature', 'calls', 'errors', 'input_tokens', 'cache_read', 'cache_write', 'output_tokens', 'images', 'cost_usd' ) );
		ksort( $d['days'] );
		foreach ( $d['days'] as $day => $rows ) {
			if ( 0 !== strpos( $day, $ym ) ) {
				continue;
			}
			foreach ( $rows as $key => $r ) {
				list( $prov, $model, $feat ) = array_pad( explode( '|', $key, 3 ), 3, '' );
				$cells                       = array( $day, $prov, $model, $feat, $r['n'], $r['err'], $r['in'], $r['cr'], $r['cw'], $r['out'], $r['img'], round( $r['usd'], 6 ) );
				// กัน CSV injection: เซลล์ข้อความที่ขึ้นต้นด้วย = + - @ ใส่ ' นำหน้า.
				foreach ( $cells as $i => $c ) {
					if ( is_string( $c ) && preg_match( '/^[=+\-@]/', $c ) ) {
						$cells[ $i ] = "'" . $c;
					}
				}
				fputcsv( $o, $cells );
			}
		}
		fclose( $o );
		exit;
	}
}

MZ_AI_Usage::init();
