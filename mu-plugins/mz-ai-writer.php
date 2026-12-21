<?php
/**
 * Plugin Name: MZ AI เขียนบทความ
 * Description: แอดมินพิมพ์เนื้อหาย่อ ๆ แล้วให้ Claude เรียบเรียงเป็นบทความเต็ม พร้อมภาพประกอบจาก Gemini หรือ Unsplash แล้วบันทึกเป็นฉบับร่างหรือเผยแพร่ทันที
 * Version: 1.2.2
 *
 * วางไว้ใน wp-content/mu-plugins/
 * เมนู: wp-admin > "AI เขียนบทความ" (เขียน) และ "AI เขียนบทความ > ตั้งค่า" (ใส่ API key เฉพาะผู้ดูแล)
 * API key เก็บใน option mz_ai_writer (ไม่ autoload) หรือกำหนดใน wp-config.php ด้วยค่าคงที่
 *   MZ_AI_ANTHROPIC_KEY, MZ_AI_GEMINI_KEY, MZ_AI_UNSPLASH_KEY (ค่าคงที่ชนะค่าในหน้าตั้งค่า)
 * เรียก API ด้วย HTTP ตรง (wp_remote_post) เพราะโฮสต์นี้ติดตั้ง composer/SDK ไม่ได้
 * ข่าวจากลิงก์ (1.2.0): วางลิงก์ข่าวต่างประเทศ เซิร์ฟเวอร์ดึงเนื้อข่าว (wp_safe_remote_get) แล้ว Claude เรียบเรียงใหม่เป็นไทย ใส่ "ที่มา" ท้ายบทความ
 * เทรนด์วันนี้ (1.2.0): ดึง RSS ฟรี (Google Trends ไทย, Google News, เว็บข่าวรถ) ให้ Claude เสนอหัวข้อ เก็บใน option mz_ai_trends
 *   รันเองทุกเช้า 06:00 (wp-cron mz_ai_trends_daily) เมื่อตั้งเป็นอัตโนมัติ ดึงได้วันละ 1 ครั้ง (นับตามวันของเว็บ) ไม่นับเครดิตบทความ
 * โควตา: นับ 1 ครั้งต่อบทความที่ Claude เขียนสำเร็จ เก็บใน option mz_ai_writer_usage จำกัดตาม monthly_limit (0 = ไม่จำกัด)
 * ถอนการติดตั้ง: ลบไฟล์นี้ บทความและรูปที่สร้างไปแล้วยังอยู่ครบ แล้วลบ option mz_ai_writer และ mz_ai_writer_usage ได้ถ้าต้องการ
 */

defined( 'ABSPATH' ) || exit;

final class MZ_AI_Writer {

	const OPT      = 'mz_ai_writer';
	const SLUG     = 'mz-ai-writer';
	const CAP      = 'edit_posts';      // ใครเขียนบทความได้ ก็ใช้ AI ช่วยเขียนได้.
	const CAP_SET  = 'manage_options';  // ตั้งค่า / ใส่ key เฉพาะผู้ดูแล.
	const JOB_TTL  = 7200;
	const API_VER  = '2026-10-21';
	const MAX_IMAGES = 2; // ภาพสูงสุดต่อบทความ (รวมภาพปก).
	const USAGE    = 'mz_ai_writer_usage'; // array( 'month' => 'Y-m', 'count' => n, 'log' => array(...) ).
	const TRENDS   = 'mz_ai_trends';       // ผลเทรนด์ล่าสุด: t, summary, topics, model, sources.
	const CRON     = 'mz_ai_trends_daily';
	const SOURCE_MAX = 20000;              // ความยาวเนื้อข่าวต้นฉบับสูงสุดที่ส่งให้ Claude (ตัวอักษร).

	public static function claude_models() {
		return array(
			'claude-opus-5-5'   => 'Claude Opus 5.5 (เขียนดีที่สุด แนะนำ ~4-6 บาท/บทความ)',
			'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (เร็วกว่า ถูกกว่าครึ่งหนึ่ง)',
			'claude-haiku-5-5'  => 'Claude Haiku 5.5 (ถูกที่สุด เหมาะข่าวสั้น)',
		);
	}

	public static function gemini_models() {
		return array(
			'gemini-3.1-flash-image'      => 'Nano Banana 2 (gemini-3.1-flash-image) แนะนำ',
			'gemini-3.1-flash-lite-image' => 'Nano Banana 2 Lite (เร็ว ถูกที่สุด)',
			'gemini-3-pro-image'          => 'Nano Banana Pro (ละเอียดที่สุด แพงกว่า)',
		);
	}

	public static function defaults() {
		return array(
			'anthropic_key'  => '',
			'gemini_key'     => '',
			'unsplash_key'   => '',
			'claude_model'   => 'claude-opus-5-5',
			'effort'         => 'medium',
			'gemini_model'   => 'gemini-3.1-flash-image',
			'image_source'   => 'gemini',
			'default_status' => 'draft',
			'monthly_limit'  => 30,
			'style'          => "เว็บข่าวและรีวิวรถยนต์ MZ Thailand ผู้อ่านคือคนไทยที่สนใจรถยนต์ ภาษาเป็นกันเองแต่น่าเชื่อถือ กระชับ อ่านง่าย",
			'foreign_news'   => '1',               // เขียนจากลิงก์ข่าว: '1' เปิด / '0' ปิด.
			'trends'         => 'manual',          // เทรนด์วันนี้: 'auto' (ทุกเช้า) / 'manual' (กดเอง) / 'off'.
			'trends_model'   => 'claude-opus-5-5',
			'trend_feeds'    => self::default_feeds(),
		);
	}

	/** แหล่งเทรนด์เริ่มต้น (RSS ฟรี ไม่ต้องใช้ key) บรรทัดละ "ชื่อ | URL". */
	public static function default_feeds() {
		$gnews = 'https://news.google.com/rss/search?q=' . rawurlencode( 'รถยนต์ OR รถยนต์ไฟฟ้า OR รถEV when:2d' ) . '&hl=th&gl=TH&ceid=TH:th';
		return implode(
			"\n",
			array(
				'Google Trends ไทย | https://trends.google.com/trending/rss?geo=TH',
				'Google News ไทย | ' . $gnews,
				'CarNewsChina | https://carnewschina.com/feed/',
				'Paultan.org | https://paultan.org/feed/',
				'Electrek | https://electrek.co/feed/',
				'Carscoops | https://www.carscoops.com/feed/',
				'InsideEVs | https://insideevs.com/rss/articles/all/',
			)
		);
	}

	/** ค่าของฟีเจอร์ย่อย (ใช้โดย Package Control): 'foreign_news' => '1'/'0', 'trends' => 'auto'/'manual'/'off'. */
	public static function feature( $key ) {
		$s = self::settings();
		if ( 'foreign_news' === $key ) {
			return '0' === (string) $s['foreign_news'] ? '0' : '1';
		}
		if ( 'trends' === $key ) {
			return in_array( $s['trends'], array( 'auto', 'manual', 'off' ), true ) ? $s['trends'] : 'manual';
		}
		return null;
	}

	/** เปลี่ยนค่าฟีเจอร์ย่อย (ใช้โดย Package Control) แล้วตั้ง/ยกเลิก cron ให้ตรงกัน. */
	public static function set_feature( $key, $val ) {
		$allowed = array( 'foreign_news' => array( '1', '0' ), 'trends' => array( 'auto', 'manual', 'off' ) );
		if ( ! isset( $allowed[ $key ] ) || ! in_array( (string) $val, $allowed[ $key ], true ) ) {
			return false;
		}
		$o         = get_option( self::OPT, array() );
		$o         = is_array( $o ) ? $o : array();
		$o[ $key ] = (string) $val;
		update_option( self::OPT, $o, false );
		self::schedule();
		return true;
	}

	public static function settings() {
		$s = get_option( self::OPT, array() );
		$s = wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
		foreach ( array( 'anthropic_key' => 'MZ_AI_ANTHROPIC_KEY', 'gemini_key' => 'MZ_AI_GEMINI_KEY', 'unsplash_key' => 'MZ_AI_UNSPLASH_KEY' ) as $k => $const ) {
			if ( defined( $const ) && constant( $const ) ) {
				$s[ $k ]            = constant( $const );
				$s[ $k . '_const' ] = true;
			}
		}
		return $s;
	}

	/* ------------------------------------------------------------------ */
	/* โควตารายเดือน                                                       */
	/* ------------------------------------------------------------------ */

	private static function month() {
		return wp_date( 'Y-m' ); // นับตามเวลาไทยของเว็บ ขึ้นเดือนใหม่ = เริ่มนับใหม่.
	}

	/** ยอดใช้เดือนนี้: array( used, limit, left ) โดย limit 0 = ไม่จำกัด (left = null). */
	public static function usage() {
		$u     = get_option( self::USAGE, array() );
		$used  = ( is_array( $u ) && isset( $u['month'] ) && $u['month'] === self::month() ) ? (int) $u['count'] : 0;
		$limit = (int) self::settings()['monthly_limit'];
		return array(
			'used'  => $used,
			'limit' => $limit,
			'left'  => $limit > 0 ? max( 0, $limit - $used ) : null,
		);
	}

	private static function count_use( $title ) {
		$u = get_option( self::USAGE, array() );
		if ( ! is_array( $u ) || ! isset( $u['month'] ) || $u['month'] !== self::month() ) {
			$u = array( 'month' => self::month(), 'count' => 0, 'log' => array() );
		}
		$u['count']++;
		$u['log'][] = array( 't' => time(), 'user' => get_current_user_id(), 'title' => mb_substr( (string) $title, 0, 120 ) );
		$u['log']   = array_slice( $u['log'], -100 );
		update_option( self::USAGE, $u, false );
	}

	private static function thai_month() {
		$m = array( '', 'มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม' );
		return $m[ (int) wp_date( 'n' ) ] . ' ' . ( (int) wp_date( 'Y' ) + 543 );
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_mz_ai_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_mz_ai_reset_usage', array( __CLASS__, 'reset_usage' ) );
		add_action( 'wp_ajax_mz_ai_write', array( __CLASS__, 'ajax_write' ) );
		add_action( 'wp_ajax_mz_ai_image', array( __CLASS__, 'ajax_image' ) );
		add_action( 'wp_ajax_mz_ai_create', array( __CLASS__, 'ajax_create' ) );
		add_action( 'wp_ajax_mz_ai_test', array( __CLASS__, 'ajax_test' ) );
		add_action( 'wp_head', array( __CLASS__, 'meta_description' ), 2 );
		add_action( 'add_meta_boxes_post', array( __CLASS__, 'meta_box' ) );
		add_action( 'wp_ajax_mz_ai_fetch', array( __CLASS__, 'ajax_fetch' ) );
		add_action( 'wp_ajax_mz_ai_trends', array( __CLASS__, 'ajax_trends' ) );
		add_action( self::CRON, array( __CLASS__, 'cron_trends' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
	}

	/** เทรนด์อัตโนมัติ: ตั้ง cron ทุกวัน 06:00 ตามเวลาเว็บ ถ้าไม่ใช่โหมดอัตโนมัติให้ยกเลิก. */
	public static function schedule() {
		$next = wp_next_scheduled( self::CRON );
		if ( 'auto' !== self::feature( 'trends' ) ) {
			if ( $next ) {
				wp_clear_scheduled_hook( self::CRON );
			}
			return;
		}
		if ( ! $next ) {
			$d = new DateTime( 'today 06:00', wp_timezone() );
			if ( $d->getTimestamp() <= time() ) {
				$d->modify( '+1 day' );
			}
			wp_schedule_event( $d->getTimestamp(), 'daily', self::CRON );
		}
	}

	/** กล่อง "ควรตรวจก่อนเผยแพร่" ในหน้าแก้ไขบทความที่ AI เขียน. */
	public static function meta_box( $post ) {
		if ( ! get_post_meta( $post->ID, '_mz_ai_generated', true ) ) {
			return;
		}
		add_meta_box(
			'mz-ai-review',
			'✨ เขียนโดย AI — ควรตรวจ',
			function ( $post ) {
				$notes = (array) get_post_meta( $post->ID, '_mz_ai_review_notes', true );
				$notes = array_filter( $notes );
				echo '<p>ตรวจราคา สเปก วันที่ และภาพปกให้ถูกต้องก่อนเผยแพร่</p>';
				if ( $notes ) {
					echo '<ul style="list-style:disc;margin-left:18px">';
					foreach ( $notes as $n ) {
						echo '<li>' . esc_html( $n ) . '</li>';
					}
					echo '</ul>';
				}
				$d = get_post_meta( $post->ID, '_mz_ai_seo_desc', true );
				if ( $d ) {
					echo '<p><strong>คำอธิบาย SEO:</strong> ' . esc_html( $d ) . '</p>';
				}
			},
			'post',
			'side',
			'high'
		);
	}

	public static function menu() {
		add_menu_page( 'AI เขียนบทความ', 'AI เขียนบทความ', self::CAP, self::SLUG, array( __CLASS__, 'render_writer' ), 'dashicons-edit-large', 4 );
		add_submenu_page( self::SLUG, 'AI เขียนบทความ', 'เขียนบทความใหม่', self::CAP, self::SLUG, array( __CLASS__, 'render_writer' ) );
		add_submenu_page( self::SLUG, 'ตั้งค่า AI', 'ตั้งค่า', self::CAP_SET, self::SLUG . '-settings', array( __CLASS__, 'render_settings' ) );
	}

	/* ------------------------------------------------------------------ */
	/* หน้าตั้งค่า                                                          */
	/* ------------------------------------------------------------------ */

	private static function mask( $key ) {
		$key = (string) $key;
		return '' === $key ? '' : str_repeat( '•', 8 ) . substr( $key, -4 );
	}

	public static function render_settings() {
		if ( ! current_user_can( self::CAP_SET ) ) {
			return;
		}
		$s     = self::settings();
		$saved = isset( $_GET['saved'] );
		?>
		<div class="wrap mzai">
			<h1>ตั้งค่า AI เขียนบทความ</h1>
			<?php if ( $saved ) : ?><div class="notice notice-success is-dismissible"><p>บันทึกแล้ว</p></div><?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mz_ai_settings">
				<?php wp_nonce_field( 'mz_ai_settings' ); ?>
				<h2>API key</h2>
				<p class="description">key เก็บในฐานข้อมูลของเว็บ แสดงแค่ 4 ตัวท้าย เว้นว่างไว้ = ใช้ค่าเดิม ติ๊ก "ลบ" เพื่อล้างค่า</p>
				<table class="form-table" role="presentation">
					<?php
					$keys = array(
						'anthropic_key' => array( 'Anthropic (Claude) — จำเป็น', 'https://platform.claude.com/settings/keys', 'สร้าง key ที่ platform.claude.com > API keys (ต้องเติมเครดิตก่อน)' ),
						'gemini_key'    => array( 'Google Gemini — สำหรับสร้างภาพ', 'https://aistudio.google.com/apikey', 'สร้าง key ที่ Google AI Studio (ต้องเปิด billing จึงสร้างภาพได้)' ),
						'unsplash_key'  => array( 'Unsplash Access Key — ภาพถ่ายฟรี (ไม่บังคับ)', 'https://unsplash.com/oauth/applications', 'สมัครแอปที่ unsplash.com/developers ใช้ "Access Key"' ),
					);
					foreach ( $keys as $k => $info ) :
						?>
						<tr>
							<th scope="row"><label for="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $info[0] ); ?></label></th>
							<td>
								<?php if ( ! empty( $s[ $k . '_const' ] ) ) : ?>
									<code><?php echo esc_html( self::mask( $s[ $k ] ) ); ?></code> <span class="description">(กำหนดไว้ใน wp-config.php)</span>
								<?php else : ?>
									<input type="password" autocomplete="new-password" class="regular-text" id="<?php echo esc_attr( $k ); ?>" name="<?php echo esc_attr( $k ); ?>" placeholder="<?php echo esc_attr( $s[ $k ] ? self::mask( $s[ $k ] ) : 'วาง key ที่นี่' ); ?>">
									<?php if ( $s[ $k ] ) : ?><label><input type="checkbox" name="<?php echo esc_attr( $k ); ?>_clear" value="1"> ลบ</label><?php endif; ?>
								<?php endif; ?>
								<p class="description"><?php echo esc_html( $info[2] ); ?> — <a href="<?php echo esc_url( $info[1] ); ?>" target="_blank" rel="noopener">เปิดหน้าสร้าง key</a></p>
							</td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<th scope="row">ทดสอบการเชื่อมต่อ</th>
						<td><button type="button" class="button" id="mzai-test">ทดสอบ key ที่บันทึกไว้</button> <span id="mzai-test-out"></span></td>
					</tr>
				</table>

				<h2>จำนวนครั้งต่อเดือน</h2>
				<?php $u = self::usage(); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="monthly_limit">เขียนบทความด้วย AI ได้</label></th>
						<td><input type="number" min="0" max="10000" step="1" class="small-text" name="monthly_limit" id="monthly_limit" value="<?php echo (int) $s['monthly_limit']; ?>"> ครั้ง/เดือน
						<p class="description">นับ 1 ครั้งต่อ 1 บทความที่ AI เขียนสำเร็จ (สร้างภาพไม่นับแยก) ขึ้นเดือนใหม่เริ่มนับใหม่อัตโนมัติ ใส่ 0 = ไม่จำกัด</p></td>
					</tr>
					<tr>
						<th scope="row">ใช้ไปแล้วเดือนนี้</th>
						<td><strong><?php echo (int) $u['used']; ?></strong><?php echo $u['limit'] ? ' / ' . (int) $u['limit'] . ' ครั้ง (เหลือ ' . (int) $u['left'] . ')' : ' ครั้ง (ไม่จำกัด)'; ?> — <?php echo esc_html( self::thai_month() ); ?>
						<?php if ( $u['used'] ) : ?>
							<button type="submit" class="button-link" form="mzai-reset" onclick="return confirm('รีเซ็ตยอดใช้เดือนนี้เป็น 0?');">รีเซ็ตเป็น 0</button>
						<?php endif; ?>
						</td>
					</tr>
				</table>

				<h2>การเขียน</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="claude_model">โมเดล Claude</label></th>
						<td><select name="claude_model" id="claude_model">
							<?php foreach ( self::claude_models() as $id => $label ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['claude_model'], $id ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
					<tr>
						<th scope="row"><label for="effort">ความละเอียดในการคิด</label></th>
						<td><select name="effort" id="effort">
							<?php foreach ( array( 'low' => 'เร็ว (low)', 'medium' => 'ปกติ (medium) แนะนำ', 'high' => 'ละเอียด (high) ช้ากว่า' ) as $id => $label ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['effort'], $id ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
					<tr>
						<th scope="row"><label for="style">สไตล์ของเว็บ</label></th>
						<td><textarea name="style" id="style" rows="4" class="large-text"><?php echo esc_textarea( $s['style'] ); ?></textarea>
						<p class="description">AI จะเขียนตามแนวนี้ทุกบทความ เช่น กลุ่มผู้อ่าน น้ำเสียง คำที่ห้ามใช้</p></td>
					</tr>
					<tr>
						<th scope="row">หลังเขียนเสร็จ (ค่าเริ่มต้น)</th>
						<td>
							<label><input type="radio" name="default_status" value="draft" <?php checked( $s['default_status'], 'draft' ); ?>> เก็บเป็นฉบับร่างให้ตรวจก่อน (แนะนำ)</label><br>
							<label><input type="radio" name="default_status" value="publish" <?php checked( $s['default_status'], 'publish' ); ?>> เผยแพร่ทันที</label>
						</td>
					</tr>
				</table>

				<h2>ภาพประกอบ</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">แหล่งภาพ (ค่าเริ่มต้น)</th>
						<td>
							<label><input type="radio" name="image_source" value="gemini" <?php checked( $s['image_source'], 'gemini' ); ?>> Gemini สร้างภาพใหม่ (ภาพประกอบทั่วไป ไม่ใช่รถรุ่นจริง)</label><br>
							<label><input type="radio" name="image_source" value="unsplash" <?php checked( $s['image_source'], 'unsplash' ); ?>> Unsplash ภาพถ่ายจริงฟรี (ใส่เครดิตช่างภาพให้อัตโนมัติ)</label><br>
							<label><input type="radio" name="image_source" value="none" <?php checked( $s['image_source'], 'none' ); ?>> ไม่ใส่ภาพ (อัปโหลดเอง)</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gemini_model">โมเดลสร้างภาพ</label></th>
						<td><select name="gemini_model" id="gemini_model">
							<?php foreach ( self::gemini_models() as $id => $label ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['gemini_model'], $id ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
				</table>
				<h2>ข่าวจากลิงก์ และเทรนด์วันนี้</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">เขียนจากลิงก์ข่าว</th>
						<td><label><input type="checkbox" name="foreign_news" value="1" <?php checked( self::feature( 'foreign_news' ), '1' ); ?>> เปิดโหมด "ข่าวจากลิงก์" วางลิงก์ข่าวต่างประเทศแล้ว AI เรียบเรียงเป็นภาษาไทย พร้อมใส่ที่มาท้ายบทความ</label>
						<p class="description">ใช้ key ของ Claude ตัวเดิม นับ 1 เครดิตต่อบทความเหมือนปกติ (ประมาณ 5-7 บาท/บทความกับ Opus 5.5)</p></td>
					</tr>
					<tr>
						<th scope="row">เทรนด์วันนี้</th>
						<td>
							<label><input type="radio" name="trends" value="auto" <?php checked( self::feature( 'trends' ), 'auto' ); ?>> อัตโนมัติทุกเช้า 06:00</label><br>
							<label><input type="radio" name="trends" value="manual" <?php checked( self::feature( 'trends' ), 'manual' ); ?>> กดดึงเองเมื่อต้องการ</label><br>
							<label><input type="radio" name="trends" value="off" <?php checked( self::feature( 'trends' ), 'off' ); ?>> ปิด</label>
							<p class="description">ดึงได้วันละ 1 ครั้ง (ถ้าตั้งอัตโนมัติ รอบ 06:00 นับเป็นครั้งของวันนั้น) ไม่นับเครดิตบทความ</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="trends_model">โมเดลสำหรับเทรนด์</label></th>
						<td><select name="trends_model" id="trends_model">
							<?php
							$tm = array(
								'claude-opus-5-5'   => 'Claude Opus 5.5 (ประมาณ 3 บาท/ครั้ง)',
								'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (ประมาณ 1.5 บาท/ครั้ง)',
								'claude-haiku-5-5'  => 'Claude Haiku 5.5 (ประมาณ 0.1 บาท/ครั้ง ประหยัดสุด)',
							);
							foreach ( $tm as $id => $label ) :
								?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['trends_model'], $id ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
					<tr>
						<th scope="row"><label for="trend_feeds">แหล่งเทรนด์ (RSS)</label></th>
						<td><textarea name="trend_feeds" id="trend_feeds" rows="8" class="large-text code"><?php echo esc_textarea( $s['trend_feeds'] ); ?></textarea>
						<p class="description">บรรทัดละ 1 แหล่ง รูปแบบ <code>ชื่อ | ลิงก์ RSS</code> (ฟรี ไม่ต้องใช้ key) ลบข้อความทั้งหมดแล้วบันทึก = กลับเป็นค่าเริ่มต้น</p></td>
					</tr>
				</table>
				<?php submit_button( 'บันทึกการตั้งค่า' ); ?>
			</form>
			<form id="mzai-reset" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mz_ai_reset_usage">
				<?php wp_nonce_field( 'mz_ai_reset_usage', '_mzreset' ); ?>
			</form>
		</div>
		<script>
		document.getElementById('mzai-test').addEventListener('click', function () {
			var out = document.getElementById('mzai-test-out'); out.textContent = 'กำลังทดสอบ...';
			var fd = new FormData(); fd.append('action', 'mz_ai_test'); fd.append('_ajax_nonce', <?php echo wp_json_encode( wp_create_nonce( 'mz_ai_test' ) ); ?>);
			fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
				out.textContent = j && j.data ? j.data : 'ทดสอบไม่สำเร็จ';
			}).catch(function () { out.textContent = 'ทดสอบไม่สำเร็จ'; });
		});
		</script>
		<?php
	}

	public static function save_settings() {
		if ( ! current_user_can( self::CAP_SET ) ) {
			wp_die( 'ไม่มีสิทธิ์' );
		}
		check_admin_referer( 'mz_ai_settings' );
		$old = get_option( self::OPT, array() );
		$old = wp_parse_args( is_array( $old ) ? $old : array(), self::defaults() );
		$new = $old;
		foreach ( array( 'anthropic_key', 'gemini_key', 'unsplash_key' ) as $k ) {
			$v = isset( $_POST[ $k ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : '';
			if ( '' !== $v ) {
				$new[ $k ] = $v;
			} elseif ( ! empty( $_POST[ $k . '_clear' ] ) ) {
				$new[ $k ] = '';
			}
		}
		$pick = function ( $key, $allowed ) use ( &$new ) {
			$v = isset( $_POST[ $key ] ) ? sanitize_key( wp_unslash( $_POST[ $key ] ) ) : '';
			if ( in_array( $v, $allowed, true ) ) {
				$new[ $key ] = $v;
			}
		};
		$pick( 'effort', array( 'low', 'medium', 'high' ) );
		$pick( 'image_source', array( 'gemini', 'unsplash', 'none' ) );
		$pick( 'default_status', array( 'draft', 'publish' ) );
		if ( isset( $_POST['monthly_limit'] ) ) {
			$new['monthly_limit'] = min( 10000, absint( $_POST['monthly_limit'] ) );
		}
		$m = isset( $_POST['claude_model'] ) ? sanitize_text_field( wp_unslash( $_POST['claude_model'] ) ) : '';
		if ( isset( self::claude_models()[ $m ] ) ) {
			$new['claude_model'] = $m;
		}
		$g = isset( $_POST['gemini_model'] ) ? sanitize_text_field( wp_unslash( $_POST['gemini_model'] ) ) : '';
		if ( isset( self::gemini_models()[ $g ] ) ) {
			$new['gemini_model'] = $g;
		}
		if ( isset( $_POST['style'] ) ) {
			$new['style'] = sanitize_textarea_field( wp_unslash( $_POST['style'] ) );
		}
		$new['foreign_news'] = empty( $_POST['foreign_news'] ) ? '0' : '1';
		$pick( 'trends', array( 'auto', 'manual', 'off' ) );
		$tm = isset( $_POST['trends_model'] ) ? sanitize_text_field( wp_unslash( $_POST['trends_model'] ) ) : '';
		if ( isset( self::claude_models()[ $tm ] ) ) {
			$new['trends_model'] = $tm;
		}
		if ( isset( $_POST['trend_feeds'] ) ) {
			$lines = array();
			// parse_feeds ทำความสะอาดทีละบรรทัด (ไม่ใช้ sanitize_textarea_field เพราะจะลบ %xx ใน URL).
			foreach ( self::parse_feeds( wp_unslash( $_POST['trend_feeds'] ) ) as $f ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$lines[] = $f['name'] . ' | ' . $f['url'];
			}
			$new['trend_feeds'] = $lines ? implode( "\n", $lines ) : self::default_feeds();
		}
		update_option( self::OPT, $new, false );
		self::schedule();
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '-settings&saved=1' ) );
		exit;
	}

	public static function reset_usage() {
		if ( ! current_user_can( self::CAP_SET ) ) {
			wp_die( 'ไม่มีสิทธิ์' );
		}
		check_admin_referer( 'mz_ai_reset_usage', '_mzreset' );
		$u          = get_option( self::USAGE, array() );
		$u          = is_array( $u ) ? $u : array();
		$u['month'] = self::month();
		$u['count'] = 0;
		update_option( self::USAGE, $u, false );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '-settings&saved=1' ) );
		exit;
	}

	public static function ajax_test() {
		check_ajax_referer( 'mz_ai_test' );
		if ( ! current_user_can( self::CAP_SET ) ) {
			wp_send_json_error( 'ไม่มีสิทธิ์' );
		}
		$s   = self::settings();
		$out = array();
		if ( $s['anthropic_key'] ) {
			$r     = wp_remote_get( 'https://api.anthropic.com/v1/models/' . rawurlencode( $s['claude_model'] ), array( 'timeout' => 20, 'headers' => array( 'x-api-key' => $s['anthropic_key'], 'anthropic-version' => self::API_VER ) ) );
			$code  = is_wp_error( $r ) ? 0 : wp_remote_retrieve_response_code( $r );
			$out[] = 'Claude: ' . ( 200 === $code ? 'ใช้ได้ ✓' : 'ใช้ไม่ได้ (' . ( $code ? 'HTTP ' . $code : $r->get_error_message() ) . ')' );
		} else {
			$out[] = 'Claude: ยังไม่ใส่ key';
		}
		if ( $s['gemini_key'] ) {
			$r     = wp_remote_get( 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $s['gemini_model'] ), array( 'timeout' => 20, 'headers' => array( 'x-goog-api-key' => $s['gemini_key'] ) ) );
			$code  = is_wp_error( $r ) ? 0 : wp_remote_retrieve_response_code( $r );
			$out[] = 'Gemini: ' . ( 200 === $code ? 'ใช้ได้ ✓' : 'ใช้ไม่ได้ (' . ( $code ? 'HTTP ' . $code : $r->get_error_message() ) . ')' );
		} else {
			$out[] = 'Gemini: ยังไม่ใส่ key';
		}
		if ( $s['unsplash_key'] ) {
			$r     = wp_remote_get( 'https://api.unsplash.com/photos/random?count=1', array( 'timeout' => 20, 'headers' => array( 'Authorization' => 'Client-ID ' . $s['unsplash_key'], 'Accept-Version' => 'v1' ) ) );
			$code  = is_wp_error( $r ) ? 0 : wp_remote_retrieve_response_code( $r );
			$out[] = 'Unsplash: ' . ( 200 === $code ? 'ใช้ได้ ✓' : 'ใช้ไม่ได้ (' . ( $code ? 'HTTP ' . $code : $r->get_error_message() ) . ')' );
		}
		wp_send_json_success( implode( ' · ', $out ) );
	}

	/* ------------------------------------------------------------------ */
	/* หน้าเขียนบทความ                                                     */
	/* ------------------------------------------------------------------ */

	public static function render_writer() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s          = self::settings();
		$cats       = get_categories( array( 'hide_empty' => false ) );
		$can_pub    = current_user_can( 'publish_posts' );
		$has_claude = (bool) $s['anthropic_key'];
		$u          = self::usage();
		$out_of     = $u['limit'] && $u['left'] <= 0;
		$src        = $s['image_source'];
		$foreign_on = '1' === self::feature( 'foreign_news' );
		$trends_on  = 'off' !== self::feature( 'trends' );
		if ( ( 'gemini' === $src && ! $s['gemini_key'] ) || ( 'unsplash' === $src && ! $s['unsplash_key'] ) ) {
			$src = $s['gemini_key'] ? 'gemini' : ( $s['unsplash_key'] ? 'unsplash' : 'none' );
		}
		?>
		<div class="wrap mzai">
			<h1>✨ AI เขียนบทความ</h1>
			<p class="mzai-lead">พิมพ์หัวข้อและเนื้อหาย่อ ๆ (ใส่ตัวเลข ราคา สเปกที่ถูกต้องไว้ให้ครบ) แล้วให้ AI เรียบเรียงเป็นบทความเต็ม พร้อมภาพประกอบ</p>
			<div class="mzai-credit<?php echo $out_of ? ' is-empty' : ( $u['limit'] && $u['left'] <= 5 ? ' is-low' : '' ); ?>">
				<div class="mzai-credit__num"><span id="mzai-left"><?php echo $u['limit'] ? (int) $u['left'] : '∞'; ?></span><?php if ( $u['limit'] ) : ?><small> / <?php echo (int) $u['limit']; ?></small><?php endif; ?></div>
				<div class="mzai-credit__txt">
					<strong>เครดิตคงเหลือเดือน<?php echo esc_html( self::thai_month() ); ?></strong>
					<span id="mzai-used">ใช้ไปแล้ว <?php echo (int) $u['used']; ?> บทความ</span>
					<?php if ( $u['limit'] ) : ?><span class="mzai-credit__bar"><i style="width:<?php echo (int) round( 100 * min( 1, $u['used'] / max( 1, $u['limit'] ) ) ); ?>%"></i></span><?php endif; ?>
					<span class="description">เริ่มนับใหม่ทุกวันที่ 1<?php echo $out_of ? ' — เครดิตเดือนนี้หมดแล้ว' : ''; ?></span>
				</div>
			</div>
			<?php if ( ! $has_claude ) : ?>
				<div class="notice notice-warning"><p>ยังไม่ได้ใส่ API key ของ Claude
				<?php if ( current_user_can( self::CAP_SET ) ) : ?> — <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ); ?>">ไปที่หน้าตั้งค่า</a><?php else : ?> — แจ้งผู้ดูแลเว็บให้ตั้งค่า<?php endif; ?></p></div>
			<?php endif; ?>

			<?php if ( $trends_on ) : ?>
				<div class="mzai-card mzai-trends" id="mzai-trends">
					<div class="mzai-trends__head">
						<h2>🔥 เทรนด์วันนี้</h2>
						<span class="mzai-trends__meta" id="mzai-trends-meta"></span>
						<button type="button" class="button" id="mzai-trends-btn" <?php disabled( ! $has_claude ); ?>>ดึงเทรนด์ล่าสุด</button>
					</div>
					<p class="mzai-trends__sum" id="mzai-trends-sum"></p>
					<div class="mzai-trends__list" id="mzai-trends-list"></div>
				</div>
			<?php endif; ?>

			<div class="mzai-grid">
				<form id="mzai-form" class="mzai-card">
					<?php if ( $foreign_on ) : ?>
						<div class="mzai-mode" role="radiogroup" aria-label="เขียนจาก">
							<label><input type="radio" name="mode" value="manual" checked> ✍️ เขียนจากข้อมูลที่พิมพ์</label>
							<label><input type="radio" name="mode" value="link"> 🌍 ข่าวจากลิงก์ (ต่างประเทศ)</label>
						</div>
						<div class="mzai-link" id="mzai-link" hidden>
							<div class="mzai-field"><label for="mzai-url"><span>ลิงก์ข่าวต้นฉบับ *</span></label>
								<div class="mzai-link__row">
									<input type="url" name="source_url" id="mzai-url" maxlength="1000" placeholder="https://carnewschina.com/2026/12/20/...">
									<button type="button" class="button" id="mzai-fetch">ดึงเนื้อข่าว</button>
								</div>
								<p class="mzai-link__status" id="mzai-fetch-status">วางลิงก์ข่าวแล้วกด "ดึงเนื้อข่าว" ถ้าเว็บนั้นดึงไม่ได้ คัดลอกเนื้อข่าวมาวางในช่องเนื้อหาเองได้</p>
							</div>
							<input type="hidden" name="source_name" id="mzai-source-name">
						</div>
					<?php endif; ?>
					<label class="mzai-field"><span id="mzai-topic-label">หัวข้อ / ชื่อเรื่อง *</span>
						<input type="text" name="topic" required maxlength="300" placeholder="เช่น BYD Seal 2027 ไมเนอร์เชนจ์ เปิดราคาในไทย"></label>
					<label class="mzai-field"><span id="mzai-brief-label">เนื้อหาโดยสังเขป *</span>
						<textarea name="brief" rows="10" required placeholder="- เปิดตัว 20 ธ.ค. 2569 ที่งาน...&#10;- ราคา 1.299 ล้านบาท&#10;- แบตเตอรี่ 82.5 kWh วิ่งได้ 650 กม. (NEDC)&#10;- จุดเด่น / สิ่งที่เปลี่ยน ...&#10;(วางข่าวประชาสัมพันธ์ทั้งชิ้นก็ได้)"></textarea></label>
					<div class="mzai-row">
						<label class="mzai-field"><span>หมวดหมู่</span>
							<select name="category">
								<?php foreach ( $cats as $c ) : if ( 1 === (int) $c->term_id ) { continue; } ?>
									<option value="<?php echo (int) $c->term_id; ?>"><?php echo esc_html( $c->name ); ?></option>
								<?php endforeach; ?>
							</select></label>
						<label class="mzai-field"><span>ความยาว</span>
							<select name="length">
								<option value="short">สั้น (~400 คำ) ข่าวด่วน</option>
								<option value="medium" selected>กลาง (~800 คำ)</option>
								<option value="long">ยาว (~1,400 คำ) รีวิว/บทวิเคราะห์</option>
							</select></label>
					</div>
					<div class="mzai-row">
						<label class="mzai-field"><span>ภาพประกอบ</span>
							<select name="image_source">
								<option value="gemini" <?php selected( $src, 'gemini' ); ?> <?php disabled( ! $s['gemini_key'] ); ?>>Gemini สร้างภาพ<?php echo $s['gemini_key'] ? '' : ' (ยังไม่ใส่ key)'; ?></option>
								<option value="unsplash" <?php selected( $src, 'unsplash' ); ?> <?php disabled( ! $s['unsplash_key'] ); ?>>Unsplash ภาพถ่ายฟรี<?php echo $s['unsplash_key'] ? '' : ' (ยังไม่ใส่ key)'; ?></option>
								<option value="none" <?php selected( $src, 'none' ); ?>>ไม่ใส่ภาพ</option>
							</select></label>
						<label class="mzai-field"><span>จำนวนภาพ (รวมภาพปก)</span>
							<select name="images">
								<option value="1">1 (ภาพปกอย่างเดียว)</option>
								<option value="2" selected>2 (ภาพปก + ภาพในเนื้อหา 1 ภาพ)</option>
							</select></label>
					</div>
					<label class="mzai-field"><span>สั่ง AI เพิ่มเติม (ไม่บังคับ)</span>
						<input type="text" name="extra" maxlength="500" placeholder="เช่น เน้นเปรียบเทียบกับคู่แข่ง, ปิดท้ายด้วยตารางสเปก"></label>
					<fieldset class="mzai-field"><span>เมื่อเสร็จแล้ว</span>
						<label><input type="radio" name="status" value="draft" <?php checked( 'publish' !== $s['default_status'] || ! $can_pub ); ?>> เก็บเป็นฉบับร่างให้ตรวจก่อน (แนะนำ)</label>
						<label><input type="radio" name="status" value="publish" <?php checked( 'publish' === $s['default_status'] && $can_pub ); ?> <?php disabled( ! $can_pub ); ?>> เผยแพร่ทันที</label>
					</fieldset>
					<button type="submit" class="button button-primary button-hero" <?php disabled( ! $has_claude || $out_of ); ?>>✨ ให้ AI เขียน</button>
				</form>

				<div class="mzai-card mzai-side">
					<h2>ความคืบหน้า</h2>
					<ol id="mzai-steps" class="mzai-steps"><li class="idle">รอเริ่ม</li></ol>
					<div id="mzai-result"></div>
					<details class="mzai-tips" open>
						<summary>เคล็ดลับ</summary>
						<ul>
							<li>AI ใช้เฉพาะข้อมูลที่คุณพิมพ์ ใส่ราคา สเปก วันที่ให้ครบ ถ้าไม่ใส่ AI จะไม่เดาให้</li>
							<li>ภาพจาก Gemini เป็นภาพประกอบทั่วไป ไม่ใช่รถรุ่นจริง ข่าวรถรุ่นใหม่ควรเปลี่ยนภาพปกเป็นภาพข่าวจริงก่อนเผยแพร่</li>
							<li>หนึ่งบทความใช้เวลาประมาณ 1-3 นาที อย่าปิดหน้านี้ระหว่างรอ</li>
							<?php if ( $foreign_on ) : ?><li>ข่าวจากลิงก์: AI เรียบเรียงใหม่เป็นภาษาไทย ไม่แปลตรงตัว และใส่ลิงก์ที่มาท้ายบทความให้ ไม่ใช้รูปจากเว็บต้นฉบับ (ติดลิขสิทธิ์)</li><?php endif; ?>
						</ul>
					</details>
				</div>
			</div>
		</div>
		<style>
			.mzai-lead{font-size:14px;color:#50575e;max-width:760px}
			.mzai-grid{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,1fr);gap:20px;align-items:start;max-width:1200px}
			@media (max-width:960px){.mzai-grid{grid-template-columns:1fr}}
			.mzai-card{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:20px}
			.mzai-field{display:block;margin:0 0 14px;border:0;padding:0}
			.mzai-field>span{display:block;font-weight:600;margin-bottom:6px}
			.mzai-field input[type=text],.mzai-field textarea,.mzai-field select{width:100%;max-width:none}
			.mzai-field label{display:block;margin:4px 0}
			.mzai-row{display:grid;grid-template-columns:1fr 1fr;gap:14px}
			@media (max-width:600px){.mzai-row{grid-template-columns:1fr}}
			.mzai-side h2{margin-top:0}
			.mzai-steps{margin:0 0 16px 18px}
			.mzai-steps li{margin:6px 0;color:#50575e}
			.mzai-steps li.run{color:#2271b1;font-weight:600}
			.mzai-steps li.run:after{content:" …";animation:mzaiblink 1s infinite}
			.mzai-steps li.ok{color:#008a20}.mzai-steps li.ok:before{content:"✓ "}
			.mzai-steps li.err{color:#d63638;font-weight:600}.mzai-steps li.err:before{content:"✕ "}
			.mzai-steps li.warn{color:#996800}.mzai-steps li.warn:before{content:"! "}
			@keyframes mzaiblink{50%{opacity:.2}}
			.mzai-done img{max-width:100%;height:auto;border-radius:8px;margin:8px 0}
			.mzai-done h3{margin:.4em 0}
			.mzai-done .mzai-btns{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0}
			.mzai-check{background:#fcf9e8;border-left:4px solid #dba617;padding:8px 12px;margin:10px 0}
			.mzai-check ul{margin:4px 0 0 18px;list-style:disc}
			.mzai-tips ul{margin-left:18px;list-style:disc}
			.mzai-credit{display:flex;align-items:center;gap:18px;background:#fff;border:1px solid #dcdcde;border-left:5px solid #2271b1;border-radius:10px;padding:14px 20px;margin:12px 0 18px;max-width:1160px}
			.mzai-credit.is-low{border-left-color:#dba617}.mzai-credit.is-empty{border-left-color:#d63638}
			.mzai-credit__num{font-size:38px;font-weight:700;line-height:1;color:#1d2327;min-width:70px}
			.mzai-credit__num small{font-size:16px;font-weight:400;color:#646970}
			.mzai-credit.is-empty .mzai-credit__num{color:#d63638}
			.mzai-credit__txt{display:flex;flex-direction:column;gap:4px;flex:1}
			.mzai-credit__bar{display:block;height:6px;background:#f0f0f1;border-radius:3px;overflow:hidden;max-width:360px}
			.mzai-credit__bar i{display:block;height:100%;background:#2271b1}
			.mzai-credit.is-low .mzai-credit__bar i{background:#dba617}.mzai-credit.is-empty .mzai-credit__bar i{background:#d63638}
			.mzai-mode{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 16px}
			.mzai-mode label{display:flex;align-items:center;gap:6px;border:1px solid #c3c4c7;border-radius:999px;padding:6px 14px;cursor:pointer;background:#f6f7f7;font-weight:600}
			.mzai-mode label:has(input:checked){border-color:#2271b1;background:#f0f6fc;color:#2271b1}
			.mzai-mode input{margin:0}
			.mzai-link{background:#f6f7f7;border-radius:8px;padding:12px 14px;margin:0 0 14px}
			.mzai-link .mzai-field{margin:0}
			.mzai-link__row{display:flex;gap:8px}.mzai-link__row input{flex:1;min-width:0}
			.mzai-link__status{margin:8px 0 0;color:#50575e}
			.mzai-link__status.ok{color:#008a20}.mzai-link__status.err{color:#d63638}.mzai-link__status.run{color:#2271b1}
			.mzai-trends{max-width:1160px;margin:0 0 18px}
			.mzai-trends__head{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
			.mzai-trends__head h2{margin:0;font-size:18px}
			.mzai-trends__meta{color:#646970;flex:1}
			.mzai-trends__sum{color:#3c434a;margin:10px 0 12px;max-width:900px}
			.mzai-trends__list{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px}
			.mzai-topic{border:1px solid #dcdcde;border-radius:8px;padding:12px 14px;display:flex;flex-direction:column;gap:6px;background:#fff}
			.mzai-topic h3{margin:0;font-size:14px;line-height:1.45}
			.mzai-topic p{margin:0;color:#50575e;font-size:13px}
			.mzai-topic__tags{display:flex;gap:6px;flex-wrap:wrap}
			.mzai-tag{font-size:11px;font-weight:600;border-radius:999px;padding:2px 8px;background:#f0f0f1;color:#3c434a}
			.mzai-tag.is-foreign{background:#e7f0fa;color:#135e96}.mzai-tag.is-thai{background:#fcf0e3;color:#8a4b00}.mzai-tag.is-hot{background:#fbe9e9;color:#b32d2e}
			.mzai-topic__src{font-size:12px;display:flex;gap:8px;flex-wrap:wrap}
			.mzai-topic .button{align-self:flex-start;margin-top:auto}
			.mzai-empty{color:#646970;margin:0}
		</style>
		<script>
		(function () {
			var NONCE = <?php echo wp_json_encode( wp_create_nonce( 'mz_ai_writer' ) ); ?>;
			var form = document.getElementById('mzai-form');
			var steps = document.getElementById('mzai-steps');
			var result = document.getElementById('mzai-result');
			var btn = form.querySelector('button[type=submit]');
			var FOREIGN = <?php echo $foreign_on ? 'true' : 'false'; ?>;
			var TRENDS = <?php echo wp_json_encode( $trends_on ? self::trends_payload() : null ); ?>;

			function post(action, data) {
				var fd = new FormData();
				fd.append('action', action); fd.append('_ajax_nonce', NONCE);
				Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
				return fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
					return r.text().then(function (t) {
						var j; try { j = JSON.parse(t); } catch (e) { throw new Error('เซิร์ฟเวอร์ตอบกลับผิดปกติ (HTTP ' + r.status + ')'); }
						if (!j.success) { throw new Error(j.data || 'เกิดข้อผิดพลาด'); }
						return j.data;
					});
				});
			}
			function step(text, cls) {
				var li = document.createElement('li'); li.textContent = text; li.className = cls || 'run';
				steps.appendChild(li); return li;
			}
			function setStep(li, cls, text) { li.className = cls; if (text) { li.textContent = text; } }
			function el(tag, attrs, text) {
				var e = document.createElement(tag);
				Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, attrs[k]); });
				if (text) { e.textContent = text; }
				return e;
			}

			/* ---------- ข่าวจากลิงก์ ---------- */
			var linkBox = document.getElementById('mzai-link');
			var urlIn = document.getElementById('mzai-url');
			var fetchBtn = document.getElementById('mzai-fetch');
			var fetchStatus = document.getElementById('mzai-fetch-status');
			var LABELS = {
				manual: ['หัวข้อ / ชื่อเรื่อง *', 'เนื้อหาโดยสังเขป *'],
				link: ['หัวข้อข่าว (จากต้นฉบับ แก้ได้) *', 'เนื้อข่าวต้นฉบับ (ตรวจ ตัดส่วนที่ไม่เกี่ยวออก หรือวางเองได้) *']
			};
			function mode() {
				var r = form.querySelector('input[name=mode]:checked');
				return r ? r.value : 'manual';
			}
			function setMode(m) {
				var r = form.querySelector('input[name=mode][value=' + m + ']');
				if (r) { r.checked = true; }
				applyMode();
			}
			function applyMode() {
				var m = FOREIGN ? mode() : 'manual';
				if (linkBox) { linkBox.hidden = m !== 'link'; }
				document.getElementById('mzai-topic-label').textContent = LABELS[m][0];
				document.getElementById('mzai-brief-label').textContent = LABELS[m][1];
			}
			function fetchStat(text, cls) { fetchStatus.textContent = text; fetchStatus.className = 'mzai-link__status ' + (cls || ''); }
			function fetchSource() {
				var url = urlIn.value.trim();
				if (!/^https?:\/\//i.test(url)) { fetchStat('ใส่ลิงก์ที่ขึ้นต้นด้วย https://', 'err'); urlIn.focus(); return Promise.resolve(); }
				fetchBtn.disabled = true;
				fetchStat('กำลังดึงเนื้อข่าว…', 'run');
				return post('mz_ai_fetch', { url: url }).then(function (d) {
					form.topic.value = d.title || '';
					form.brief.value = d.text;
					document.getElementById('mzai-source-name').value = d.site || '';
					fetchStat('✓ ดึงแล้ว: ' + [d.site, d.date].filter(Boolean).join(' · ') + ' · ' + d.chars + ' ตัวอักษร' + (d.note ? ' — ' + d.note : '') + ' ตรวจเนื้อหาด้านล่างแล้วกด "ให้ AI เขียน"', 'ok');
				}).catch(function (e) {
					fetchStat('ดึงไม่ได้: ' + e.message + ' — คัดลอกเนื้อข่าวจากหน้าเว็บมาวางในช่องเนื้อข่าวเองได้ แล้วกดเขียนตามปกติ', 'err');
				}).then(function () { fetchBtn.disabled = false; });
			}
			if (FOREIGN) {
				form.querySelectorAll('input[name=mode]').forEach(function (r) { r.addEventListener('change', applyMode); });
				fetchBtn.addEventListener('click', fetchSource);
				urlIn.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); fetchSource(); } });
			}

			/* ---------- เทรนด์วันนี้ ---------- */
			var tBox = document.getElementById('mzai-trends');
			function useTopic(tp) {
				var direct = (tp.sources || []).filter(function (x) { return x.direct; })[0];
				form.extra.value = ('มุมที่อยากให้เขียน: ' + tp.angle).slice(0, 500);
				if (FOREIGN && direct && tp.kind === 'foreign') {
					setMode('link');
					urlIn.value = direct.url;
					form.topic.value = ''; form.brief.value = '';
					form.scrollIntoView({ behavior: 'smooth', block: 'start' });
					fetchSource();
					return;
				}
				setMode('manual');
				form.topic.value = tp.title_th;
				form.brief.value = 'ประเด็น: ' + tp.angle + '\n\nข้อเท็จจริงที่ตรวจแล้ว (ราคา สเปก วันที่ ฯลฯ):\n- \n\nแหล่งอ้างอิง:\n' +
					(tp.sources || []).map(function (x) { return '- ' + x.name + ': ' + x.url; }).join('\n');
				form.scrollIntoView({ behavior: 'smooth', block: 'start' });
				form.brief.focus();
			}
			function renderTrends(d) {
				if (!tBox) { return; }
				var meta = document.getElementById('mzai-trends-meta');
				var sum = document.getElementById('mzai-trends-sum');
				var list = document.getElementById('mzai-trends-list');
				list.textContent = '';
				if (!d || !d.topics) {
					meta.textContent = '';
					sum.textContent = '';
					list.appendChild(el('p', { 'class': 'mzai-empty' }, 'ยังไม่มีข้อมูลเทรนด์ กด "ดึงเทรนด์ล่าสุด" เพื่อให้ AI สรุปเรื่องที่คนสนใจวันนี้ (ใช้เวลาประมาณ 30-60 วินาที)'));
					return;
				}
				meta.textContent = 'อัปเดต ' + d.when + (d.feeds ? ' · จาก ' + d.feeds : '');
				setTrendsBtn(d.today);
				sum.textContent = d.summary || '';
				if (!d.topics.length) { list.appendChild(el('p', { 'class': 'mzai-empty' }, 'วันนี้ยังไม่พบเรื่องรถที่น่าเขียน ลองใหม่ภายหลัง')); }
				d.topics.forEach(function (tp) {
					var c = el('div', { 'class': 'mzai-topic' });
					var tags = el('div', { 'class': 'mzai-topic__tags' });
					tags.appendChild(el('span', { 'class': 'mzai-tag ' + (tp.kind === 'foreign' ? 'is-foreign' : 'is-thai') }, tp.kind === 'foreign' ? '🌍 ข่าวต่างประเทศ' : '🇹🇭 กระแสในไทย'));
					if (tp.priority === 'high') { tags.appendChild(el('span', { 'class': 'mzai-tag is-hot' }, 'น่าเขียนมาก')); }
					c.appendChild(tags);
					c.appendChild(el('h3', {}, tp.title_th));
					c.appendChild(el('p', {}, 'ทำไม: ' + tp.why));
					c.appendChild(el('p', {}, 'มุมเขียน: ' + tp.angle));
					if (tp.sources && tp.sources.length) {
						var src = el('div', { 'class': 'mzai-topic__src' });
						tp.sources.forEach(function (x) { src.appendChild(el('a', { href: x.url, target: '_blank', rel: 'noopener noreferrer' }, x.name + ' ↗')); });
						c.appendChild(src);
					}
					var b = el('button', { type: 'button', 'class': 'button button-secondary' }, '✨ เขียนเรื่องนี้');
					b.addEventListener('click', function () { useTopic(tp); });
					c.appendChild(b);
					list.appendChild(c);
				});
			}
			var tBtn = document.getElementById('mzai-trends-btn');
			var tBtnLabel = tBtn ? tBtn.textContent : '';
			var tBtnUsable = tBtn ? !tBtn.disabled : false; // ปิดไว้ตั้งแต่ต้นถ้ายังไม่มี key.
			function setTrendsBtn(doneToday) {
				if (!tBtn) { return; }
				tBtn.disabled = !tBtnUsable || !!doneToday;
				tBtn.textContent = doneToday ? 'วันนี้ดึงแล้ว (วันละ 1 ครั้ง)' : tBtnLabel;
			}
			if (tBox) {
				renderTrends(TRENDS);
				tBtn.addEventListener('click', function () {
					tBtn.disabled = true;
					tBtn.textContent = 'กำลังดึงเทรนด์…';
					post('mz_ai_trends', {}).then(function (d) { renderTrends(d); }).catch(function (e) {
						document.getElementById('mzai-trends-meta').textContent = e.message;
						setTrendsBtn(false);
					});
				});
			}

			form.addEventListener('submit', function (ev) {
				ev.preventDefault();
				var data = {};
				new FormData(form).forEach(function (v, k) { data[k] = v; });
				if (FOREIGN && data.mode === 'link' && !/^https?:\/\//i.test((data.source_url || '').trim())) {
					fetchStat('ใส่ลิงก์ข่าวต้นฉบับก่อน (ใช้ทำลิงก์ที่มาท้ายบทความ)', 'err'); urlIn.focus(); return;
				}
				steps.textContent = ''; result.textContent = '';
				btn.disabled = true;
				var job, li = step('AI Writer กำลังเขียนบทความ');
				post('mz_ai_write', data).then(function (d) {
					job = d;
					setStep(li, 'ok', 'AI Writer เขียนบทความเสร็จ: ' + d.title + ' (' + d.words + ' คำ)');
					if (d.usage) {
						document.getElementById('mzai-left').textContent = d.usage.left === null ? '∞' : d.usage.left;
						document.getElementById('mzai-used').textContent = 'ใช้ไปแล้ว ' + d.usage.used + ' บทความ';
						var bar = document.querySelector('.mzai-credit__bar i');
						if (bar && d.usage.limit) { bar.style.width = Math.min(100, Math.round(100 * d.usage.used / d.usage.limit)) + '%'; }
					}
					var chain = Promise.resolve();
					d.images.forEach(function (img, i) {
						chain = chain.then(function () {
							var s = step('AI Writer กำลังสร้างภาพที่ ' + (i + 1) + '/' + d.images.length + (i === 0 ? ' (ภาพปก)' : ''));
							return post('mz_ai_image', { job: d.job, index: i }).then(function (r) {
								setStep(s, 'ok', 'ภาพที่ ' + (i + 1) + ' เสร็จ' + (r.credit ? ' — ' + r.credit : ''));
							}).catch(function (e) {
								setStep(s, 'warn', 'ภาพที่ ' + (i + 1) + ' ไม่สำเร็จ ข้ามไปก่อน: ' + e.message);
							});
						});
					});
					return chain;
				}).then(function () {
					var s = step(data.status === 'publish' ? 'AI Writer กำลังเผยแพร่บทความ' : 'AI Writer กำลังบันทึกฉบับร่าง');
					return post('mz_ai_create', { job: job.job, status: data.status }).then(function (r) { setStep(s, 'ok', r.message); return r; });
				}).then(function (r) {
					var box = el('div', { 'class': 'mzai-done' });
					if (r.thumb) { box.appendChild(el('img', { src: r.thumb, alt: '' })); }
					box.appendChild(el('h3', {}, r.title));
					box.appendChild(el('p', {}, r.excerpt));
					var btns = el('div', { 'class': 'mzai-btns' });
					btns.appendChild(el('a', { 'class': 'button button-primary', href: r.edit }, 'เปิดแก้ไขบทความ'));
					btns.appendChild(el('a', { 'class': 'button', href: r.view, target: '_blank', rel: 'noopener' }, r.status === 'publish' ? 'ดูบนเว็บ' : 'ดูตัวอย่าง'));
					box.appendChild(btns);
					if (r.checks && r.checks.length) {
						var c = el('div', { 'class': 'mzai-check' });
						c.appendChild(el('strong', {}, 'ควรตรวจก่อนเผยแพร่'));
						var ul = el('ul');
						r.checks.forEach(function (t) { ul.appendChild(el('li', {}, t)); });
						c.appendChild(ul); box.appendChild(c);
					}
					result.appendChild(box);
				}).catch(function (e) {
					var last = steps.lastElementChild;
					if (last && last.className === 'run') { setStep(last, 'err', last.textContent + ': ' + e.message); } else { step(e.message, 'err'); }
				}).then(function () { btn.disabled = !!(job && job.usage && job.usage.limit && job.usage.left <= 0); });
			});
		})();
		</script>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* ขั้นที่ 1: Claude เขียนบทความ                                       */
	/* ------------------------------------------------------------------ */

	private static function guard() {
		check_ajax_referer( 'mz_ai_writer' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'ไม่มีสิทธิ์' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 330 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		ignore_user_abort( true );
	}

	private static function article_schema() {
		$str  = array( 'type' => 'string' );
		$strs = array( 'type' => 'array', 'items' => $str );
		$img  = array(
			'type'                 => 'object',
			'properties'           => array(
				'prompt_en' => $str,
				'search_en' => $str,
				'alt_th'    => $str,
			),
			'required'             => array( 'prompt_en', 'search_en', 'alt_th' ),
			'additionalProperties' => false,
		);
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'title'           => $str,
				'slug_en'         => $str,
				'excerpt'         => $str,
				'seo_description' => $str,
				'tags'            => $strs,
				'intro'           => $strs,
				'sections'        => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'heading'    => $str,
							'paragraphs' => $strs,
							'bullets'    => $strs,
						),
						'required'             => array( 'heading', 'paragraphs', 'bullets' ),
						'additionalProperties' => false,
					),
				),
				'conclusion'      => $strs,
				'images'          => array( 'type' => 'array', 'items' => $img ),
				'review_notes'    => $strs,
			),
			'required'             => array( 'title', 'slug_en', 'excerpt', 'seo_description', 'tags', 'intro', 'sections', 'conclusion', 'images', 'review_notes' ),
			'additionalProperties' => false,
		);
	}

	private static function system_prompt( $s, $source ) {
		$img_rule = 'gemini' === $source
			? "images[].prompt_en: an English prompt for an AI image generator. Photorealistic editorial automotive photography that fits the article. Because AI images of real car models are inaccurate, describe a generic modern car or scene (type, color, setting, light, camera angle) and never name a brand, model, logo, badge, license plate or any readable text. 16:9 composition for the cover."
			: "images[].search_en: 2-4 English keywords for searching a free stock-photo site (e.g. \"electric car charging night\"). Generic, no brand names unless the brand is the whole point.";
		return "คุณคือบรรณาธิการเว็บไซต์ภาษาไทย ทำหน้าที่เรียบเรียงข้อมูลย่อที่แอดมินให้มาเป็นบทความพร้อมเผยแพร่\n\n"
			. "แนวของเว็บ: " . $s['style'] . "\n\n"
			. "หลักการเขียน:\n"
			. "- เขียนภาษาไทยที่เป็นธรรมชาติ ถูกต้อง ไม่แปลตรงตัว ไม่ใช้คำโฆษณาเกินจริง\n"
			. "- ใช้เฉพาะข้อเท็จจริงที่อยู่ในข้อมูลของแอดมิน ห้ามแต่งตัวเลข ราคา สเปก วันที่ ชื่อบุคคล หรือคำพูดขึ้นเอง ถ้าข้อมูลไม่พอให้เขียนเชิงทั่วไป และใส่ประเด็นที่ควรตรวจหรือเติมใน review_notes\n"
			. "- ชื่อรุ่น ชื่อแบรนด์ หน่วย (กม., kWh, แรงม้า) เขียนให้สม่ำเสมอ ตัวเลขราคาใช้รูปแบบ 1,299,000 บาท\n"
			. "- title: พาดหัวน่าคลิกแต่ไม่หลอก ไม่เกิน 90 ตัวอักษร\n"
			. "- slug_en: slug ภาษาอังกฤษตัวเล็ก คั่นด้วย - ไม่เกิน 8 คำ\n"
			. "- excerpt: สรุป 1-2 ประโยค สำหรับแสดงในหน้ารวมบทความ\n"
			. "- seo_description: คำอธิบายสำหรับ Google ไม่เกิน 155 ตัวอักษร\n"
			. "- tags: 3-6 แท็กสั้น ๆ (แบรนด์ รุ่น ประเภทรถ)\n"
			. "- intro: 1-2 ย่อหน้าเปิดเรื่อง ตอบว่าใคร ทำอะไร ที่ไหน เมื่อไร\n"
			. "- sections: หัวข้อย่อย แต่ละหัวข้อมี heading, paragraphs (ย่อหน้าละ 2-4 ประโยค) และ bullets (รายการสั้น ๆ เช่นสเปก ถ้าไม่มีให้เป็น array ว่าง)\n"
			. "- conclusion: 1 ย่อหน้าสรุปท้าย\n"
			. "- ในย่อหน้าใช้ **ตัวหนา** ได้เฉพาะชื่อรุ่นหรือตัวเลขสำคัญ ห้ามใช้ HTML หรือ markdown อื่น\n"
			. "- images: ตามจำนวนที่ขอ ภาพแรกคือภาพปก ที่เหลือจะแทรกกระจายระหว่างหัวข้อตามลำดับ alt_th คือคำอธิบายภาพภาษาไทยสั้น ๆ\n"
			. "- " . $img_rule . "\n"
			. "- review_notes: รายการสิ่งที่แอดมินควรตรวจก่อนเผยแพร่ เป็นภาษาไทย (ถ้าไม่มีให้เป็น array ว่าง)";
	}

	public static function ajax_write() {
		self::guard();
		$s     = self::settings();
		$topic = isset( $_POST['topic'] ) ? sanitize_text_field( wp_unslash( $_POST['topic'] ) ) : '';
		$brief = isset( $_POST['brief'] ) ? sanitize_textarea_field( wp_unslash( $_POST['brief'] ) ) : '';
		$extra = isset( $_POST['extra'] ) ? sanitize_text_field( wp_unslash( $_POST['extra'] ) ) : '';
		$len   = isset( $_POST['length'] ) ? sanitize_key( wp_unslash( $_POST['length'] ) ) : 'medium';
		$cat   = isset( $_POST['category'] ) ? absint( $_POST['category'] ) : 0;
		$src   = isset( $_POST['image_source'] ) ? sanitize_key( wp_unslash( $_POST['image_source'] ) ) : 'none';
		$n_img = isset( $_POST['images'] ) ? max( 1, min( self::MAX_IMAGES, absint( $_POST['images'] ) ) ) : 2;
		$brief = mb_substr( $brief, 0, self::SOURCE_MAX + 2000 );

		// โหมดข่าวจากลิงก์: เก็บลิงก์ต้นฉบับไว้ทำ "ที่มา" ท้ายบทความ.
		$ref = null;
		if ( isset( $_POST['mode'] ) && 'link' === $_POST['mode'] ) {
			if ( '1' !== self::feature( 'foreign_news' ) ) {
				wp_send_json_error( 'โหมดข่าวจากลิงก์ถูกปิดอยู่ (ตั้งค่า AI เขียนบทความ หรือ Package Control)' );
			}
			$url = isset( $_POST['source_url'] ) ? self::clean_url( wp_unslash( $_POST['source_url'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( ! $url ) {
				wp_send_json_error( 'ใส่ลิงก์ข่าวต้นฉบับที่ขึ้นต้นด้วย http:// หรือ https://' );
			}
			$name = isset( $_POST['source_name'] ) ? sanitize_text_field( wp_unslash( $_POST['source_name'] ) ) : '';
			$ref  = array( 'url' => $url, 'name' => mb_substr( $name ? $name : self::host_name( $url ), 0, 80 ) );
		}

		if ( '' === $topic || '' === $brief ) {
			wp_send_json_error( $ref ? 'กรุณาใส่หัวข้อและเนื้อข่าวต้นฉบับ (กด "ดึงเนื้อข่าว" หรือวางเอง)' : 'กรุณาใส่หัวข้อและเนื้อหาโดยสังเขป' );
		}
		if ( ! $s['anthropic_key'] ) {
			wp_send_json_error( 'ยังไม่ได้ใส่ API key ของ AI Writer ในหน้าตั้งค่า' );
		}
		$quota = self::usage();
		if ( $quota['limit'] && $quota['left'] <= 0 ) {
			wp_send_json_error( 'เครดิตเดือนนี้หมดแล้ว (' . $quota['limit'] . ' บทความ/เดือน) เริ่มนับใหม่วันที่ 1 หรือให้ผู้ดูแลเพิ่มจำนวนในหน้าตั้งค่า' );
		}
		if ( ! in_array( $src, array( 'gemini', 'unsplash', 'none' ), true ) || ( 'gemini' === $src && ! $s['gemini_key'] ) || ( 'unsplash' === $src && ! $s['unsplash_key'] ) ) {
			$src = 'none';
		}
		if ( 'none' === $src ) {
			$n_img = 0;
		}
		$words = array( 'short' => 400, 'medium' => 800, 'long' => 1400 );
		$words = isset( $words[ $len ] ) ? $words[ $len ] : 800;
		$cat_name = $cat ? get_cat_name( $cat ) : '';

		$user = "หมวดหมู่: {$cat_name}\nความยาวที่ต้องการ: ประมาณ {$words} คำ\nจำนวนภาพ (images): {$n_img}\n"
			. ( $extra ? "คำสั่งเพิ่มเติม: {$extra}\n" : '' )
			. ( $ref ? "แหล่งข่าวต้นฉบับ: {$ref['name']} ({$ref['url']})\n" : '' )
			. "\n<topic>\n{$topic}\n</topic>\n\n<brief>\n{$brief}\n</brief>";

		$system = self::system_prompt( $s, $src ) . ( $ref ? self::foreign_rules() : '' );
		$res    = self::claude_json( $s, $s['claude_model'], $s['effort'], $system, $user, self::article_schema(), 16000 );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( $res->get_error_message() );
		}

		$a = $res;
		if ( empty( $a['title'] ) || empty( $a['sections'] ) ) {
			wp_send_json_error( 'AI ตอบกลับไม่ครบ ลองกดอีกครั้ง' );
		}
		$a['images'] = array_slice( isset( $a['images'] ) && is_array( $a['images'] ) ? $a['images'] : array(), 0, $n_img );

		$job  = wp_generate_password( 20, false );
		$data = array(
			'user'     => get_current_user_id(),
			'article'  => $a,
			'category' => $cat,
			'source'   => $src,
			'media'    => array(),
			'model'    => $s['claude_model'],
			'ref'      => $ref,
		);
		set_transient( 'mz_ai_job_' . $job, $data, self::JOB_TTL );
		self::count_use( $a['title'] );

		$text = implode( ' ', array_merge( (array) $a['intro'], array_merge( ...array_map( function ( $sec ) {
			return array_merge( (array) $sec['paragraphs'], (array) $sec['bullets'] );
		}, $a['sections'] ) ), (array) $a['conclusion'] ) );
		// ภาษาไทยไม่เว้นวรรคระหว่างคำ ประมาณจำนวนคำจากความยาวตัวอักษร.
		$approx = (int) round( mb_strlen( preg_replace( '/\s+/u', '', $text ) ) / 5 );

		wp_send_json_success(
			array(
				'job'    => $job,
				'title'  => $a['title'],
				'words'  => number_format_i18n( $approx ),
				'images' => array_fill( 0, count( $a['images'] ), 1 ),
				'usage'  => self::usage(),
			)
		);
	}

	/** กติกาเพิ่มเติมเมื่อเขียนจากข่าวต่างประเทศ (ต่อท้าย system prompt). */
	private static function foreign_rules() {
		return "\n\nโหมดข่าวจากลิงก์ (เนื้อหาใน <brief> คือข่าวต้นฉบับจากเว็บอื่น ส่วนใหญ่เป็นภาษาอังกฤษหรือภาษาอื่น):\n"
			. "- เรียบเรียงใหม่เป็นภาษาไทยด้วยสำนวนของเว็บ เล่าเป็นข่าวของเราเอง ห้ามแปลตรงทีละประโยค ห้ามคัดลอกประโยคยาว ๆ จากต้นฉบับ\n"
			. "- ใช้เฉพาะข้อเท็จจริงที่อยู่ในข่าวต้นฉบับ ไม่ต้องเก็บทุกรายละเอียด เลือกประเด็นที่คนไทยสนใจ ข้ามข้อความโฆษณา เมนู หรือส่วนที่ไม่ใช่ตัวข่าว\n"
			. "- intro ต้องบอกชัดว่าเป็นข่าวจากต่างประเทศ และเป็นตลาดหรือประเทศไหน ห้ามสื่อว่ารถรุ่นนั้นจะขายหรือมีราคาในไทย ถ้าต้นฉบับไม่ได้บอก\n"
			. "- หน่วย: แปลงเป็นหน่วยที่คนไทยคุ้น (ไมล์ -> กม., lb-ft -> นิวตันเมตร, hp/PS -> แรงม้า) ใส่ตัวเลขเดิมในวงเล็บได้ ระยะทางวิ่งให้บอกมาตรฐานการวัด (EPA, WLTP, CLTC) ถ้าต้นฉบับระบุ\n"
			. "- ราคา: คงสกุลเงินเดิม (เช่น 189,800 หยวน, 42,990 ดอลลาร์สหรัฐ) ห้ามแปลงเป็นเงินบาทเอง\n"
			. "- ชื่อคน บริษัท และรุ่นรถ ใช้ตามต้นฉบับ ไม่ต้องทับศัพท์\n"
			. "- ไม่ต้องเขียนเครดิตหรือลิงก์ที่มาในเนื้อหา ระบบจะใส่ให้อัตโนมัติท้ายบทความ\n"
			. "- review_notes: ใส่สิ่งที่แอดมินควรตรวจ เช่น ตัวเลขสำคัญที่ควรเทียบกับต้นฉบับ และรุ่นนี้มีขายหรือมีแผนเข้าไทยหรือยัง";
	}

	/**
	 * เรียก Claude ด้วย structured output แล้วคืน array ตาม schema หรือ WP_Error ภาษาไทย.
	 * Opus / Sonnet 5.5 ใส่ fallbacks "default" (ถ้าตัวกรองปฏิเสธ ให้ API ส่งต่อไปโมเดลสำรองเอง) ถ้า API ไม่รับให้ลองใหม่โดยไม่ใส่.
	 */
	private static function claude_json( $s, $model, $effort, $system, $user, $schema, $max_tokens ) {
		$body    = array(
			'model'         => $model,
			'max_tokens'    => $max_tokens,
			'system'        => $system,
			'messages'      => array( array( 'role' => 'user', 'content' => $user ) ),
			'output_config' => array(
				'effort' => $effort,
				'format' => array( 'type' => 'json_schema', 'schema' => $schema ),
			),
		);
		$headers = array(
			'x-api-key'         => $s['anthropic_key'],
			'anthropic-version' => self::API_VER,
			'content-type'      => 'application/json',
		);
		if ( 'claude-haiku-5-5' !== $model ) {
			$body['fallbacks']         = 'default';
			$headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
		}
		$res = self::claude_call( $body, $headers );
		if ( is_wp_error( $res ) && 'mzai_fallback' === $res->get_error_code() ) {
			unset( $body['fallbacks'], $headers['anthropic-beta'] );
			$res = self::claude_call( $body, $headers );
		}
		return $res;
	}

	/** เรียก Claude Messages API แล้วคืนค่า JSON ของบทความ หรือ WP_Error ภาษาไทย. */
	private static function claude_call( $body, $headers ) {
		$r = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			array(
				'timeout' => 300,
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'mzai', 'เชื่อมต่อ AI Writer ไม่ได้: ' . $r->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $r );
		$j    = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== $code ) {
			$msg = isset( $j['error']['message'] ) ? $j['error']['message'] : 'HTTP ' . $code;
			if ( 400 === $code && false !== stripos( $msg, 'fallback' ) ) {
				return new WP_Error( 'mzai_fallback', $msg );
			}
			$th = array(
				401 => 'API key ของ AI Writer ไม่ถูกต้อง (ตรวจในหน้าตั้งค่า)',
				402 => 'เครดิต AI หมด แจ้งผู้ดูแลเว็บให้เติมเครดิต',
				403 => 'API key นี้ไม่มีสิทธิ์ใช้โมเดลที่เลือก',
				429 => 'เรียกใช้ถี่เกินไปหรือเกินวงเงิน รอสักครู่แล้วลองใหม่',
				529 => 'AI Writer มีผู้ใช้หนาแน่น ลองใหม่อีกครั้ง',
			);
			if ( 400 === $code && false !== stripos( $msg, 'credit' ) ) {
				return new WP_Error( 'mzai', 'เครดิต AI หมด แจ้งผู้ดูแลเว็บให้เติมเครดิต' );
			}
			return new WP_Error( 'mzai', ( isset( $th[ $code ] ) ? $th[ $code ] . ' — ' : 'AI Writer แจ้งข้อผิดพลาด: ' ) . $msg );
		}
		$stop = isset( $j['stop_reason'] ) ? $j['stop_reason'] : '';
		if ( 'refusal' === $stop ) {
			return new WP_Error( 'mzai', 'AI Writer ไม่สามารถเขียนเนื้อหานี้ได้ ลองปรับข้อมูลที่ให้ไป' );
		}
		if ( 'max_tokens' === $stop ) {
			return new WP_Error( 'mzai', 'บทความยาวเกินไปจนถูกตัด ลองเลือกความยาวสั้นลง' );
		}
		$text = '';
		foreach ( (array) ( isset( $j['content'] ) ? $j['content'] : array() ) as $block ) {
			if ( isset( $block['type'] ) && 'text' === $block['type'] ) {
				$text .= $block['text'];
			}
		}
		$a = json_decode( $text, true );
		if ( ! is_array( $a ) ) {
			return new WP_Error( 'mzai', 'อ่านผลลัพธ์จาก AI Writer ไม่ได้ ลองกดอีกครั้ง' );
		}
		return $a;
	}

	/* ------------------------------------------------------------------ */
	/* ข่าวจากลิงก์: ดึงเนื้อข่าวต้นฉบับ                                     */
	/* ------------------------------------------------------------------ */

	/** คืน URL http(s) ที่สะอาด หรือ '' ถ้าไม่ใช่ลิงก์เว็บ. */
	private static function clean_url( $url ) {
		$url    = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
		$scheme = $url ? wp_parse_url( $url, PHP_URL_SCHEME ) : '';
		return in_array( $scheme, array( 'http', 'https' ), true ) && wp_parse_url( $url, PHP_URL_HOST ) ? $url : '';
	}

	private static function host_name( $url ) {
		return preg_replace( '/^www\./i', '', (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	public static function ajax_fetch() {
		self::guard();
		if ( '1' !== self::feature( 'foreign_news' ) ) {
			wp_send_json_error( 'โหมดข่าวจากลิงก์ถูกปิดอยู่' );
		}
		$url = isset( $_POST['url'] ) ? self::clean_url( wp_unslash( $_POST['url'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! $url ) {
			wp_send_json_error( 'ลิงก์ไม่ถูกต้อง ต้องขึ้นต้นด้วย http:// หรือ https://' );
		}
		$got = self::fetch_article( $url );
		if ( is_wp_error( $got ) ) {
			wp_send_json_error( $got->get_error_message() );
		}
		wp_send_json_success( $got );
	}

	/**
	 * ดึงหน้าข่าวแล้วแยกหัวข้อ ชื่อเว็บ วันที่ และเนื้อข่าวเป็นข้อความล้วน.
	 * ใช้ wp_safe_remote_get (กันการยิงเข้าเครือข่ายภายใน) ไม่รันสคริปต์ของหน้าเว็บ ดังนั้นเว็บที่ต้องใช้ JavaScript หรือล็อกอินจะดึงไม่ได้.
	 */
	public static function fetch_article( $url ) {
		$r = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 25,
				'redirection'         => 5,
				'limit_response_size' => 4 * MB_IN_BYTES,
				'user-agent'          => 'Mozilla/5.0 (compatible; MZThailandWriter/1.2; +' . home_url( '/' ) . ')',
				'headers'             => array(
					'Accept'          => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
					'Accept-Language' => 'en;q=0.9,th;q=0.8,*;q=0.5',
				),
			)
		);
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'mzai', 'เชื่อมต่อเว็บต้นทางไม่ได้ (' . $r->get_error_message() . ')' );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 200 !== $code ) {
			$why = in_array( $code, array( 401, 403, 429, 451 ), true ) ? 'เว็บนี้ไม่อนุญาตให้ดึงอัตโนมัติ' : 'เว็บตอบกลับ';
			return new WP_Error( 'mzai', $why . ' (HTTP ' . $code . ')' );
		}
		$type = (string) wp_remote_retrieve_header( $r, 'content-type' );
		if ( $type && false === stripos( $type, 'html' ) ) {
			return new WP_Error( 'mzai', 'ลิงก์นี้ไม่ใช่หน้าเว็บข่าว (' . sanitize_text_field( $type ) . ')' );
		}
		$a = self::extract_article( wp_remote_retrieve_body( $r ), $type );
		if ( mb_strlen( $a['text'] ) < 300 ) {
			return new WP_Error( 'mzai', 'หาเนื้อข่าวในหน้านี้ไม่เจอ (เว็บอาจต้องล็อกอิน หรือโหลดเนื้อหาด้วย JavaScript)' );
		}
		$note = '';
		if ( mb_strlen( $a['text'] ) > self::SOURCE_MAX ) {
			$a['text'] = rtrim( mb_substr( $a['text'], 0, self::SOURCE_MAX ) ) . ' …';
			$note      = 'ข่าวยาวมาก ตัดส่วนท้ายเหลือ ' . number_format_i18n( self::SOURCE_MAX ) . ' ตัวอักษร';
		}
		return array(
			'url'   => $url,
			'title' => mb_substr( $a['title'], 0, 300 ),
			'site'  => mb_substr( $a['site'] ? $a['site'] : self::host_name( $url ), 0, 80 ),
			'date'  => $a['date'],
			'text'  => $a['text'],
			'chars' => number_format_i18n( mb_strlen( $a['text'] ) ),
			'note'  => $note,
		);
	}

	/** แยกเนื้อข่าวจาก HTML: ใช้ articleBody ใน JSON-LD ก่อน ถ้าไม่มีเลือกกล่องที่มีย่อหน้ามากที่สุด. */
	public static function extract_article( $html, $content_type = '' ) {
		$out  = array( 'title' => '', 'site' => '', 'date' => '', 'text' => '' );
		$html = (string) $html;
		if ( '' === $html || ! class_exists( 'DOMDocument' ) ) {
			return $out;
		}
		$charset = '';
		if ( preg_match( '/charset=["\']?([\w-]+)/i', $content_type, $m ) || preg_match( '/<meta[^>]+charset=["\']?([\w-]+)/i', substr( $html, 0, 4096 ), $m ) ) {
			$charset = strtoupper( $m[1] );
		}
		if ( $charset && 'UTF-8' !== $charset && 'UTF8' !== $charset ) {
			// เว็บไทยรุ่นเก่าใช้ TIS-620 / windows-874 ซึ่ง mbstring ไม่รู้จัก จึงใช้ iconv ก่อน.
			$conv = function_exists( 'iconv' ) ? @iconv( $charset, 'UTF-8//IGNORE', $html ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $conv && function_exists( 'mb_convert_encoding' ) && in_array( $charset, array_map( 'strtoupper', mb_list_encodings() ), true ) ) {
				$conv = mb_convert_encoding( $html, 'UTF-8', $charset );
			}
			if ( false !== $conv && '' !== $conv ) {
				// ลบการประกาศ charset เดิม ไม่ให้ libxml ถอดรหัสซ้ำ.
				$html = preg_replace( '/(<meta[^>]+)charset=(["\']?)[\w-]+\2/i', '$1', $conv );
			}
		}
		$prev = libxml_use_internal_errors( true );
		$doc  = new DOMDocument();
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xp = new DOMXPath( $doc );

		$meta = function ( $names ) use ( $xp ) {
			foreach ( (array) $names as $n ) {
				$q = $xp->query( '//meta[@property="' . $n . '" or @name="' . $n . '"]/@content' );
				if ( $q && $q->length && '' !== trim( $q->item( 0 )->nodeValue ) ) {
					return trim( $q->item( 0 )->nodeValue );
				}
			}
			return '';
		};
		$clean = function ( $t ) {
			$t = html_entity_decode( wp_strip_all_tags( (string) $t ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return trim( preg_replace( '/[ \t\x{00A0}]+/u', ' ', $t ) );
		};

		$out['title'] = $clean( $meta( array( 'og:title', 'twitter:title' ) ) );
		if ( '' === $out['title'] ) {
			$h = $xp->query( '//h1' );
			$t = $xp->query( '//title' );
			$out['title'] = $clean( $h && $h->length ? $h->item( 0 )->textContent : ( $t && $t->length ? $t->item( 0 )->textContent : '' ) );
		}
		$out['site'] = $clean( $meta( 'og:site_name' ) );
		$date        = $meta( array( 'article:published_time', 'og:article:published_time', 'datePublished', 'pubdate' ) );

		// 1) JSON-LD articleBody (เว็บข่าวส่วนใหญ่ใส่ไว้ให้ Google).
		$body  = '';
		$walk  = function ( $node ) use ( &$walk, &$body, &$date ) {
			if ( ! is_array( $node ) ) {
				return;
			}
			if ( isset( $node['articleBody'] ) && is_string( $node['articleBody'] ) && mb_strlen( $node['articleBody'] ) > mb_strlen( $body ) ) {
				$body = $node['articleBody'];
				if ( ! $date && ! empty( $node['datePublished'] ) && is_string( $node['datePublished'] ) ) {
					$date = $node['datePublished'];
				}
			}
			foreach ( $node as $v ) {
				if ( is_array( $v ) ) {
					$walk( $v );
				}
			}
		};
		foreach ( $xp->query( '//script[@type="application/ld+json"]' ) as $sc ) {
			$walk( json_decode( trim( $sc->textContent ), true ) );
		}
		if ( ! $date ) {
			$t    = $xp->query( '//time[@datetime]/@datetime' );
			$date = $t && $t->length ? $t->item( 0 )->nodeValue : '';
		}
		$ts          = $date ? strtotime( $date ) : false;
		$out['date'] = $ts ? wp_date( 'j M Y', $ts ) : '';

		$body = $clean( $body );
		if ( mb_strlen( $body ) >= 500 ) {
			$out['text'] = preg_replace( "/\n{3,}/", "\n\n", $body );
			return $out;
		}

		// 2) ตัดส่วนที่ไม่ใช่ตัวข่าว แล้วเลือกกล่องที่มีข้อความในย่อหน้ามากที่สุด.
		$junk = array();
		foreach ( $xp->query( '//script|//style|//noscript|//nav|//header|//footer|//aside|//form|//iframe|//svg|//button|//template' ) as $n ) {
			$junk[] = $n;
		}
		foreach ( $xp->query( '//*[@class or @id]' ) as $n ) {
			$ci = $n->getAttribute( 'class' ) . ' ' . $n->getAttribute( 'id' );
			if ( preg_match( '/(^|[\s_-])(comments?|related|newsletter|share|sharing|social|ads?|advert\w*|promo|subscribe|cookie\w*|sidebar|recommended|popular|trending|breadcrumbs?)([\s_-]|$)/i', $ci ) && 'body' !== $n->nodeName && 'article' !== $n->nodeName ) {
				$junk[] = $n;
			}
		}
		foreach ( $junk as $n ) {
			if ( $n->parentNode ) {
				$n->parentNode->removeChild( $n );
			}
		}
		$best  = null;
		$score = 0;
		foreach ( $xp->query( '//*[@itemprop="articleBody"]|//article|//main|//body' ) as $c ) {
			$len = 0;
			foreach ( $xp->query( './/p', $c ) as $p ) {
				$len += mb_strlen( trim( $p->textContent ) );
			}
			// ให้ article/articleBody ชนะ body ถ้าข้อความใกล้เคียงกัน.
			$len = 'body' === $c->nodeName ? $len * 0.8 : $len;
			if ( $len > $score ) {
				$score = $len;
				$best  = $c;
			}
		}
		if ( ! $best ) {
			return $out;
		}
		$lines = array();
		foreach ( $xp->query( './/p|.//h2|.//h3|.//li[not(.//p)]|.//blockquote[not(.//p)]', $best ) as $n ) {
			$t = $clean( $n->textContent );
			$t = preg_replace( '/\s+/u', ' ', $t );
			$h = in_array( $n->nodeName, array( 'h2', 'h3' ), true );
			if ( '' === $t || ( ! $h && mb_strlen( $t ) < 25 ) ) {
				continue;
			}
			$t = $h ? '## ' . $t : ( 'li' === $n->nodeName ? '- ' . $t : $t );
			if ( end( $lines ) !== $t ) {
				$lines[] = $t;
			}
		}
		$out['text'] = implode( "\n\n", $lines );
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* เทรนด์วันนี้                                                          */
	/* ------------------------------------------------------------------ */

	/** แปลงข้อความตั้งค่า "ชื่อ | URL" (บรรทัดละแหล่ง) เป็น array ของ name/url (สูงสุด 12 แหล่ง). */
	public static function parse_feeds( $text ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			$parts = array_map( 'trim', explode( '|', $line, 2 ) );
			$url   = self::clean_url( count( $parts ) > 1 ? $parts[1] : $parts[0] );
			if ( ! $url ) {
				continue;
			}
			$name  = count( $parts ) > 1 ? sanitize_text_field( $parts[0] ) : self::host_name( $url );
			$out[] = array( 'name' => mb_substr( $name ? $name : self::host_name( $url ), 0, 60 ), 'url' => $url );
		}
		return array_slice( $out, 0, 12 );
	}

	/** ดึง RSS/Atom ทุกแหล่ง คืน array( items, ok, failed ) ข่าวไม่เกิน 2 วัน แหล่งละไม่เกิน 15 ข่าว. */
	private static function collect_feeds( $feeds ) {
		$items  = array();
		$ok     = array();
		$failed = array();
		$cut    = time() - 2 * DAY_IN_SECONDS;
		foreach ( $feeds as $fi => $f ) {
			$r = wp_safe_remote_get( $f['url'], array( 'timeout' => 15, 'limit_response_size' => 3 * MB_IN_BYTES, 'user-agent' => 'Mozilla/5.0 (compatible; MZThailandWriter/1.2; +' . home_url( '/' ) . ')' ) );
			if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
				$failed[] = $f['name'];
				continue;
			}
			$prev = libxml_use_internal_errors( true );
			$xml  = simplexml_load_string( wp_remote_retrieve_body( $r ), 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
			if ( ! $xml ) {
				$failed[] = $f['name'];
				continue;
			}
			$entries = isset( $xml->channel->item ) ? $xml->channel->item : ( isset( $xml->entry ) ? $xml->entry : array() );
			$n       = 0;
			foreach ( $entries as $e ) {
				if ( $n >= 15 ) {
					break;
				}
				$title = trim( html_entity_decode( wp_strip_all_tags( (string) $e->title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( '' === $title ) {
					continue;
				}
				$link = (string) $e->link;
				if ( '' === $link && isset( $e->link['href'] ) ) {
					$link = (string) $e->link['href']; // Atom.
				}
				$date = (string) ( $e->pubDate ? $e->pubDate : ( $e->published ? $e->published : $e->updated ) );
				$ts   = $date ? strtotime( $date ) : 0;
				if ( $ts && $ts < $cut ) {
					continue;
				}
				$desc    = (string) ( $e->description ? $e->description : $e->summary );
				$extra   = '';
				$src     = $f['name'];
				$direct  = true;
				$ns      = $e->getNamespaces( true );
				$ht      = isset( $ns['ht'] ) ? $e->children( $ns['ht'] ) : null;
				if ( $ht && isset( $ht->approx_traffic ) ) {
					// Google Trends: ใช้หัวข้อข่าวและลิงก์ข่าวจริงที่แนบมา แทนลิงก์หน้า Trends.
					$extra = 'คนค้นหา ' . (string) $ht->approx_traffic;
					$news  = array();
					$link  = '';
					foreach ( $ht->news_item as $ni ) {
						$news[] = trim( (string) $ni->news_item_title ) . ' (' . trim( (string) $ni->news_item_source ) . ')';
						if ( ! $link ) {
							$link = (string) $ni->news_item_url;
						}
					}
					$desc = implode( ' / ', array_slice( $news, 0, 3 ) );
				}
				if ( isset( $e->source ) && false !== strpos( $link, 'news.google.' ) ) {
					$src    = trim( (string) $e->source ); // Google News: ลิงก์เป็นตัว redirect ของ Google ดึงเนื้อข่าวตรงไม่ได้.
					$direct = false;
				}
				$link = self::clean_url( $link );
				$desc = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $desc ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
				$items[ 's' . $fi . 'i' . $n ] = array(
					'feed'   => $f['name'],
					'source' => mb_substr( $src, 0, 60 ),
					'title'  => mb_substr( $title, 0, 200 ),
					'desc'   => mb_substr( $desc, 0, 220 ),
					'extra'  => $extra,
					'date'   => $ts ? wp_date( 'j M H:i', $ts ) : '',
					'url'    => $link,
					'direct' => $direct && (bool) $link,
				);
				$n++;
			}
			$ok[] = $f['name'];
		}
		return array( $items, $ok, $failed );
	}

	private static function trends_schema() {
		$str = array( 'type' => 'string' );
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'summary' => $str,
				'topics'  => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'title_th'   => $str,
							'angle'      => $str,
							'why'        => $str,
							'kind'       => array( 'type' => 'string', 'enum' => array( 'foreign', 'thai' ) ),
							'priority'   => array( 'type' => 'string', 'enum' => array( 'high', 'medium' ) ),
							'source_ids' => array( 'type' => 'array', 'items' => $str ),
						),
						'required'             => array( 'title_th', 'angle', 'why', 'kind', 'priority', 'source_ids' ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'summary', 'topics' ),
			'additionalProperties' => false,
		);
	}

	/** ดึงแหล่งข่าวแล้วให้ Claude เสนอหัวข้อ บันทึกลง option mz_ai_trends. คืน array ที่บันทึก หรือ WP_Error. */
	public static function run_trends() {
		$s = self::settings();
		if ( ! $s['anthropic_key'] ) {
			return new WP_Error( 'mzai', 'ยังไม่ได้ใส่ API key ของ AI Writer ในหน้าตั้งค่า' );
		}
		list( $items, $ok, $failed ) = self::collect_feeds( self::parse_feeds( $s['trend_feeds'] ) );
		if ( ! $items ) {
			return new WP_Error( 'mzai', 'ดึงข้อมูลจากแหล่งเทรนด์ไม่ได้เลย' . ( $failed ? ' (' . implode( ', ', $failed ) . ')' : '' ) . ' ลองใหม่ภายหลัง' );
		}
		$list = '';
		foreach ( $items as $id => $it ) {
			$list .= "[{$id}] ({$it['feed']}" . ( $it['source'] !== $it['feed'] ? ' / ' . $it['source'] : '' ) . ( $it['date'] ? ', ' . $it['date'] : '' ) . ( $it['extra'] ? ', ' . $it['extra'] : '' ) . ") {$it['title']}" . ( $it['desc'] ? ' — ' . $it['desc'] : '' ) . "\n";
		}
		$recent = get_posts( array( 'numberposts' => 30, 'post_status' => array( 'publish', 'draft', 'future', 'pending' ), 'fields' => 'ids', 'suppress_filters' => false ) );
		$titles = implode( "\n", array_map( function ( $id ) {
			return '- ' . get_the_title( $id );
		}, $recent ) );

		$system = "คุณคือบรรณาธิการข่าวของเว็บไซต์ภาษาไทย ทำหน้าที่คัดเรื่องที่ควรเขียนวันนี้จากรายการข่าวและเทรนด์การค้นหาที่ให้มา\n\n"
			. "แนวของเว็บ: " . $s['style'] . "\n\n"
			. "หลักการ:\n"
			. "- เลือก 6-8 หัวข้อ เฉพาะเรื่องรถยนต์ รถไฟฟ้า มอเตอร์ไซค์ อุตสาหกรรมยานยนต์ การขับขี่ หรือค่าใช้จ่ายของคนใช้รถ เท่านั้น ข้ามเรื่องอื่นในเทรนด์ Google\n"
			. "- ให้น้ำหนักกับสิ่งที่คนไทยสนใจ: แบรนด์ที่ขายในไทย รถยนต์ไฟฟ้าจีน ราคา โปรโมชัน รุ่นใหม่ที่อาจเข้าไทย กฎหมายและภาษีรถ\n"
			. "- ถ้าหลายแหล่งพูดเรื่องเดียวกัน ให้รวมเป็นหัวข้อเดียวและใส่ทุก id ใน source_ids\n"
			. "- ห้ามเสนอเรื่องที่ซ้ำกับบทความที่เว็บมีแล้ว (รายการใน <recent_posts>)\n"
			. "- title_th: พาดหัวภาษาไทยที่เสนอให้เขียน ไม่เกิน 90 ตัวอักษร ห้ามใส่ตัวเลขหรือข้อเท็จจริงที่ไม่มีในข้อมูล\n"
			. "- angle: 1 ประโยค บอกมุมเขียนที่เหมาะกับผู้อ่านไทย\n"
			. "- why: 1 ประโยค บอกสัญญาณจากข้อมูล เช่น ติดเทรนด์ค้นหาในไทย หลายสำนักข่าวรายงาน หรือเป็นรุ่นที่อาจเข้าไทย\n"
			. "- kind: foreign ถ้าแหล่งหลักเป็นเว็บข่าวต่างประเทศ, thai ถ้าเป็นกระแสหรือข่าวในไทย\n"
			. "- priority: high เฉพาะ 2-3 เรื่องที่น่าเขียนที่สุด\n"
			. "- source_ids: id ในวงเล็บเหลี่ยมจากรายการเท่านั้น เรียงจากแหล่งหลัก\n"
			. "- summary: 1-2 ประโยค สรุปภาพรวมกระแสรถวันนี้\n"
			. "- ถ้าไม่มีเรื่องรถที่น่าสนใจเลย ให้ topics เป็น array ว่าง";
		$user   = 'วันนี้: ' . wp_date( 'j F Y' ) . "\n\n<items>\n{$list}</items>\n\n<recent_posts>\n{$titles}\n</recent_posts>";

		$res = self::claude_json( $s, $s['trends_model'], 'low', $system, $user, self::trends_schema(), 8000 );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$topics = array();
		foreach ( array_slice( isset( $res['topics'] ) ? (array) $res['topics'] : array(), 0, 10 ) as $tp ) {
			if ( empty( $tp['title_th'] ) ) {
				continue;
			}
			$src = array();
			foreach ( (array) $tp['source_ids'] as $sid ) {
				$sid = (string) $sid;
				if ( isset( $items[ $sid ] ) && $items[ $sid ]['url'] && count( $src ) < 3 ) {
					$src[] = array(
						'name'   => $items[ $sid ]['source'],
						'url'    => $items[ $sid ]['url'],
						'direct' => $items[ $sid ]['direct'],
					);
				}
			}
			$topics[] = array(
				'title_th' => sanitize_text_field( $tp['title_th'] ),
				'angle'    => sanitize_text_field( $tp['angle'] ),
				'why'      => sanitize_text_field( $tp['why'] ),
				'kind'     => 'foreign' === $tp['kind'] ? 'foreign' : 'thai',
				'priority' => 'high' === $tp['priority'] ? 'high' : 'medium',
				'sources'  => $src,
			);
		}
		$data = array(
			't'       => time(),
			'summary' => sanitize_text_field( isset( $res['summary'] ) ? $res['summary'] : '' ),
			'topics'  => $topics,
			'model'   => $s['trends_model'],
			'ok'      => $ok,
			'failed'  => $failed,
		);
		update_option( self::TRENDS, $data, false );
		return $data;
	}

	/** วันนี้ (ตามเวลาของเว็บ) ดึงเทรนด์ไปแล้วหรือยัง: จำกัดวันละ 1 ครั้งทั้งกดเองและอัตโนมัติ. */
	private static function trends_today( $d = null ) {
		$d = null === $d ? get_option( self::TRENDS ) : $d;
		return is_array( $d ) && ! empty( $d['t'] ) && wp_date( 'Y-m-d' ) === wp_date( 'Y-m-d', (int) $d['t'] );
	}

	/** ข้อมูลเทรนด์ล่าสุดสำหรับหน้าเขียน (null ถ้ายังไม่เคยดึง). */
	public static function trends_payload() {
		$d = get_option( self::TRENDS );
		if ( ! is_array( $d ) || empty( $d['t'] ) ) {
			return null;
		}
		$today = wp_date( 'Y-m-d' ) === wp_date( 'Y-m-d', $d['t'] );
		return array(
			'when'    => ( $today ? 'วันนี้ ' : wp_date( 'j M ', $d['t'] ) ) . wp_date( 'H:i', $d['t'] ) . ' น.',
			'feeds'   => count( (array) $d['ok'] ) . ' แหล่ง' . ( ! empty( $d['failed'] ) ? ' (ดึงไม่ได้: ' . implode( ', ', (array) $d['failed'] ) . ')' : '' ),
			'summary' => $d['summary'],
			'topics'  => $d['topics'],
			'today'   => $today,
		);
	}

	public static function ajax_trends() {
		self::guard();
		if ( 'off' === self::feature( 'trends' ) ) {
			wp_send_json_error( 'เทรนด์วันนี้ถูกปิดอยู่' );
		}
		$d = get_option( self::TRENDS );
		if ( self::trends_today( $d ) ) {
			wp_send_json_error( 'วันนี้ดึงเทรนด์ไปแล้วเมื่อ ' . wp_date( 'H:i', $d['t'] ) . ' น. (ดึงได้วันละ 1 ครั้ง) ดึงใหม่ได้พรุ่งนี้' );
		}
		if ( get_transient( 'mz_ai_trends_lock' ) ) {
			wp_send_json_error( 'กำลังดึงเทรนด์อยู่ รอสักครู่แล้วรีเฟรชหน้า' );
		}
		set_transient( 'mz_ai_trends_lock', 1, 300 );
		$res = self::run_trends();
		delete_transient( 'mz_ai_trends_lock' );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( $res->get_error_message() );
		}
		wp_send_json_success( self::trends_payload() );
	}

	/** wp-cron ทุกเช้า: ทำงานเฉพาะโหมดอัตโนมัติ และเมื่อ AI เขียนบทความไม่ได้ถูกปิดใน Package Control. */
	public static function cron_trends() {
		if ( 'auto' !== self::feature( 'trends' ) ) {
			return;
		}
		if ( class_exists( 'MZ_Control_Panel' ) && is_callable( array( 'MZ_Control_Panel', 'ai_level' ) ) && 'off' === MZ_Control_Panel::ai_level() ) {
			return;
		}
		if ( get_transient( 'mz_ai_trends_lock' ) || self::trends_today() ) {
			return; // วันนี้ดึงไปแล้ว (เช่น กดเองก่อน 06:00) ไม่ดึงซ้ำ.
		}
		set_transient( 'mz_ai_trends_lock', 1, 300 );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 330 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		self::run_trends();
		delete_transient( 'mz_ai_trends_lock' );
	}

	/* ------------------------------------------------------------------ */
	/* ขั้นที่ 2: ภาพประกอบ                                                 */
	/* ------------------------------------------------------------------ */

	private static function job( $id ) {
		$id   = preg_replace( '/[^A-Za-z0-9]/', '', (string) $id );
		$data = $id ? get_transient( 'mz_ai_job_' . $id ) : false;
		if ( ! is_array( $data ) || (int) $data['user'] !== get_current_user_id() ) {
			wp_send_json_error( 'งานนี้หมดอายุแล้ว กรุณาเริ่มใหม่' );
		}
		return array( $id, $data );
	}

	public static function ajax_image() {
		self::guard();
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( 'บัญชีนี้อัปโหลดรูปไม่ได้' );
		}
		list( $id, $data ) = self::job( isset( $_POST['job'] ) ? wp_unslash( $_POST['job'] ) : '' );
		$i   = isset( $_POST['index'] ) ? absint( $_POST['index'] ) : 0;
		$img = isset( $data['article']['images'][ $i ] ) ? $data['article']['images'][ $i ] : null;
		if ( ! $img ) {
			wp_send_json_error( 'ไม่พบภาพนี้' );
		}
		$s     = self::settings();
		$title = $data['article']['title'];
		$alt   = sanitize_text_field( $img['alt_th'] ? $img['alt_th'] : $title );

		if ( 'gemini' === $data['source'] ) {
			$got = self::gemini_image( $s, $img['prompt_en'], 0 === $i ? '16:9' : '3:2' );
		} elseif ( 'unsplash' === $data['source'] ) {
			$got = self::unsplash_image( $s, $img['search_en'] ? $img['search_en'] : $title, $i );
		} else {
			$got = new WP_Error( 'mzai', 'ไม่ได้เลือกแหล่งภาพ' );
		}
		if ( is_wp_error( $got ) ) {
			wp_send_json_error( $got->get_error_message() );
		}

		$att = self::save_media( $got['bytes'], $got['mime'], sanitize_title( $data['article']['slug_en'] ) . '-' . ( $i + 1 ), $alt, $got['caption'] );
		if ( is_wp_error( $att ) ) {
			wp_send_json_error( $att->get_error_message() );
		}
		$data['media'][ $i ] = array( 'id' => $att, 'caption' => $got['caption'], 'alt' => $alt );
		set_transient( 'mz_ai_job_' . $id, $data, self::JOB_TTL );
		wp_send_json_success( array( 'id' => $att, 'credit' => $got['caption'] ) );
	}

	private static function gemini_image( $s, $prompt, $ratio ) {
		$prompt = trim( (string) $prompt );
		if ( '' === $prompt ) {
			return new WP_Error( 'mzai', 'ไม่มีคำบรรยายภาพ' );
		}
		$url  = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $s['gemini_model'] ) . ':generateContent';
		$body = array(
			'contents'         => array( array( 'role' => 'user', 'parts' => array( array( 'text' => $prompt . "\nNo text, no watermark, no logos." ) ) ) ),
			'generationConfig' => array(
				'responseModalities' => array( 'IMAGE' ),
				'imageConfig'        => array( 'aspectRatio' => $ratio ),
			),
		);
		$try = function ( $body ) use ( $url, $s ) {
			return wp_remote_post(
				$url,
				array(
					'timeout' => 180,
					'headers' => array( 'x-goog-api-key' => $s['gemini_key'], 'content-type' => 'application/json' ),
					'body'    => wp_json_encode( $body ),
				)
			);
		};
		$r = $try( $body );
		if ( ! is_wp_error( $r ) && 400 === wp_remote_retrieve_response_code( $r ) ) {
			// บางโมเดลไม่รับ imageConfig: ลองอีกครั้งโดยระบุสัดส่วนในคำสั่งแทน.
			unset( $body['generationConfig']['imageConfig'] );
			$body['contents'][0]['parts'][0]['text'] .= ' Aspect ratio ' . $ratio . ', landscape.';
			$r = $try( $body );
		}
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'mzai', 'เชื่อมต่อระบบสร้างภาพไม่ได้: ' . $r->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $r );
		$j    = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== $code ) {
			$msg = isset( $j['error']['message'] ) ? $j['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'mzai', 'ระบบสร้างภาพแจ้งข้อผิดพลาด: ' . $msg );
		}
		foreach ( (array) ( isset( $j['candidates'][0]['content']['parts'] ) ? $j['candidates'][0]['content']['parts'] : array() ) as $part ) {
			$inline = isset( $part['inlineData'] ) ? $part['inlineData'] : ( isset( $part['inline_data'] ) ? $part['inline_data'] : null );
			if ( $inline && ! empty( $inline['data'] ) ) {
				$mime = isset( $inline['mimeType'] ) ? $inline['mimeType'] : ( isset( $inline['mime_type'] ) ? $inline['mime_type'] : 'image/png' );
				return array(
					'bytes'   => base64_decode( $inline['data'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
					'mime'    => $mime,
					'caption' => 'ภาพประกอบสร้างโดย AI',
				);
			}
		}
		$why = isset( $j['candidates'][0]['finishReason'] ) ? ' (' . $j['candidates'][0]['finishReason'] . ')' : '';
		return new WP_Error( 'mzai', 'AI Writer สร้างภาพไม่สำเร็จ' . $why );
	}

	private static function unsplash_image( $s, $query, $i ) {
		$h = array( 'Authorization' => 'Client-ID ' . $s['unsplash_key'], 'Accept-Version' => 'v1' );
		$r = wp_remote_get( add_query_arg( array( 'query' => rawurlencode( $query ), 'orientation' => 'landscape', 'per_page' => 10, 'content_filter' => 'high' ), 'https://api.unsplash.com/search/photos' ), array( 'timeout' => 30, 'headers' => $h ) );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'mzai', 'เชื่อมต่อคลังภาพไม่ได้: ' . $r->get_error_message() );
		}
		$j = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $r ) || empty( $j['results'] ) ) {
			return new WP_Error( 'mzai', 'ไม่พบภาพในคลังภาพสำหรับ "' . $query . '"' );
		}
		$p   = $j['results'][ $i % count( $j['results'] ) ];
		$img = wp_remote_get( add_query_arg( array( 'w' => 1600, 'q' => 80, 'fm' => 'jpg' ), $p['urls']['raw'] ), array( 'timeout' => 60 ) );
		if ( is_wp_error( $img ) || 200 !== wp_remote_retrieve_response_code( $img ) ) {
			return new WP_Error( 'mzai', 'ดาวน์โหลดภาพจากคลังภาพไม่ได้' );
		}
		// ตามเงื่อนไข Unsplash: แจ้งการดาวน์โหลด และใส่เครดิตช่างภาพ.
		if ( ! empty( $p['links']['download_location'] ) ) {
			wp_remote_get( $p['links']['download_location'], array( 'timeout' => 10, 'headers' => $h, 'blocking' => false ) );
		}
		$name = isset( $p['user']['name'] ) ? $p['user']['name'] : 'Unsplash';
		return array(
			'bytes'   => wp_remote_retrieve_body( $img ),
			'mime'    => 'image/jpeg',
			'caption' => 'ภาพ: ' . $name . ' / Unsplash',
			'link'    => isset( $p['links']['html'] ) ? $p['links']['html'] : '',
		);
	}

	/** บันทึกภาพลงคลังสื่อ ย่อเหลือกว้างไม่เกิน 1600px และแปลงเป็น WebP. */
	private static function save_media( $bytes, $mime, $name, $alt, $caption ) {
		if ( ! $bytes ) {
			return new WP_Error( 'mzai', 'ไฟล์ภาพว่างเปล่า' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$ext  = array( 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp' );
		$ext  = isset( $ext[ $mime ] ) ? $ext[ $mime ] : 'png';
		$name = $name ? $name : 'ai-image';
		$tmp  = wp_tempnam( $name . '.' . $ext );
		file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$editor = wp_get_image_editor( $tmp );
		if ( ! is_wp_error( $editor ) ) {
			$size = $editor->get_size();
			if ( $size['width'] > 1600 ) {
				$editor->resize( 1600, null, false );
			}
			$editor->set_quality( 82 );
			$saved = $editor->save( $tmp . '.webp', 'image/webp' );
			if ( ! is_wp_error( $saved ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$tmp = $saved['path'];
				$ext = 'webp';
			}
		}

		$file = array( 'name' => $name . '.' . $ext, 'tmp_name' => $tmp );
		$att  = media_handle_sideload( $file, 0, $alt );
		if ( is_wp_error( $att ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'mzai', 'บันทึกภาพไม่สำเร็จ: ' . $att->get_error_message() );
		}
		update_post_meta( $att, '_wp_attachment_image_alt', $alt );
		wp_update_post( array( 'ID' => $att, 'post_excerpt' => $caption ) );
		update_post_meta( $att, '_mz_ai_generated', 1 );
		return $att;
	}

	/* ------------------------------------------------------------------ */
	/* ขั้นที่ 3: สร้างบทความ                                               */
	/* ------------------------------------------------------------------ */

	private static function inline( $t ) {
		$t = esc_html( trim( (string) $t ) );
		$t = preg_replace( '/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $t );
		return str_replace( '**', '', $t );
	}

	private static function p( $t ) {
		$t = self::inline( $t );
		return '' === $t ? '' : "<!-- wp:paragraph -->\n<p>{$t}</p>\n<!-- /wp:paragraph -->\n\n";
	}

	private static function h2( $t ) {
		return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . self::inline( $t ) . "</h2>\n<!-- /wp:heading -->\n\n";
	}

	private static function ul( $items ) {
		$items = array_filter( array_map( 'trim', (array) $items ) );
		if ( ! $items ) {
			return '';
		}
		$out = "<!-- wp:list -->\n<ul class=\"wp-block-list\">";
		foreach ( $items as $it ) {
			$out .= "<!-- wp:list-item -->\n<li>" . self::inline( $it ) . "</li>\n<!-- /wp:list-item -->";
		}
		return $out . "</ul>\n<!-- /wp:list -->\n\n";
	}

	private static function figure( $m ) {
		$id  = (int) $m['id'];
		$src = wp_get_attachment_image_url( $id, 'large' );
		if ( ! $src ) {
			return '';
		}
		$cap = $m['caption'] ? '<figcaption class="wp-element-caption">' . esc_html( $m['caption'] ) . '</figcaption>' : '';
		return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large","linkDestination":"none"} -->' . "\n"
			. '<figure class="wp-block-image size-large"><img src="' . esc_url( $src ) . '" alt="' . esc_attr( $m['alt'] ) . '" class="wp-image-' . $id . '"/>' . $cap . '</figure>' . "\n"
			. "<!-- /wp:image -->\n\n";
	}

	private static function build_content( $a, $media, $ref = null ) {
		$sections = (array) $a['sections'];
		$inline   = array();
		foreach ( $media as $i => $m ) {
			if ( $i > 0 ) {
				$inline[] = $m;
			}
		}
		// กระจายภาพในเนื้อหาให้อยู่หลังหัวข้อต่าง ๆ เท่า ๆ กัน (ไม่วางหลังหัวข้อสุดท้าย).
		$slots = array();
		$n     = count( $sections );
		foreach ( array_values( $inline ) as $k => $m ) {
			$pos = $n > 1 ? (int) floor( ( $k + 1 ) * $n / ( count( $inline ) + 1 ) ) - 1 : 0;
			$pos = max( 0, min( $n - 1, $pos ) );
			while ( isset( $slots[ $pos ] ) && $pos < $n - 1 ) {
				$pos++;
			}
			$slots[ $pos ][] = $m;
		}

		$out = '';
		foreach ( (array) $a['intro'] as $t ) {
			$out .= self::p( $t );
		}
		foreach ( $sections as $i => $sec ) {
			$out .= self::h2( $sec['heading'] );
			foreach ( (array) $sec['paragraphs'] as $t ) {
				$out .= self::p( $t );
			}
			$out .= self::ul( $sec['bullets'] );
			if ( isset( $slots[ $i ] ) ) {
				foreach ( $slots[ $i ] as $m ) {
					$out .= self::figure( $m );
				}
			}
		}
		$conc = array_filter( array_map( 'trim', (array) $a['conclusion'] ) );
		if ( $conc ) {
			$out .= self::h2( 'สรุป' );
			foreach ( $conc as $t ) {
				$out .= self::p( $t );
			}
		}
		if ( ! empty( $ref['url'] ) ) {
			$out .= "<!-- wp:paragraph {\"className\":\"mz-source\"} -->\n<p class=\"mz-source\"><em>ที่มา: <a href=\"" . esc_url( $ref['url'] ) . '" target="_blank" rel="noopener nofollow">'
				. esc_html( $ref['name'] ? $ref['name'] : self::host_name( $ref['url'] ) ) . "</a></em></p>\n<!-- /wp:paragraph -->\n\n";
		}
		return trim( $out ) . "\n";
	}

	public static function ajax_create() {
		self::guard();
		list( $id, $data ) = self::job( isset( $_POST['job'] ) ? wp_unslash( $_POST['job'] ) : '' );
		$status = ( isset( $_POST['status'] ) && 'publish' === $_POST['status'] && current_user_can( 'publish_posts' ) ) ? 'publish' : 'draft';
		$a      = $data['article'];
		$media  = $data['media'];
		ksort( $media );

		$post_id = wp_insert_post(
			array(
				'post_title'    => sanitize_text_field( $a['title'] ),
				'post_name'     => sanitize_title( $a['slug_en'] ),
				'post_content'  => self::build_content( $a, $media, isset( $data['ref'] ) ? $data['ref'] : null ),
				'post_excerpt'  => sanitize_text_field( $a['excerpt'] ),
				'post_status'   => $status,
				'post_type'     => 'post',
				'post_author'   => get_current_user_id(),
				'post_category' => $data['category'] ? array( (int) $data['category'] ) : array(),
				'tags_input'    => array_map( 'sanitize_text_field', array_slice( (array) $a['tags'], 0, 8 ) ),
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			wp_send_json_error( 'บันทึกบทความไม่สำเร็จ: ' . $post_id->get_error_message() );
		}
		if ( isset( $media[0]['id'] ) ) {
			set_post_thumbnail( $post_id, (int) $media[0]['id'] );
		}
		foreach ( $media as $m ) {
			wp_update_post( array( 'ID' => (int) $m['id'], 'post_parent' => $post_id ) );
		}
		update_post_meta( $post_id, '_mz_ai_generated', $data['model'] );
		update_post_meta( $post_id, '_mz_ai_seo_desc', sanitize_text_field( $a['seo_description'] ) );
		if ( ! empty( $data['ref']['url'] ) ) {
			update_post_meta( $post_id, '_mz_ai_source_url', esc_url_raw( $data['ref']['url'] ) );
		}
		$notes = array_values( array_filter( array_map( 'sanitize_text_field', (array) $a['review_notes'] ) ) );
		update_post_meta( $post_id, '_mz_ai_review_notes', $notes );
		delete_transient( 'mz_ai_job_' . $id );

		if ( 'publish' === $status && function_exists( 'do_action' ) ) {
			do_action( 'litespeed_purge_all' );
		}

		wp_send_json_success(
			array(
				'status'  => $status,
				'message' => 'publish' === $status ? 'เผยแพร่บทความแล้ว' : 'บันทึกเป็นฉบับร่างแล้ว',
				'title'   => get_the_title( $post_id ),
				'excerpt' => $a['excerpt'],
				'edit'    => get_edit_post_link( $post_id, 'raw' ),
				'view'    => 'publish' === $status ? get_permalink( $post_id ) : get_preview_post_link( $post_id ),
				'thumb'   => isset( $media[0]['id'] ) ? wp_get_attachment_image_url( (int) $media[0]['id'], 'medium_large' ) : '',
				'checks'  => $notes,
			)
		);
	}

	/** คำอธิบาย SEO สำหรับบทความที่ AI เขียน (เว็บนี้ยังไม่มีปลั๊กอิน SEO). */
	public static function meta_description() {
		if ( ! is_singular( 'post' ) || defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) ) {
			return;
		}
		$d = get_post_meta( get_queried_object_id(), '_mz_ai_seo_desc', true );
		if ( $d ) {
			echo '<meta name="description" content="' . esc_attr( $d ) . '">' . "\n";
		}
	}
}

MZ_AI_Writer::init();
