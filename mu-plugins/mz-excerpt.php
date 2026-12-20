<?php
/**
 * Plugin Name: MZ Article Preview (excerpt)
 * Description: สร้างข้อความตัวอย่างบทความ (preview) อัตโนมัติจากเนื้อหา ตัดตามจำนวนตัวอักษร (เหมาะกับภาษาไทย) + ปุ่ม "อ่านต่อ" และเติมตัวอย่างให้รายการบทความเล็กบนหน้าแรก ถ้าผู้เขียนกรอก "เรื่องย่อ" (Excerpt) เอง จะใช้ข้อความนั้นแทน
 * Version: 1.0.0
 * Uninstall: ลบไฟล์นี้ออก เว็บจะกลับไปแสดงแบบเดิม
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const MZ_EXCERPT_CHARS = 350;

/** Build a plain-text preview from the post body, cut by characters (Thai has no spaces between words). */
function mz_excerpt_from_content( $post, $chars = MZ_EXCERPT_CHARS ) {
	$post = get_post( $post );
	if ( ! $post ) { return ''; }
	$text = $post->post_content;
	if ( function_exists( 'excerpt_remove_blocks' ) ) { $text = excerpt_remove_blocks( $text ); }
	$text = strip_shortcodes( $text );
	$text = preg_replace( '#<(script|style|figcaption|iframe)[^>]*>.*?</\1>#is', ' ', $text );
	$text = wp_strip_all_tags( $text );
	$text = preg_replace( '#https?://\S+#u', ' ', $text );           // bare embed URLs (YouTube etc.)
	$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
	$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
	if ( $text === '' ) { return ''; }
	if ( mb_strlen( $text ) <= $chars ) { return $text; }
	$cut = mb_substr( $text, 0, $chars );
	$sp  = mb_strrpos( $cut, ' ' );                                     // prefer to end at a space if one is near the end
	if ( $sp !== false && $sp > $chars * 0.6 ) { $cut = mb_substr( $cut, 0, $sp ); }
	return rtrim( $cut, " ,.:;-–(" ) . '…';
}

/** Auto excerpt when the writer left "Excerpt" empty; a manual excerpt is kept as written. */
add_filter( 'wp_trim_excerpt', function ( $text, $raw_excerpt ) {
	if ( '' !== trim( (string) $raw_excerpt ) ) { return $text; }
	$auto = mz_excerpt_from_content( get_post() );
	return $auto !== '' ? esc_html( $auto ) : $text;
}, 20, 2 );

/** "อ่านต่อ" link under previews shown by homepage widgets (archive pages already have the theme's button). */
add_filter( 'the_excerpt', function ( $html ) {
	if ( is_admin() || is_feed() || is_single() || in_the_loop() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) { return $html; }
	$p = get_post();
	if ( ! $p || trim( wp_strip_all_tags( $html ) ) === '' ) { return $html; }
	return $html . '<a class="mz-readmore" href="' . esc_url( get_permalink( $p ) ) . '">อ่านต่อ <span aria-hidden="true">→</span></a>';
}, 20 );

/** Small list items in the homepage category blocks: fetch their previews and show 2 lines. */
add_action( 'wp_footer', function () {
	if ( is_admin() || is_single() ) { return; }
	?>
<style id="mz-excerpt-css">
.cm-entry-summary p{margin:0 0 6px;line-height:1.65}
.mz-readmore{display:inline-flex;align-items:center;gap:4px;font-size:13px;font-weight:600;color:var(--mz-accent,#e11d48)!important;text-decoration:none}
.mz-readmore:hover{text-decoration:underline}
.mz-ex-sm{margin-top:4px}
.mz-ex-sm p{font-size:13px!important;line-height:1.55!important;margin:0!important;display:-webkit-box;-webkit-line-clamp:4;-webkit-box-orient:vertical;overflow:hidden}
@media (max-width:600px){.mz-ex-sm p{-webkit-line-clamp:3;font-size:12.5px!important}}
</style>
<script id="mz-excerpt-js">
(function(){
 var items=[].slice.call(document.querySelectorAll('.cm-featured-posts .cm-posts .cm-post')).filter(function(el){return !el.querySelector('.cm-entry-summary')&&el.querySelector('.cm-entry-title a')});
 if(!items.length)return;
 var slug=function(u){try{var p=new URL(u,location.href).pathname.replace(/\/+$/,'').split('/');return decodeURIComponent(p[p.length-1]);}catch(e){return ''}};
 var map={},slugs=[];
 items.forEach(function(el){var s=slug(el.querySelector('.cm-entry-title a').href);if(s){(map[s]=map[s]||[]).push(el);if(slugs.indexOf(s)<0)slugs.push(s);}});
 if(!slugs.length)return;
 fetch('/wp-json/wp/v2/posts?per_page=100&_fields=slug,excerpt&slug='+slugs.map(encodeURIComponent).join(',')).then(function(r){return r.json()}).then(function(ps){
  (ps||[]).forEach(function(p){
   var d=document.createElement('div');d.innerHTML=p.excerpt&&p.excerpt.rendered||'';var t=d.textContent.trim();if(!t)return;
   (map[decodeURIComponent(p.slug)]||[]).forEach(function(el){
    var box=document.createElement('div');box.className='cm-entry-summary mz-ex-sm';var para=document.createElement('p');para.textContent=t;box.appendChild(para);
    var meta=el.querySelector('.cm-below-entry-meta');var c=el.querySelector('.cm-post-content');
    if(meta&&meta.parentNode)meta.parentNode.insertBefore(box,meta.nextSibling);else if(c)c.appendChild(box);
   });
  });
 }).catch(function(){});
})();
</script>
	<?php
}, 30 );
