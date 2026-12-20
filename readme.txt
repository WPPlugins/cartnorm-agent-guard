=== Cartnorm Agent Guard ===
Contributors: cartnorm
Tags: mcp, ai, woocommerce, privacy, abilities
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let AI assistants work with your site safely: customer data masked, risky actions blocked until you allow them, every call logged.

== Description ==

AI assistants such as Claude, ChatGPT and Cursor can now talk to WordPress through the official **MCP Adapter** and the WordPress Abilities API. WooCommerce registers abilities for orders and products, other plugins add their own. That is useful, and it is also a direct line from an AI service to your customers' names, e-mails, phone numbers and addresses, and to actions that change prices, orders and content.

Cartnorm Agent Guard sits between the AI and your site. It works with the official MCP Adapter, so every AI client that connects through it is covered: tools, resources and prompts. It does not change anything for people: your admin, your shop and the REST API work as before for everyone except the AI users it creates.

= Customer data is masked =

* Before an answer goes back to the AI, **names, e-mails, phone numbers, street addresses, postcodes and companies in the fields where they are stored** (billing, shipping, customers, users, contacts) **are replaced by placeholders** such as `[[email_3f9a1c22b07d4e5f]]`. E-mails, phone numbers, IP addresses, IBANs and card numbers are also found inside free text.
* **Names typed into free text** (a customer note, a post) **cannot always be recognised.** Strict mode masks customer notes completely; use the "Try it" box to check your own data.
* **The AI can still work with them.** When it uses a placeholder in an action (search orders by e-mail, add a note "Customer [[email_…]] asked about delivery"), Agent Guard puts the real value back on your server. The AI never sees it.
* Placeholders belong to one AI user and expire after 24 hours. Unknown or foreign placeholders are refused.
* **Standard** mode keeps city and country, so the AI can still tell you where your customers are. **Strict** mode hides those too, plus customer notes and any long number that looks like a phone number.
* A "Try it" box shows exactly what the AI would receive for any text you paste.

= You decide what the AI may do =

* A list of everything an AI can do on your site, from WordPress, WooCommerce and your plugins, marked "Reads" or "Changes".
* **Reading is allowed, anything that changes data is blocked until you allow it.** Allow or block each action with one click.
* Blocked actions are hidden from the AI (in its lists of tools, resources and prompts), so it does not keep trying them. If it does, it gets a clear message telling it to ask you.
* **Placeholders cannot be used to reveal data:** if an action would send a real value back to the AI, it is replaced by its placeholder again.

= Connect an AI in a minute =

* Create a separate WordPress user for each AI, with a limited role: **Look only**, **Content** (like an editor) or **Shop** (like a shop manager). It signs in with an application password, never with yours, and can be removed at any time.
* **AI users can only use the MCP endpoint**, where every call is checked. Their password does not open the rest of the REST API, XML-RPC or the login screen, and their roles never include site settings, user management, import/export or raw HTML.
* While Agent Guard is deactivated, AI users can only read; activating it restores their access.
* Ready-to-paste settings for **Claude Desktop, Claude Code, Cursor and VS Code**, with copy buttons.
* A warning when administrators have application passwords, because an AI connected as an administrator can do everything.

= Every call logged =

* Every MCP call that reaches Agent Guard: time, AI user and client, action, result (ran, stopped, error), how many values were hidden, and the input with personal data masked.
* Filters by result, automatic clean-up after 30 days (adjustable).

= Shop insights for the AI =

Two extra read-only abilities that give an AI useful answers without any customer data:

* **Sales report:** revenue, paid orders, average order value, refunds and best-selling products for a period.
* **Stock alerts:** products that are out of stock or below the low-stock threshold.

= Agent Guard Pro =

For shops that want the AI to do more, with a safety net:

* **Ask me first:** chosen actions wait for your approval (in the admin or by e-mail) instead of being blocked.
* **Undo:** a snapshot before every change by the AI, restore with one click for 72 hours.
* Bulk product and price changes with a preview, limits per hour, and log export for GDPR records.

== Installation ==

1. Install and activate **MCP Adapter** (by WordPress.org) and this plugin. WordPress shows the dependency on the plugin screen.
2. Go to **Tools → Agent Guard**. The Overview tab shows what is ready and what is missing.
3. On **Connect an AI**, create an AI user, choose its access level and copy the settings into your AI client.
4. On **What AI may do**, allow the actions that change data that you want the AI to use.

Application passwords need HTTPS (or a local development site), and some security plugins turn them off. The Overview tab tells you if they are not available.

== Frequently Asked Questions ==

= Does this plugin send data to an AI service? =

No. Agent Guard does not contact any outside service. AI clients connect to your site through the MCP Adapter; Agent Guard filters what they can do and what they receive.

= Which AI clients work? =

Every client that connects through the MCP Adapter: Claude Desktop and Claude Code, Cursor, VS Code, ChatGPT connectors and others that support MCP.

= Is WooCommerce required? =

No. Without WooCommerce the guard, masking and log work for every ability on the site; the shop insights and order masking simply have nothing to do.

= Does it change the normal REST API or my admin? =

Not for people. Calls through the MCP Adapter are checked and masked, and the AI users created by Agent Guard can only use MCP. If you connect an AI with an administrator's own application password instead, its MCP calls are still checked, but other REST routes are not, so use AI users.

= Where are the real values for placeholders stored? =

In a table in your own database, tied to the AI user, and deleted after 24 hours.

= Can masking miss something? =

Fields are recognised by their names (billing and shipping data, customers, users, contacts, addresses, in snake_case or camelCase, also inside JSON text). In free text (notes, post content) e-mails, phone numbers, IP addresses, IBANs and card numbers are recognised; names inside free text cannot always be recognised. Strict mode masks customer notes completely. Use the "Try it" box with your own data, and tell us about fields we miss.

== Privacy ==

Agent Guard does not send data anywhere. It stores on your site:

* an activity log of AI calls (action, result, AI user, client name, input with personal data masked), deleted after the number of days you choose (30 by default);
* the real values behind placeholders, per AI user, deleted after 24 hours.

Storing the input can be turned off in the settings. When you delete the plugin, the settings, the log and the AI users created by it are removed if you turn on "On uninstall" in the settings.

== Screenshots ==

1. Overview: what is protected and what the AI did in the last 7 days.
2. What AI may do: every ability on the site, reading allowed, changes blocked until you allow them.
3. Customer data: masking modes and a live preview of what the AI receives.
4. Connect an AI: a separate user with limited rights and ready settings for Claude, Cursor and VS Code.
5. Activity: every AI call with its result and the number of hidden values.

== Changelog ==

= 1.0.0 =
* First release.
