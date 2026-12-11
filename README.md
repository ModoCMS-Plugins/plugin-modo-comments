# Modo Comments

[English version](README.en.md)

Kompletny system komentarzy dla **Modo CMS 3.x**: komentarze gości i zalogowanych
użytkowników, odpowiedzi w wątkach, moderacja, captcha, powiadomienia e-mail,
ochrona antyspamowa i narzędzia prywatności (RODO).

Repozytorium: [ModoCMS-Plugins/plugin-modo-comments](https://github.com/ModoCMS-Plugins/plugin-modo-comments)

☕ Wsparcie: [ko-fi.com/multicolorplugins](https://ko-fi.com/multicolorplugins)

Wtyczka działa w całości jako rozszerzenie — **nie modyfikuje plików core**.
Komentarze trzyma w tabeli `modo_comments`, ustawienia per wpis w
`modo_comment_page_settings`, a konfigurację globalną w istniejącej tabeli
`settings` z prefiksem `mcmt_`.

---

## 1. Instalacja

1. Pobierz repozytorium (**Code → Download ZIP**) albo sklonuj je — zawiera
   tylko tę wtyczkę.
2. Skopiuj **zawartość** archiwum do katalogu `plugins/modo-comments/`
   w instalacji Modo CMS:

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

3. Wejdź do panelu: **Plugins → Plugins**.
4. Znajdź **Modo Comments** i kliknij **Activate**.
5. Otwórz **Plugins → Comments → Settings** i skonfiguruj captchę, moderację
   oraz powiadomienia.
6. Komentarze pojawią się automatycznie pod wpisami.
7. Wyczyść cache stron (Panel → Cache), jeśli jest włączony.

Wymagania: PHP 8.0+ (zgodnie z Modo CMS), rozszerzenia `pdo_sqlite`, `mbstring`.
Katalog `data/` musi być zapisywalny przez PHP.

> Po dezaktywacji wtyczki dane **nie są usuwane**. Możesz je usunąć ręcznie w
> **Settings → Privacy and data removal**.

---

## 2. Funkcje

### Frontend

- komentarze pod wpisami (opcjonalnie także pod stronami),
- odpowiedzi w wątkach z konfigurowalną maksymalną głębokością,
- paginacja i sortowanie (najstarsze/najnowsze),
- stałe linki `#comment-ID`,
- formularz działający bez JavaScriptu,
- avatary: inicjały lub opcjonalnie Gravatar,
- bezpieczne formatowanie: nowe linie i automatyczne linki, bez surowego HTML,
- zapamiętywanie danych gościa w cookie (opcjonalnie),
- powiadomienia o odpowiedziach,
- zamykanie komentarzy globalnie, po X dniach lub per wpis,
- funkcje motywu i shortcode’y:

```php
<?php modo_comments(); ?>          // wyświetla komentarze dla bieżącego wpisu
<?php the_comments(); ?>           // alias
<?php echo modo_comments_count(); ?> // liczba zatwierdzonych komentarzy
<?php if (modo_comments_open()): ?> ... <?php endif; ?>
<?php modo_recent_comments(5); ?>  // ostatnie komentarze
```

```text
[modo_comments]
[modo_comments id="123"]
[modo_recent_comments limit="5"]
```

### Moderacja

- statusy: `pending`, `approved`, `spam`, `trash`,
- panel **Plugins → Comments** z zakładkami, filtrami, wyszukiwaniem,
  paginacją i licznikami,
- akcje pojedyncze i zbiorcze: zatwierdź, oczekujące, spam, kosz, usuń,
- edycja treści i danych autora,
- odpowiedź administratora jako zatwierdzony komentarz,
- eksport CSV (z ochroną przed formułami w Excelu),
- czyszczenie spamu i kosza,
- widget „Comments” na dashboardzie z szybkimi akcjami,
- panel komentarzy w edytorze wpisu (dla redaktorów),
- jednoklikowe linki moderacyjne w e-mailach (podpisane HMAC, ważne 14 dni),
- dziennik zdarzeń w `audit_log`.

> **Ważne:** pełny ekran moderacji jest dostępny dla administratorów, ponieważ
> core’owy `admin/plugins.php` wymaga uprawnienia `manage_settings`. Redaktorzy
> i autorzy otrzymują widget na dashboardzie oraz panel w edytorze wpisu.

### Antyspam i captcha

- CSRF na każdym formularzu i akcji,
- honeypot + podpisana pułapka czasowa,
- limit zapytań per IP i per e-mail,
- wykrywanie duplikatów,
- limit linków w treści,
- lista blokowanych słów,
- opcjonalna moderacja wszystkich nowych komentarzy,
- captcha:
  - wbudowana captcha obrazkowa (GD) z fallbackiem matematycznym,
  - hCaptcha,
  - Google reCAPTCHA v2/v3,
  - Cloudflare Turnstile,
  - tryb `auto`: pierwszy skonfigurowany dostawca, w razie braku — pytanie
    wbudowana captcha (obraz, a bez GD pytanie matematyczne).

> Captcha obrazkowa jest wizualna. Jeśli ważniejsza jest dostępność, wybierz
> **Pytanie matematyczne** jako styl wbudowanej captchy.

### Powiadomienia e-mail

Wszystkie wiadomości przechodzą przez `Core\Mailer`, więc używają globalnej
konfiguracji SMTP/PHP `mail()` z Modo CMS.

- administrator o nowym komentarzu (oczekującym lub zatwierdzonym),
- autor o zatwierdzeniu komentarza,
- autor komentarza nadrzędnego o odpowiedzi,
- opcjonalny `Reply-To` na adres autora,
- link wypisania się z powiadomień,
- testowa wiadomość z panelu.

### Prywatność / RODO

- e-mail nigdy nie jest publikowany,
- tryb przechowywania IP: `none` / `hash` (domyślnie) / `full`,
- retencja danych (spam, kosz, IP, user-agent),
- usuwanie wszystkich komentarzy po adresie e-mail,
- eksport CSV,
- ręczne czyszczenie danych,
- pełne usunięcie danych wtyczki z podwójnym potwierdzeniem.

---

## 3. Ustawienia

Panel: **Plugins → Comments → Settings**.

Najważniejsze opcje:

| Sekcja | Opcja | Domyślnie |
|---|---|---|
| General | Włącz komentarze | tak |
| General | Automatyczne wyświetlanie | pod wpisami |
| General | Zamknij po dniach | 0 (nigdy) |
| General | Komentarzy na stronę | 20 |
| General | Głębokość odpowiedzi | 3 |
| Moderation | Nowe komentarze do moderacji | tak |
| Moderation | Auto-akceptacja zalogowanych | tak |
| Captcha | Tryb | auto |
| Captcha | Wbudowany styl | auto (obraz, gdy GD) |
| Captcha | Długość kodu | 5 |
| Captcha | Ważność | 900 s |
| Captcha | Honeypot | tak |
| Captcha | Minimalny czas wysyłki | 3 s |
| Captcha | Limit komentarzy | 5 / 3600 s |
| Notifications | Powiadom administratora | tak |
| Notifications | Powiadom autora o zatwierdzeniu | tak |
| Notifications | Powiadom o odpowiedziach | tak |
| Privacy | Przechowywanie IP | hash |
| Privacy | Retencja | 90 dni |
| Privacy | Wymagaj akceptacji polityki | nie |
| Privacy | Adres polityki | pusty |
| Privacy | Wersja polityki | pusta |

---

## 3a. Polityka prywatności i zgoda (RODO)

To **nie jest porada prawna**. Przy wdrożeniu skonsultuj się z prawnikiem.

### Czy „checkbox akceptacji polityki prywatności” jest obowiązkowy?

Nie ma jednego unijnego przepisu, który zawsze wymaga zaznaczenia „akceptuję
politykę prywatności” przy komentowaniu. Kluczowe są:

- **Obowiązek informacyjny** — art. 12–14 RODO: administrator musi jasno
  poinformować, jakie dane zbiera, w jakim celu, na jakiej podstawie prawnej,
  jak długo je przechowuje i jakie prawa przysługują osobie.
- **Podstawa prawna** — art. 6 RODO. Dla komentarzy często stosuje się:
  - **uzasadniony interes** (art. 6 ust. 1 lit. f) — wtedy potrzebna jest
    informacja i możliwość wniesienia sprzeciwu (art. 21), a checkbox nie musi
    być warunkiem wysłania komentarza,
  - **zgodę** (art. 6 ust. 1 lit. a) — wtedy zgoda musi być dobrowolna,
    konkretna, świadoma i jednoznaczna (art. 4 pkt 11 i art. 7 RODO), a checkbox
    nie może być zaznaczony z góry.
- **ePrivacy / cookies** — art. 5 ust. 3 dyrektywy 2002/58/WE: zgoda jest
  wymagana m.in. na zapisywanie informacji w przeglądarce, jeśli nie jest to
  ściśle konieczne do świadczenia usługi. Dotyczy to np. cookie „zapamiętaj
  moje dane”. Sesja/CSRF są zwykle niezbędne, więc są wyłączone z wymogu zgody.

Wtyczka daje **opcję**, a nie automatyczny obowiązek. Włącz ją, jeśli Twoja
polityka prywatności lub podstawa prawna tego wymaga.

### Co robi ta opcja

Po włączeniu **Require privacy policy acceptance before commenting**:

- w formularzu pojawia się checkbox z linkiem do polityki,
- bez zaznaczenia komentarz nie zostanie wysłany (walidacja serwerowa),
- przy komentarzu zapisywane są: `privacy_accepted`, `privacy_version`,
  `privacy_accepted_at`,
- dane widać w panelu moderacji i w eksporcie CSV.

Ustawienia: **Plugins → Comments → Settings → Privacy** — adres polityki,
wersja (np. `2026-12-11`), własna etykieta (placeholder `{policy}`).

### Ważne

- Sama „akceptacja polityki” nie zastępuje informacji o przetwarzaniu.
- Nie łącz zgody na komentarz z zgodą na newsletter lub marketing.
- Osobno rozważ zgodę na cookie „zapamiętaj mnie”, Gravatar oraz zewnętrzne
  captche (hCaptcha / reCAPTCHA / Turnstile), bo mogą wiązać się z dostępem do
  urządzenia lub danymi przekazywanymi do dostawcy.
- Wbudowana captcha obrazkowa działa lokalnie i nie wymaga zgody na cookie
  podmiotu trzeciego.

Źródła:

- [RODO — EUR-Lex](https://eur-lex.europa.eu/eli/reg/2016/679/oj)
- [EDPB Guidelines 05/2020 — zgoda](https://www.edpb.europa.eu/documents/guideline/guidelines-052020-on-consent-under-regulation-2016679_en)
- [EDPB Guidelines 1/2024 — uzasadniony interes](https://www.edpb.europa.eu/system/files/2024-10/edpb_guidelines_202401_legitimateinterest_en.pdf)
- [EDPB Guidelines 2/2023 — art. 5(3) ePrivacy](https://www.edpb.europa.eu/documents/guideline/guidelines-22023-on-technical-scope-of-art-53-of-eprivacy-directive_en)
- [KE — podstawy prawne przetwarzania](https://commission.europa.eu/law/law-topic/data-protection/information-business-and-organisations/legal-grounds-processing-data_en)

---

## 4. Integracja z motywem

Komentarze są domyślnie dopinane przez filtr `the_content` (priorytet 30).
Jeśli wolisz pełną kontrolę, ustaw w panelu:

**Settings → General → Automatically show comments → Only via template function or shortcode**

a następnie w `single.php` / `page.php` dodaj:

```php
<?php modo_comments(); ?>
```

lub w treści wpisu:

```text
[modo_comments]
```

Dodatkowe funkcje:

```php
modo_comments_count(?int $pageId = null): int
modo_comments_open(?int $pageId = null): bool
modo_recent_comments(int $limit = 5, bool $echo = true): string
```

Kolory można nadpisać w CSS motywu:

```css
.modo-comments {
    --mcmt-accent: #0d6efd;
    --mcmt-border: rgba(0, 0, 0, 0.15);
}
```

---

## 5. Hooki dla desarrollera

Wtyczka używa standardowych hooków Modo CMS:

| Hook | Przeznaczenie |
|---|---|
| `the_content` (20) | shortcode `[modo_comments]` / `[modo_recent_comments]` |
| `the_content` (30) | automatyczne dopięcie komentarzy |
| `theme-header` / `theme-footer` | CSS/JS frontendu |
| `admin_head` / `admin_footer` | CSS/JS panelu + panel komentarzy wstrzykiwany do formularza edycji wpisu |
| `admin_dashboard_widgets` | widget na dashboardzie |
| `plugins_loaded` | rejestracja pluginu i pozycji w menu |

Własne hooki do rozbudowy:

```php
\Core\Hooks::doAction('modo_comments_after_submit', $commentId, $status);
\Core\Hooks::applyFilters('modo_comments_content_html', $html, $comment);
\Core\Hooks::doAction('modo_comments_after_moderate', $commentId, $status);
```

---

## 6. Bezpieczeństwo

- wszystkie zapytania SQL przez PDO prepared statements,
- wszystkie wyjścia escapowane (`htmlspecialchars`, `ENT_QUOTES`, UTF-8),
- CSRF na formularzach i akcjach administracyjnych,
- podpisane HMAC linki moderacyjne i wypisania,
- stałe porównywanie tokenów (`hash_equals`),
- limit zapytań i wykrywanie duplikatów,
- brak surowego HTML w komentarzach,
- cache stron z formularzem komentarzy jest wyłączany automatycznie
  (pole `mf_csrf` jest rozpoznawane przez `Core\PageCache`).

---

## 7. Rozwiązywanie problemów

**Komentarze się nie pokazują**
- sprawdź, czy wtyczka jest aktywna,
- sprawdź **Settings → General → Automatically show comments**,
- sprawdź, czy wpis nie ma wyłączonych komentarzy w panelu edycji,
- sprawdź, czy motyw wywołuje `page_content()` / `the_content`.

**Formularz zwraca „Security token expired”**
- wyczyść cache stron (`Settings → Performance`) i odśwież stronę,
- upewnij się, że sesje PHP działają poprawnie.

**Captcha nie działa**
- w trybie `auto` wtyczka użyje pierwszego dostawcy z kompletnymi kluczami,
- jeśli kluczy brak, wróci do wbudowanej captchy (obraz lub pytanie matematyczne),
- sprawdź, czy serwer może wykonywać wychodzące połączenia HTTPS.

**Brak e-maili**
- sprawdź **Settings → E-mail** w Modo CMS,
- użyj **Plugins → Comments → Settings → Send a test e-mail**,
- sprawdź log `data/logs/app.log`.

**Redaktor nie widzi pełnego panelu**
- to ograniczenie core: `admin/plugins.php` wymaga `manage_settings`,
- redaktor ma widget na dashboardzie i panel w edytorze wpisu.

---

## 8. Odinstalowanie

1. Dezaktywuj plugin w **Plugins**.
2. Aby usunąć dane: **Plugins → Comments → Settings → Privacy and data removal →
   Remove all plugin data**.
3. Usuń folder `plugins/modo-comments/`.

---

## 9. Tłumaczenia

Interfejs jest dostępny po polsku i angielsku. Słowniki leżą w
`assets/lang/pl.php` i `assets/lang/en.php`. Kluczem jest angielski tekst
źródłowy, więc dodanie kolejnego języka to skopiowanie pliku i przetłumaczenie
wartości.

---

## 10. Wsparcie

Wtyczka jest darmowa. Jeśli oszczędza Ci czas — ☕
[postaw kawę](https://ko-fi.com/multicolorplugins). Błędy i pomysły zgłaszaj w
[issues](https://github.com/ModoCMS-Plugins/plugin-modo-comments/issues).

---

## 11. Licencja

MIT. Zobacz plik `LICENSE`.
