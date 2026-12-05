=== ServerSMTP ===
Contributors: serversmtp
Tags: email, smtp, transactional email, woocommerce, wp_mail
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.10.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress and WooCommerce emails through the ServerSMTP API, with attachments, CC, BCC and delivery logs.

== Description ==

ServerSMTP replaces the default PHP mail transport with the [ServerSMTP](https://serversmtp.ro) transactional email API. Email sent with `wp_mail()`, including WooCommerce order emails and invoices, goes through Amazon SES from your verified sending domain.

* One-click quick connect: paste a single setup code generated in the ServerSMTP setup wizard (`serversmtp_setup_v1:...`) to automatically configure the API key, verified sender address, email transport and optional WooCommerce order events.
* Sends HTML and plain-text emails with one Reply-To address.
* Sends attachments, such as WooCommerce PDF invoices: up to 10 files and 10 MB in total. Embedded images are sent as regular attachments.
* Sends CC and BCC, up to 50 recipients in total. Every address counts as one email in your ServerSMTP plan.
* Keeps a short local send history (the last 100 attempts from the last 30 days) with links to the detailed delivery report in ServerSMTP.
* Never retries automatically and never falls back to another transport, so a message is not sent twice.
* No SMTP credentials to manage: the plugin uses an API key, which can also be defined in `wp-config.php`.
* WooCommerce order events (optional): when an order status changes, ServerSMTP receives an event with the customer email, phone, order data and automatically detected courier AWB (`{{tracking_number}}`, `{{awb}}` and `{{courier_name}}`) from popular Romanian courier plugins (Curiero, FAN Courier, Sameday, Cargus, DPD, GLS, Colete-Online, Ecolet, Packeta, Innoship and WooCommerce Shipment Tracking). Developers can still customize fields with the `serversmtp_order_event_data` filter.
* Form lead capture (optional): automatically sync contacts from Contact Form 7, WPForms and Elementor Forms into a ServerSMTP audience (`POST /v1/audiences/{id}/contacts`), with GDPR consent checkbox verification enabled by default.

A ServerSMTP account with an active subscription and a verified sending domain is required.

The plugin interface is in English and Romanian.

[SMTPWarden](https://smtpwarden.com) is the English entry point to the same ServerSMTP service. See the [English WooCommerce setup guide](https://smtpwarden.com/woocommerce-smtp) and [check your sending domain's DNS records](https://smtpwarden.com/check).

== Installation ==

1. In WordPress, go to Plugins > Add New > Upload Plugin. Select the ServerSMTP plugin ZIP file and activate it.
2. In ServerSMTP, verify your sending domain and create an API key dedicated to this site.
3. In WordPress, open Settings > ServerSMTP. Enter the sender address and the API key, then save.
4. Send a test email and open its report from the send history.
5. Enable "Send WordPress and WooCommerce emails through ServerSMTP" and save. Disable any other plugin that takes over `wp_mail()`.

To keep the key out of the database, define it in `wp-config.php`:

`define( 'SERVERSMTP_API_KEY', 'em_live_...' );`

== Frequently Asked Questions ==

= Do I need a ServerSMTP account? =

Yes. The plugin sends through the ServerSMTP API, which requires an account, an active subscription and a verified sending domain. See [serversmtp.ro](https://serversmtp.ro).

= Can I use it together with another SMTP plugin? =

Use only one transport. Disable the other plugin's mailer, or leave ServerSMTP disabled in its settings.

= Why was an email with an attachment refused? =

Attachments must be readable on the server, not empty, at most 10 files and 10 MB in total, and must not be executable files. The send history and the WordPress `wp_mail_failed` action show the reason.

= Does the plugin store message contents? =

No. The local history stores only the date, subject, initial result and the ServerSMTP request ID. Message bodies, recipients and the API key are never written to the history.

== External services ==

This plugin connects to the ServerSMTP API (`https://api.serversmtp.ro/v1/send`), operated by Think AI SRL, to deliver the emails WordPress sends. It is only used after you enter an API key and enable the transport in Settings > ServerSMTP.

For each email, the plugin sends the sender address, the recipients (To, CC, BCC), the Reply-To address, the subject, the message body and any attachments, together with your API key. Nothing is sent when the transport is disabled.

If you enable WooCommerce order events, the plugin also calls `https://api.serversmtp.ro/v1/events` when an order status you mapped changes. It sends the event name, the customer billing email, the shipping or billing phone, the audience ID and the order number, total, currency, status name, courier AWB/name (if present on the order) and site name. Nothing is sent when order events are disabled.

If you enable form lead capture, the plugin calls `https://api.serversmtp.ro/v1/audiences/{audienceId}/contacts` when a form in Contact Form 7, WPForms or Elementor Forms is submitted (and consented, when consent verification is enabled). It sends the contact email, optional first/last name, phone and form title. Nothing is sent when form lead capture is disabled.

The service is provided under the ServerSMTP terms of service and privacy policy: [https://serversmtp.ro/legal](https://serversmtp.ro/legal).

== Screenshots ==

1. Settings > ServerSMTP: sender address, API key, test email and send history.

== Changelog ==

= 1.10.0 =
* Opt-in ServerSMTP discount coupons: a unique code from an automation email becomes a WooCommerce coupon the first time a customer enters it (percentage, single use, with an expiry date).

= 1.9.0 =
* Opt-in viewed product events (produs.vizualizat) for logged-in customers, for the ServerSMTP browse abandonment automation. Only customers who are already subscribed contacts receive it.

= 1.6.0 =
* Form lead capture also for Gravity Forms, Fluent Forms and Ninja Forms (name, email, phone and consent fields detected automatically).

= 1.5.0 =
* Opt-in form lead capture for Contact Form 7, WPForms and Elementor Forms into ServerSMTP audiences, with GDPR consent checkbox enforcement.

= 1.4.0 =
* Automatic courier AWB and carrier name detection for Romanian WooCommerce courier plugins (Curiero, FAN Courier, Sameday, Cargus, DPD, GLS, Colete-Online, Ecolet, Packeta, Innoship and WooCommerce Shipment Tracking), exposed as `tracking_number`, `awb` and `courier_name`.

= 1.3.0 =
* WooCommerce order events for ServerSMTP email and SMS automations, mapped per order status.

= 1.2.0 =
* English interface with a bundled Romanian translation, ready for WordPress.org.
* Settings link on the Plugins screen. Deleting the plugin removes its settings and local history.

= 1.1.0 =
* Attachments (up to 10 files, 10 MB in total), CC and BCC.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.9.0 =
Adds optional viewed product events for the browse abandonment automation.

= 1.6.0 =
Adds lead capture from Gravity Forms, Fluent Forms and Ninja Forms.

= 1.5.0 =
Adds optional lead capture from Contact Form 7, WPForms and Elementor Forms into ServerSMTP audiences.

= 1.4.0 =
Adds automatic AWB detection for Romanian courier plugins in WooCommerce order events (email and SMS).

= 1.3.0 =
Adds optional WooCommerce order events for email and SMS automations.

= 1.2.0 =
Adds the English interface and a bundled Romanian translation.
