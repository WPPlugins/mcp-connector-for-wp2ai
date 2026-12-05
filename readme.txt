=== MCP Connector for wp2ai – Edit, Audit and Publish Safely with ChatGPT & Claude ===
Contributors: webndev
Tags: ai, mcp, content, woocommerce, seo
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.146
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The WordPress MCP server that protects your sites from AI mistakes. Nothing is published without your approval. Undo anything in one click.

== Description ==

wp2ai is a WordPress MCP server that protects your sites from AI mistakes. Connect ChatGPT or Claude from their official directories, or any MCP assistant, and manage your content from the conversation while you stay in control of what goes live.

Unlike MCP plugins that only connect your AI to WordPress, wp2ai checks every change before it goes live and lets you undo it in one click.

= What your AI can do =

* Read your posts and pages, and edit them in place, block by block, without touching the rest of the page (Gutenberg, Classic Editor, Elementor including the Atomic Editor, Bricks).
* Create drafts, update titles, slugs, excerpts, categories, tags and featured images, and manage your media library.
* Manage your WooCommerce products: descriptions, prices, stock, variations, gallery and attributes.
* Read and write SEO titles and meta descriptions in Yoast SEO, Rank Math, SEOPress, All in One SEO and Squirrly SEO.
* Audit existing content with up to 30 checks: incomplete pages, missing SEO, broken links, poorly structured posts, orphan and outdated content, internal linking suggestions.
* Simulate a publication against these checks before publishing it.

= Safeguards =

* Changes to published content wait for your approval in the wp2ai app, with a detailed analysis. Automatic mode can be turned on site by site.
* A WordPress revision, or a full product backup for WooCommerce, is created before each change, and every action can be undone in one click.
* Per-site protection rules: a daily action limit and control over media deletion.
* Editorial instructions (tone, structure, length) are sent to your AI at the start of every session.
* All your sites in one multi-site view, with rights per user and per site for teams.

= Freemium and Premium =

* **Freemium**: create an account and get Pro features included for 14 days, no credit card required. After that, you keep MCP access for one site, without checks, approval, history or dashboard. 20 actions per month, trial included.
* **Premium (Solo, Pro and Agency plans)**: unlimited actions, approval or automatic publishing with one-click undo, action history, editorial instructions, protection rules, and checks before every change, with simulation and a health score (12 checks on Solo, 30 from Pro, including SEO and quality). Pro adds up to 3 sites with a multi-site view, internal linking, and detection of broken links, orphan and outdated content. Agency adds up to 20 sites, 5 users with separate AI access, access rights and protection rules per user and per site, shared editorial instructions and a weekly report per site. Plans and prices: https://wp2ai.io/#pricing

= External services =

This plugin is the connector to wp2ai, a hosted service operated by webNdev: an account is required. Nothing is sent until an administrator connects the site from the plugin page, and nothing more is sent once the disconnection has been confirmed to wp2ai.

* **wp2ai API (api.wp2ai.app)**: once the site is connected, the plugin sends the content and metadata of your posts and pages (text, SEO fields, images, page structure), the site settings and versions, change notifications and technical error reports, so that wp2ai can analyze your content. It receives the changes your AI requests and reports whether they were applied. If connecting the site fails, the plugin page sends a technical report once, from your browser, to help find the cause.
* **wp2ai app (app.wp2ai.io)**: the "Connect my site" button opens it in your browser so you can sign in and authorize the site.
* **Images from a web address**: when your AI asks to add an image from a URL, the plugin downloads that file from the address given to add it to your media library.

No visitor data, user accounts or email addresses are sent. Terms of service: https://wp2ai.io/terms. Privacy policy: https://wp2ai.io/privacy.

== Installation ==

1. Install and activate the plugin.
2. Go to the wp2ai menu entry in the WordPress admin.
3. Click "Connect my site". You are sent to app.wp2ai.io to sign in and authorize the site.
4. You are returned to the plugin page and the connection is finalized automatically.

To stop the connection, click Disconnect on the same page. The plugin notifies the service and removes the stored credentials.

== Frequently Asked Questions ==

= Is a wp2ai account required? =

Yes. The plugin connects your site to the hosted wp2ai service and does nothing on its own.

= Which AI assistants are compatible? =

ChatGPT and Claude from their official directories, and any assistant that supports the Model Context Protocol (MCP), such as Gemini or Copilot.

= Are my existing sites compatible? =

Yes, from WordPress 6.0. The plugin installs in two minutes without modifying your theme or your other plugins.

= Can an AI publish to my site without my consent? =

Not on a paid plan: every change to published content waits for your approval by default and can be undone in one click, unless you turn on automatic mode. On the Free plan, actions are applied directly. Content sent by your AI is sanitized before it is saved.

= What happens if I uninstall the plugin? =

The connection credentials and plugin settings are removed from your site. Data held by wp2ai stays manageable from your wp2ai account.

== Screenshots ==

1. The plugin settings page before connecting a site.
2. Once connected, with the plugin page confirming the link.

== Changelog ==

= 0.6.146 =
* New: complete content analysis for blog, shop and listing pages
* Improved: header and footer detection for ElementsKit and Avada
* Improved: full site sync now completes on more hosts
* Improved: media totals count only the media your AI can use
* Improved: faster category and tag lists
* Fixed: page blocks now work on servers without PHP mbstring

= 0.6.145 =
* Fixed: errors when editing the same WooCommerce product repeatedly

= 0.6.144 =
* New: pages of a site in maintenance or coming-soon mode are analyzed too
* Fixed: post-sync processing now completes correctly
* Fixed: deactivating or uninstalling the plugin now removes all its scheduled tasks

= 0.6.143 =
* New: WooCommerce compatibility
* New: your AI assistant can create, edit and publish your products
* New: product changes made by your AI assistant can be undone
* Improved: even lighter and faster plugin
* Improved: every site connection now goes through a two-step confirmation
* Improved: a change is applied only once, even on an unstable connection
* Improved: more accurate content checks

= 0.6.142 =
* New: connect ChatGPT or Claude in one click from the plugin page

= 0.6.141 =
* New: category and tag changes made by your AI assistant can be undone
* New: featured image changes made by your AI assistant can be undone
* Improved: undoing a move to the trash restores the content as it was, published, private or scheduled
* Improved: links to a section keep working when your AI assistant rewrites that block
* Improved: images still shown on a page, at any size or in a classic gallery, are protected from deletion
* Improved: categories and tags that could not be added are reported to your AI assistant
* Improved: an interrupted site sync resumes and finishes in the background
* Improved: faster support when a site fails to connect
* Improved: undoing a category or tag change no longer leaves unused categories or tags behind
* Improved: undoing a category or tag deletion restores its Yoast SEO and All in One SEO settings
* Fixed: special characters in category and tag names are now handled correctly
* Fixed: when your AI assistant adds, rewrites or removes a section, only that section changes

= 0.6.140 =
* New: Squirrly SEO compatibility
* New: SEO corrections from AI assistants are saved in all compatible SEO plugins
* New: pages are automatically rechecked when a template, menu or theme changes
* Fixed: site connection reliability
* Improved: images, buttons and anchor links are checked on Elementor pages and templates
* Improved: more reliable updates on slow hosting
* Improved: the plugin is now available in French

= 0.6.139 =
* New: image, call to action and anchor link alerts now reflect what visitors actually see on the page
* Improved: scheduled publications follow your site's time zone
* Improved: content from shortcodes and third-party blocks is now analyzed
* Improved: undoing a change made by your AI assistant also restores its SEO title and description
* Improved: a change that would break the page layout is refused with a clear message
* Improved: the plugin page shows how many items could not be synced

= 0.6.138 =
* New: your edits in WordPress, drafts included, are now checked automatically
* Improved: every save is taken into account, even several in quick succession
* Improved: content changes made by your AI assistant can always be undone
* Improved: faster saves on LiteSpeed hosting

= 0.6.137 =
* Improved: full compatibility with Yoast SEO, Rank Math, SEOPress and All in One SEO, SEO titles, descriptions and title separators match what each page displays
* Improved: drafts get the same SEO titles and descriptions as published content
* Improved: after a temporary interruption of the connection between the site and wp2ai, sync, change notifications and plugin disconnection resume automatically

= 0.6.136 =
* New: the plugin page shows the date and any error from the last full sync
* Improved: sync error messages now make it easier to identify the cause of a failure

= 0.6.135 =
* Fixed: SEO titles and descriptions managed by Rank Math are correctly recognised as custom or auto-generated
* Fixed: Rank Math title separators display properly

= 0.6.134 =
* Improved: editing a page no longer delays the next full site sync

= 0.6.133 =
* New: each page now reports a content-reading confidence level
* Improved: full content analysis support for pages built with Bricks and with Elementor's Atomic Editor
* Improved: internal and external links, and images, are now analyzed on all Elementor pages
* Improved: calls to action and Bricks headers/footers are now analyzed
* Improved: archive pages built with Elementor's Atomic Editor are now analyzed
* Improved: calls to action and images inside components and reusable templates are now detected
* Improved: Elementor Pro forms are now included in content analysis
* Improved: headings, paragraphs, links and buttons built with Elementor's Atomic Editor can now be edited by wp2ai
* Improved: Bricks pages can now be edited by wp2ai, with the rest of the page kept exactly as built
* Improved: scripts and embeds placed on an Elementor page stay exactly as they are when wp2ai edits another part of it
* Fixed: nested accordions, icon lists, and headings using global widgets are now included in content analysis
* Fixed: images used in Bricks layouts are now correctly recognized as in use
* Fixed: accented and other special characters are now preserved correctly when applying content corrections

= 0.6.132 =
* Initial release.
