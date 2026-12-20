<?php
/**
 * Plugin Name: MZ YouTube Feed
 * Description: [mz_youtube handle="CineMindTH" count="6"] วิดีโอล่าสุดจากช่อง YouTube ผ่าน RSS (ไม่ต้องใช้ API key) แคช 1 ชั่วโมง
 */
if (!defined('ABSPATH')) exit;

class MZ_YouTube_Feed {
	const TTL = HOUR_IN_SECONDS;

	static function init() {
		add_shortcode('mz_youtube', [__CLASS__, 'shortcode']);
	}

	static function http($url) {
		$r = wp_remote_get($url, [
			'timeout' => 12,
			'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
			'headers' => ['Accept-Language' => 'th,en;q=0.8', 'Cookie' => 'CONSENT=YES+cb; SOCS=CAI'],
		]);
		if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) return null;
		return wp_remote_retrieve_body($r);
	}

	/** @handle -> UC... channel id (stored permanently once found) */
	static function channel_id($handle) {
		if (preg_match('/^UC[\w-]{22}$/', $handle)) return $handle;
		$key = 'mz_yt_cid_' . md5(strtolower($handle));
		$cid = get_option($key);
		if ($cid) return $cid;
		if (get_transient($key . '_fail')) return null;
		$html = self::http('https://www.youtube.com/@' . rawurlencode($handle));
		if ($html && (preg_match('#<link rel="canonical" href="https://www\.youtube\.com/channel/(UC[\w-]{22})"#', $html, $m)
			|| preg_match('/"externalId":"(UC[\w-]{22})"/', $html, $m)
			|| preg_match('/"channelId":"(UC[\w-]{22})"/', $html, $m))) {
			update_option($key, $m[1], false);
			return $m[1];
		}
		set_transient($key . '_fail', 1, 10 * MINUTE_IN_SECONDS);
		return null;
	}

	static function is_short($id) {
		$r = wp_remote_head('https://www.youtube.com/shorts/' . $id, ['timeout' => 6, 'redirection' => 0,
			'headers' => ['Cookie' => 'CONSENT=YES+cb; SOCS=CAI']]);
		return !is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200;
	}

	static function videos($handle, $shorts) {
		$cid = self::channel_id($handle);
		if (!$cid) return [];
		$key = 'mz_yt_feed_' . $cid . ($shorts ? '_s' : '');
		$cached = get_transient($key);
		if (is_array($cached)) return $cached;
		$stale = get_option($key . '_last', []);
		$xml = self::http('https://www.youtube.com/feeds/videos.xml?channel_id=' . $cid);
		if (!$xml || !($feed = @simplexml_load_string($xml))) {
			set_transient($key, $stale, 10 * MINUTE_IN_SECONDS);
			return $stale;
		}
		$short_cache = get_option('mz_yt_shorts', []);
		$out = [];
		$channel = (string) $feed->title;
		foreach ($feed->entry as $e) {
			$yt = $e->children('http://www.youtube.com/xml/schemas/2015');
			$media = $e->children('http://search.yahoo.com/mrss/')->group;
			$id = (string) $yt->videoId;
			if (!$id) continue;
			if (!$shorts) {
				if (!isset($short_cache[$id])) $short_cache[$id] = self::is_short($id) ? 1 : 0;
				if ($short_cache[$id]) continue;
			}
			$views = 0;
			if ($media && $media->community) {
				$st = $media->community->statistics;
				if ($st) $views = (int) $st->attributes()->views;
			}
			$out[] = [
				'id' => $id,
				'title' => (string) $e->title,
				'published' => strtotime((string) $e->published),
				'views' => $views,
				'channel' => $channel,
			];
		}
		update_option('mz_yt_shorts', array_slice($short_cache, -200, null, true), false);
		if ($out) update_option($key . '_last', $out, false);
		else $out = $stale;
		set_transient($key, $out, self::TTL);
		return $out;
	}

	static function ago($ts) {
		$d = time() - $ts;
		if ($d < HOUR_IN_SECONDS) return max(1, floor($d / 60)) . ' นาทีที่แล้ว';
		if ($d < DAY_IN_SECONDS) return floor($d / HOUR_IN_SECONDS) . ' ชั่วโมงที่แล้ว';
		if ($d < 30 * DAY_IN_SECONDS) return floor($d / DAY_IN_SECONDS) . ' วันที่แล้ว';
		return date_i18n('j M Y', $ts);
	}

	static function views($n) {
		if ($n >= 1000000) return round($n / 1000000, 1) . 'M';
		if ($n >= 1000) return round($n / 1000, 1) . 'K';
		return (string) $n;
	}

	static function shortcode($atts) {
		$a = shortcode_atts(['handle' => 'CineMindTH', 'count' => 6, 'shorts' => 'no'], $atts, 'mz_youtube');
		$handle = ltrim(trim($a['handle']), '@');
		$vids = array_slice(self::videos($handle, $a['shorts'] === 'yes'), 0, max(1, (int) $a['count']));
		if (!$vids) return '<!-- mz_youtube: no videos -->';
		$h = '<div class="mz-ytfeed__grid">';
		foreach ($vids as $i => $v) {
			$id = esc_attr($v['id']);
			$clean = trim(preg_replace('/(\s*#[^\s#]+)+\s*$/u', '', $v['title']));
			if ($clean !== '') $v['title'] = $clean;
			$t = esc_html($v['title']);
			$meta = esc_html(self::ago($v['published'])) . ($v['views'] ? ' · ' . esc_html(self::views($v['views'])) . ' views' : '');
			$h .= '<article class="mz-ytfeed__item' . ($i === 0 ? ' is-first' : '') . '">'
				. '<button type="button" class="mz-ytfeed__thumb" data-id="' . $id . '" data-title="' . esc_attr($v['title']) . '" aria-label="เล่นวิดีโอ: ' . esc_attr($v['title']) . '">'
				. '<img src="https://i.ytimg.com/vi/' . $id . '/' . ($i === 0 ? 'maxresdefault' : 'hqdefault') . '.jpg" alt="" loading="lazy" decoding="async"'
				. ' onerror="if(!this.dataset.f){this.dataset.f=1;this.src=\'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg\'}">'
				. '<span class="mz-ytfeed__play" aria-hidden="true"></span></button>'
				. '<div class="mz-ytfeed__body"><h3 class="mz-ytfeed__t"><a href="https://www.youtube.com/watch?v=' . $id . '" target="_blank" rel="noopener">' . $t . '</a></h3>'
				. '<p class="mz-ytfeed__meta">' . $meta . '</p></div></article>';
		}
		$h .= '</div>';
		static $js = false;
		if (!$js) {
			$js = true;
			$h .= '<script>document.addEventListener("click",function(e){var b=e.target.closest(".mz-ytfeed__thumb");if(!b)return;var f=document.createElement("iframe");f.src="https://www.youtube-nocookie.com/embed/"+b.dataset.id+"?autoplay=1&rel=0";f.title=b.dataset.title;f.allow="accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture";f.allowFullscreen=true;f.className="mz-ytfeed__frame";b.replaceWith(f);});</script>';
		}
		return $h;
	}
}
MZ_YouTube_Feed::init();
