# Modo Comments

[Polska wersja](README.md)

A complete commenting system for **Modo CMS 3.x**: guest and logged-in comments,
threaded replies, moderation, captcha, e-mail notifications, anti-spam and
privacy (GDPR) tools.

Repository: [ModoCMS-Plugins/plugin-modo-comments](https://github.com/ModoCMS-Plugins/plugin-modo-comments)

☕ Support: [ko-fi.com/multicolorplugins](https://ko-fi.com/multicolorplugins)

---

## Installation

1. Download this repository (**Code → Download ZIP**) or clone it — it contains
   only this plugin.
2. Copy the **contents** of the archive into `plugins/modo-comments/` in your
   Modo CMS installation:

   ```text
   plugins/
   └── modo-comments/
       ├── modo-comments.php
       ├── plugin.json
       ├── assets/
       │   ├── modo-comments.css
       │   ├── modo-comments.js
       │   ├── admin.css
       │   ├── admin.js
       │   └── lang/
       ├── README.md
       ├── README.en.md
       ├── CHANGELOG.md
       └── LICENSE
   ```

3. Open the admin panel: **Plugins → Plugins**.
4. Find **Modo Comments** and click **Activate**.
5. Open **Plugins → Comments → Settings** and configure captcha, moderation and
   notifications.
6. Comments appear automatically below posts.
7. Clear the page cache (Admin → Cache) if caching is enabled.

Requirements: PHP 8.0+ (as required by Modo CMS), `pdo_sqlite` and `mbstring`
extensions. The `data/` directory must be writable by PHP.

> Deactivating the plugin does **not** delete data. Use
> **Settings → Privacy and data removal** to remove it.

---

## Features

### Frontend

- comments below posts (optionally below pages),
- threaded replies with a configurable maximum depth,
- pagination and sorting,
- stable `#comment-ID` permalinks,
- form works without JavaScript,
- avatars: initials or optional Gravatar,
- safe formatting: new lines and automatic links, no raw HTML,
- optional guest-detail cookie,
- reply notifications,
- global / per-post comment closing,
- theme functions and shortcodes:

```php
<?php modo_comments(); ?>
<?php the_comments(); ?>
<?php echo modo_comments_count(); ?>
<?php if (modo_comments_open()): ?> ... <?php endif; ?>
<?php modo_recent_comments(5); ?>
```

```text
[modo_comments]
[modo_comments id="123"]
[modo_recent_comments limit="5"]
```

### Moderation

- statuses: `pending`, `approved`, `spam`, `trash`,
- **Plugins → Comments** screen with tabs, filters, search, pagination and
  counters,
- single and bulk actions: approve, pending, spam, trash, delete,
- edit comment data and content,
- administrator reply published as an approved comment,
- CSV export (with Excel formula-injection protection),
- empty spam / trash,
- dashboard widget with quick actions,
- comments panel in the post editor for editors,
- signed one-click moderation links in e-mails (14 days),
- audit log entries.

> **Note:** the full moderation screen is available to administrators because
> the core `admin/plugins.php` requires `manage_settings`. Editors and authors
> get the dashboard widget and the per-post comments panel.

### Captcha and anti-spam

- CSRF on every form and action,
- honeypot + signed time trap,
- per-IP and per-e-mail rate limits,
- duplicate detection,
- link limit,
- blocked words list,
- optional moderation of all new comments,
- captcha:
  - built-in image captcha (GD) with a math fallback,
  - hCaptcha,
  - Google reCAPTCHA v2/v3,
  - Cloudflare Turnstile,
  - `auto` mode: first configured provider, otherwise the built-in captcha (image, or math without GD).

> The image captcha is visual. If accessibility matters more than the extra
> protection, choose **Math question** as the built-in captcha style.

### E-mail notifications

All messages go through `Core\Mailer`, so they use the global SMTP/PHP `mail()`
configuration from Modo CMS.

- administrator notification about a new comment,
- commenter notification on approval,
- parent-comment author notification on reply,
- optional `Reply-To` set to the commenter,
- unsubscribe link,
- test message from the settings screen.

### Privacy / GDPR

- e-mail is never published,
- IP storage modes: `none` / `hash` (default) / `full`,
- retention period for spam, trash and stored IP data,
- delete all comments by e-mail address,
- CSV export,
- manual cleanup,
- full plugin-data removal with double confirmation.

---

## Settings

Panel: **Plugins → Comments → Settings**.

Most important options:

| Section | Option | Default |
|---|---|---|
| General | Enable comments | yes |
| General | Automatic display | below posts |
| General | Close after days | 0 (never) |
| General | Comments per page | 20 |
| General | Reply depth | 3 |
| Moderation | Hold new comments | yes |
| Moderation | Auto-approve logged-in users | yes |
| Captcha | Mode | auto |
| Captcha | Built-in style | auto (image when GD is available) |
| Captcha | Code length | 5 |
| Captcha | Validity | 900 s |
| Captcha | Honeypot | yes |
| Captcha | Minimum submit time | 3 s |
| Captcha | Rate limit | 5 / 3600 s |
| Notifications | Notify administrator | yes |
| Notifications | Notify author on approval | yes |
| Notifications | Notify about replies | yes |
| Privacy | IP storage | hash |
| Privacy | Retention | 90 days |
| Privacy | Require policy acceptance | no |
| Privacy | Policy URL | empty |
| Privacy | Policy version | empty |

---

## 3a. Privacy policy acceptance (GDPR)

This is **not legal advice**. Consult a lawyer before deployment.

### Is a “privacy policy checkbox” always required?

There is no single EU rule that always requires ticking “I accept the privacy
policy” to post a comment. The key points are:

- **Information obligation** — Articles 12–14 GDPR: the controller must clearly
  explain what data is collected, for what purpose, on which legal basis, how
  long it is kept and what rights the person has.
- **Legal basis** — Article 6 GDPR. Comments often rely on:
  - **legitimate interest** (Art. 6(1)(f)) — information and the right to object
    (Art. 21) are required; a checkbox does not have to block the comment,
  - **consent** (Art. 6(1)(a)) — consent must be freely given, specific,
    informed and unambiguous (Art. 4(11) and Art. 7 GDPR); pre-ticked boxes are
    invalid.
- **ePrivacy / cookies** — Article 5(3) of Directive 2002/58/EC: consent is
  required for storing/accessing information on terminal equipment unless it is
  strictly necessary for the service. This covers e.g. a “remember me” cookie.
  Session/CSRF cookies are usually strictly necessary and exempt.

The plugin gives you an **option**, not an automatic obligation. Enable it only
if your privacy policy or legal basis requires it.

### What the option does

With **Require privacy policy acceptance before commenting** enabled:

- the form shows a checkbox with a link to the policy,
- comments cannot be submitted without it (server-side validation),
- each comment stores `privacy_accepted`, `privacy_version` and
  `privacy_accepted_at`,
- the data is visible in the moderation panel and CSV export.

Settings: **Plugins → Comments → Settings → Privacy** — policy URL, version
(e.g. `2026-12-11`), optional custom label (`{policy}` placeholder).

### Important

- A privacy-policy checkbox does not replace the privacy information itself.
- Do not bundle comment consent with newsletter or marketing consent.
- Consider separate consent for the “remember me” cookie, Gravatar and external
  captchas (hCaptcha / reCAPTCHA / Turnstile), as they may involve device access
  or data sent to a third party.
- The built-in image captcha runs locally and does not require consent for a
  third-party cookie.

Sources:

- [GDPR — EUR-Lex](https://eur-lex.europa.eu/eli/reg/2016/679/oj)
- [EDPB Guidelines 05/2020 — consent](https://www.edpb.europa.eu/documents/guideline/guidelines-052020-on-consent-under-regulation-2016679_en)
- [EDPB Guidelines 1/2024 — legitimate interest](https://www.edpb.europa.eu/system/files/2024-10/edpb_guidelines_202401_legitimateinterest_en.pdf)
- [EDPB Guidelines 2/2023 — Art. 5(3) ePrivacy](https://www.edpb.europa.eu/documents/guideline/guidelines-22023-on-technical-scope-of-art-53-of-eprivacy-directive_en)
- [European Commission — legal grounds for processing](https://commission.europa.eu/law/law-topic/data-protection/information-business-and-organisations/legal-grounds-processing-data_en)

---

## Theme integration

Comments are appended automatically through the `the_content` filter (priority
30). For full control, set:

**Settings → General → Automatically show comments → Only via template function or shortcode**

and add one of these to `single.php` / `page.php`:

```php
<?php modo_comments(); ?>
```

or in the post content:

```text
[modo_comments]
```

Additional helpers:

```php
modo_comments_count(?int $pageId = null): int
modo_comments_open(?int $pageId = null): bool
modo_recent_comments(int $limit = 5, bool $echo = true): string
```

You can override colours in your theme CSS:

```css
.modo-comments {
    --mcmt-accent: #0d6efd;
    --mcmt-border: rgba(0, 0, 0, 0.15);
}
```

---

## Hooks

| Hook | Purpose |
|---|---|
| `the_content` (20) | `[modo_comments]` / `[modo_recent_comments]` shortcodes |
| `the_content` (30) | automatic comments block |
| `theme-header` / `theme-footer` | frontend CSS/JS |
| `admin_head` / `admin_footer` | admin CSS/JS and the post-editor panel |
| `admin_dashboard_widgets` | dashboard widget |
| `plugins_loaded` | plugin registration and menu item |

Custom extension hooks:

```php
\Core\Hooks::doAction('modo_comments_after_submit', $commentId, $status);
\Core\Hooks::applyFilters('modo_comments_content_html', $html, $comment);
\Core\Hooks::doAction('modo_comments_after_moderate', $commentId, $status);
```

---

## Security

- all SQL through PDO prepared statements,
- all output escaped (`htmlspecialchars`, `ENT_QUOTES`, UTF-8),
- CSRF on forms and admin actions,
- HMAC-signed moderation and unsubscribe links,
- constant-time token comparison (`hash_equals`),
- rate limits and duplicate detection,
- no raw HTML in comments,
- pages containing the comment form are excluded from the full-page cache
  (the `mf_csrf` marker is recognised by `Core\PageCache`).

---

## Troubleshooting

**Comments do not appear**
- check that the plugin is active,
- check **Settings → General → Automatically show comments**,
- check the per-post toggle in the editor,
- make sure the theme calls `page_content()` / `the_content`.

**“Security token expired”**
- clear the page cache and reload,
- make sure PHP sessions work correctly.

**Captcha does not work**
- in `auto` mode the plugin uses the first provider with complete keys,
- without keys it falls back to the built-in captcha (image or math question),
- make sure the server can make outbound HTTPS requests.

**No e-mails**
- check **Settings → E-mail** in Modo CMS,
- use **Plugins → Comments → Settings → Send a test e-mail**,
- check `data/logs/app.log`.

**Editor cannot see the full moderation screen**
- this is a core limitation: `admin/plugins.php` requires `manage_settings`,
- editors get the dashboard widget and the post-editor comments panel.

---

## Uninstall

1. Deactivate the plugin in **Plugins**.
2. To remove data: **Plugins → Comments → Settings → Privacy and data removal →
   Remove all plugin data**.
3. Delete `plugins/modo-comments/`.

---

## Translations

The interface is available in Polish and English. Dictionaries live in
`assets/lang/pl.php` and `assets/lang/en.php`. Keys are English source strings,
so adding another language means copying a file and translating the values.

---

## Support

The plugin is free. If it saves you time — ☕
[buy me a coffee](https://ko-fi.com/multicolorplugins). Report bugs and ideas in
[issues](https://github.com/ModoCMS-Plugins/plugin-modo-comments/issues).

---

## License

MIT. See the `LICENSE` file.
