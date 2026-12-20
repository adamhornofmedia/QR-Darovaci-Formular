=== Hornof Czech QR Donation Form ===
Contributors: hornofcz
Tags: donation, qr code, qr platba, payment, czech
Requires at least: 5.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Donation form that creates a Czech QR payment code (QR Platba) in the visitor's browser.

== Description ==

Add a simple donation form to any page. The donor picks an account and a purpose, enters a name and an amount, and gets a QR code to scan in a Czech banking app.

* Several bank accounts
* Predefined payment messages with the `{{name}}` placeholder for the donor's name
* IBAN calculated from the Czech account number, with a check for typos
* QR codes follow the Czech QR Platba format (SPD 1.0), in CZK
* No external service: the code is generated in the browser, and the plugin does not store or send the donor's name or amount

The plugin is made for Czech non-profits and associations, who may know it as "QR Darovací Formulář". It is in English and includes a Czech translation.

= Usage =

Insert the shortcode `[qr_darovaci_formular]`. To show only one account, add its position counted from 0: `[qr_darovaci_formular account="0"]`.

= Source code =

The plugin is developed at [GitHub](https://github.com/adamhornofmedia/QR-Darovaci-Formular). It bundles [qrcode.js](https://github.com/davidshimjs/qrcodejs) (MIT license) as `js/qrcode.min.js`. The human-readable source is [qrcode.js in the same project](https://github.com/davidshimjs/qrcodejs/blob/master/qrcode.js).

== Installation ==

1. Install and activate the plugin.
2. Open "QR Donation Form" in the admin menu and add a bank account.
3. Insert `[qr_darovaci_formular]` into a page.

== Frequently Asked Questions ==

= Does the plugin process payments? =

No. It only creates a QR code with payment details. The donor sends the payment from their own banking app.

= Why does the message have no diacritics? =

Plain characters keep the code readable in banking apps. The message is limited to 60 characters.

== Changelog ==

= 2.2.1 =
* Changed: the plugin is now called Hornof Czech QR Donation Form (formerly QR Darovací Formulář). The shortcode and settings stay the same.

= 2.2.0 =
* Fixed: no QR code was created for messages containing a dash such as "–".
* Fixed: the `ucet` shortcode parameter was ignored.
* Fixed: the form did nothing for accounts without predefined messages.
* Fixed: only the first form on a page worked.
* Added: English interface with a bundled Czech translation, the `{{name}}` placeholder and the `account` parameter. The older `{{jmeno}}` and `ucet` still work.
* Added: account number validation and admin notices.
* Changed: scripts and styles are loaded from files. HTML ids were replaced by classes starting with `qrdf-`.
