<?php
/**
 * Plugin Name: MZ Premium Background
 * Description: พื้นหลังเว็บแบบมีพื้นผิว (ลายทอคาร์บอน + เกรนละเอียด + แสงสีแบรนด์แดง/ส้มจาง ๆ) ทั้งโหมดสว่างและโหมดมืด แทนสีพื้นเรียบ
 * Version: 1.0.0
 * Uninstall: ลบไฟล์นี้ออก พื้นหลังจะกลับเป็นสีพื้นเรียบ (--mz-bg) แบบเดิม
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

// Printed after the Customizer "Additional CSS" (wp_custom_css_cb runs at priority 101) so these rules win.
// Everything is CSS (inline SVG for the weave and grain): no image files, no extra requests.
add_action( 'wp_head', function () {
	echo "<style id=\"mz-premium-bg\">\n";
	?>
html{background-color:var(--mz-bg)!important;
 --mzbg-glow-a:rgba(227,6,19,.07);--mzbg-glow-b:rgba(243,146,0,.06);--mzbg-glow-c:rgba(15,23,42,.05);
 --mzbg-weave-op:.6;
 --mzbg-weave:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='10'%3E%3Cdefs%3E%3ClinearGradient id='h' x2='0' y2='1'%3E%3Cstop offset='0' stop-color='%23000' stop-opacity='0'/%3E%3Cstop offset='.5' stop-color='%23000' stop-opacity='.05'/%3E%3Cstop offset='1' stop-color='%23000' stop-opacity='.11'/%3E%3C/linearGradient%3E%3ClinearGradient id='v' x2='1' y2='0'%3E%3Cstop offset='0' stop-color='%23000' stop-opacity='0'/%3E%3Cstop offset='.5' stop-color='%23000' stop-opacity='.05'/%3E%3Cstop offset='1' stop-color='%23000' stop-opacity='.11'/%3E%3C/linearGradient%3E%3C/defs%3E%3Crect width='5' height='5' fill='url(%23h)'/%3E%3Crect x='5' y='5' width='5' height='5' fill='url(%23h)'/%3E%3Crect x='5' width='5' height='5' fill='url(%23v)'/%3E%3Crect y='5' width='5' height='5' fill='url(%23v)'/%3E%3C/svg%3E");
 --mzbg-grain:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='240' height='240'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.9' numOctaves='3' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 -.2 .13'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
}
html[data-theme="dark"]{
 --mzbg-glow-a:rgba(227,6,19,.13);--mzbg-glow-b:rgba(243,146,0,.07);--mzbg-glow-c:rgba(70,90,130,.18);
 --mzbg-weave-op:1;
 --mzbg-weave:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='10'%3E%3Cdefs%3E%3ClinearGradient id='h' x2='0' y2='1'%3E%3Cstop offset='0' stop-color='%23fff' stop-opacity='.035'/%3E%3Cstop offset='.45' stop-color='%23fff' stop-opacity='.012'/%3E%3Cstop offset='1' stop-color='%23000' stop-opacity='.28'/%3E%3C/linearGradient%3E%3ClinearGradient id='v' x2='1' y2='0'%3E%3Cstop offset='0' stop-color='%23fff' stop-opacity='.035'/%3E%3Cstop offset='.45' stop-color='%23fff' stop-opacity='.012'/%3E%3Cstop offset='1' stop-color='%23000' stop-opacity='.28'/%3E%3C/linearGradient%3E%3C/defs%3E%3Crect width='5' height='5' fill='url(%23h)'/%3E%3Crect x='5' y='5' width='5' height='5' fill='url(%23h)'/%3E%3Crect x='5' width='5' height='5' fill='url(%23v)'/%3E%3Crect y='5' width='5' height='5' fill='url(%23v)'/%3E%3C/svg%3E");
 --mzbg-grain:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='240' height='240'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.9' numOctaves='3' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 1 0 0 0 0 1 0 0 0 0 1 0 0 0 .22 -.06'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
}
body,#page,.cm-content,#cm-content,.advertisement_above_footer,.mz-adslider-wrap{background:transparent!important}
body::before,body::after{content:"";position:fixed;inset:0;z-index:-1;pointer-events:none}
/* soft brand light: red top-left, orange bottom-right, cool sheen top-right */
body::before{background:
 radial-gradient(900px 620px at 0% 0%,var(--mzbg-glow-a),transparent 70%),
 radial-gradient(800px 600px at 100% 100%,var(--mzbg-glow-b),transparent 70%),
 radial-gradient(700px 500px at 100% 0%,var(--mzbg-glow-c),transparent 70%),
 var(--mzbg-grain)}
/* carbon twill weave, strongest at the edges, fading behind the content column */
body::after{background:var(--mzbg-weave);opacity:var(--mzbg-weave-op);
 -webkit-mask-image:radial-gradient(ellipse 75% 85% at 50% 45%,rgba(0,0,0,.35),#000 100%);
 mask-image:radial-gradient(ellipse 75% 85% at 50% 45%,rgba(0,0,0,.35),#000 100%)}
@media (max-width:768px){
 body::after{-webkit-mask-image:none;mask-image:none;opacity:calc(var(--mzbg-weave-op)*.6)}
}
@media print{body::before,body::after{display:none}}
	<?php
	echo "</style>\n";
}, 103 );
