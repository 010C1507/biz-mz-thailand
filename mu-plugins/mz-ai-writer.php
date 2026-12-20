<?php
/**
 * Plugin Name: MZ AI เขียนบทความ
 * Description: แอดมินพิมพ์เนื้อหาย่อ ๆ แล้วให้ Claude เรียบเรียงเป็นบทความเต็ม พร้อมภาพประกอบจาก Gemini หรือ Unsplash แล้วบันทึกเป็นฉบับร่างหรือเผยแพร่ทันที
 * Version: 1.1.1
 *
 * วางไว้ใน wp-content/mu-plugins/
 * เมนู: wp-admin > "AI เขียนบทความ" (เขียน) และ "AI เขียนบทความ > ตั้งค่า" (ใส่ API key เฉพาะผู้ดูแล)
 * API key เก็บใน option mz_ai_writer (ไม่ autoload) หรือกำหนดใน wp-config.php ด้วยค่าคงที่
 *   MZ_AI_ANTHROPIC_KEY, MZ_AI_GEMINI_KEY, MZ_AI_UNSPLASH_KEY (ค่าคงที่ชนะค่าในหน้าตั้งค่า)
 * เรียก API ด้วย HTTP ตรง (wp_remote_post) เพราะโฮสต์นี้ติดตั้ง composer/SDK ไม่ได้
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
		);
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
		update_option( self::OPT, $new, false );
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

			<div class="mzai-grid">
				<form id="mzai-form" class="mzai-card">
					<label class="mzai-field"><span>หัวข้อ / ชื่อเรื่อง *</span>
						<input type="text" name="topic" required maxlength="300" placeholder="เช่น BYD Seal 2027 ไมเนอร์เชนจ์ เปิดราคาในไทย"></label>
					<label class="mzai-field"><span>เนื้อหาโดยสังเขป *</span>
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
		</style>
		<script>
		(function () {
			var NONCE = <?php echo wp_json_encode( wp_create_nonce( 'mz_ai_writer' ) ); ?>;
			var form = document.getElementById('mzai-form');
			var steps = document.getElementById('mzai-steps');
			var result = document.getElementById('mzai-result');
			var btn = form.querySelector('button[type=submit]');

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

			form.addEventListener('submit', function (ev) {
				ev.preventDefault();
				var data = {};
				new FormData(form).forEach(function (v, k) { data[k] = v; });
				steps.textContent = ''; result.textContent = '';
				btn.disabled = true;
				var job, li = step('Claude กำลังเขียนบทความ');
				post('mz_ai_write', data).then(function (d) {
					job = d;
					setStep(li, 'ok', 'เขียนบทความเสร็จ: ' + d.title + ' (' + d.words + ' คำ)');
					if (d.usage) {
						document.getElementById('mzai-left').textContent = d.usage.left === null ? '∞' : d.usage.left;
						document.getElementById('mzai-used').textContent = 'ใช้ไปแล้ว ' + d.usage.used + ' บทความ';
						var bar = document.querySelector('.mzai-credit__bar i');
						if (bar && d.usage.limit) { bar.style.width = Math.min(100, Math.round(100 * d.usage.used / d.usage.limit)) + '%'; }
					}
					var chain = Promise.resolve();
					d.images.forEach(function (img, i) {
						chain = chain.then(function () {
							var s = step('สร้างภาพที่ ' + (i + 1) + '/' + d.images.length + (i === 0 ? ' (ภาพปก)' : ''));
							return post('mz_ai_image', { job: d.job, index: i }).then(function (r) {
								setStep(s, 'ok', 'ภาพที่ ' + (i + 1) + ' เสร็จ' + (r.credit ? ' — ' + r.credit : ''));
							}).catch(function (e) {
								setStep(s, 'warn', 'ภาพที่ ' + (i + 1) + ' ไม่สำเร็จ ข้ามไปก่อน: ' + e.message);
							});
						});
					});
					return chain;
				}).then(function () {
					var s = step(data.status === 'publish' ? 'กำลังเผยแพร่บทความ' : 'กำลังบันทึกฉบับร่าง');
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

		if ( '' === $topic || '' === $brief ) {
			wp_send_json_error( 'กรุณาใส่หัวข้อและเนื้อหาโดยสังเขป' );
		}
		if ( ! $s['anthropic_key'] ) {
			wp_send_json_error( 'ยังไม่ได้ใส่ API key ของ Claude ในหน้าตั้งค่า' );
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
			. "\n<topic>\n{$topic}\n</topic>\n\n<brief>\n{$brief}\n</brief>";

		$body = array(
			'model'         => $s['claude_model'],
			'max_tokens'    => 16000,
			'system'        => self::system_prompt( $s, $src ),
			'messages'      => array( array( 'role' => 'user', 'content' => $user ) ),
			'output_config' => array(
				'effort' => $s['effort'],
				'format' => array( 'type' => 'json_schema', 'schema' => self::article_schema() ),
			),
		);
		$headers = array(
			'x-api-key'         => $s['anthropic_key'],
			'anthropic-version' => self::API_VER,
			'content-type'      => 'application/json',
		);
		// Opus / Sonnet 5.5: ถ้าตัวกรองความปลอดภัยปฏิเสธ ให้ API ส่งต่อไปโมเดลสำรองเอง.
		if ( 'claude-haiku-5-5' !== $s['claude_model'] ) {
			$body['fallbacks']         = 'default';
			$headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
		}

		$res = self::claude_call( $body, $headers );
		if ( is_wp_error( $res ) && 'mzai_fallback' === $res->get_error_code() ) {
			unset( $body['fallbacks'], $headers['anthropic-beta'] );
			$res = self::claude_call( $body, $headers );
		}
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
			return new WP_Error( 'mzai', 'เชื่อมต่อ Claude ไม่ได้: ' . $r->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $r );
		$j    = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== $code ) {
			$msg = isset( $j['error']['message'] ) ? $j['error']['message'] : 'HTTP ' . $code;
			if ( 400 === $code && false !== stripos( $msg, 'fallback' ) ) {
				return new WP_Error( 'mzai_fallback', $msg );
			}
			$th = array(
				401 => 'API key ของ Claude ไม่ถูกต้อง',
				402 => 'เครดิต Claude หมด กรุณาเติมเงินที่ platform.claude.com',
				403 => 'API key นี้ไม่มีสิทธิ์ใช้โมเดลที่เลือก',
				429 => 'เรียกใช้ถี่เกินไปหรือเกินวงเงิน รอสักครู่แล้วลองใหม่',
				529 => 'Claude มีผู้ใช้หนาแน่น ลองใหม่อีกครั้ง',
			);
			if ( 400 === $code && false !== stripos( $msg, 'credit' ) ) {
				return new WP_Error( 'mzai', 'เครดิต Claude หมด กรุณาเติมเงินที่ platform.claude.com' );
			}
			return new WP_Error( 'mzai', ( isset( $th[ $code ] ) ? $th[ $code ] . ' — ' : 'Claude แจ้งข้อผิดพลาด: ' ) . $msg );
		}
		$stop = isset( $j['stop_reason'] ) ? $j['stop_reason'] : '';
		if ( 'refusal' === $stop ) {
			return new WP_Error( 'mzai', 'Claude ปฏิเสธเนื้อหานี้ ลองปรับข้อมูลที่ให้ไป' );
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
			return new WP_Error( 'mzai', 'อ่านผลลัพธ์จาก Claude ไม่ได้ ลองกดอีกครั้ง' );
		}
		return $a;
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
			return new WP_Error( 'mzai', 'เชื่อมต่อ Gemini ไม่ได้: ' . $r->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $r );
		$j    = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== $code ) {
			$msg = isset( $j['error']['message'] ) ? $j['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'mzai', 'Gemini แจ้งข้อผิดพลาด: ' . $msg );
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
		return new WP_Error( 'mzai', 'Gemini ไม่ได้ส่งภาพกลับมา' . $why );
	}

	private static function unsplash_image( $s, $query, $i ) {
		$h = array( 'Authorization' => 'Client-ID ' . $s['unsplash_key'], 'Accept-Version' => 'v1' );
		$r = wp_remote_get( add_query_arg( array( 'query' => rawurlencode( $query ), 'orientation' => 'landscape', 'per_page' => 10, 'content_filter' => 'high' ), 'https://api.unsplash.com/search/photos' ), array( 'timeout' => 30, 'headers' => $h ) );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'mzai', 'เชื่อมต่อ Unsplash ไม่ได้: ' . $r->get_error_message() );
		}
		$j = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $r ) || empty( $j['results'] ) ) {
			return new WP_Error( 'mzai', 'ไม่พบภาพใน Unsplash สำหรับ "' . $query . '"' );
		}
		$p   = $j['results'][ $i % count( $j['results'] ) ];
		$img = wp_remote_get( add_query_arg( array( 'w' => 1600, 'q' => 80, 'fm' => 'jpg' ), $p['urls']['raw'] ), array( 'timeout' => 60 ) );
		if ( is_wp_error( $img ) || 200 !== wp_remote_retrieve_response_code( $img ) ) {
			return new WP_Error( 'mzai', 'ดาวน์โหลดภาพจาก Unsplash ไม่ได้' );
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

	private static function build_content( $a, $media ) {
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
				'post_content'  => self::build_content( $a, $media ),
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
