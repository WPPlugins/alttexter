=== AltTexter ===
Contributors: aixplugins
Tags: alt text, accessibility, images, seo, media
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.5.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generate AI alt text in the WordPress Media Library. Meaningful image descriptions for accessibility and SEO, with no API key.

== Description ==

AltTexter adds a "Generate AI Alt Text" control to the Media Library and the attachment screen. It sends the image to the AltTexter API and saves the description in the standard alt text field.

Features (free, within the monthly credit allowance):

* Generate alt text for one image at a time.
* Auto-generate on upload when enabled in settings.
* Bulk optimizer / review queue (Media → AltTexter Bulk).
* Coverage audit and health score (Media → AltTexter Audit).
* Optional SEO focus keyphrase from Yoast SEO, Rank Math, All in One SEO, or SEOPress when the image belongs to a post or product.
* Recent log of the last 10 generations.
* No API key. Connect the site once under Settings → AltTexter.

The AltTexter API includes a free monthly allowance (50 generations per site). Paid plans raise that allowance and unlock AltTexter Pro extras such as custom prompts, auto-apply, one-click Fix-all, white-label, multisite inheritance, weekly digest, and the compliance badge. WPML/Polylang language-aware prompts are available on Business and Agency.

Images larger than 2 MB are sent from the generated large size when one exists, and files over 20 MB are skipped. Only JPEG, PNG, GIF, and WebP files inside the uploads directory are read.

An AltTexter API connection is required: the plugin itself does not run an AI model. See "External services" below for exactly what is sent and when.

== Installation ==

1. In wp-admin open Plugins → Add New, search for AltTexter, then Install Now and Activate. (Secondary: upload the plugin zip from Plugins → Add New → Upload Plugin, or copy the `alttexter` folder into `/wp-content/plugins/` and activate.)
2. After activation you are redirected once to Settings → AltTexter.
3. The first visit may show an optional Freemius opt-in with Allow & Continue and Skip. Skipping sends nothing to Freemius. You can connect to the AltTexter API without opting in.
4. On the same page, click Connect AltTexter.
5. Generate alt text from the Media Library, enable auto-generate on upload, or use Media → AltTexter Bulk / Audit.

== Frequently Asked Questions ==

= Can I use AltTexter without the Freemius opt-in? =

Yes. Install, activate, and click Connect AltTexter under Settings → AltTexter. Connecting without Freemius uses a site-key handshake with the AltTexter API (a local site secret plus your site URL). The API still enforces the per-site monthly quota and rate limits. The Freemius opt-in stays optional for licensing, account, and updates.

= Do I need an API key? =

No. Connecting the site gives it a site token, stored in a WordPress option that is not autoloaded and sent only to the AltTexter API as a bearer token. Disconnect under Settings → AltTexter to revoke it. Uninstalling the plugin deletes the token, site secret, usage counters, and queued jobs.

= What happens when I use all 50 free generations? =

The API returns a clear quota error and the plugin shows an upgrade prompt. Bulk and auto-generate stop spending credits until the next month or until you upgrade. The free plugin keeps working for viewing settings, the audit score, and the review queue.

= Which images are skipped? =

Images that already have alt text (auto-generate only), files that are not JPEG, PNG, GIF, or WebP, files outside the uploads directory, and files larger than 20 MB.

= What stays in AltTexter Pro (paid)? =

Custom prompts, context-aware prompts, auto-apply on the bulk screen, one-click Fix-all from the audit, white-label, multisite network inheritance, weekly compliance email, and the compliance badge. WPML/Polylang language detection is Business+. Free includes single-image generate, auto-generate on upload, bulk review, coverage audit, and SEO focus keyphrase within the monthly allowance.

= Which model is used? =

The hosted AltTexter API writes the description with an OpenAI vision model. The plugin has no model setting.


== Screenshots ==

1. The Media Library, with product and studio photos that already have descriptions.
2. Attachment details, with a generated description in WordPress's Alternative Text field and the Generate AI Alt Text control.
3. Settings → AltTexter on the free plugin, showing the site connection and the recent generation log.
4. Settings → AltTexter on a paid plan, with a custom prompt and auto-apply.
5. The Bulk Optimizer, reviewing images that are still missing alt text.
6. The Media Library audit, with a coverage score and a list of images still missing alt text.

== External services ==

AltTexter does not run an AI model inside WordPress. It relies on two external services, described below. Nothing is sent to either service until an administrator opts in or clicks a button; activating the plugin alone sends nothing.

= AltTexter API (api.aixplugins.com) =

The AltTexter API is a hosted service run by aixplugins, the author of this plugin. It writes the alt text: the plugin sends it an image and receives a short description back. The plugin cannot generate alt text without it.

What is sent, and when:

* When an administrator clicks Connect AltTexter (Settings → AltTexter): either (a) a site-key payload — site address (home URL) and a local site secret — or (b) if Freemius is opted in, the Freemius install ID and install secret, license ID and license key (only if a paid license is active), the site address, and the plan name. These go to `https://api.aixplugins.com/alttexter/sites/connect`. The API returns a site token, which is stored on your site. Site-key connects are always on the free plan; Freemius connects receive the verified plan.
* When a user generates alt text (Media Library, attachment screen, media modal, auto-upload, bulk, or Fix-all): the image file (base64-encoded), its MIME type and file name, the prompt text, an optional SEO focus keyphrase from the related post or product (when that setting is on), the plugin version, and the plan name are sent to `https://api.aixplugins.com/alttexter/generate`, with the site token. The returned text is saved as the image's alt text. The API passes the image and prompt to OpenAI to write the description; the image is not stored by the AltTexter API. The API enforces the monthly quota server-side.
* When an administrator opens Settings → AltTexter while connected: the site token is sent to `https://api.aixplugins.com/alttexter/usage` to show this month's credits.
* When an administrator clicks Disconnect, or the plugin is deleted: the site token is sent to `https://api.aixplugins.com/alttexter/sites/disconnect` so the API revokes it.

The plugin never sends post content, user accounts, or images you did not choose. Do not generate alt text for images you are not allowed to share with these services.

* AltTexter API terms of use: https://aixplugins.com/terms
* AltTexter API privacy policy: https://aixplugins.com/privacy
* OpenAI terms of use: https://openai.com/policies/row-terms-of-use/
* OpenAI privacy policy: https://openai.com/policies/row-privacy-policy/

= Freemius (freemius.com) =

Freemius, Inc. provides the optional opt-in, account, licensing, pricing, and checkout screens through the Freemius SDK included in this plugin. Freemius is not required to connect the free plugin to the AltTexter API.

What is sent, and when:

* Only if an administrator clicks Allow & Continue on the optional opt-in screen (or later on Settings → AltTexter): the administrator's display name and email address, the site URL and title, the WordPress, PHP, and plugin versions, and the site language are sent to Freemius (`https://api.freemius.com`). Sharing the list of installed plugins and themes is off by default.
* After opting in: plugin activation, deactivation, and uninstall events and a periodic sync of the same site details are sent to Freemius. You can disconnect from the plugin's Account page.
* When an administrator opens the Pricing page or a checkout: plan and price data are loaded from Freemius, and the checkout runs on `https://checkout.freemius.com`.

If you skip the opt-in, the plugin sends nothing to Freemius.

* Freemius terms of service: https://freemius.com/terms/
* Freemius privacy policy: https://freemius.com/privacy/

== Changelog ==

= 1.5.1 =
* Fresh free installs redirect once to Settings → AltTexter after activation (skipped for bulk, network, WP-CLI, AJAX/REST, and users without manage_options).
* Connect is always available via the site-key handshake — Freemius opt-in is optional and skippable, and never blocks core functionality. Opt-in links that Freemius cannot provide are omitted instead of rendering a silent no-op.
* Clearer first-run onboarding (Connect → generate one image → auto-generate / bulk) and a success state after connecting.
* Clearer error when the AltTexter API is unreachable.
* Fixed Connect on MySQL/MariaDB where the first connect sequence could pick up the wp_options AUTO_INCREMENT id and show "Another connection replaced this one" with no recovery on retry.

= 1.5.0 =
* Free tier: auto-generate on upload, bulk optimizer / review queue, and coverage audit / health score within the 50 free generations per month.
* Connect without Freemius opt-in via a site-key handshake; Freemius opt-in stays optional. Server-side quota and rate limits still apply.
* Clear upgrade prompt when the free monthly quota is exhausted. Fix-all, white-label, custom prompts, auto-apply, weekly digest, badge, and multisite remain paid. WPML/Polylang language detection is Business+.
* Optional dismissible WordPress.org review request after several successful generations.
* Optional SEO focus keyphrase: when generating alt text for an image on a post or product, AltTexter can read the focus keyphrase from Yoast SEO, Rank Math, All in One SEO, or SEOPress and pass it to the API so the model may work it in naturally (accessibility first; never keyword-stuffed). Toggle under Settings → AltTexter; available on every plan including Free.
* WPML and Polylang language detection moved from Agency to Business (and Agency).

= 1.4.4 =
* No redirect after activation. The optional Freemius opt-in now appears only when you open Settings → AltTexter.
* AltTexter and Freemius notices now appear only on AltTexter's own screens and the Media Library. The deactivation survey is turned off.
* Clearer "External services" documentation in this readme.
* Removed the WordPress.org directory icons from the plugin package and removed unused legacy migration code.

= 1.4.3 =
* Improved text readability in dark mode: headings, helper text, image captions, tables and form fields on the AltTexter screens now meet WCAG AA contrast.
* Clearer Freemius notice labels and Dismiss links on AltTexter screens.

= 1.4.2 =
* Fixed a fatal error in AltTexter Pro on sites where another Freemius-powered plugin's free version provides the shared Freemius SDK.

= 1.4.1 =
* Refreshed the Settings page and Media Library controls with a clearer, more consistent design.

= 1.4.0 =
* First release on WordPress.org: single-image alt text generation from the Media Library and attachment screen, site connection to the AltTexter API, and a recent generation log.
