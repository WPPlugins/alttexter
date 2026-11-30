=== AltTexter ===
Contributors: aixplugins
Tags: alt text, accessibility, images, seo, media
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.4.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generate AI alt text in the WordPress Media Library. Meaningful image descriptions for accessibility and SEO, with no API key.

== Description ==

AltTexter adds a "Generate AI Alt Text" control to the Media Library and the attachment screen. It sends the image to the AltTexter API and saves the description in the standard alt text field.

Features:

* Generate alt text for one image at a time.
* Recent log of the last 10 generations.
* No API key. Connect the site once under Settings → AltTexter.

The AltTexter API includes a free monthly allowance. Paid plans raise that allowance.

Images larger than 2 MB are sent from the generated large size when one exists, and files over 20 MB are skipped. Only JPEG, PNG, GIF, and WebP files inside the uploads directory are read.

An AltTexter account connection is required: the plugin itself does not run an AI model. See "External services" below for exactly what is sent and when.

== Installation ==

1. Upload the `alttexter` folder to `/wp-content/plugins/`, or install the zip from Plugins → Add New → Upload Plugin.
2. Activate AltTexter.
3. Open Settings → AltTexter. The first visit shows an optional Freemius opt-in with Allow & Continue and Skip. Skipping sends nothing anywhere. The AltTexter API currently verifies sites through this opt-in, so you need it before you can connect; you can opt in later from the same page.
4. On the same page, click Connect AltTexter.
5. Generate alt text from the Media Library.

== Frequently Asked Questions ==

= Can I use AltTexter without the Freemius opt-in? =

You can install and activate it without opting in, and nothing is sent. To generate alt text the site must connect to the AltTexter API, and the API currently verifies sites through the Freemius opt-in. Settings → AltTexter shows an "Opt in and continue" button when the site has skipped it.

= Do I need an API key? =

No. Connecting the site gives it a site token, stored in a WordPress option that is not autoloaded and sent only to the AltTexter API as a bearer token. Disconnect under Settings → AltTexter to revoke it. Uninstalling the plugin deletes the token, the prompt, usage counters, and queued jobs.

= Which images are skipped? =

Images that already have alt text (auto-generate only), files that are not JPEG, PNG, GIF, or WebP, files outside the uploads directory, and files larger than 20 MB.

= How do I get bulk generation and a custom prompt? =

Those tools are part of AltTexter Pro, which comes with the paid plans and is downloaded from your aixplugins account after upgrading. This plugin does not include them, and single-image generation here is not time-limited.

= Which model is used? =

The hosted AltTexter API writes the description with an OpenAI vision model. The plugin has no model setting.


== Screenshots ==

1. The Media Library, with product and studio photos that already have descriptions.
2. Attachment details, with a generated description in WordPress's Alternative Text field and the Generate AI Alt Text control.
3. Settings → AltTexter on the free plugin, showing the site connection and the recent generation log.
4. Settings → AltTexter on a paid plan, with auto-generate on upload, a custom prompt, and auto-apply.
5. The Bulk Optimizer (AltTexter Pro), reviewing images that are still missing alt text.
6. The Media Library audit (AltTexter Pro), with a coverage score and a list of images still missing alt text.

== External services ==

AltTexter does not run an AI model inside WordPress. It relies on two external services, described below. Nothing is sent to either service until an administrator opts in or clicks a button; activating the plugin alone sends nothing.

= AltTexter API (api.aixplugins.com) =

The AltTexter API is a hosted service run by aixplugins, the author of this plugin. It writes the alt text: the plugin sends it an image and receives a short description back. The plugin cannot generate alt text without it.

What is sent, and when:

* When an administrator clicks Connect AltTexter (Settings → AltTexter): the Freemius install ID and install secret, the license ID and license key (only if a paid license is active), the site address (home URL), and the plan name are sent to `https://api.aixplugins.com/alttexter/sites/connect`. The API checks them with Freemius and returns a site token, which is stored on your site.
* When a user clicks Generate AI Alt Text on an image (Media Library, attachment screen, or media modal): the image file (base64-encoded), its MIME type and file name, the prompt text, the plugin version, and the plan name are sent to `https://api.aixplugins.com/alttexter/generate`, with the site token. The returned text is saved as the image's alt text. The API passes the image and prompt to OpenAI to write the description; the image is not stored by the AltTexter API.
* When an administrator opens Settings → AltTexter while connected: the site token is sent to `https://api.aixplugins.com/alttexter/usage` to show this month's credits.
* When an administrator clicks Disconnect, or the plugin is deleted: the site token is sent to `https://api.aixplugins.com/alttexter/sites/disconnect` so the API revokes it.

The plugin never sends post content, user accounts, or images you did not choose. Do not generate alt text for images you are not allowed to share with these services.

* AltTexter API terms of use: https://aixplugins.com/terms
* AltTexter API privacy policy: https://aixplugins.com/privacy
* OpenAI terms of use: https://openai.com/policies/row-terms-of-use/
* OpenAI privacy policy: https://openai.com/policies/row-privacy-policy/

= Freemius (freemius.com) =

Freemius, Inc. provides the opt-in, account, licensing, pricing, and checkout screens through the Freemius SDK included in this plugin. The AltTexter API also uses the Freemius install ID to verify a site when it connects.

What is sent, and when:

* Only if an administrator clicks Allow & Continue on the optional opt-in screen (or later on Settings → AltTexter): the administrator's display name and email address, the site URL and title, the WordPress, PHP, and plugin versions, and the site language are sent to Freemius (`https://api.freemius.com`). Sharing the list of installed plugins and themes is off by default.
* After opting in: plugin activation, deactivation, and uninstall events and a periodic sync of the same site details are sent to Freemius. You can disconnect from the plugin's Account page.
* When an administrator opens the Pricing page or a checkout: plan and price data are loaded from Freemius, and the checkout runs on `https://checkout.freemius.com`.

If you skip the opt-in, the plugin sends nothing to Freemius.

* Freemius terms of service: https://freemius.com/terms/
* Freemius privacy policy: https://freemius.com/privacy/

== Changelog ==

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
