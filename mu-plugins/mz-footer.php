<?php
/**
 * Plugin Name: MZ Compact Footer
 * Description: ฟุตเตอร์แบบกระชับ ตัวอักษรเล็กลง ลดระยะห่าง หมวดหมู่เรียง 2 คอลัมน์ ข่าวล่าสุดตัดเหลือบรรทัดเดียว และแถบลิขสิทธิ์บรรทัดเดียว
 * Version: 1.0.0
 * Uninstall: ลบไฟล์นี้ออก ฟุตเตอร์จะกลับไปเป็นแบบเดิม
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

// Printed after the Customizer "Additional CSS" (wp_custom_css_cb runs at priority 101) so these rules win.
add_action( 'wp_head', function () {
	echo "<style id=\"mz-compact-footer\">\n";
	?>
#cm-footer .cm-footer-main-row{padding:28px 0 18px!important;font-size:13px!important;line-height:1.6!important}
#cm-footer .cm-main-row{grid-template-columns:1.3fr 1.2fr 2fr 1.2fr!important;gap:12px 32px!important}
#cm-footer .cm-footer-col,#cm-footer .cm-footer-col .widget{min-width:0;max-width:100%;overflow:hidden}
#cm-footer .cm-widget-title{font-size:13px!important;margin:0 0 10px!important;padding:0!important;line-height:1.4!important}
#cm-footer .cm-widget-title span{font-size:inherit!important}
#cm-footer .textwidget p{font-size:13px!important;line-height:1.6!important;margin:0!important}
#cm-footer .widget ul{margin:0!important;padding:0!important}
#cm-footer .widget li{font-size:13px!important;line-height:1.5!important;padding:3px 0!important;margin:0!important;border:0!important}
#cm-footer .widget li a{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#cm-footer .widget_categories ul{display:grid;grid-template-columns:1fr 1fr;column-gap:16px}
#cm-footer .cm-footer-bottom-row{padding:0!important}
#cm-footer .cm-footer-bottom-row .cm-bottom-row{grid-template-columns:1fr!important;padding:10px 0!important;min-height:0!important}
#cm-footer .cm-footer-bottom-2-col:empty{display:none}
#cm-footer .cm-copyright,#cm-footer .cm-copyright a{font-size:12px!important;line-height:1.5!important}
#cm-footer .cm-copyright p{display:inline!important;margin:0!important;font-size:inherit!important}
#cm-footer .cm-copyright .mzc-foot-links{display:inline}
@media (max-width:768px){
 #cm-footer .cm-footer-main-row{padding:20px 0 8px!important}
 #cm-footer .cm-main-row{display:grid!important;grid-template-columns:1fr 1fr!important;gap:16px 20px!important}
 #cm-footer .cm-footer-col{width:auto!important;margin:0!important;padding:0!important}
 #cm-footer .cm-footer-main-1-col,#cm-footer .cm-footer-main-3-col{grid-column:1/-1}
 #cm-footer .cm-footer-main-3-col{order:3}
 #cm-footer .widget_categories ul{grid-template-columns:1fr}
 #cm-footer .cm-footer-bottom-row .cm-bottom-row{padding:10px 0 14px!important;text-align:center}
}
	<?php
	echo "</style>\n";
}, 102 );
