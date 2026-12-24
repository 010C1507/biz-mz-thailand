# MZ Thailand: custom site code

Custom code for the MZ Thailand WordPress site on Hostinger
(`grey-penguin-791157.hostingersite.com`, theme **ColorMag**).
WordPress core, the theme and third-party plugins are **not** in this repo; only the pieces written for this site are.

This repo is a copy of what is live. The server is still the source of truth: a change made here does nothing until it is copied to the server path in the tables below.

Snapshot taken 20 Dec 2026. Every file under `mu-plugins/` was downloaded from the server and its MD5 matches the live file.

## Must-use plugins (`mu-plugins/`)

Server path: `public_html/wp-content/mu-plugins/<file>`. WordPress loads these automatically; to turn one off, delete it from the server.

| File | Version | What it does | wp-admin menu | Notes |
|---|---|---|---|---|
| `mz-banners.php` | 1.1.0 | Simple banner manager on top of Advanced Ads (top slider, under-slider banner, home middle, sidebar, before footer) | แบนเนอร์ | [docs/banner-manager.md](docs/banner-manager.md) |
| `mz-banner-stats.php` | 1.3.0 | Banner views/clicks (table `wp_mzb_stats`, REST `POST /wp-json/mzb/v1/t`), reports, CSV | แบนเนอร์ > สถิติ | [docs/banner-stats.md](docs/banner-stats.md) |
| `mz-side-banners.php` | 1.1.0 | Closable floating banners in the left/right gutters on wide screens (hidden on mobile), remembers close in localStorage, option `mz_side_banners` | แบนเนอร์ > แบนเนอร์ลอยข้างจอ | [docs/side-banners.md](docs/side-banners.md) |
| `mz-control-panel.php` | 1.6.0 | All-in-one admin panel: on/off for YouTube and Facebook home sections, who can use the AI writer, who can see banner stats, LINE OA new-post alerts, PDPA cookie banner, SEO, floating side banners, car compare; change log | Package Control (admins only) | [docs/control-panel.md](docs/control-panel.md) |
| `mz-home-sections.php` | 1.3.0 | On/off switches and link editor for the YouTube and Facebook home sections | ส่วนหน้าแรก | [docs/home-sections.md](docs/home-sections.md) |
| `mz-youtube.php` | — | `[mz_youtube]` shortcode: latest videos from a channel via RSS (no API key) | — | [docs/youtube-feed.md](docs/youtube-feed.md) |
| `mz-excerpt.php` | 1.0.0 | Thai-friendly excerpts (350 chars) and "อ่านต่อ" links on the home page | — | [docs/article-preview.md](docs/article-preview.md) |
| `mz-background.php` | 1.0.0 | Premium textured site background (carbon twill + fine grain + soft red/orange brand light) for light and dark mode | — | [docs/premium-bg.md](docs/premium-bg.md) |
| `mz-ai-writer.php` | 1.1.1 | AI article writer (Claude for text, Gemini or Unsplash for images), monthly limit | AI เขียนบทความ | [docs/ai-writer.md](docs/ai-writer.md) |
| `mz-ai-usage.php` | 1.0.0 | AI Usage Monitor: เรียก AI กี่ครั้ง โทเคน ค่าใช้จ่ายประมาณการ แยกวัน/โมเดล/ฟีเจอร์ พร้อม CSV (ดักผลคำขอ HTTP ไม่แก้ปลั๊กอินอื่น) | AI เขียนบทความ > AI Usage Monitor | [docs/ai-usage.md](docs/ai-usage.md) |
| `mz-line-oa.php` | 1.0.0 | Sends new posts to the site's LINE Official Account as Flex cards (auto, manual or off) | Package Control > LINE OA | [docs/line-oa.md](docs/line-oa.md) |
| `mz-cookie-consent.php` | 1.0.0 | PDPA cookie banner (accept all / reject / settings); blocks YouTube, Facebook and banner stats until consent; creates the privacy policy page | Package Control > คุกกี้ PDPA | [docs/cookie-consent.md](docs/cookie-consent.md) |
| `mz-car-compare.php` (+ folder `mz-car-compare/`) | 1.0.4 | "เปรียบเทียบรถ" page (`/car-compare/`, shortcode `[mz_car_compare]`): every new car on sale in Thailand, compare up to 4; daily check stores model names only; price and specs fetched from the maker's site only when a visitor picks that model, then cached | เปรียบเทียบรถ | [docs/car-compare.md](docs/car-compare.md) |
| `mz-site-lock.php` | — | Admin-bar toggle for the password lock (HTTP Basic Auth block in `.htaccess`) | เครื่องมือ > ล็อกเว็บ | [docs/site-lock.md](docs/site-lock.md) |
| `mz-seo.php` | 1.0.0 | Meta description, Open Graph, NewsArticle schema, sitemap tweaks; AI Writer writes missing meta descriptions (new posts + backfill) | Package Control > SEO | [docs/seo.md](docs/seo.md) |

Not included on purpose: Hostinger's own `hostinger-*.php` files, and the emptied temporary files `mz-tmp-dump.php`, `mz-zz-test-aiwriter.php`, `mz-zz-test-homesections.php`, `mz-zz-tmp-banner-debug.php` (safe to delete on the server).

## Widgets (`widgets/`)

These are **Custom HTML widgets stored in the database** (option `widget_custom_html`), not files. Edit them in wp-admin > Appearance > Widgets, or paste the file content into the widget.

| File | Widget area (sidebar) | What it is |
|---|---|---|
| `custom_html-2.html` | `colormag_advertisement_above_the_footer_sidebar` | Light/dark theme toggle script |
| `custom_html-3.html` | `colormag_front_page_content_top_section` | Video hero section ("วิดีโอล่าสุด") |
| `custom_html-4.html` | `colormag_front_page_slider_area` | Under-slider banner (`.mz-fixbanner`) styles and mover script |
| `custom_html-5.html` | `colormag_front_page_area_beside_slider` | Trending list beside the slider |
| `custom_html-6.html` | `colormag_right_sidebar` | "ติดตามเรา" social buttons ([docs/follow-redesign.md](docs/follow-redesign.md)) |
| `custom_html-7.html` | `colormag_right_sidebar` | Post list "must read" (categories 4, 5) |
| `custom_html-8.html` | `colormag_right_sidebar` | Ranked recent posts |
| `custom_html-9.html` | `colormag_front_page_content_bottom_section` | "ข่าวล่าสุด" latest news |
| `custom_html-10.html` | `colormag_front_page_content_bottom_section` | Facebook feed (`[custom-facebook-feed feed=1]`) ([docs/facebook-feed.md](docs/facebook-feed.md)) |
| `custom_html-11.html` | `colormag_front_page_content_bottom_section` | YouTube feed (`[mz_youtube ...]`) ([docs/youtube-feed.md](docs/youtube-feed.md)) |

`mz-home-sections.php` rewrites the links inside widgets 6, 10 and 11 when someone saves a new YouTube or Facebook link, so these files can drift from live. Re-export them after such changes.

## Additional CSS (`css/additional-css.css`)

The site's Customizer "Additional CSS" for ColorMag (stored in the database as the `custom_css` post). Edit in wp-admin > Appearance > Customize > Additional CSS. It defines the `--mz-*` colour variables the widgets use for light and dark mode.

## Docs and tools

- `docs/`: change notes for each feature (Thai), including how each was tested and how to roll it back. Paths like "สำเนา: x" refer to the copy in this repo.
- `docs/photo-credits.md`: credits for stock photos used on the site.
- `tools/fixbanner/`: scripts used to build the 1600×540 under-slider banner image.
- `tools/wp-admin/`: small helpers that post to wp-admin with a logged-in cookie jar. They contain no credentials; you supply the cookie jar.

## Secrets: never commit these

API keys (Anthropic, Gemini, Unsplash) live in the WordPress option `mz_ai_writer` or as constants in `wp-config.php` (`MZ_AI_ANTHROPIC_KEY`, `MZ_AI_GEMINI_KEY`, `MZ_AI_UNSPLASH_KEY`). The site-lock password hash is in `.htpasswd` outside `public_html`. None of these are in the repo, and `.gitignore` blocks `wp-config.php`, `.htaccess`, `.htpasswd` and `.env`.

## Updating this repo

1. Make the change on the server (or here, then copy it to the server path).
2. Copy the live file back into this repo so the two match.
3. Commit with a message saying what changed on the site.
