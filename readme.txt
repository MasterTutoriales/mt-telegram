=== MT Telegram ===
Contributors: mastertutoriales
Tags: telegram, channel, autopost, whatsapp, social
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Posts every new article to a Telegram channel as soon as it is published, and prepares the text for a WhatsApp channel, ready to copy. The bot token is stored encrypted and never shown.

== Description ==

* New posts (published by hand or scheduled) are sent to the Telegram channel a few seconds after they go live, with a large link preview of the featured image.
* Per-post "Do not post to Telegram" checkbox, excluded categories and post types.
* Message templates with {titulo}, {extracto}, {url}, {categoria}, {sitio}. The excerpt is the Rank Math SEO description or the post excerpt (max. 220 characters).
* WhatsApp: there is no official API to post to WhatsApp channels, so the editor shows the message ready to copy, and the bot can also send it to you privately.
* Manual "Post now" / "Post again" button in the editor, token check (getMe) and a private test message that never posts to the channel.
* Log of the last 20 sends, without the token.
* Export and import settings as JSON (never the token or the private chat).

= Token storage =

* The token is encrypted with libsodium (secretbox). The key is derived with HKDF from the WordPress security keys in wp-config.php, with a context unique to this plugin, and the option is not autoloaded.
* The settings screen never prints the token; errors and the log mask it.
* Alternatively define MT_TELEGRAM_TOKEN in wp-config.php: then nothing is stored in the database.
* This protects against a leak of the database alone (backup, export, SQL read). It does not protect against someone who has both the files and the database. Give the bot only the "Post messages" right in the channel; revoke the token with /revoke in @BotFather if needed.
* If the WordPress security keys change, the token can no longer be decrypted: nothing is sent and the settings screen asks for it again.

== External services ==

This plugin connects to the Telegram Bot API (https://api.telegram.org) to send messages to the channel and, optionally, to your private chat, and to check the token (getMe). It sends the bot token (in the URL, over HTTPS), the chat ID, the message text (title, excerpt and URL of the post) and the link preview settings. Nothing is sent until you add a token and a channel and turn on automatic posting. Telegram terms: https://telegram.org/tos/bot-developers and privacy policy: https://telegram.org/privacy

== Changelog ==

= 1.0.0 =
* First version.
